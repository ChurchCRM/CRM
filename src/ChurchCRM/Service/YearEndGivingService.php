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

        return count(array_unique(array_merge($dated, $holding)));
    }

    /**
     * @return array{
     *   year: int,
     *   startDate: string,
     *   endDate: string,
     *   label: string,
     *   coveredThrough: string,
     *   statements: array{statements: int, gifts: int, total: string},
     *   emailable: int,
     *   mailOnly: int,
     *   openDeposits: int,
     *   undeposited: int,
     *   unassigned: int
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
            'openDeposits' => self::openDeposits($year, $coveredThrough),
            'undeposited' => PledgeQuery::create()
                ->filterByPledgeOrPayment('Payment')
                ->filterByDate(['min' => $dateStart, 'max' => $coveredThrough])
                // A payment saved with no deposit has a NULL deposit id; 0 is the legacy form.
                ->condition('noDeposit', 'Pledge.DepId IS NULL')
                ->condition('zeroDeposit', 'Pledge.DepId = ?', 0)
                ->where(['noDeposit', 'zeroDeposit'], Criteria::LOGICAL_OR)
                ->count(),
            'unassigned' => $unassigned,
        ];
    }
}
