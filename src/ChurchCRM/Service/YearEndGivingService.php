<?php

namespace ChurchCRM\Service;

use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * What the finance team needs to see before they download a year's giving statements.
 * A chosen year is a statement year: the calendar year, or with fiscal-year statements
 * (sGivingStatementPeriod) the fiscal year that ends in that calendar year.
 */
class YearEndGivingService
{
    /**
     * Statement years with payments, each named by the calendar year it ends in, newest first.
     * The current statement year is always offered; a later year, from a gift dated ahead, is not.
     *
     * @return int[]
     */
    public static function years(): array
    {
        $currentYear = GivingStatementService::currentYear();
        $years = [$currentYear];
        $rows = PledgeQuery::create()
            ->filterByPledgeOrPayment('Payment')
            ->filterByDate(null, Criteria::ISNOTNULL)
            ->withColumn('YEAR(pledge_plg.plg_date)', 'PaymentYear')
            ->withColumn('MONTH(pledge_plg.plg_date)', 'PaymentMonth')
            ->groupBy('PaymentYear')
            ->groupBy('PaymentMonth')
            ->select(['PaymentYear', 'PaymentMonth'])
            ->find();
        foreach ($rows as $row) {
            $years[] = GivingStatementService::yearForDate(sprintf('%04d-%02d-01', $row['PaymentYear'], $row['PaymentMonth']));
        }
        $years = array_values(array_unique(array_filter($years, static fn (int $year): bool => $year <= $currentYear)));
        rsort($years);

        return $years;
    }

    /**
     * The year the statement pages open on: the one asked for, else the user's last pick,
     * else the newest completed year. $years is newest first.
     *
     * @param int[] $years
     */
    public static function chooseYear(array $years, ?int $requested, ?int $remembered, int $lastCompleted): int
    {
        foreach ([$requested, $remembered] as $candidate) {
            if ($candidate !== null && in_array($candidate, $years, true)) {
                return $candidate;
            }
        }
        foreach ($years as $year) {
            if ($year <= $lastCompleted) {
                return $year;
            }
        }

        return $years[0];
    }

    public static function selectedYear(?int $requested = null): int
    {
        return self::chooseYear(
            self::years(),
            $requested,
            FinanceSessionService::rememberedEndYear(),
            GivingStatementService::currentYear() - 1
        );
    }

    /**
     * Open deposits dated in the period, and open deposits of any date that hold a gift dated in it:
     * statements select gifts by their own date, so a later-dated deposit can still hold one.
     * The year in progress counts through today, as its statements do.
     */
    public static function openDeposits(int $year, ?string $coveredThrough = null): int
    {
        return count(self::openDepositIds($year, $coveredThrough));
    }

    /**
     * @return list<int>
     */
    public static function openDepositIds(int $year, ?string $coveredThrough = null): array
    {
        $period = GivingStatementService::periodForYear($year);
        $dates = ['min' => $period['startDate'], 'max' => $coveredThrough ?? min($period['endDate'], DateTimeUtils::getTodayDate())];

        $dated = DepositQuery::create()
            ->filterByClosed(false)
            ->filterByDate($dates)
            ->find()
            ->getPrimaryKeys(false);
        $holding = DepositQuery::create()
            ->filterByClosed(false)
            ->usePledgeQuery()
                ->filterByPledgeOrPayment('Payment')
                ->filterByDate($dates)
            ->endUse()
            ->distinct()
            ->find()
            ->getPrimaryKeys(false);

        $ids = array_map(intval(...), array_unique(array_merge($dated, $holding)));
        sort($ids);

        return $ids;
    }

    /**
     * @return array{
     *   year: int,
     *   startDate: string,
     *   endDate: string,
     *   label: string,
     *   coveredThrough: string,
     *   statements: array{statements: int, gifts: int, total: string, giftsInKind: array{gifts: int, estimate: string}},
     *   emailable: int,
     *   mailOnly: int,
     *   openDepositIds: list<int>,
     *   openDeposits: int,
     *   toConfirm: array<string, array{count: int, allocations: int, anonymous: int, total: string, text: string, statements: array<int, array<string, mixed>>}>,
     *   unassigned: int,
     *   csvAnonymous: int
     * }
     */
    public static function overview(int $year): array
    {
        $period = GivingStatementService::periodForYear($year);
        $dateStart = $period['startDate'];
        $dateEnd = $period['endDate'];

        $criteria = GivingStatementService::criteriaFromQuery(['DateStart' => $dateStart, 'DateEnd' => $dateEnd]);
        $groups = GivingStatementService::paymentsByStatement($criteria);
        $unassigned = GivingStatementService::anonymousPaymentCount($criteria);
        // One as-of date for the label, the covered-through date and the checklist counts.
        $yearToDate = GivingStatementService::isYearToDate($dateStart, $dateEnd, $criteria['asOf']);
        $coveredThrough = $yearToDate ? $criteria['asOf'] : $dateEnd;

        $openDepositIds = self::openDepositIds($year, $coveredThrough);

        $emailable = 0;
        foreach (array_keys($groups) as $key) {
            [$kind, $id] = explode('-', (string) $key, 2);
            $recipient = $kind === 'person' ? PersonQuery::create()->findPk((int) $id) : FamilyQuery::create()->findPk((int) $id);
            $emails = $recipient instanceof Person ? array_filter([(string) $recipient->getEmail()]) : ($recipient?->getEmails() ?? []);
            if ($emails !== []) {
                $emailable++;
            }
        }

        return [
            'year' => $year,
            'startDate' => $dateStart,
            'endDate' => $dateEnd,
            'label' => GivingStatementService::yearLabel($year, $criteria['asOf']),
            'coveredThrough' => $coveredThrough,
            'statements' => GivingStatementService::summary($groups),
            'emailable' => $emailable,
            'mailOnly' => count($groups) - $emailable,
            'openDepositIds' => $openDepositIds,
            'openDeposits' => count($openDepositIds),
            'toConfirm' => GivingStatementService::paymentsToConfirm($criteria, $groups),
            'unassigned' => $unassigned,
            'csvAnonymous' => GivingStatementService::csvAnonymousPaymentCount($criteria),
        ];
    }
}
