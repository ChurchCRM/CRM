<?php

namespace ChurchCRM\Portal;

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\DonationFund;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\GivingScope;
use ChurchCRM\Service\PledgeCommitmentService;
use ChurchCRM\Service\PledgeProgressService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * A member's pledges in the Member Portal (RFC 0004 §2.1, D13–D21).
 *
 * A pledge is one group of pledge_plg rows: one row per fund, one fiscal year, one
 * owner (the member, or the household for its head), one schedule. A recurring pledge
 * stores the amount per gift and its first and last gift dates in the installment
 * columns; plg_amount holds the fiscal-year total, as office pledges do. Ending a
 * pledge moves its last gift date, so the total shrinks to the gifts up to the end.
 */
final class PortalPledgeService
{
    public const OWNER_ME = 'me';
    public const OWNER_HOUSEHOLD = 'household';
    public const SCHEDULES = ['Once', 'Weekly', 'Monthly', 'Quarterly'];

    public function __construct(private Person $actor, private GivingScope $scope)
    {
    }

    public function canPledgeForHousehold(): bool
    {
        return $this->scope->household;
    }

    /**
     * @return array<int, array{id: int, name: string, description: string}>
     */
    public function funds(): array
    {
        return array_map(
            static fn (DonationFund $fund): array => ['id' => (int) $fund->getId(), 'name' => (string) $fund->getName(), 'description' => (string) $fund->getDescription()],
            iterator_to_array(DonationFundQuery::create()->filterByActive('true')->orderByOrder()->find())
        );
    }

    /**
     * The fiscal years a member may pledge for: this one and the next, labelled by their dates.
     *
     * @return array<int, array{fyId: int, label: string, startDate: string, endDate: string}>
     */
    public static function pledgeYears(): array
    {
        $current = FiscalYearUtils::getCurrentFiscalYearId();

        return array_map(static fn (int $fyId): array => self::fiscalYear($fyId), [$current, $current + 1]);
    }

    /**
     * @return array{fyId: int, label: string, startDate: string, endDate: string}
     */
    public static function fiscalYear(int $fyId): array
    {
        $dates = FiscalYearUtils::getFiscalYearDatesById($fyId);

        return [
            'fyId'      => $fyId,
            'label'     => sprintf(gettext('%s – %s'), DateTimeUtils::formatDate($dates['startDate']), DateTimeUtils::formatDate($dates['endDate'])),
            'startDate' => $dates['startDate'],
            'endDate'   => $dates['endDate'],
        ];
    }

    /**
     * The member's pledges for last year, this year and the next, current year first.
     */
    public function cards(): array
    {
        $current = FiscalYearUtils::getCurrentFiscalYearId();
        $rows = $this->scope->filter(PledgeQuery::create())
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->filterByFyId($current - 1, Criteria::GREATER_EQUAL)
            ->orderById()
            ->find();

        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row->getGroupKey()] = true;
        }
        $cards = array_map(fn (string $groupKey): array => $this->card($groupKey), array_keys($groups));
        usort($cards, static function (array $a, array $b) use ($current): int {
            $rank = static fn (int $fy): int => $fy === $current ? 0 : ($fy > $current ? 1 : 2);

            return [$rank($a['fyId']), $a['id']] <=> [$rank($b['fyId']), $b['id']];
        });

        return $cards;
    }

    public function create(array $input): array
    {
        $owner = (string) ($input['owner'] ?? self::OWNER_ME);
        if (!in_array($owner, [self::OWNER_ME, self::OWNER_HOUSEHOLD], true)) {
            throw new PortalSelfServiceException(gettext('Choose who the pledge is from.'));
        }
        if ($owner === self::OWNER_HOUSEHOLD && !$this->scope->household) {
            throw new PortalSelfServiceException(gettext('Only the head of household can pledge for the household.'), [], 403);
        }
        $plan = $this->plan($input);
        $groupKey = $this->write(function (PledgeWriter $writer, ConnectionInterface $con) use ($owner, $plan): string {
            $this->refuseSecondPledge($owner, $plan, null, $con);

            return $writer->create($this->writeInput($owner, $plan));
        });

        return $this->card($groupKey);
    }

    public function update(int $pledgeId, array $input): array
    {
        $groupKey = $this->ownedGroup($pledgeId);
        $owner = $this->ownerOf($groupKey);
        $plan = $this->plan($input);
        $this->write(function (PledgeWriter $writer, ConnectionInterface $con) use ($owner, $plan, $groupKey): void {
            $this->refuseSecondPledge($owner, $plan, $groupKey, $con);
            $saved = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con);
            $writer->replace($groupKey, $this->writeInput($owner, $plan, iterator_to_array($saved)));
        });

        return $this->card($groupKey);
    }

    /**
     * Moves the last gift date back to the cutoff, today when none is given. A
     * cutoff past the current last gift date keeps that date: ending never adds
     * gifts. The pledge is read under its row locks, so two Ends at once apply
     * one after the other.
     */
    public function end(int $pledgeId, ?string $date): array
    {
        $groupKey = $this->ownedGroup($pledgeId);
        $owner = $this->ownerOf($groupKey);
        $cutoff = $date === null || $date === '' ? DateTimeUtils::getTodayDate() : $date;
        $this->write(function (PledgeWriter $writer, ConnectionInterface $con) use ($groupKey, $owner, $cutoff): void {
            $saved = iterator_to_array(PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con));
            $first = $saved[0];
            $start = $first->getFirstInstallment('Y-m-d') ?? $first->getDate('Y-m-d');
            $last = $first->getLastInstallment('Y-m-d') ?? self::fiscalYear((int) $first->getFyId())['endDate'];
            $gifts = $this->giftCount($first, $start, $last);
            $plan = $this->plan([
                'funds'    => array_map(fn (Pledge $row): array => ['fund' => (int) $row->getFundId(), 'amount' => $this->amountPerGift($row, $gifts)], $saved),
                'schedule' => (string) $first->getSchedule(),
                'start'    => $start,
                'end'      => DateTimeUtils::parseIsoDate($cutoff) > $last ? $last : $cutoff,
            ]);
            $writer->replace($groupKey, $this->writeInput($owner, $plan, $saved));
        });

        return $this->card($groupKey);
    }

    public function delete(int $pledgeId): void
    {
        $groupKey = $this->ownedGroup($pledgeId);
        if ($this->card($groupKey)['given'] > 0) {
            throw new PortalSelfServiceException(gettext('Gifts have been given toward this pledge. End it instead.'), [], 409);
        }
        (new PledgeWriter((int) $this->actor->getId()))->delete($groupKey);
    }

    /**
     * The payments counted toward a pledge, per fund.
     *
     * @return array<int, array{fundId: int, date: string, amount: float, method: string}>
     */
    public function gifts(int $pledgeId): array
    {
        $groupKey = $this->visibleGroup($pledgeId);
        $gifts = [];
        foreach ($this->progress($groupKey) as $line) {
            foreach ($line['payments'] as $payment) {
                $gifts[] = [
                    'fundId' => (int) $line['fundId'],
                    'date'   => $payment->getDate('Y-m-d'),
                    'amount' => (float) $payment->getAmount(),
                    'method' => (string) ($payment->getMethod() ?? ''),
                ];
            }
        }
        usort($gifts, static fn (array $a, array $b): int => [$a['date'], $a['fundId']] <=> [$b['date'], $b['fundId']]);

        return $gifts;
    }

    /**
     * @return array{funds: array<int, array{fundId: int, amount: float}>, schedule: string, start: string, end: ?string, fyId: int, last: ?string, gifts: int}
     */
    private function plan(array $input): array
    {
        $schedule = (string) ($input['schedule'] ?? '');
        if (!in_array($schedule, self::SCHEDULES, true)) {
            throw new PortalSelfServiceException(gettext('Choose how often you will give.'));
        }
        $start = DateTimeUtils::parseIsoDate($input['start'] ?? null);
        if ($start === '') {
            throw new PortalSelfServiceException(gettext('Enter the start date as YYYY-MM-DD.'));
        }
        $fyId = FiscalYearUtils::getFiscalYearIdForDate($start);
        if (!in_array($fyId, array_column(self::pledgeYears(), 'fyId'), true)) {
            throw new PortalSelfServiceException(gettext('The start date must be in this fiscal year or the next.'));
        }
        $yearEnd = FiscalYearUtils::getFiscalYearDatesById($fyId)['endDate'];
        $end = null;
        if (($input['end'] ?? '') !== '' && $input['end'] !== null) {
            $end = DateTimeUtils::parseIsoDate($input['end']);
            if ($end === '' || $end < $start || $end > $yearEnd) {
                throw new PortalSelfServiceException(gettext("The end date must be on or after the start date and no later than the fiscal year's end."));
            }
        }
        $last = $schedule === 'Once' ? null : ($end ?? $yearEnd);
        $gifts = $last === null ? 1 : PledgeCommitmentService::installmentCount($schedule, $start, $last, $fyId);

        $funds = [];
        foreach ((array) ($input['funds'] ?? []) as $line) {
            $fund = $this->activeFund(is_array($line) ? ($line['fund'] ?? null) : null);
            $amount = filter_var(is_array($line) ? ($line['amount'] ?? null) : null, FILTER_VALIDATE_FLOAT);
            if ($amount === false || $amount < 0.01 || $amount > PledgeWriter::MAX_AMOUNT || round($amount, 2) !== $amount) {
                throw new PortalSelfServiceException(gettext('Enter an amount per gift between 0.01 and 999,999.99.'));
            }
            if (round($amount * $gifts, 2) > PledgeWriter::MAX_AMOUNT) {
                throw new PortalSelfServiceException(gettext("The year's total cannot be more than 999,999.99."));
            }
            if (isset($funds[(int) $fund->getId()])) {
                throw new PortalSelfServiceException(gettext('Choose each fund once.'));
            }
            $funds[(int) $fund->getId()] = ['fundId' => (int) $fund->getId(), 'amount' => $amount];
        }
        if ($funds === []) {
            throw new PortalSelfServiceException(gettext('Choose a fund the church offers.'));
        }

        return [
            'funds'    => array_values($funds),
            'schedule' => $schedule,
            'start'    => $start,
            'end'      => $end,
            'fyId'     => $fyId,
            'last'     => $last,
            'gifts'    => $gifts,
        ];
    }

    /**
     * A new pledge is credited to the member or their household as it is today. A
     * changed pledge keeps the person and family it is recorded to (I5) and each
     * fund keeps the non-deductible amount and comment the office entered.
     *
     * @param ?Pledge[] $saved the rows of the pledge being changed
     */
    private function writeInput(string $owner, array $plan, ?array $saved = null): PledgeGroupInput
    {
        $recurring = $plan['last'] !== null;
        $savedByFund = [];
        foreach ($saved ?? [] as $row) {
            $savedByFund[(int) $row->getFundId()] ??= $row;
        }

        return new PledgeGroupInput(
            type: Pledge::TYPE_PLEDGE,
            familyId: $saved === null ? PledgeWriter::familyOf($this->actor) : null,
            date: $plan['start'],
            funds: array_map(static fn (array $line): array => [
                'fundId'            => $line['fundId'],
                'amount'            => round($line['amount'] * $plan['gifts'], 2),
                'nonDeductible'     => (float) (isset($savedByFund[$line['fundId']]) ? $savedByFund[$line['fundId']]->getNondeductible() : 0.0),
                'comment'           => (string) (isset($savedByFund[$line['fundId']]) ? $savedByFund[$line['fundId']]->getComment() : ''),
                'installmentAmount' => $recurring ? $line['amount'] : null,
            ], $plan['funds']),
            fyId: $plan['fyId'],
            schedule: $plan['schedule'],
            personId: $saved === null && $owner === self::OWNER_ME ? (int) $this->actor->getId() : null,
            personGiven: $saved === null,
            familyGiven: $saved === null,
            firstInstallment: $recurring ? $plan['start'] : null,
            lastInstallment: $plan['last'],
        );
    }

    /**
     * Runs a write with the member and their family locked, so two requests for
     * the same owner check for an existing pledge one after the other.
     *
     * @template T
     *
     * @param \Closure(PledgeWriter, ConnectionInterface): T $write
     *
     * @return T
     */
    private function write(\Closure $write): mixed
    {
        $writer = new PledgeWriter((int) $this->actor->getId());
        $con = Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
        $result = $con->transaction(function () use ($write, $writer, $con): mixed {
            if (PledgeWriter::lockDonor((int) $this->actor->getId(), $con) !== $this->scope->familyId) {
                throw new PortalSelfServiceException(gettext('This person just moved to another family. Try again.'), [], 409);
            }
            // Propel hands back pooled rows without reading them again; rows loaded
            // before the locks may be stale once another request has committed.
            PledgeTableMap::clearInstancePool();

            return $write($writer, $con);
        });
        $writer->releaseHooks();

        return $result;
    }

    /**
     * One pledge per owner, fund and fiscal year (D13): the page offers Edit instead.
     */
    private function refuseSecondPledge(string $owner, array $plan, ?string $exceptGroupKey, ConnectionInterface $con): void
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->filterByFundId(array_column($plan['funds'], 'fundId'), Criteria::IN)
            ->filterByFyId($plan['fyId']);
        if ($owner === self::OWNER_ME) {
            $query->filterByPerId($this->actor->getId());
        } else {
            $query->filterByFamId($this->scope->familyId)->filterByPerId(null);
        }
        if ($exceptGroupKey !== null) {
            $query->filterByGroupKey($exceptGroupKey, Criteria::NOT_EQUAL);
        }
        $existing = $query->lockForUpdate()->findOne($con);
        if ($existing !== null) {
            throw new PortalSelfServiceException(
                sprintf(gettext('You already have a pledge for %s this year. Edit that pledge instead.'), (string) $existing->getDonationFund()?->getName()),
                [],
                409
            );
        }
    }

    private function activeFund(mixed $fundId): DonationFund
    {
        $fund = DonationFundQuery::create()->filterById((int) $fundId)->filterByActive('true')->findOne();
        if ($fund === null) {
            throw new PortalSelfServiceException(gettext('Choose a fund the church offers.'));
        }

        return $fund;
    }

    private function visibleGroup(int $pledgeId): string
    {
        $row = PledgeQuery::create()->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)->findPk($pledgeId);
        if ($row === null || !$this->scope->canSee($row)) {
            throw new PortalSelfServiceException(gettext('Pledge not found'), [], 404);
        }

        return (string) $row->getGroupKey();
    }

    private function ownedGroup(int $pledgeId): string
    {
        $groupKey = $this->visibleGroup($pledgeId);
        $card = $this->card($groupKey);
        if (!$card['canEdit']) {
            throw new PortalSelfServiceException((string) $card['readOnlyReason'], [], 403);
        }

        return $groupKey;
    }

    private function ownerOf(string $groupKey): string
    {
        return PledgeQuery::create()->filterByGroupKey($groupKey)->findOne()?->getPerId() === null ? self::OWNER_HOUSEHOLD : self::OWNER_ME;
    }

    /**
     * Progress lines for each fund of the group; a line also counts the owner's other
     * pledges for that fund and year, which only the office entered.
     *
     * @return array<int, array<string, mixed>> keyed by fund id
     */
    private function progress(string $groupKey): array
    {
        $rows = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->find();
        $first = $rows->getFirst();
        $siblings = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->filterByFyId($first->getFyId())
            ->filterByFundId(array_map(static fn (Pledge $row): int => (int) $row->getFundId(), iterator_to_array($rows)), Criteria::IN);
        $siblings = $first->getPerId() !== null
            ? $siblings->filterByPerId($first->getPerId())
            : $siblings->filterByFamId($first->getFamId())->filterByPerId(null);

        $lines = [];
        foreach ((new PledgeProgressService())->progress($siblings->orderById()->find()) as $line) {
            $lines[(int) $line['fundId']] = $line;
        }

        return $lines;
    }

    private function card(string $groupKey): array
    {
        $rows = iterator_to_array(PledgeQuery::create()->filterByGroupKey($groupKey)->leftJoinWithDonationFund()->orderById()->find());
        $first = $rows[0];
        $fyId = (int) $first->getFyId();
        $fy = self::fiscalYear($fyId);
        $progress = $this->progress($groupKey);
        $start = $first->getFirstInstallment('Y-m-d') ?? $first->getDate('Y-m-d');
        // The last installment is the end date the member chose, or the year's end when they chose none.
        $last = $first->getLastInstallment('Y-m-d');
        $gifts = $this->giftCount($first, $start, $last ?? $fy['endDate']);

        $lines = [];
        $sharedLine = false;
        foreach ($rows as $row) {
            $line = $progress[(int) $row->getFundId()] ?? ['pledged' => 0.0, 'given' => 0.0, 'remaining' => 0.0, 'pledges' => []];
            $sharedLine = $sharedLine || count($line['pledges']) > 1;
            $lines[] = [
                'fundId'        => (int) $row->getFundId(),
                'fundName'      => (string) ($row->getDonationFund()?->getName() ?? ''),
                'amountPerGift' => $this->amountPerGift($row, $gifts),
                'pledged'       => round((float) $line['pledged'], 2),
                'given'         => round((float) $line['given'], 2),
                'remaining'     => (float) $line['remaining'],
            ];
        }

        $isOwn = $first->getPerId() !== null && (int) $first->getPerId() === (int) $this->actor->getId();
        $isHousehold = $first->getPerId() === null;
        $readOnlyReason = null;
        if (!$isOwn && !($isHousehold && $this->scope->household)) {
            $readOnlyReason = gettext('Only the person who made this pledge can change it.');
        } elseif ($sharedLine || in_array(null, array_column($lines, 'amountPerGift'), true)) {
            $readOnlyReason = gettext('Contact the church office to change this pledge');
        } elseif (!in_array($fyId, array_column(self::pledgeYears(), 'fyId'), true)) {
            $readOnlyReason = gettext('This fiscal year has ended.');
        }

        return [
            'id'             => (int) $first->getId(),
            'fyId'           => $fyId,
            'fyLabel'        => $fy['label'],
            'owner'          => $isHousehold ? self::OWNER_HOUSEHOLD : ($isOwn ? self::OWNER_ME : 'person'),
            'ownerName'      => $isHousehold ? (string) ($first->getFamily()?->getName() ?? '') : (string) ($first->getDonor()?->getFullName() ?? ''),
            'schedule'       => (string) $first->getSchedule(),
            'start'          => $start,
            'end'            => $last,
            'ended'          => $last !== null && $last < $fy['endDate'] && $last <= DateTimeUtils::getTodayDate(),
            'yearEnd'        => $fy['endDate'],
            'lines'          => $lines,
            'pledged'        => round(array_sum(array_column($lines, 'pledged')), 2),
            'given'          => round(array_sum(array_column($lines, 'given')), 2),
            'remaining'      => round(array_sum(array_column($lines, 'remaining')), 2),
            'canEdit'        => $readOnlyReason === null,
            'readOnlyReason' => $readOnlyReason,
        ];
    }

    /**
     * Gifts a schedule has from the start to the last gift date; null when the office
     * entered a schedule this page cannot count.
     */
    private function giftCount(Pledge $row, string $start, string $last): ?int
    {
        $schedule = (string) $row->getSchedule();
        if ($schedule === 'Once') {
            return 1;
        }
        if (!in_array($schedule, self::SCHEDULES, true)) {
            return null;
        }
        try {
            return PledgeCommitmentService::installmentCount($schedule, $start, $last, (int) $row->getFyId());
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /**
     * The stored amount per gift, or the total split evenly over the gifts when that
     * comes out in whole cents (an office pledge entered as a total).
     */
    private function amountPerGift(Pledge $row, ?int $gifts): ?float
    {
        if ($row->getInstallmentAmount() !== null) {
            return (float) $row->getInstallmentAmount();
        }
        if ($gifts === null || $gifts <= 0) {
            return null;
        }
        $perGift = round((float) $row->getAmount() / $gifts, 2);

        return abs($perGift * $gifts - (float) $row->getAmount()) < 0.005 ? $perGift : null;
    }
}
