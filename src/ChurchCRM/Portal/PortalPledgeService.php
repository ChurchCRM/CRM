<?php

namespace ChurchCRM\Portal;

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\DonationFund;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\GivingScope;
use ChurchCRM\Service\PledgeCommitmentService;
use ChurchCRM\Service\PledgeProgressService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\QueryExecutor\QueryExecutionException;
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
final readonly class PortalPledgeService
{
    public const string OWNER_ME = 'me';
    public const string OWNER_HOUSEHOLD = 'household';
    public const array SCHEDULES = ['Once', 'Weekly', 'Monthly', 'Quarterly'];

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
        return array_values(array_map(self::withoutProgressKeys(...), $this->displayedCards()));
    }

    /**
     * The cards as cards() shows them, keyed by group, with each line's progress key.
     */
    private function displayedCards(): array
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
        $cards = $this->buildCards(array_keys($groups));
        uasort($cards, static function (array $a, array $b) use ($current): int {
            $rank = static fn (int $fy): int => $fy === $current ? 0 : ($fy > $current ? 1 : 2);

            return [$rank($a['fyId']), $a['id']] <=> [$rank($b['fyId']), $b['id']];
        });

        // Pledges the office recorded for the same owner, fund and year share one
        // progress line (D17): it shows on the first card only.
        $shown = [];
        $result = [];
        foreach ($cards as $groupKey => $card) {
            $lines = array_values(array_filter($card['lines'], static fn (array $line): bool => !isset($shown[$line['progressKey']])));
            if ($lines === []) {
                continue;
            }
            foreach ($lines as $line) {
                $shown[$line['progressKey']] = true;
            }
            if (count($lines) !== count($card['lines'])) {
                $card['lines'] = $lines;
                foreach (['pledged', 'given', 'remaining'] as $total) {
                    $card[$total] = round(array_sum(array_column($lines, $total)), 2);
                }
            }
            $result[$groupKey] = $card;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $input
     */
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
        $groupKey = $this->write($owner, null, function (PledgeWriter $writer, ConnectionInterface $con) use ($owner, $plan): string {
            $this->refuseSecondPledge($owner, $plan, null, $con);

            return $writer->create($this->writeInput($owner, $plan));
        });

        return $this->card($groupKey);
    }

    public function update(int $pledgeId, array $input): array
    {
        $groupKey = $this->ownedGroup($pledgeId);
        $this->write($this->ownerOf($groupKey), $groupKey, function (PledgeWriter $writer, ConnectionInterface $con, array $saved, string $owner) use ($input, $groupKey): void {
            $plan = $this->plan($input, $saved);
            $kept = array_column($plan['funds'], 'fundId');
            foreach ($this->groupLines($groupKey, true) as $line) {
                if ((float) $line['given'] > 0 && !in_array((int) $line['fundId'], $kept, true)) {
                    throw new PortalSelfServiceException(gettext('Gifts have been given toward a fund you removed. Keep that fund on the pledge.'), [], 409);
                }
            }
            $this->refuseSecondPledge($owner, $plan, $groupKey, $con);
            $writer->replace($groupKey, $this->writeInput($owner, $plan, $saved));
        });

        return $this->card($groupKey);
    }

    /**
     * Moves the last gift date back to the cutoff, today when none is given. A
     * cutoff past the current last gift date keeps that date: ending never adds
     * gifts. A cutoff before the pledge's start date ends the pledge at its
     * start date. The pledge is read under its row locks, so two Ends at once apply
     * one after the other, and it keeps its fiscal year and its funds, a fund the
     * office has since closed included.
     */
    public function end(int $pledgeId, ?string $date): array
    {
        $groupKey = $this->ownedGroup($pledgeId);
        $cutoff = $date === null || $date === '' ? DateTimeUtils::getTodayDate() : $date;
        $this->write($this->ownerOf($groupKey), $groupKey, function (PledgeWriter $writer, ConnectionInterface $con, array $saved, string $owner) use ($groupKey, $cutoff): void {
            $first = $saved[0];
            if ((string) $first->getSchedule() === 'Once') {
                throw new PortalSelfServiceException(gettext('A one-time pledge has no later gifts to end. Change or delete it instead.'), [], 409);
            }
            $start = $first->getFirstInstallment('Y-m-d') ?? $first->getDate('Y-m-d');
            $last = $first->getLastInstallment('Y-m-d') ?? self::fiscalYear((int) $first->getFyId())['endDate'];
            $gifts = $this->giftCount($first, $start, $last);
            $endDate = DateTimeUtils::parseIsoDate($cutoff) > $last ? $last : $cutoff;
            if ($endDate < $start) {
                $endDate = $start;
            }
            $plan = $this->plan([
                'funds'    => array_map(fn (Pledge $row): array => ['fund' => (int) $row->getFundId(), 'amount' => $this->amountPerGift($row, $gifts)], $saved),
                'schedule' => (string) $first->getSchedule(),
                'start'    => $start,
                'end'      => $endDate,
            ], $saved);
            $writer->replace($groupKey, $this->writeInput($owner, $plan, $saved));
        });

        return $this->card($groupKey);
    }

    public function delete(int $pledgeId): void
    {
        $groupKey = $this->ownedGroup($pledgeId);
        $this->write($this->ownerOf($groupKey), $groupKey, function (PledgeWriter $writer, ConnectionInterface $con, array $saved) use ($groupKey): void {
            $given = 0.0;
            foreach ($this->groupLines($groupKey, true) as $line) {
                $given += (float) $line['given'];
            }
            if ($given > 0) {
                throw new PortalSelfServiceException(gettext('Gifts have been given toward this pledge. End it instead.'), [], 409);
            }
            $writer->delete($groupKey);
        });
    }

    /**
     * The payments counted toward the lines the pledge's card shows, per fund.
     *
     * @return array<int, array{fundId: int, date: string, amount: float, method: string}>
     */
    public function gifts(int $pledgeId): array
    {
        $groupKey = $this->visibleGroup($pledgeId);
        $lines = $this->groupLines($groupKey);
        $shown = $this->displayedCards()[$groupKey]['lines'] ?? null;
        if ($shown !== null) {
            $lines = array_intersect_key($lines, array_flip(array_column($shown, 'progressKey')));
        }
        $gifts = [];
        foreach ($lines as $line) {
            foreach ($line['payments'] as $payment) {
                if (!$this->scope->canSee($payment)) {
                    continue;
                }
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
     * @param Pledge[] $saved the rows of a pledge being ended: it keeps their fiscal year, and their funds even when closed
     *
     * @param array<string, mixed> $input
     * @return array{funds: array<int, array{fundId: int, amount: float}>, schedule: string, start: string, end: ?string, fyId: int, last: ?string, gifts: int}
     */
    private function plan(array $input, array $saved = []): array
    {
        $schedule = (string) ($input['schedule'] ?? '');
        if (!in_array($schedule, self::SCHEDULES, true)) {
            throw new PortalSelfServiceException(gettext('Choose how often you will give.'));
        }
        $start = DateTimeUtils::parseIsoDate($input['start'] ?? null);
        if ($start === '') {
            throw new PortalSelfServiceException(gettext('Enter the start date as YYYY-MM-DD.'));
        }
        $fyId = $saved === [] ? FiscalYearUtils::getFiscalYearIdForDate($start) : (int) $saved[0]->getFyId();
        $savedStart = $saved === [] ? null : ($saved[0]->getFirstInstallment('Y-m-d') ?? $saved[0]->getDate('Y-m-d'));
        if ($savedStart !== null && $start !== $savedStart && FiscalYearUtils::getFiscalYearIdForDate($start) !== $fyId) {
            throw new PortalSelfServiceException(gettext("The start date must be in the pledge's fiscal year."));
        }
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
        try {
            $gifts = $last === null ? 1 : PledgeCommitmentService::installmentCount($schedule, $start, $last, $fyId);
        } catch (\UnexpectedValueException) {
            throw new PortalSelfServiceException(gettext('Contact the church office to change this pledge'), [], 409);
        }
        $savedFunds = array_map(static fn (Pledge $row): int => (int) $row->getFundId(), $saved);

        $funds = [];
        foreach ((array) ($input['funds'] ?? []) as $line) {
            $fund = $this->activeFund(is_array($line) ? ($line['fund'] ?? null) : null, $savedFunds);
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
     * changed pledge keeps the person and family it is recorded to (I5), its recorded
     * date while it stays recurring from the same start, and each fund keeps the non-deductible amount and
     * comment the office entered.
     *
     * @param ?Pledge[] $saved the rows of the pledge being changed
     * @param array<string, mixed> $plan
     */
    private function writeInput(string $owner, array $plan, ?array $saved = null): PledgeGroupInput
    {
        $recurring = $plan['last'] !== null;
        $savedStart = $saved === null ? null : ($saved[0]->getFirstInstallment('Y-m-d') ?? $saved[0]->getDate('Y-m-d'));
        $savedByFund = [];
        foreach ($saved ?? [] as $row) {
            $savedByFund[(int) $row->getFundId()] ??= $row;
        }
        foreach ($plan['funds'] as $line) {
            $office = isset($savedByFund[$line['fundId']]) ? (float) $savedByFund[$line['fundId']]->getNondeductible() : 0.0;
            if ($office < 0 || $office > round($line['amount'] * $plan['gifts'], 2)) {
                throw new PortalSelfServiceException(gettext('Contact the church office to change this pledge'), [], 409);
            }
        }

        return new PledgeGroupInput(
            type: Pledge::TYPE_PLEDGE,
            familyId: $saved === null ? PledgeWriter::familyOf($this->actor) : null,
            date: $recurring && $savedStart !== null && $savedStart === $plan['start'] ? (string) $saved[0]->getDate('Y-m-d') : $plan['start'],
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
     * Runs a write with the member, their family and the pledge locked, so two
     * requests for the same owner check for an existing pledge one after the
     * other, and checks again under those locks who may change the pledge.
     *
     * @template T
     *
     * @param string $owner OWNER_ME or OWNER_HOUSEHOLD for a new pledge; a changed one takes its owner from its locked rows
     * @param ?string $groupKey the pledge being changed
     * @param \Closure(PledgeWriter, ConnectionInterface, Pledge[], string): T $write gets the locked rows and the owner
     *
     * @return T
     */
    private function write(string $owner, ?string $groupKey, \Closure $write): mixed
    {
        $actorId = (int) $this->actor->getId();
        $writer = new PledgeWriter($actorId);
        $con = Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
        try {
            $result = $con->transaction(fn (): mixed => $this->lockedWrite($owner, $groupKey, $write, $writer, $con, $actorId));
        } catch (QueryExecutionException $e) {
            if (!self::changedSinceRead($e)) {
                throw $e;
            }
            throw new PortalSelfServiceException(gettext('Your pledges just changed. Reload the page and try again.'), [], 409);
        }
        $writer->releaseHooks();

        return $result;
    }

    /**
     * MariaDB with innodb_snapshot_isolation refuses a locking read of a row another
     * request changed after this transaction's first read; MySQL returns the new row.
     */
    private static function changedSinceRead(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && (int) ($cause->errorInfo[1] ?? 0) === 1020) {
                return true;
            }
        }

        return false;
    }

    private function lockedWrite(string $owner, ?string $groupKey, \Closure $write, PledgeWriter $writer, ConnectionInterface $con, int $actorId): mixed
    {
        if (PledgeWriter::lockDonor($actorId, $con) !== $this->scope->familyId) {
            throw new PortalSelfServiceException(gettext('This person just moved to another family. Try again.'), [], 409);
        }
        // Propel hands back pooled rows without reading them again; rows loaded
        // before the locks may be stale once another request has committed.
        PledgeTableMap::clearInstancePool();
        PersonTableMap::clearInstancePool();
        FamilyTableMap::clearInstancePool();

        $saved = [];
        if ($groupKey !== null) {
            $saved = iterator_to_array(PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con));
            if ($saved === []) {
                throw new PortalSelfServiceException(gettext('Pledge not found'), [], 404);
            }
            $owner = $saved[0]->getPerId() === null ? self::OWNER_HOUSEHOLD : self::OWNER_ME;
            $owned = $owner === self::OWNER_ME
                ? (int) $saved[0]->getPerId() === $actorId
                : (int) $saved[0]->getFamId() === $this->scope->familyId;
            if (!$owned) {
                throw new PortalSelfServiceException(gettext('Only the person who made this pledge can change it.'), [], 403);
            }
            if (!self::oneOwnerPledge($saved)) {
                throw new PortalSelfServiceException(gettext('Contact the church office to change this pledge'), [], 409);
            }
        }
        if ($owner === self::OWNER_HOUSEHOLD) {
            $member = PersonQuery::create()->filterById($actorId)->lockForUpdate()->findOne($con);
            if ($member === null || !GivingScope::holdsHouseholdRight($member, $con)) {
                throw new PortalSelfServiceException(gettext('Only the head of household can pledge for the household.'), [], 403);
            }
        }
        if ($groupKey !== null) {
            $card = $this->buildCards([$groupKey], true)[$groupKey] ?? null;
            if ($card === null || !$card['canEdit']) {
                throw new PortalSelfServiceException((string) ($card['readOnlyReason'] ?? gettext('Pledge not found')), [], $card === null ? 404 : 403);
            }
        }

        return $write($writer, $con, $saved, $owner);
    }

    /**
     * One pledge per owner, fund and fiscal year (D13): the page offers Edit instead.
     *
     * @param array<string, mixed> $plan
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
                sprintf(
                    gettext('You already have a pledge for %1$s in the fiscal year %2$s. Edit that pledge instead.'),
                    (string) $existing->getDonationFund()?->getName(),
                    self::fiscalYear((int) $plan['fyId'])['label']
                ),
                [],
                409
            );
        }
    }

    /**
     * @param int[] $keptFunds funds the pledge already has, which stay usable after the office closes them
     */
    private function activeFund(mixed $fundId, array $keptFunds = []): DonationFund
    {
        $query = DonationFundQuery::create()->filterById((int) $fundId);
        if (!in_array((int) $fundId, $keptFunds, true)) {
            $query->filterByActive('true');
        }
        $fund = $query->findOne();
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
     * The progress line of each pledge row, keyed by pledge id. A line also counts the
     * owner's other pledges for that fund and year, which only the office entered.
     *
     * @param Pledge[] $rows
     * @param bool $current read the latest committed rows under shared locks, for a check inside a write
     *
     * @return array<int, array<string, mixed>>
     */
    private function progressLines(array $rows, bool $current = false): array
    {
        $people = [];
        $families = [];
        $funds = [];
        $years = [];
        foreach ($rows as $row) {
            if ($row->getPledgeOrPayment() !== Pledge::TYPE_PLEDGE) {
                continue;
            }
            $funds[(int) $row->getFundId()] = true;
            $years[(int) $row->getFyId()] = true;
            if ($row->getPerId() !== null) {
                $people[(int) $row->getPerId()] = true;
            } elseif ($row->getFamId() !== null) {
                $families[(int) $row->getFamId()] = true;
            }
        }
        $siblings = [];
        foreach (['people' => $people, 'families' => $families] as $owners => $ids) {
            if ($ids === []) {
                continue;
            }
            $query = PledgeQuery::create()
                ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
                ->filterByFundId(array_keys($funds), Criteria::IN)
                ->filterByFyId(array_keys($years), Criteria::IN);
            $query = $owners === 'people'
                ? $query->filterByPerId(array_keys($ids), Criteria::IN)
                : $query->filterByFamId(array_keys($ids), Criteria::IN)->filterByPerId(null);
            if ($current) {
                $query->lockForShare();
            }
            array_push($siblings, ...iterator_to_array($query->orderById()->find()));
        }

        $lineOf = [];
        foreach ((new PledgeProgressService($current))->progress($siblings) as $line) {
            foreach ($line['pledges'] as $pledge) {
                $lineOf[(int) $pledge->getId()] = $line;
            }
        }

        return $lineOf;
    }

    /**
     * The distinct progress lines of a pledge's rows.
     *
     * @param bool $current read the latest committed rows under shared locks, for a check inside a write
     *
     * @return array<string, array<string, mixed>> keyed by progress key
     */
    private function groupLines(string $groupKey, bool $current = false): array
    {
        $query = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById();
        $rows = iterator_to_array(($current ? $query->lockForShare() : $query)->find());
        $lineOf = $this->progressLines($rows, $current);
        $lines = [];
        foreach ($rows as $row) {
            $line = $lineOf[(int) $row->getId()] ?? null;
            if ($line !== null) {
                $lines[(string) $line['key']] = $line;
            }
        }

        return $lines;
    }

    private function card(string $groupKey): array
    {
        $card = $this->buildCards([$groupKey])[$groupKey] ?? null;
        if ($card === null) {
            throw new PortalSelfServiceException(gettext('Pledge not found'), [], 404);
        }

        return self::withoutProgressKeys($card);
    }

    /**
     * @param array<string, mixed> $card
     */
    private static function withoutProgressKeys(array $card): array
    {
        $card['lines'] = array_map(static function (array $line): array {
            unset($line['progressKey']);

            return $line;
        }, $card['lines']);

        return $card;
    }

    /**
     * Pledges as the member sees them, keyed by group, with the progress of all
     * of them worked out together. A group no row of which is visible is left out.
     *
     * @param string[] $groupKeys
     * @param bool $current read the latest committed rows under shared locks, for a check inside a write
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildCards(array $groupKeys, bool $current = false): array
    {
        if ($groupKeys === []) {
            return [];
        }
        $query = PledgeQuery::create()->filterByGroupKey($groupKeys, Criteria::IN)->leftJoinWithDonationFund()->orderById();
        $groups = [];
        foreach (($current ? $query->lockForShare() : $query)->find() as $row) {
            $groups[(string) $row->getGroupKey()][] = $row;
        }
        $lineOf = $this->progressLines(array_merge(...array_values($groups)), $current);

        $cards = [];
        $totals = [];
        foreach ($groups as $groupKey => $rows) {
            $card = $this->buildCard((string) $groupKey, $rows, $lineOf, $totals);
            if ($card !== null) {
                $cards[(string) $groupKey] = $card;
            }
        }

        return $cards;
    }

    /**
     * A pledge as the member sees it: its pledge rows this member may see, each with
     * the progress line of its owner, fund and year. A line shared with the owner's
     * other pledges, a schedule this page cannot count, or a group the office mixed
     * with another owner or a payment makes the card read-only. Totals count only
     * the pledges and gifts this member may see (D3).
     *
     * @param Pledge[] $rows every row of the group
     * @param array<int, array<string, mixed>> $lineOf progress lines by pledge id
     * @param array<string, array{float, float}> $totals visible pledged and given by progress key, shared across the cards built together
     */
    private function buildCard(string $groupKey, array $rows, array $lineOf, array &$totals): ?array
    {
        $visible = array_values(array_filter($rows, fn (Pledge $row): bool => $row->getPledgeOrPayment() === Pledge::TYPE_PLEDGE && $this->scope->canSee($row)));
        if ($visible === []) {
            return null;
        }
        $first = $visible[0];
        $fyId = (int) $first->getFyId();
        $fy = self::fiscalYear($fyId);
        $start = $first->getFirstInstallment('Y-m-d') ?? $first->getDate('Y-m-d');
        // The last installment is the end date the member chose, or the year's end when they chose none.
        $last = $first->getLastInstallment('Y-m-d');
        $gifts = $this->giftCount($first, $start, $last ?? $fy['endDate']);

        $lines = [];
        $officeOnly = !self::oneOwnerPledge($rows) || $gifts === null;
        foreach ($visible as $row) {
            $line = $lineOf[(int) $row->getId()] ?? ['key' => $groupKey . '|' . $row->getFundId(), 'pledges' => [$row], 'payments' => []];
            $officeOnly = $officeOnly || count($line['pledges']) > 1;
            if (in_array((string) $line['key'], array_column($lines, 'progressKey'), true)) {
                $officeOnly = true;

                continue;
            }
            [$pledged, $given] = $totals[(string) $line['key']] ??= [$this->visibleTotal($line['pledges']), $this->visibleTotal($line['payments'])];
            $lines[] = [
                'fundId'        => (int) $row->getFundId(),
                'fundName'      => (string) ($row->getDonationFund()?->getName() ?? ''),
                'amountPerGift' => $this->amountPerGift($row, $gifts),
                'pledged'       => $pledged,
                'given'         => $given,
                'remaining'     => max(0.0, round($pledged - $given, 2)),
                'progressKey'   => (string) $line['key'],
            ];
        }

        $isOwn = $first->getPerId() !== null && (int) $first->getPerId() === (int) $this->actor->getId();
        $isHousehold = $first->getPerId() === null;
        $readOnlyReason = null;
        if (!$isOwn && !($isHousehold && $this->scope->household)) {
            $readOnlyReason = gettext('Only the person who made this pledge can change it.');
        } elseif ($officeOnly || in_array(null, array_column($lines, 'amountPerGift'), true)) {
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
     * @param Pledge[] $rows
     */
    private function visibleTotal(array $rows): float
    {
        $total = 0.0;
        foreach ($rows as $row) {
            if ($this->scope->canSee($row)) {
                $total += (float) $row->getAmount();
            }
        }

        return round($total, 2);
    }

    /**
     * Every row is a pledge credited to one owner; the office may have grouped others.
     *
     * @param Pledge[] $rows
     */
    private static function oneOwnerPledge(array $rows): bool
    {
        $owner = PledgeProgressService::ownerOf($rows[0]);
        foreach ($rows as $row) {
            if ($row->getPledgeOrPayment() !== Pledge::TYPE_PLEDGE || PledgeProgressService::ownerOf($row) !== $owner) {
                return false;
            }
        }

        return $owner !== null;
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
