<?php

namespace ChurchCRM\Service;

use ChurchCRM\Bootstrapper;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\ExpenseCategoryQuery;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use Propel\Runtime\ActiveQuery\Criteria;

final class ExpenseReportService
{
    /**
     * The dates a request asks for: both `from` and `to`, else the fiscal year `fyid`, else the current one.
     * `fyid` is 0 for chosen dates.
     *
     * @param array<string, mixed> $query
     *
     * @return array{fyid: int, from: string, to: string}
     */
    public static function period(array $query): array
    {
        $from = DateTimeUtils::parseIsoDate($query['from'] ?? null);
        $to = DateTimeUtils::parseIsoDate($query['to'] ?? null);
        if ($from !== '' && $to !== '') {
            return ['fyid' => 0, 'from' => min($from, $to), 'to' => max($from, $to)];
        }
        $fyid = filter_var($query['fyid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]])
            ?: FiscalYearUtils::getCurrentFiscalYearId();
        $year = FiscalYearUtils::getFiscalYearDatesById($fyid);

        return ['fyid' => $fyid, 'from' => $year['startDate'], 'to' => $year['endDate']];
    }

    /** @return array<int, array{id: int, label: string}> Back to the first gift or expense, newest first. */
    public static function fiscalYears(): array
    {
        $dates = array_filter([
            PledgeQuery::create()->filterByPledgeOrPayment('Payment')->filterByDate(null, Criteria::ISNOTNULL)->orderByDate()->findOne()?->getDate('Y-m-d'),
            ExpenseQuery::create()->orderByDate()->findOne()?->getDate('Y-m-d'),
        ]);

        return FiscalYearUtils::buildFiscalYearList($dates === [] ? 0 : FiscalYearUtils::getFiscalYearIdForDate(min($dates)));
    }

    /**
     * Gifts received and money spent between two ISO dates. Amounts are decimal strings.
     * Gifts leave out payments flagged as a problem, as giving statements do, and gifts in kind.
     *
     * @return array{
     *     funds: list<array{id: int, name: string, received: string, spent: string, difference: string}>,
     *     categories: list<array{id: int, name: string, spent: string}>,
     *     totals: array{received: string, spent: string, difference: string}
     * }
     */
    public function moneyInOut(string $from, string $to): array
    {
        return Bootstrapper::inChurchLocale(fn (): array => $this->buildMoneyInOut($from, $to));
    }

    private function buildMoneyInOut(string $from, string $to): array
    {
        $gifts = PledgeQuery::create()
            ->filterByPledgeOrPayment('Payment')
            ->filterByDate($from, Criteria::GREATER_EQUAL)
            ->filterByDate($to, Criteria::LESS_EQUAL)
            ->filterByPaymentFlagged(false)
            ->filterOutGiftsInKind()
            ->withColumn('SUM(Pledge.Amount)', 'Total')
            ->groupByFundId()
            ->select(['FundId', 'Total'])
            ->find();
        $received = [];
        foreach ($gifts as $row) {
            $id = (int) $row['FundId'];
            $received[$id] = bcadd($received[$id] ?? '0', self::decimal($row['Total']), 2);
        }

        $paid = ExpenseQuery::create()
            ->filterByStatus(ExpenseStatus::Paid->value)
            ->filterByDate($from, Criteria::GREATER_EQUAL)
            ->filterByDate($to, Criteria::LESS_EQUAL)
            ->withColumn('SUM(Expense.Amount)', 'Total')
            ->groupByFundId()
            ->groupByCategoryId()
            ->select(['FundId', 'CategoryId', 'Total'])
            ->find();
        $spentByFund = [];
        $spentByCategory = [];
        $spent = '0.00';
        foreach ($paid as $row) {
            $amount = self::decimal($row['Total']);
            $fund = (int) $row['FundId'];
            $category = (int) $row['CategoryId'];
            $spentByFund[$fund] = bcadd($spentByFund[$fund] ?? '0', $amount, 2);
            $spentByCategory[$category] = bcadd($spentByCategory[$category] ?? '0', $amount, 2);
            $spent = bcadd($spent, $amount, 2);
        }

        $fundNames = [];
        foreach (DonationFundQuery::create()->orderByOrder()->orderByName()->find() as $fund) {
            $fundNames[$fund->getId()] = $fund->getName();
        }
        $funds = [];
        $totalReceived = '0.00';
        // Money on no fund, or on a fund that is gone, still counts.
        foreach (array_keys($fundNames + $received + $spentByFund) as $id) {
            if (!isset($received[$id]) && !isset($spentByFund[$id])) {
                continue;
            }
            $in = $received[$id] ?? '0.00';
            $out = $spentByFund[$id] ?? '0.00';
            $totalReceived = bcadd($totalReceived, $in, 2);
            $funds[] = [
                'id' => $id,
                'name' => $fundNames[$id] ?? gettext('Unassigned'),
                'received' => $in,
                'spent' => $out,
                'difference' => bcsub($in, $out, 2),
            ];
        }

        $categories = [];
        foreach (ExpenseCategoryQuery::create()->orderByOrder()->orderByName()->find() as $category) {
            if (isset($spentByCategory[$category->getId()])) {
                $categories[] = ['id' => $category->getId(), 'name' => $category->getName(), 'spent' => $spentByCategory[$category->getId()]];
            }
        }

        return [
            'funds' => $funds,
            'categories' => $categories,
            'totals' => ['received' => $totalReceived, 'spent' => $spent, 'difference' => bcsub($totalReceived, $spent, 2)],
        ];
    }

    private static function decimal(mixed $sum): string
    {
        return number_format((float) $sum, 2, '.', '');
    }
}
