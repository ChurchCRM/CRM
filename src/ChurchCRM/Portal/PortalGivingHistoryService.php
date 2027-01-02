<?php

namespace ChurchCRM\Portal;

use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Service\GivingScope;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * A member's giving history in the Member Portal (RFC 0004, GIV-30), by the statement
 * years statements use (GivingStatementService::periodForYear). Visibility follows GivingScope (D3): the household's gifts
 * with who gave each for a member with the household grant, otherwise only the gifts
 * credited to the member.
 */
final readonly class PortalGivingHistoryService
{
    public function __construct(private Person $actor, private GivingScope $scope)
    {
    }

    public function isHousehold(): bool
    {
        return $this->scope->household;
    }

    /**
     * Statement years with gifts in scope dated through the church's today.
     *
     * @return int[]
     */
    public function giftYears(): array
    {
        return GivingStatementService::giftYears($this->payments());
    }

    /**
     * The year's gifts, newest first, with fund subtotals and the total. A gift on neither the
     * member's statement nor, when the page offers it, the family's household statement names
     * the statement it is on in `statementElsewhere`. A gift flagged as a problem is on no
     * statement: it stays listed with `notOnStatement`, outside the subtotals and the total, so
     * the total matches the statements. A gift in kind is listed with `giftInKind` and what was
     * given, with no value, and stays outside the subtotals and the total as on the statement.
     *
     * @return array{rows: array<int, array<string, mixed>>, funds: array<int, array{name: string, total: float}>, total: float, dateStart: string, dateEnd: string}
     */
    public function year(int $year, bool $withHouseholdStatement = false): array
    {
        $period = GivingStatementService::periodForYear($year);
        $rows = [];
        $funds = [];
        $total = 0.0;
        $payments = PledgeQuery::markPaymentFlagged(iterator_to_array($this->payments()
            ->filterByDate(['min' => $period['startDate'], 'max' => min($period['endDate'], DateTimeUtils::getTodayDate())])
            ->leftJoinWithDonationFund()
            ->orderByDate(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->find()));
        $elsewhere = $this->statementsElsewhere($year, $payments, $withHouseholdStatement);
        foreach ($payments as $row) {
            $amount = (float) $row->getAmount();
            $fund = $row->getDonationFund()?->getName() ?? gettext('Undesignated');
            $notOnStatement = $row->isPaymentFlagged();
            $giftInKind = $row->isGiftInKind();
            $rows[] = [
                'date'               => DateTimeUtils::formatDate($row->getDate('Y-m-d')),
                'givenBy'            => $row->getDonor()?->getFullName() ?? gettext('Household'),
                'fund'               => $fund,
                'method'             => self::methodLabel($row->getMethod()),
                'amount'             => $giftInKind ? 0.0 : $amount,
                'refund'             => !$giftInKind && self::isRefund($amount),
                'giftInKind'         => $giftInKind,
                'description'        => $giftInKind ? trim((string) $row->getComment()) : '',
                'statementElsewhere' => $elsewhere[(int) $row->getId()] ?? null,
                'notOnStatement'     => $notOnStatement,
            ];
            if ($notOnStatement || $giftInKind) {
                continue;
            }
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
     * With $creditedOnly, a statement only when it holds every gift credited to them and no other.
     *
     * @return array{groups: array<string, Pledge[]>, donated: array<string, Expense[]>, summary: bool, dateStart: string, dateEnd: string, asOf: string}|null
     */
    public function statement(int $year, bool $creditedOnly = false): ?array
    {
        $period = GivingStatementService::periodForYear($year);
        $criteria = [
            'dateStart' => $period['startDate'],
            'dateEnd'   => $period['endDate'],
            'personId'  => $this->scope->personId,
        ] + GivingStatementService::criteriaFromQuery(['familyId' => $this->scope->familyId ?? 0]);
        $own = 'person-' . $this->scope->personId;
        $keys = [$own];
        if (!$creditedOnly && $this->receivesHouseholdStatement()) {
            $keys[] = 'family-' . $this->scope->familyId;
        }

        $isCredited = fn (Pledge $payment): bool => (int) $payment->getPerId() === $this->scope->personId;
        $groups = GivingStatementService::paymentsByStatement($criteria);
        $donated = GivingStatementService::donatedByStatement($criteria, null, $groups);
        $holdsExactlyCredited = static fn (string $key): bool => array_all(
            $groups,
            static fn (array $payments, string $group): bool => array_all($payments, static fn (Pledge $payment): bool => $isCredited($payment) === ($group === $key))
        );
        foreach ($keys as $key) {
            $holdsGifts = isset($groups[$key]) && (!$creditedOnly || $holdsExactlyCredited($key));
            // A donated expense is credited to one person, so it is theirs alone on their own statement.
            $holdsDonated = isset($donated[$key]) && (!$creditedOnly || $key === $own) && (!isset($groups[$key]) || $holdsGifts);
            if ($holdsGifts || $holdsDonated) {
                return ['groups' => isset($groups[$key]) ? [$key => $groups[$key]] : [], 'donated' => isset($donated[$key]) ? [$key => $donated[$key]] : [], 'summary' => false, 'dateStart' => $criteria['dateStart'], 'dateEnd' => $criteria['dateEnd'], 'asOf' => $criteria['asOf']];
            }
        }

        // The summary lists only gifts credited to the member: individual statements also give a
        // head of household the family's uncredited gifts, which need the household grant.
        $credited = array_values(array_filter(
            GivingStatementService::paymentsByStatement($criteria, GivingStatementService::MODE_INDIVIDUAL)[$own] ?? [],
            $isCredited
        ));

        return $credited !== []
            ? ['groups' => [$own => $credited], 'donated' => [], 'summary' => true, 'dateStart' => $criteria['dateStart'], 'dateEnd' => $criteria['dateEnd'], 'asOf' => $criteria['asOf']]
            : null;
    }

    /**
     * For each gift that the page's downloads leave out, the statement staff mail it on, by
     * payment id. Under household statements a gift credited to the member but recorded to
     * another family, or to their family while they have a statement of their own, is on that
     * family's statement.
     *
     * @param Pledge[] $payments
     *
     * @return array<int, string>
     */
    private function statementsElsewhere(int $year, array $payments, bool $withHouseholdStatement): array
    {
        $own = $this->statement($year);
        $offered = [];
        foreach ($own === null ? [] : array_merge(...array_values($own['groups'])) as $payment) {
            $offered[(int) $payment->getId()] = true;
        }
        $left = array_filter(
            $payments,
            fn (Pledge $payment): bool => !isset($offered[(int) $payment->getId()])
                && !$payment->isPaymentFlagged()
                && !($withHouseholdStatement && (int) $payment->getFamId() === $this->scope->familyId)
        );

        $labels = [];
        foreach (GivingStatementService::statementKeys(array_values($left)) as $id => $key) {
            [$kind, $recipientId] = explode('-', $key);
            $labels[$id] = $kind === 'family'
                ? sprintf(gettext('On the statement for the %s household'), FamilyQuery::create()->findPk((int) $recipientId)?->getName() ?? '')
                : sprintf(gettext('On the statement for %s'), PersonQuery::create()->findPk((int) $recipientId)?->getFullName() ?? '');
        }

        return $labels;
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

    /**
     * Statement years with expenses the member kept as a donation, in scope like the gifts.
     *
     * @return int[]
     */
    public function donatedYears(): array
    {
        $years = [];
        foreach ($this->donatedQuery()->select(['Date'])->find() as $date) {
            $years[GivingStatementService::yearForDate((string) $date)] = true;
        }

        return array_keys($years);
    }

    /**
     * The year's donated expenses, newest first. They are in no total here or on a statement.
     *
     * @return list<array{date: string, description: string, amount: string}>
     */
    public function donatedExpenses(int $year): array
    {
        $period = GivingStatementService::periodForYear($year);

        return array_map(static fn (Expense $expense): array => [
            'date' => DateTimeUtils::formatDate($expense->getDate('Y-m-d')),
            'description' => $expense->getExpenseCategory()->getName() . ': ' . $expense->getDescription(),
            'amount' => CurrencyFormatter::format($expense->getAmount()),
        ], iterator_to_array($this->donatedQuery()
            ->filterByDate(['min' => $period['startDate'], 'max' => $period['endDate']])
            ->orderByDate(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->find(), false));
    }

    private function donatedQuery(): ExpenseQuery
    {
        $query = ExpenseQuery::create()->filterByStatus(ExpenseStatus::Donated->value)->condition('own', ExpenseTableMap::COL_EXP_PER_ID . ' = ?', $this->scope->personId);
        if (!$this->scope->household) {
            return $query->where(['own']);
        }

        return $query->condition('family', ExpenseTableMap::COL_EXP_FAM_ID . ' = ?', $this->scope->familyId)->where(['own', 'family'], Criteria::LOGICAL_OR);
    }

    private function payments(): PledgeQuery
    {
        return $this->scope->filter(PledgeQuery::create()->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT));
    }

    /** A negative payment is a refund or adjustment, on the portal and on printed statements alike. */
    public static function isRefund(float $amount): bool
    {
        return $amount < 0;
    }

    public static function methodLabel(?string $method): string
    {
        return match ($method) {
            'CHECK'      => gettext('Check Payment'),
            'CASH'       => gettext('Cash'),
            'CREDITCARD' => gettext('Credit Card'),
            'BANKDRAFT'  => gettext('Bank Draft'),
            'TRANSFER'   => gettext('Bank Transfer'),
            'NONCASH'    => gettext('Gift in kind'),
            default      => gettext('Other'),
        };
    }
}
