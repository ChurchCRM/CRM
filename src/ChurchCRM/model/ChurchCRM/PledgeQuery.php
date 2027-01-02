<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\PledgeQuery as BasePledgeQuery;
use ChurchCRM\model\ChurchCRM\Map\DepositTableMap;
use ChurchCRM\model\ChurchCRM\Map\DonationFundTableMap;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\FilterExpression\ColumnToQueryFilter;

/**
 * Skeleton subclass for performing query and update operations on the 'pledge_plg' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class PledgeQuery extends BasePledgeQuery
{
    public function filterForCanadianGiftReview(int $year, array $familyIds): self
    {
        return $this->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByDate(["min" => "$year-01-01", "max" => "$year-12-31"])
            ->filterByFamId($familyIds, Criteria::IN);
    }

    public const string PAYMENT_FLAGGED = 'PaymentFlagged';

    /**
     * The group keys, among these payments, of those with a fund row flagged as a problem. A payment
     * is one group key, and one flagged fund row flags all of it.
     *
     * @param string[] $groupKeys
     *
     * @return string[]
     */
    public static function flaggedPaymentKeys(array $groupKeys): array
    {
        $groupKeys = array_values(array_unique(array_filter($groupKeys, static fn (string $key): bool => $key !== '')));
        if ($groupKeys === []) {
            return [];
        }

        return array_map(strval(...), self::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByProblem(true)
            ->filterByGroupKey($groupKeys, Criteria::IN)
            ->select(['GroupKey'])
            ->distinct()
            ->find()
            ->getData());
    }

    /**
     * Marks each row with whether its payment is flagged, for Pledge::isPaymentFlagged().
     *
     * @param Pledge[] $rows
     *
     * @return Pledge[]
     */
    public static function markPaymentFlagged(array $rows): array
    {
        $flagged = array_fill_keys(self::flaggedPaymentKeys(array_map(static fn (Pledge $row): string => (string) $row->getGroupKey(), $rows)), true);
        foreach ($rows as $row) {
            $row->setVirtualColumn(self::PAYMENT_FLAGGED, (bool) $row->getProblem() || isset($flagged[(string) $row->getGroupKey()]));
        }

        return $rows;
    }

    /**
     * Rows whose payment is, or is not, flagged as a problem on any of its fund rows, wherever its
     * other rows fall. A row with no group key stands alone.
     */
    public function filterByPaymentFlagged(bool $flagged = true): self
    {
        $flaggedKeys = self::create()
            ->setModelAlias('flagged_payment', true)
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByProblem(true)
            ->filterByGroupKey('', Criteria::NOT_EQUAL)
            ->select(['GroupKey']);
        $byPayment = new ColumnToQueryFilter($this, $this->resolveColumn('Pledge.GroupKey'), $flagged ? Criteria::IN : Criteria::NOT_IN, $flaggedKeys);
        if ($flagged) {
            return $this->filterByProblem(true)->_or()->addUsingOperator($byPayment);
        }

        return $this->condition('rowNotSet', PledgeTableMap::COL_PLG_PROBLEM . ' IS NULL')
            ->condition('rowClear', PledgeTableMap::COL_PLG_PROBLEM . ' = ?', 0)
            ->where(['rowNotSet', 'rowClear'], Criteria::LOGICAL_OR)
            ->addUsingOperator($byPayment);
    }

    /**
     * The amount a row adds to a bank total: a gift in kind is property, never money in the bank.
     */
    public static function bankAmountSql(): string
    {
        return 'CASE WHEN ' . PledgeTableMap::COL_PLG_METHOD . " = '" . Pledge::METHOD_GIFT_IN_KIND . "' THEN 0 ELSE " . PledgeTableMap::COL_PLG_AMOUNT . ' END';
    }

    /** Rows that are money: every method but a gift in kind, and rows with no method. */
    public function filterOutGiftsInKind(): self
    {
        return $this->condition('noMethod', PledgeTableMap::COL_PLG_METHOD . ' IS NULL')
            ->condition('notInKind', PledgeTableMap::COL_PLG_METHOD . ' <> ?', Pledge::METHOD_GIFT_IN_KIND)
            ->where(['noMethod', 'notInKind'], Criteria::LOGICAL_OR);
    }

    public function filterByDepositPayments(int $depositId): self
    {
        return $this->filterByDepId($depositId)->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT);
    }

    /**
     * Filter for Tax Report (Giving Report)
     * Payments with optional date range, funds, families, and classifications
     *
     * @param string $dateStart Start date (Y-m-d format)
     * @param string $dateEnd End date (Y-m-d format)
     * @param array $fundIds Optional fund IDs to filter
     * @param array $familyIds Optional family IDs to filter
     * @param array $classificationIds Optional classification IDs to filter
     * @param bool $byDepositDate True to apply the date range to the deposit date instead of the payment date
     */
    public function filterForTaxReport(
        string $dateStart = '',
        string $dateEnd = '',
        array $fundIds = [],
        array $familyIds = [],
        array $classificationIds = [],
        bool $byDepositDate = false
    ): self {
        $this->filterByPledgeOrPayment('Payment');
        $this->filterByDateRange($dateStart, $dateEnd, $byDepositDate);

        if ($fundIds !== []) {
            $this->filterByFundId($fundIds, Criteria::IN);
        }
        $this->filterByFamiliesAndClassifications($familyIds, $classificationIds);

        return $this->leftJoinWithFamily()
            ->leftJoinWithDonationFund()
            ->leftJoinWithPerson()
            ->orderByFamId()
            ->orderByDate();
    }

    /**
     * Filter for Advanced Deposit Report
     * Payments with sorting, date range, funds, families, methods, and classifications
     *
     * @param string $dateStart Start date (Y-m-d format)
     * @param string $dateEnd End date (Y-m-d format)
     * @param array $fundIds Optional fund IDs to filter
     * @param array $familyIds Optional family IDs to filter
     * @param array $methods Optional payment methods to filter
     * @param array $classificationIds Optional classification IDs to filter
     * @param string $datetype 'Payment' for pledge date, 'Deposit' for deposit date
     * @param string $sort Sort order: 'deposit', 'fund', or 'family'
     */
    public function filterForAdvancedDeposit(
        string $dateStart = '',
        string $dateEnd = '',
        array $fundIds = [],
        array $familyIds = [],
        array $methods = [],
        array $classificationIds = [],
        string $datetype = 'Payment',
        string $sort = 'deposit'
    ): self {
        $this->filterByPledgeOrPayment('Payment');

        $this->filterByDateRange($dateStart, $dateEnd, $datetype === 'Deposit');

        if ($fundIds !== []) {
            $this->filterByFundId($fundIds, Criteria::IN);
        }
        $this->filterByFamiliesAndClassifications($familyIds, $classificationIds);
        // Handle payment methods - use IN clause (supports array)
        if ($methods !== []) {
            $this->filterByMethod($methods, Criteria::IN);
        }

        // Left joins for optional relationships
        $this->leftJoinWithFamily()
            ->leftJoinWithDonationFund()
            ->leftJoinWithPerson();

        // Add columns from joined tables to avoid needing foreign objects in toArray()
        $this->addAsColumn('FamilyName', FamilyTableMap::COL_FAM_NAME)
            ->addAsColumn('FamilyAddress1', FamilyTableMap::COL_FAM_ADDRESS1)
            ->addAsColumn('FamilyAddress2', FamilyTableMap::COL_FAM_ADDRESS2)
            ->addAsColumn('FamilyCity', FamilyTableMap::COL_FAM_CITY)
            ->addAsColumn('FamilyState', FamilyTableMap::COL_FAM_STATE)
            ->addAsColumn('FamilyZip', FamilyTableMap::COL_FAM_ZIP)
            ->addAsColumn('FamilyCountry', FamilyTableMap::COL_FAM_COUNTRY)
            ->addAsColumn('FundName', DonationFundTableMap::COL_FUN_NAME)
            ->addAsColumn('DepositDate', DepositTableMap::COL_DEP_DATE);

        // Apply sorting
        if ($sort === 'fund') {
            $this->orderByFundId()
                ->orderByFamId();
        } elseif ($sort === 'family') {
            $this->orderByFamId()
                ->orderByFundId();
        } else {
            // default: 'deposit'
            $this->orderByDepId()
                ->orderByFundId()
                ->orderByFamId();
        }

        return $this;
    }

    /**
     * Filter for Zero Givers Report
     * Get pledges by date range and optional filters
     *
     * @param string $dateStart Start date (Y-m-d format)
     * @param string $dateEnd End date (Y-m-d format)
     */
    public function filterForZeroGivers(
        string $dateStart = '',
        string $dateEnd = ''
    ): self {
        $this->filterByPledgeOrPayment('Payment');

        if (!empty($dateStart)) {
            $this->filterByDate($dateStart, Criteria::GREATER_EQUAL);
        }
        if (!empty($dateEnd)) {
            $this->filterByDate($dateEnd, Criteria::LESS_EQUAL);
        }

        return $this->orderByFamId();
    }

    /**
     * Apply a date range to the payment date, or to the deposit date the payment was banked on.
     *
     * The deposit join is made once inside a single useDepositQuery() block: calling
     * innerJoinWithDeposit() first, or opening a second useDepositQuery(), leaves
     * conditions pointing at a stale alias and the query returns no rows.
     */
    private function filterByDateRange(string $dateStart, string $dateEnd, bool $byDepositDate): void
    {
        if ($byDepositDate) {
            $depositQuery = $this->useDepositQuery(null, Criteria::INNER_JOIN);
            if (!empty($dateStart)) {
                $depositQuery->filterByDate($dateStart, Criteria::GREATER_EQUAL);
            }
            if (!empty($dateEnd)) {
                $depositQuery->filterByDate($dateEnd, Criteria::LESS_EQUAL);
            }
            $depositQuery->endUse();

            return;
        }

        if (!empty($dateStart)) {
            $this->filterByDate($dateStart, Criteria::GREATER_EQUAL);
        }
        if (!empty($dateEnd)) {
            $this->filterByDate($dateEnd, Criteria::LESS_EQUAL);
        }
        $this->leftJoinWithDeposit();
    }

    /**
     * Restrict payments to the chosen families, and to families that have a member in one of
     * the chosen classifications. Both given: a family must satisfy both.
     */
    private function filterByFamiliesAndClassifications(array $familyIds, array $classificationIds): void
    {
        $familyIds = array_values(array_unique(array_map(intval(...), $familyIds)));

        if ($classificationIds !== []) {
            $classifiedFamilyIds = FamilyQuery::create()
                ->usePersonQuery()
                    ->filterByClsId(array_map(intval(...), $classificationIds), Criteria::IN)
                ->endUse()
                ->select('Id')
                ->distinct()
                ->find()
                ->toArray();
            $classifiedFamilyIds = array_map(intval(...), $classifiedFamilyIds);
            $familyIds = $familyIds === [] ? $classifiedFamilyIds : array_values(array_intersect($familyIds, $classifiedFamilyIds));

            // No family qualifies: match nothing rather than dropping the filter.
            if ($familyIds === []) {
                $familyIds = [-1];
            }
        }

        if ($familyIds !== []) {
            $this->filterByFamId($familyIds, Criteria::IN);
        }
    }
}
