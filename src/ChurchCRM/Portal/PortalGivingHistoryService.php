<?php

namespace ChurchCRM\Portal;

use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\GivingScope;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * A member's giving history in the Member Portal (RFC 0004, GIV-30), by the fiscal
 * years statements use. Visibility follows GivingScope (D3): the household's gifts
 * with who gave each for a member with the household grant, otherwise only the gifts
 * credited to the member.
 */
final class PortalGivingHistoryService
{
    public function __construct(private readonly Person $actor, private readonly GivingScope $scope)
    {
    }

    public function isHousehold(): bool
    {
        return $this->scope->household;
    }

    /**
     * Statement years with gifts in scope, plus the current one, newest first.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function years(): array
    {
        $years = [FiscalYearUtils::endYearForId(FiscalYearUtils::getCurrentFiscalYearId()) => true];
        foreach ($this->payments()->select(['Date'])->find() as $date) {
            $iso = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : (string) $date;
            $years[FiscalYearUtils::getEndYearForDate($iso)] = true;
        }
        $years = array_keys($years);
        rsort($years);

        return array_map(
            static fn (int $year): array => ['value' => $year, 'label' => FiscalYearUtils::getFiscalYearDatesForCalendarYear($year)['label']],
            $years
        );
    }

    /**
     * The year's gifts, newest first, with fund subtotals and the total.
     *
     * @return array{rows: array<int, array<string, mixed>>, funds: array<int, array{name: string, total: float}>, total: float, dateStart: string, dateEnd: string}
     */
    public function year(int $year): array
    {
        $period = FiscalYearUtils::getFiscalYearDatesForCalendarYear($year);
        $rows = [];
        $funds = [];
        $total = 0.0;
        $query = $this->payments()
            ->filterByDate(['min' => $period['startDate'], 'max' => $period['endDate']])
            ->leftJoinWithDonationFund()
            ->orderByDate(Criteria::DESC)
            ->orderById(Criteria::DESC);
        foreach ($query->find() as $row) {
            $amount = (float) $row->getAmount();
            $fund = $row->getDonationFund()?->getName() ?? gettext('Undesignated');
            $rows[] = [
                'date'    => DateTimeUtils::formatDate($row->getDate('Y-m-d')),
                'givenBy' => $row->getDonor()?->getFullName() ?? gettext('Household'),
                'fund'    => $fund,
                'method'  => self::methodLabel($row),
                'amount'  => $amount,
                'refund'  => $amount < 0,
            ];
            $total += $amount;
            $funds[$fund] = ($funds[$fund] ?? 0.0) + $amount;
        }
        ksort($funds);

        return [
            'rows'      => $rows,
            'funds'     => array_map(static fn (string $name, float $sum): array => ['name' => $name, 'total' => $sum], array_keys($funds), $funds),
            'total'     => $total,
            'dateStart' => $period['startDate'],
            'dateEnd'   => $period['endDate'],
        ];
    }

    /**
     * The statement the member would be mailed for the year under sGivingStatementMode,
     * or, when that mode gives them none, a summary of the gifts credited to them.
     *
     * @return array{groups: array<string, Pledge[]>, summary: bool, dateStart: string, dateEnd: string}|null
     */
    public function statement(int $year): ?array
    {
        $period = FiscalYearUtils::getFiscalYearDatesForCalendarYear($year);
        $criteria = GivingStatementService::criteriaFromQuery([
            'familyId'  => $this->scope->familyId ?? 0,
            'DateStart' => $period['startDate'],
            'DateEnd'   => $period['endDate'],
        ]);
        $criteria['personId'] = $this->scope->personId;
        $own = 'person-' . $this->scope->personId;
        $keys = [$own];
        if ($this->receivesHouseholdStatement()) {
            $keys[] = 'family-' . $this->scope->familyId;
        }

        $groups = GivingStatementService::paymentsByStatement($criteria);
        foreach ($keys as $key) {
            if (isset($groups[$key])) {
                return ['groups' => [$key => $groups[$key]], 'summary' => false, 'dateStart' => $criteria['dateStart'], 'dateEnd' => $criteria['dateEnd']];
            }
        }

        // The summary lists only gifts credited to the member: individual statements also give a
        // head of household the family's uncredited gifts, which need the household grant.
        $credited = array_values(array_filter(
            GivingStatementService::paymentsByStatement($criteria, GivingStatementService::MODE_INDIVIDUAL)[$own] ?? [],
            fn (Pledge $payment): bool => (int) $payment->getPerId() === $this->scope->personId
        ));

        return $credited !== []
            ? ['groups' => [$own => $credited], 'summary' => true, 'dateStart' => $criteria['dateStart'], 'dateEnd' => $criteria['dateEnd']]
            : null;
    }

    /**
     * The household statement is mailed to the family under household statements, and to
     * its head of household otherwise.
     */
    private function receivesHouseholdStatement(): bool
    {
        if (!$this->scope->household) {
            return false;
        }

        return GivingStatementService::mode() === GivingStatementService::MODE_HOUSEHOLD
            || GivingScope::isHeadOfHousehold($this->actor, $this->actor->getFamily());
    }

    private function payments(): PledgeQuery
    {
        return $this->scope->filter(PledgeQuery::create()->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT));
    }

    private static function methodLabel(Pledge $row): string
    {
        return match ($row->getMethod()) {
            'CHECK'      => gettext('Check'),
            'CASH'       => gettext('Cash'),
            'CREDITCARD' => gettext('Credit Card'),
            'BANKDRAFT'  => gettext('Bank Draft'),
            default      => gettext('Other'),
        };
    }
}
