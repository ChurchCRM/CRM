<?php

namespace ChurchCRM\Service;

use ChurchCRM\Bootstrapper;
use ChurchCRM\data\Countries;
use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use ChurchCRM\model\ChurchCRM\Map\DepositTableMap;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Portal\PortalGivingHistoryService;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use InvalidArgumentException;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Year-end giving statements: the Finance report and the Member Portal build the same
 * document from here.
 */
class GivingStatementService
{
    public const MODE_HOUSEHOLD = 'household';
    public const MODE_INDIVIDUAL = 'individual';
    public const MODE_BOTH = 'both';
    public const MODES = [self::MODE_HOUSEHOLD, self::MODE_INDIVIDUAL, self::MODE_BOTH];

    public const PERIOD_CALENDAR = 'calendar';
    public const PERIOD_FISCAL = 'fiscal';

    private const int FIRST_YEAR = 1990;

    /**
     * Families on one page of a Canadian receipt review. A page posts five fields
     * per family, so even the largest page stays under PHP's default
     * max_input_vars of 1000, and one issue request renders at most this many receipts.
     */
    public const CANADIAN_PAGE_SIZE = 50;
    public const CANADIAN_PAGE_MAX = 100;

    public const string CONFIRM_PROBLEM = 'problem';
    public const string CONFIRM_OPEN_DEPOSIT = 'openDeposit';
    public const string CONFIRM_NO_DEPOSIT = 'noDeposit';
    public const string CONFIRM_IMPORTED = 'imported';

    private const array CAD_SYMBOLS = ['$', 'CAD', 'CAD $', 'CAD$', '$ CAD', '$CAD', 'CA$', 'C$'];

    /** Sample data stays independent of the donor/payment query and model paths. */
    public static function sampleDocument(): array
    {
        $family = [
            'salutation' => 'Sample Family (fictional)',
            'address' => '123 Sample Street' . "\n" . 'Sample City',
            'envelope' => '',
            'total' => CurrencyFormatter::format(150),
            'goods_services' => CurrencyFormatter::format(0),
            'deductible' => CurrencyFormatter::format(150),
            'disclosure' => self::plainTerms(),
            'terms_set' => self::statementTermsSet(),
            'gifts' => [
                [
                    'date' => DateTimeUtils::formatDate('2025-01-12'),
                    'fund' => 'Sample General Fund',
                    'method' => gettext('Cash'),
                    'amount' => CurrencyFormatter::format(100),
                ],
                [
                    'date' => DateTimeUtils::formatDate('2025-06-15'),
                    'fund' => 'Sample Missions Fund',
                    'method' => gettext('Check Payment') . ' #1234',
                    'amount' => CurrencyFormatter::format(50),
                ],
            ],
        ];
        $document = self::document([$family], '2025-01-01', '2025-12-31');
        $document['title'] = gettext('Giving Statement — Sample Only');

        return $document;
    }

    /**
     * Turn untrusted query values into the criteria every other method takes.
     *
     * `asOf` is the church's today, read once so the selection, the document and the email of a run agree.
     *
     * @param array<string, mixed> $query
     * @return array{dateStart: string, dateEnd: string, asOf: string, depositId: int, byDepositDate: bool, minimumCents: int, fundIds: int[], familyIds: int[], personId: int, singleDonorId: int, classificationIds: int[], remittance: bool}
     */
    public static function criteriaFromQuery(array $query): array
    {
        $currentEndYear = self::currentYear();
        $year = InputUtils::filterInt(self::scalar($query['year'] ?? ''));
        $familyIds = self::intList($query['family'] ?? []);
        $familyId = InputUtils::filterInt(self::scalar($query['familyId'] ?? ''));
        if ($familyId > 0) {
            $familyIds[] = $familyId;
        }

        $dateStart = DateTimeUtils::parseIsoDate(DateTimeUtils::normalizeDate(self::scalar($query['DateStart'] ?? '')), self::FIRST_YEAR);
        $dateEnd = DateTimeUtils::parseIsoDate(DateTimeUtils::normalizeDate(self::scalar($query['DateEnd'] ?? '')), self::FIRST_YEAR);
        // A future year keeps its own dates, so its run is empty rather than another year's.
        if ($year >= self::FIRST_YEAR && $year <= 9999) {
            $fy = self::periodForYear($year);
            $dateStart = $fy['startDate'];
            $dateEnd = $fy['endDate'];
        }
        if ($dateStart === '' && $dateEnd === '') {
            $fy = self::periodForYear($currentEndYear - 1);
            $dateStart = $fy['startDate'];
            $dateEnd = $fy['endDate'];
        }
        $dateStart = $dateStart !== '' ? $dateStart : $dateEnd;
        $dateEnd = $dateEnd !== '' ? $dateEnd : $dateStart;
        if ($dateStart > $dateEnd) {
            [$dateStart, $dateEnd] = [$dateEnd, $dateStart];
        }

        $familyIds = array_values(array_unique($familyIds));
        $personId = max(0, InputUtils::filterInt(self::scalar($query['personId'] ?? '')));

        return [
            'dateStart' => $dateStart,
            'dateEnd' => $dateEnd,
            'asOf' => DateTimeUtils::getTodayDate(),
            'depositId' => max(0, InputUtils::filterInt(self::scalar($query['deposit'] ?? ''))),
            'byDepositDate' => self::scalar($query['datetype'] ?? 'Payment') === 'Deposit',
            'minimumCents' => max(0, (int) round(InputUtils::filterFloat(self::scalar($query['minimum'] ?? '')) * 100)),
            'fundIds' => self::intList($query['funds'] ?? []),
            'familyIds' => $familyIds,
            'personId' => $personId,
            // Set here only: the Member Portal overrides personId for its own scope and keeps the household rule.
            'singleDonorId' => $familyIds === [] ? $personId : 0,
            'classificationIds' => self::intList($query['classList'] ?? []),
            'remittance' => self::scalar($query['remittance'] ?? 'no') === 'yes',
        ];
    }

    /**
     * When staff filter a statement run to one donor (with no family filter), group all of
     * that donor's credited gifts across families into a single individual statement.
     *
     * @param array<string, mixed> $criteria
     */
    public static function statementMode(array $criteria): ?string
    {
        return (int) ($criteria['singleDonorId'] ?? 0) > 0
            ? self::MODE_INDIVIDUAL
            : null;
    }

    /**
     * Human-readable summary of how the donor and family filters combine for preview and downloads.
     *
     * @param array<string, mixed> $criteria
     */
    public static function scopeDescription(array $criteria): string
    {
        $hasDonor = (int) ($criteria['personId'] ?? 0) > 0;
        $hasFamilies = ($criteria['familyIds'] ?? []) !== [];
        if ($hasDonor && $hasFamilies) {
            return gettext("Scope: Selected donor's credited gifts plus all matching gifts in the selected families (combined OR filter).");
        }
        if ($hasDonor) {
            return gettext('Scope: All gifts credited to the selected donor across all families (individual donor statement).');
        }
        if ($hasFamilies) {
            return gettext('Scope: Matching gifts in the selected families (household statements).');
        }

        return gettext('Scope: All matching families and donors.');
    }

    /**
     * Who gets a statement (sGivingStatementMode): each household with all its gifts, each person
     * with their own, or both (a member who is not a head of household gets their own gifts).
     */
    public static function mode(): string
    {
        $mode = SystemConfig::getValue('sGivingStatementMode');

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_HOUSEHOLD;
    }

    /**
     * Whether a statement year is the calendar tax year, January 1 to December 31
     * (sGivingStatementPeriod, the default), rather than the church fiscal year. Donors file
     * taxes on the calendar year whatever month the church's fiscal year starts (iFYMonth).
     */
    public static function usesCalendarYear(): bool
    {
        return SystemConfig::getValue('sGivingStatementPeriod') !== self::PERIOD_FISCAL;
    }

    /**
     * The dates a statement for $year covers: January 1 to December 31 of $year, or, with
     * fiscal-year statements, the fiscal year that ends in $year. Every statement path (Year-End
     * Giving, the family profile, the emailed statement and the Member Portal) takes its dates here.
     *
     * @return array{startDate: string, endDate: string, label: string}
     */
    public static function periodForYear(int $year): array
    {
        if (!self::usesCalendarYear()) {
            $fy = FiscalYearUtils::getFiscalYearDatesForCalendarYear($year);

            return ['startDate' => $fy['startDate'], 'endDate' => $fy['endDate'], 'label' => $fy['label']];
        }

        return [
            'startDate' => sprintf('%04d-01-01', $year),
            'endDate' => sprintf('%04d-12-31', $year),
            'label' => (string) $year,
        ];
    }

    /** The statement year a gift dated $date (YYYY-MM-DD) is on. */
    public static function yearForDate(string $date): int
    {
        if (!self::usesCalendarYear()) {
            return FiscalYearUtils::getEndYearForDate($date);
        }
        $timestamp = strtotime($date);

        return (int) date('Y', $timestamp === false ? time() : $timestamp);
    }

    /**
     * The statement years of the gifts in $payments dated through the church's today.
     *
     * @return int[]
     */
    public static function giftYears(PledgeQuery $payments): array
    {
        $years = [];
        foreach ($payments->filterByDate(DateTimeUtils::getTodayDate(), Criteria::LESS_EQUAL)->select(['Date'])->find() as $date) {
            $iso = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : (string) $date;
            $years[self::yearForDate($iso)] = true;
        }

        return array_keys($years);
    }

    /** The statement year today is in: the current calendar year, or the fiscal year that ends next. */
    public static function currentYear(): int
    {
        return self::usesCalendarYear()
            ? (int) date('Y')
            : FiscalYearUtils::endYearForId(FiscalYearUtils::getCurrentFiscalYearId());
    }

    /**
     * Whether a statement for the period is a year-to-date summary: the period has begun and
     * runs past today. Such a statement counts gifts through today and is titled as of today.
     */
    public static function isYearToDate(string $dateStart, string $dateEnd, ?string $asOf = null): bool
    {
        $today = $asOf ?? DateTimeUtils::getTodayDate();

        return $dateStart <= $today && $dateEnd > $today;
    }

    /**
     * The last day a run counts: its end date, or the run's today when the period runs past it.
     *
     * @param array<string, mixed> $criteria
     */
    private static function effectiveEnd(array $criteria): string
    {
        return min($criteria['dateEnd'], $criteria['asOf']);
    }

    /** The year's name in a year list: "2026", or "2026 (year to date)" while it is in progress. */
    public static function yearLabel(int $year, ?string $asOf = null): string
    {
        $period = self::periodForYear($year);

        return self::isYearToDate($period['startDate'], $period['endDate'], $asOf)
            ? sprintf(gettext('%s (year to date)'), $period['label'])
            : $period['label'];
    }

    /**
     * Payments for a statement run, grouped by statement: "family-{id}" or "person-{id}". Every
     * payment is on exactly one statement, and an anonymous payment (no family, no person) is on none.
     *
     * - household: a family's gifts, credited to a member or not, are on the family's statement.
     * - individual: a gift credited to a person is on theirs; a family-level gift is on the first
     *   head of household's, or the family's when it has no head.
     * - both: a gift credited to a member who is not a head of household is on theirs; the rest
     *   is on the family's.
     *
     * Only living people count as heads, and a gift credited to a deceased member goes where the
     * family's own gifts go. A person with no family always gets their own statement; a deceased
     * one's is addressed to no one. Callers authorize: the Finance routes sit behind
     * FinanceRoleAuthMiddleware and the Member Portal only asks for the signed-in member's own scope.
     * A `personId` in the criteria adds that person's gifts in any family to the families' gifts.
     *
     * @param array<string, mixed> $criteria
     * @return array<string, Pledge[]>
     */
    public static function paymentsByStatement(array $criteria, ?string $mode = null): array
    {
        $groups = [];
        $explicitPersonId = (int) ($criteria['singleDonorId'] ?? 0);
        $payments = iterator_to_array(self::paymentQuery($criteria)->find());
        $keys = self::statementKeys($payments, $mode, $explicitPersonId);
        foreach ($payments as $pledge) {
            $key = $keys[(int) $pledge->getId()] ?? null;
            if ($key !== null) {
                $groups[$key][] = $pledge;
            }
        }

        // The minimum applies to a statement's total for the period, never to a single gift. A
        // statement with a gift of property always goes out: it is that gift's acknowledgment.
        if ($criteria['minimumCents'] > 0) {
            $groups = array_filter(
                $groups,
                static fn (array $payments): bool => self::totals($payments)['total'] >= $criteria['minimumCents']
                    || array_filter($payments, static fn (Pledge $pledge): bool => $pledge->isGiftInKind()) !== []
            );
        }

        return $groups;
    }

    /**
     * Expenses the member kept as their donation, on the statement a gift credited to them would
     * be on. They are in no total and no gift query. The minimum counts gifts only, so with one set
     * they join statements the run already has; without one they can make a statement of their own.
     * A run narrowed by fund, deposit or classification leaves them out.
     *
     * @param array<string, mixed>  $criteria
     * @param array<string, Pledge[]> $groups as returned by paymentsByStatement() for the same run
     *
     * @return array<string, Expense[]>
     */
    public static function donatedByStatement(array $criteria, ?string $mode = null, array $groups = []): array
    {
        if ($criteria['fundIds'] !== [] || $criteria['depositId'] > 0 || $criteria['classificationIds'] !== []) {
            return [];
        }

        $query = ExpenseQuery::create()
            ->filterByStatus(ExpenseStatus::Donated->value)
            ->filterByDate(['min' => $criteria['dateStart'], 'max' => self::effectiveEnd($criteria)])
            ->orderByDate()
            ->orderById();
        $personId = (int) ($criteria['personId'] ?? 0);
        if ($personId > 0) {
            $query->condition('byPerson', ExpenseTableMap::COL_EXP_PER_ID . ' = ?', $personId);
            if ($criteria['familyIds'] === []) {
                $query->where(['byPerson']);
            } else {
                $query->condition('byFamily', ExpenseTableMap::COL_EXP_FAM_ID . ' IN ?', $criteria['familyIds'])
                    ->where(['byPerson', 'byFamily'], Criteria::LOGICAL_OR);
            }
        } elseif ($criteria['familyIds'] !== []) {
            $query->filterByFamId($criteria['familyIds'], Criteria::IN);
        }
        $expenses = iterator_to_array($query->filterByPersonId(null, Criteria::ISNOTNULL)->find());
        if ($expenses === []) {
            return [];
        }

        $mode ??= self::mode();
        $explicitPersonId = (int) ($criteria['singleDonorId'] ?? 0);
        $recipients = $mode === self::MODE_HOUSEHOLD
            ? ['heads' => [], 'deceased' => []]
            : self::recipientsOf(array_map(static fn (Expense $expense): array => [(int) $expense->getFamId(), (int) $expense->getPersonId()], $expenses));
        $donated = [];
        foreach ($expenses as $expense) {
            $key = self::keyFor((int) $expense->getFamId(), (int) $expense->getPersonId(), $mode, $recipients, $explicitPersonId);
            if ($key !== null) {
                $donated[$key][] = $expense;
            }
        }

        return ($criteria['minimumCents'] ?? 0) > 0 ? array_intersect_key($donated, $groups) : $donated;
    }

    /**
     * The statement each payment is on, by payment id, as paymentsByStatement() groups them.
     *
     * @param Pledge[] $payments
     *
     * @return array<int, string>
     */
    public static function statementKeys(array $payments, ?string $mode = null, int $explicitPersonId = 0): array
    {
        $mode ??= self::mode();
        $recipients = $mode === self::MODE_HOUSEHOLD ? ['heads' => [], 'deceased' => []] : self::recipients($payments);
        $keys = [];
        foreach ($payments as $pledge) {
            $key = self::statementKey($pledge, $mode, $recipients, $explicitPersonId);
            if ($key !== null) {
                $keys[(int) $pledge->getId()] = $key;
            }
        }

        return $keys;
    }

    /**
     * Payments in the run that are on no statement: no family and no person.
     *
     * @return Pledge[]
     */
    public static function anonymousPayments(array $criteria): array
    {
        return iterator_to_array(self::anonymousQuery($criteria)->find());
    }

    /** Payment rows in the run with no family and no person, flagged as a problem or not. */
    public static function anonymousPaymentCount(array $criteria): int
    {
        return self::paymentQuery($criteria, true)->filterByFamId(null)->filterByPerId(null)->count();
    }

    /** Payment rows the CSV lists with no family and no person: those not flagged as a problem. */
    public static function csvAnonymousPaymentCount(array $criteria): int
    {
        return self::anonymousQuery($criteria)->count();
    }

    private static function anonymousQuery(array $criteria): PledgeQuery
    {
        return self::paymentQuery($criteria)->filterByFamId(null)->filterByPerId(null);
    }

    /**
     * The payments of a run. A payment flagged as a problem (plg_Problem on any of its fund rows)
     * is on no US statement: the church cannot stand behind it. The Canadian checks read the ledger through
     * PledgeQuery::filterForTaxReport() and refuse a receipt that includes one instead.
     *
     * @param array<string, mixed> $criteria
     */
    private static function paymentQuery(array $criteria, bool $withProblems = false): PledgeQuery
    {
        $byDeposit = $criteria['depositId'] > 0;
        $personId = (int) ($criteria['personId'] ?? 0);
        $query = PledgeQuery::create()->filterForTaxReport(
            $byDeposit ? '' : $criteria['dateStart'],
            $byDeposit ? '' : self::effectiveEnd($criteria),
            $criteria['fundIds'],
            $personId > 0 ? [] : $criteria['familyIds'],
            $criteria['classificationIds'],
            $criteria['byDepositDate']
        );
        if ($byDeposit) {
            $query->filterByDepId($criteria['depositId']);
        } elseif ($criteria['byDepositDate'] && $criteria['dateStart'] <= $criteria['asOf'] && $criteria['dateEnd'] >= $criteria['asOf']) {
            // A run that reaches today stops at today's gifts too: the deposit date alone would let a
            // later-dated gift on today's deposit in. A completed period keeps its deposit-date selection.
            $query->filterByDate($criteria['asOf'], Criteria::LESS_EQUAL);
        }
        if ($personId > 0) {
            $query->condition('givenBy', PledgeTableMap::COL_PLG_PERID . ' = ?', $personId);
            if ($criteria['familyIds'] === []) {
                $query->where(['givenBy']);
            } else {
                $query->condition('family', PledgeTableMap::COL_PLG_FAMID . ' IN ?', $criteria['familyIds'])
                    ->where(['givenBy', 'family'], Criteria::LOGICAL_OR);
            }
        }
        if (!$withProblems) {
            $query->filterByPaymentFlagged(false);
        }

        return $query;
    }

    /**
     * Payments recorded in the period that are on no deposit, so a deposit-date run
     * (PledgeQuery::filterByDateRange inner-joins the deposit) leaves them out. Only a
     * deposit-date run over a date range can drop them: payment-date runs keep them, and a
     * single chosen deposit never includes them. The payment-date filters of the run
     * (period, funds, families, classifications) apply, so the count matches the run.
     *
     * @param array<string, mixed> $criteria
     * @return array{count: int, total: string}|null null when the run cannot drop undeposited payments
     */
    public static function undepositedExcluded(array $criteria): ?array
    {
        if (!$criteria['byDepositDate'] || $criteria['depositId'] > 0) {
            return null;
        }
        $byPaymentDate = $criteria;
        $byPaymentDate['byDepositDate'] = false;
        $payments = iterator_to_array(
            self::paymentQuery($byPaymentDate)
                // The payment-date query left-joins the deposit (PledgeQuery::filterByDateRange),
                // so a payment on no deposit carries a null deposit id on the joined row.
                ->where(DepositTableMap::COL_DEP_ID . ' IS NULL')
                ->find()
        );
        $cents = 0;
        foreach ($payments as $payment) {
            $cents += (int) round((float) $payment->getAmount() * 100);
        }

        // Counted the way the preview counts Payments: one per payment row.
        return ['count' => count($payments), 'total' => CurrencyFormatter::format($cents / 100)];
    }

    /**
     * Payments recorded in the period that are on a deposit dated outside the period, so a
     * deposit-date run leaves them out even though they are deposited: the run reaches a
     * payment only through its deposit's date (PledgeQuery::filterByDateRange inner-joins
     * the deposit and filters on the deposit date). Same gating and payment-date filters
     * as undepositedExcluded(), and disjoint from it (a payment either has a deposit or it
     * does not), so the run's gifts plus both excluded groups reconcile against the
     * period's payments by Payment Date.
     *
     * @param array<string, mixed> $criteria
     * @return array{count: int, total: string}|null null when the run cannot drop deposited payments
     */
    public static function outsidePeriodDepositExcluded(array $criteria): ?array
    {
        if (!$criteria['byDepositDate'] || $criteria['depositId'] > 0) {
            return null;
        }
        if (empty($criteria['dateStart']) && empty($criteria['dateEnd'])) {
            // An unbounded run drops nothing on a deposit: every deposit date is in range.
            return ['count' => 0, 'total' => CurrencyFormatter::format(0)];
        }
        $byPaymentDate = $criteria;
        $byPaymentDate['byDepositDate'] = false;
        $query = self::paymentQuery($byPaymentDate)
            ->where(DepositTableMap::COL_DEP_ID . ' IS NOT NULL');
        $outside = [];
        if (!empty($criteria['dateStart'])) {
            $query->condition('beforeStart', DepositTableMap::COL_DEP_DATE . ' < ?', $criteria['dateStart']);
            $outside[] = 'beforeStart';
        }
        if (!empty($criteria['dateEnd'])) {
            $query->condition('afterEnd', DepositTableMap::COL_DEP_DATE . ' > ?', self::effectiveEnd($criteria));
            $outside[] = 'afterEnd';
        }
        $payments = iterator_to_array($query->where($outside, Criteria::LOGICAL_OR)->find());
        $cents = 0;
        foreach ($payments as $payment) {
            $cents += (int) round((float) $payment->getAmount() * 100);
        }

        // Counted the way the preview counts Payments: one per payment row.
        return ['count' => count($payments), 'total' => CurrencyFormatter::format($cents / 100)];
    }

    /**
     * The warning a deposit-date run shows before generation when recorded payments in the
     * period are left out (#13186): payments on no deposit, and payments on a deposit dated
     * outside the period. The two groups are named separately because their recoveries
     * differ. Empty when nothing is left out.
     */
    public static function undepositedWarning(array $criteria): string
    {
        $parts = [];
        $excluded = self::undepositedExcluded($criteria);
        if ($excluded !== null && $excluded['count'] > 0) {
            $parts[] = sprintf(
                ngettext(
                    '%1$d payment (%2$s) recorded in this period is not on any deposit, so Deposit Date leaves it off every statement. Put it on a deposit, or apply the report dates to Payment Date to include it.',
                    '%1$d payments (%2$s) recorded in this period are not on any deposit, so Deposit Date leaves them off every statement. Put them on a deposit, or apply the report dates to Payment Date to include them.',
                    $excluded['count']
                ),
                $excluded['count'],
                $excluded['total']
            );
        }
        $outside = self::outsidePeriodDepositExcluded($criteria);
        if ($outside !== null && $outside['count'] > 0) {
            // One gettext call per sentence: the combined notice was too long to translate (terms PR #13381).
            $parts[] = sprintf(
                ngettext(
                    '%1$d payment (%2$s) recorded in this period is on a deposit dated outside this period, so Deposit Date leaves it off every statement.',
                    '%1$d payments (%2$s) recorded in this period are on deposits dated outside this period, so Deposit Date leaves them off every statement.',
                    $outside['count']
                ),
                $outside['count'],
                $outside['total']
            ) . ' ' . ngettext(
                'Widen the report dates to include the deposit, or apply the report dates to Payment Date to include it.',
                'Widen the report dates to include the deposits, or apply the report dates to Payment Date to include them.',
                $outside['count']
            );
        }

        return implode(' ', $parts);
    }

    /**
     * Which list a payment is named on before statements go out, or null for none. A payment
     * flagged as a problem is left off every statement. A credit card or bank draft in a deposit
     * that is not closed, and a payment on no deposit, stay on the statements for staff to
     * confirm. An imported payment is never on a deposit, so it is only counted. A gift in kind is
     * never listed: it is property, so no deposit has to clear it, and being on none is normal.
     *
     * @param ?bool $depositClosed null when the payment is on no deposit
     */
    public static function confirmCategory(bool $problem, ?string $method, ?bool $depositClosed, bool $imported): ?string
    {
        if ($problem) {
            return self::CONFIRM_PROBLEM;
        }
        if ($method === Pledge::METHOD_GIFT_IN_KIND) {
            return null;
        }
        if ($depositClosed === null) {
            return $imported ? self::CONFIRM_IMPORTED : self::CONFIRM_NO_DEPOSIT;
        }
        if (!$depositClosed && in_array($method, ['CREDITCARD', 'BANKDRAFT'], true)) {
            return self::CONFIRM_OPEN_DEPOSIT;
        }

        return null;
    }

    /**
     * The run's payments to look at before statements go out, by list (confirmCategory()).
     * Flagged payments are listed whether or not their statement is in the run, under the
     * statement paymentsByStatement() would put them on, so each list's amounts are exactly what
     * the PDF, the email and the CSV leave out. The other lists name only payments on a
     * statement in $groups. A deposit-date run over a period reaches a payment only through its
     * deposit's date, so its problem list also names the flagged payments recorded in the period
     * that are on no deposit or on a deposit dated outside it; undepositedWarning() names the
     * unflagged ones.
     *
     * @param array<string, mixed> $criteria
     * @param array<string, Pledge[]> $groups the run, as paymentsByStatement() returned it
     *
     * @return array<string, array{count: int, allocations: int, anonymous: int, total: string, text: string, statements: array<int, array{name: string, url: string, total: string, payments: array<int, array<string, string>>}>}>
     */
    public static function paymentsToConfirm(array $criteria, array $groups): array
    {
        $statementOf = [];
        foreach ($groups as $key => $payments) {
            foreach ($payments as $payment) {
                $statementOf[(int) $payment->getId()] = (string) $key;
            }
        }
        $find = static fn (PledgeQuery $query): array => PledgeQuery::markPaymentFlagged(iterator_to_array($query
            ->withColumn(PledgeTableMap::COL_IMPORT_BATCH_ID, 'ConfirmImportBatch')
            ->find()));
        $payments = $find(self::paymentQuery($criteria, true));
        if ($criteria['byDepositDate'] && $criteria['depositId'] <= 0) {
            $byPaymentDate = $criteria;
            $byPaymentDate['byDepositDate'] = false;
            $payments = self::mergePayments($payments, $find(self::paymentQuery($byPaymentDate, true)->filterByPaymentFlagged()));
        }
        $flagged = array_filter($payments, static fn (Pledge $payment): bool => $payment->isPaymentFlagged());
        $statementOf += self::statementKeys($flagged, self::statementMode($criteria), (int) ($criteria['singleDonorId'] ?? 0));

        $depositIds = array_values(array_unique(array_filter(array_map(static fn (Pledge $payment): int => (int) $payment->getDepId(), $payments))));
        $closed = [];
        if ($depositIds !== []) {
            foreach (DepositQuery::create()->filterById($depositIds, Criteria::IN)->select(['Id', 'Closed'])->find() as $row) {
                $closed[(int) $row['Id']] = (bool) $row['Closed'];
            }
        }
        $imported = [];
        foreach ($payments as $payment) {
            if ($payment->getVirtualColumn('ConfirmImportBatch') !== null) {
                $imported[(int) $payment->getId()] = true;
            }
        }

        return self::confirmLists($payments, $statementOf, $closed, $imported);
    }

    /**
     * The payments of both lists, each payment once.
     *
     * @param Pledge[] $payments
     * @param Pledge[] $more
     *
     * @return Pledge[]
     */
    public static function mergePayments(array $payments, array $more): array
    {
        $byId = [];
        foreach ([...$payments, ...$more] as $payment) {
            $byId[(int) $payment->getId()] ??= $payment;
        }

        return array_values($byId);
    }

    /**
     * Sorts payments into the payments-to-confirm lists, an anonymous payment (no family, no
     * person) under "Anonymous". Any other payment with no statement key is not in the run and is
     * not listed.
     *
     * @param Pledge[] $payments
     * @param array<int, string> $statementOf statement key by payment id
     * @param array<int, bool> $depositClosed whether each deposit is closed, by deposit id
     * @param array<int, true> $imported ids of imported payments
     *
     * @return array<string, array{count: int, allocations: int, anonymous: int, total: string, text: string, statements: array<int, array{name: string, url: string, total: string, payments: array<int, array<string, string>>}>}>
     */
    public static function confirmLists(array $payments, array $statementOf, array $depositClosed, array $imported): array
    {
        $listed = array_fill_keys([self::CONFIRM_PROBLEM, self::CONFIRM_OPEN_DEPOSIT, self::CONFIRM_NO_DEPOSIT, self::CONFIRM_IMPORTED], []);
        foreach ($payments as $payment) {
            $id = (int) $payment->getId();
            $category = self::confirmCategory(
                $payment->isPaymentFlagged(),
                $payment->getMethod(),
                $depositClosed[(int) $payment->getDepId()] ?? null,
                isset($imported[$id])
            );
            $key = $statementOf[$id] ?? ((int) $payment->getFamId() <= 0 && (int) $payment->getPerId() <= 0 ? 'anonymous' : null);
            if ($category !== null && $key !== null) {
                $listed[$category][] = [$key, $payment];
            }
        }

        return array_combine(array_keys($listed), array_map(self::confirmList(...), array_keys($listed), $listed));
    }

    /**
     * One list: its gift and allocation counts (anonymous gifts counted apart too), its total and
     * sentence, and, except for imported payments, its payments by statement, each statement with
     * its total. Outside the problem list an anonymous gift is in the CSV and on no statement, so
     * it has a sentence of its own.
     *
     * @param array<int, array{0: string, 1: Pledge}> $entries statement key and payment
     *
     * @return array{count: int, allocations: int, anonymous: int, total: string, text: string, statements: array<int, array{name: string, url: string, total: string, payments: array<int, array<string, string>>}>}
     */
    private static function confirmList(string $category, array $entries): array
    {
        $payments = array_column($entries, 1);
        $counts = self::countGiftsAndAllocations($payments);
        $anonymous = array_column(array_filter($entries, static fn (array $entry): bool => $entry[0] === 'anonymous'), 1);
        $named = array_column(array_filter($entries, static fn (array $entry): bool => $entry[0] !== 'anonymous'), 1);
        $text = $category === self::CONFIRM_PROBLEM
            ? self::confirmText($category, $payments)
            : trim(self::confirmText($category, $named) . ' ' . self::confirmAnonymousText($category, $anonymous));

        $statements = [];
        $cents = [];
        foreach ($category === self::CONFIRM_IMPORTED ? [] : $entries as [$key, $payment]) {
            $statements[$key] ??= ['name' => self::statementName($key, $payment), 'url' => self::statementUrl($key, $payment), 'total' => '', 'payments' => []];
            $cents[$key] = ($cents[$key] ?? 0) + self::totals([$payment])['total'];
            $statements[$key]['payments'][] = [
                'url' => FinancialService::viewUrl((string) $payment->getGroupKey(), Pledge::TYPE_PAYMENT),
                'date' => DateTimeUtils::formatDate($payment->getDate('Y-m-d')),
                'method' => PortalGivingHistoryService::methodLabel($payment->getMethod()) . ($payment->getCheckNo() ? ' #' . $payment->getCheckNo() : ''),
                'fund' => $payment->getDonationFund()?->getName() ?? gettext('Undesignated'),
                'amount' => $payment->isGiftInKind()
                    ? sprintf(gettext("%s (giver's estimate)"), CurrencyFormatter::format((float) $payment->getAmount()))
                    : CurrencyFormatter::format((float) $payment->getAmount()),
            ];
        }
        foreach ($statements as $key => $statement) {
            $statements[$key]['total'] = CurrencyFormatter::format($cents[$key] / 100);
        }

        return [
            'count' => $counts['gifts'],
            'allocations' => $counts['allocations'],
            'anonymous' => self::countGiftsAndAllocations($anonymous)['gifts'],
            'total' => CurrencyFormatter::format(self::totals($payments)['total'] / 100),
            'text' => $text,
            'statements' => array_values($statements),
        ];
    }

    /**
     * A list's sentence for the given payments; empty when there are none.
     *
     * @param Pledge[] $payments
     */
    private static function confirmText(string $category, array $payments): string
    {
        $count = self::countGiftsAndAllocations($payments)['gifts'];
        $total = CurrencyFormatter::format(self::totals($payments)['total'] / 100);

        return $count === 0 ? '' : sprintf(match ($category) {
            self::CONFIRM_PROBLEM => ngettext(
                '%1$d payment (%2$s) is marked as a problem, so it is left off every statement and the CSV.',
                '%1$d payments (%2$s) are marked as a problem, so they are left off every statement and the CSV.',
                $count
            ),
            self::CONFIRM_OPEN_DEPOSIT => ngettext(
                '%1$d credit card or bank draft payment (%2$s) is in a deposit that is not closed yet. It is on the statements: confirm it cleared, then close the deposit.',
                '%1$d credit card or bank draft payments (%2$s) are in deposits that are not closed yet. They are on the statements: confirm they cleared, then close the deposits.',
                $count
            ),
            self::CONFIRM_NO_DEPOSIT => ngettext(
                '%1$d payment (%2$s) is not on any deposit. It is on the statements: confirm it, or put it on a deposit.',
                '%1$d payments (%2$s) are not on any deposit. They are on the statements: confirm them, or put them on a deposit.',
                $count
            ),
            default => ngettext(
                '%1$d imported payment (%2$s) is not on any deposit, as imported payments never are. It is on the statements.',
                '%1$d imported payments (%2$s) are not on any deposit, as imported payments never are. They are on the statements.',
                $count
            ),
        }, $count, $total);
    }

    /**
     * The sentence for a list's anonymous payments; empty when there are none.
     *
     * @param Pledge[] $payments
     */
    private static function confirmAnonymousText(string $category, array $payments): string
    {
        $count = self::countGiftsAndAllocations($payments)['gifts'];
        $total = CurrencyFormatter::format(self::totals($payments)['total'] / 100);

        return $count === 0 ? '' : sprintf(match ($category) {
            self::CONFIRM_OPEN_DEPOSIT => ngettext(
                '%1$d anonymous credit card or bank draft payment (%2$s) is in a deposit that is not closed yet. It is in the CSV and on no statement: confirm it cleared, then close the deposit.',
                '%1$d anonymous credit card or bank draft payments (%2$s) are in deposits that are not closed yet. They are in the CSV and on no statement: confirm they cleared, then close the deposits.',
                $count
            ),
            self::CONFIRM_NO_DEPOSIT => ngettext(
                '%1$d anonymous payment (%2$s) is not on any deposit. It is in the CSV and on no statement: confirm it, or put it on a deposit.',
                '%1$d anonymous payments (%2$s) are not on any deposit. They are in the CSV and on no statement: confirm them, or put them on a deposit.',
                $count
            ),
            default => ngettext(
                '%1$d anonymous imported payment (%2$s) is not on any deposit, as imported payments never are. It is in the CSV and on no statement.',
                '%1$d anonymous imported payments (%2$s) are not on any deposit, as imported payments never are. They are in the CSV and on no statement.',
                $count
            ),
        }, $count, $total);
    }

    /** The name a statement is addressed by in the payments-to-confirm lists. */
    private static function statementName(string $key, Pledge $payment): string
    {
        if (str_starts_with($key, 'person-')) {
            return PersonQuery::create()->findPk((int) substr($key, 7))?->getFullName() ?? '';
        }

        return $key === 'anonymous' ? gettext('Anonymous') : ($payment->getFamily()?->getName() ?? '');
    }

    /** The family or person page a payments-to-confirm statement links to; empty for anonymous gifts. */
    private static function statementUrl(string $key, Pledge $payment): string
    {
        if (str_starts_with($key, 'person-')) {
            return Person::getViewURIForId((int) substr($key, 7));
        }

        return $key === 'anonymous' || (int) $payment->getFamId() <= 0 ? '' : Family::getFamilyViewURIForId((int) $payment->getFamId());
    }

    /**
     * @param array{heads: array<int, int[]>, deceased: array<int, true>} $recipients
     */
    private static function statementKey(Pledge $pledge, string $mode, array $recipients, int $explicitPersonId = 0): ?string
    {
        return self::keyFor((int) $pledge->getFamId(), (int) $pledge->getPerId(), $mode, $recipients, $explicitPersonId);
    }

    /**
     * @param array{heads: array<int, int[]>, deceased: array<int, true>} $recipients
     */
    private static function keyFor(int $familyId, int $personId, string $mode, array $recipients, int $explicitPersonId = 0): ?string
    {
        if ($familyId <= 0) {
            return $personId > 0 ? 'person-' . $personId : null;
        }
        if ($mode === self::MODE_HOUSEHOLD) {
            return 'family-' . $familyId;
        }

        if ($explicitPersonId > 0 && $personId === $explicitPersonId) {
            return 'person-' . $personId;
        }
        $heads = $recipients['heads'][$familyId] ?? [];
        if (isset($recipients['deceased'][$personId]) && $personId !== $explicitPersonId) {
            $personId = 0;
        }
        if ($mode === self::MODE_INDIVIDUAL) {
            $recipient = $personId > 0 ? $personId : ($heads[0] ?? 0);

            return $recipient > 0 ? 'person-' . $recipient : 'family-' . $familyId;
        }

        return $personId > 0 && !in_array($personId, $heads, true) ? 'person-' . $personId : 'family-' . $familyId;
    }

    /**
     * Living heads of household (in id order) of every family in the run, and which credited
     * members are deceased, each read in one query.
     *
     * @param iterable<Pledge> $payments
     *
     * @return array{heads: array<int, int[]>, deceased: array<int, true>}
     */
    private static function recipients(iterable $payments): array
    {
        $pairs = [];
        foreach ($payments as $pledge) {
            $pairs[] = [(int) $pledge->getFamId(), (int) $pledge->getPerId()];
        }

        return self::recipientsOf($pairs);
    }

    /**
     * @param list<array{0: int, 1: int}> $pairs family and person ids
     *
     * @return array{heads: array<int, int[]>, deceased: array<int, true>}
     */
    private static function recipientsOf(array $pairs): array
    {
        $familyIds = [];
        $personIds = [];
        foreach ($pairs as [$familyId, $personId]) {
            if ($familyId > 0) {
                $familyIds[$familyId] = true;
                if ($personId > 0) {
                    $personIds[$personId] = true;
                }
            }
        }

        $heads = [];
        if ($familyIds !== []) {
            $headRoles = array_map(intval(...), explode(',', (string) SystemConfig::getValue('sDirRoleHead')));
            $rows = PersonQuery::create()
                ->filterByFamId(array_keys($familyIds), Criteria::IN)
                ->filterByFmrId($headRoles, Criteria::IN)
                ->filterByLiving()
                ->orderById()
                ->select(['Id', 'FamId'])
                ->find();
            foreach ($rows as $row) {
                $heads[(int) $row['FamId']][] = (int) $row['Id'];
            }
        }

        $deceased = $personIds === [] ? [] : PersonQuery::create()
            ->filterById(array_keys($personIds), Criteria::IN)
            ->filterByDateDeceased(null, Criteria::ISNOTNULL)
            ->select(['Id'])
            ->find()
            ->getData();

        return ['heads' => $heads, 'deceased' => array_fill_keys(array_map(intval(...), $deceased), true)];
    }

    /**
     * The dates a statement covers: the deposit's date when one deposit was chosen, else the chosen range.
     *
     * @param array<string, mixed> $criteria
     * @return array{0: string, 1: string}
     */
    public static function period(array $criteria): array
    {
        if ($criteria['depositId'] > 0) {
            $deposit = DepositQuery::create()->findPk($criteria['depositId']);
            if ($deposit !== null) {
                return [$deposit->getDate('Y-m-d'), $deposit->getDate('Y-m-d')];
            }
        }

        return [$criteria['dateStart'], $criteria['dateEnd']];
    }

    /**
     * One entry per family in the shape the giving-statement template takes.
     *
     * @param array<string, Pledge[]> $groups
     * @param array<string, Expense[]> $donated as returned by donatedByStatement(); a statement with only these is listed after the others
     */
    public static function families(array $groups, bool $withEnvelope = false, int $explicitPersonId = 0, array $donated = []): array
    {
        return Bootstrapper::inChurchLocale(static fn (): array => self::buildFamilies($groups, $withEnvelope, $explicitPersonId, $donated));
    }

    private static function buildFamilies(array $groups, bool $withEnvelope, int $explicitPersonId = 0, array $donated = []): array
    {
        $families = [];
        foreach ($groups + array_map(static fn (array $expenses): array => [], $donated) as $key => $payments) {
            $recipient = self::recipient((string) $key, $payments, $explicitPersonId);
            $totals = self::totals($payments);
            $showGivenBy = $recipient['person'] === null && array_filter($payments, static fn (Pledge $pledge): bool => $pledge->getPerId() !== null) !== [];

            // One payment split across funds shares a group key: print it once, with the funds as parts.
            $gifts = [];
            $giftCents = [];
            $giftByKey = [];
            $quidProQuo = [];
            $property = [];
            $household = gettext('Household');
            foreach ($payments as $pledge) {
                $date = DateTimeUtils::formatDate($pledge->getDate('Y-m-d'));
                $fund = $pledge->getDonationFund()?->getName() ?? gettext('Undesignated');
                if ($pledge->isGiftInKind()) {
                    $property[] = self::propertyGift($pledge, $date, $fund, $household);
                    continue;
                }
                $cents = (int) round((float) $pledge->getAmount() * 100);
                $part = ['fund' => $fund, 'amount' => CurrencyFormatter::format($cents / 100)];
                $groupKey = (string) $pledge->getGroupKey();
                if ($groupKey !== '' && isset($giftByKey[$groupKey])) {
                    $index = $giftByKey[$groupKey];
                    $giftCents[$index] += $cents;
                    $gifts[$index]['parts'][] = $part;
                } else {
                    $index = count($gifts);
                    if ($groupKey !== '') {
                        $giftByKey[$groupKey] = $index;
                    }
                    $giftCents[$index] = $cents;
                    $gifts[] = [
                        'date' => $date,
                        'fund' => $fund,
                        'method' => PortalGivingHistoryService::methodLabel($pledge->getMethod()) . ($pledge->getCheckNo() ? ' #' . $pledge->getCheckNo() : ''),
                        'given_by' => $showGivenBy ? ($pledge->getDonor()?->getFullName() ?? $household) : '',
                        'parts' => [$part],
                    ];
                }
                $quidProQuoGift = self::quidProQuoGift($pledge, $date, $fund);
                if ($quidProQuoGift !== null) {
                    $quidProQuo[] = $quidProQuoGift;
                }
            }
            foreach ($gifts as $index => &$gift) {
                $gift['amount'] = CurrencyFormatter::format($giftCents[$index] / 100);
                $gift['refund'] = PortalGivingHistoryService::isRefund($giftCents[$index] / 100);
                if (count($gift['parts']) > 1) {
                    $gift['fund'] = sprintf(gettext('Split across %d funds'), count($gift['parts']));
                } else {
                    $gift['parts'] = [];
                }
            }
            unset($gift);

            $termsSet = self::statementTermsSet();
            $usTerms = $termsSet === self::TERMS_US;
            $donatedRows = self::donatedRows($donated[(string) $key] ?? []);
            $disclosure = match (true) {
                $payments === [] => '',
                $usTerms => self::disclosure($totals['nonDeductible'] > 0, count($quidProQuo) < count($payments) - count($property)),
                default => self::plainTerms(),
            };

            $families[] = [
                'terms_set' => $termsSet,
                'salutation' => $recipient['salutation'],
                'address' => Family::formatAddressBlock($recipient['address']),
                'envelope' => $withEnvelope ? $recipient['envelope'] : '',
                'show_given_by' => $showGivenBy,
                'total' => CurrencyFormatter::format($totals['total'] / 100),
                'goods_services' => CurrencyFormatter::format($totals['nonDeductible'] / 100),
                'deductible' => CurrencyFormatter::format(($totals['total'] - $totals['nonDeductible']) / 100),
                'disclosure' => $disclosure,
                'gifts' => $gifts,
                'quid_pro_quo' => $usTerms ? $quidProQuo : [],
                'property_gifts' => $property,
                'donated_expenses' => $donatedRows,
                'donated_note' => $donatedRows === [] ? '' : self::donatedNote($usTerms),
                'property_note' => $property === [] ? '' : gettext('The church provided no goods or services in return.'),
                // The US affirmation covers a gift of property too, so the note prints only where it does not.
                'property_note_covered' => $usTerms && $disclosure !== '',
                'quid_pro_quo_note' => !$usTerms || $quidProQuo === [] ? '' : gettext('Goods or services were provided in exchange for the gifts listed below.') . ' ' . gettext('The amount of each of these gifts that is deductible for federal income tax purposes is limited to the excess of the amount contributed over the value of the goods or services provided.') . ' ' . gettext('The value shown is our good-faith estimate.'),
            ];
        }

        return $families;
    }

    /**
     * @param Expense[] $expenses
     *
     * @return list<array{date: string, description: string, amount: string}>
     */
    private static function donatedRows(array $expenses): array
    {
        return array_map(static fn (Expense $expense): array => [
            'date' => DateTimeUtils::formatDate($expense->getDate('Y-m-d')),
            'description' => $expense->getExpenseCategory()->getName() . ': ' . $expense->getDescription(),
            'amount' => CurrencyFormatter::format($expense->getAmount()),
        ], $expenses);
    }

    private static function donatedNote(bool $usTerms): string
    {
        $note = gettext('These were paid by you and not repaid. They are not included in the totals above.');

        return $usTerms ? $note . ' ' . gettext('The church provided no goods or services in return for these expenses.') : $note;
    }

    /**
     * The affirmation printed under a statement's totals. With no goods or services on the statement it
     * covers every gift; when some gifts had goods or services in return (IRS Publication 1771, IRC 6115),
     * it covers only the other gifts, and is left out when every gift had goods or services in return.
     */
    private static function disclosure(bool $hasQuidProQuo, bool $hasPureGifts): string
    {
        if (!$hasQuidProQuo) {
            return gettext('No goods or services were provided in exchange for these contributions, other than intangible religious benefits.');
        }

        return $hasPureGifts ? gettext('No goods or services were provided in exchange for your other contributions on this statement, other than intangible religious benefits.') : '';
    }

    /**
     * A gift of property as its acknowledgment lists it: the date and what was given, with no value.
     * The giver sets the value of property (IRS Publication 1771), so the gift is in no total.
     *
     * @return array{date: string, description: string, given_by: string}
     */
    private static function propertyGift(Pledge $pledge, string $date, string $fund, string $household): array
    {
        $description = trim((string) $pledge->getComment());

        return [
            'date' => $date,
            'description' => $description !== '' ? $description : $fund,
            'given_by' => $pledge->getDonor()?->getFullName() ?? $household,
        ];
    }

    /**
     * A gift's quid pro quo disclosure row when goods or services were given in return for it: the
     * description recorded on the gift (its fund when none was), the good-faith estimate of their value
     * (the gift's non-deductible amount) and the deductible portion. Null for a gift with none.
     *
     * @return array{date: string, description: string, amount: string, goods_services: string, deductible: string}|null
     */
    private static function quidProQuoGift(Pledge $pledge, string $date, string $fund): ?array
    {
        $goodsCents = (int) round((float) $pledge->getNondeductible() * 100);
        if ($goodsCents <= 0) {
            return null;
        }
        $amountCents = (int) round((float) $pledge->getAmount() * 100);
        $description = trim((string) $pledge->getComment());

        return [
            'date' => $date,
            'description' => $description !== '' ? $description : $fund,
            'amount' => CurrencyFormatter::format($amountCents / 100),
            'goods_services' => CurrencyFormatter::format($goodsCents / 100),
            'deductible' => CurrencyFormatter::format(max(0, $amountCents - $goodsCents) / 100),
        ];
    }

    /**
     * Who a statement is addressed to, as its letter and its CSV rows show it. A person's statement
     * goes to their own address, or their family's mailing address when they have none. A deceased
     * person with no family keeps their gifts on a statement, and is addressed to them by name, with no
     * mailing address.
     *
     * @param Pledge[] $payments
     *
     * @return array{person: ?Person, salutation: string, address: array<string, string>, envelope: string}
     */
    private static function recipient(string $key, array $payments, int $explicitPersonId = 0): array
    {
        $person = str_starts_with($key, 'person-') ? PersonQuery::create()->findPk((int) substr($key, 7)) : null;
        $deceasedName = $person !== null && $person->getDateDeceased() !== null ? $person->getFullName() : null;
        $family = match (true) {
            $person !== null => $person->getFamily(),
            $payments !== [] => $payments[0]->getFamily(),
            str_starts_with($key, 'family-') => FamilyQuery::create()->findPk((int) substr($key, 7)),
            default => null,
        };
        $isExplicitPerson = $explicitPersonId > 0 && $person !== null && (int) $person->getId() === $explicitPersonId;
        if ($deceasedName !== null && !($family instanceof Family) && !$isExplicitPerson) {
            $person = null;
        }

        if ($person !== null) {
            $address = (string) $person->getAddress1() === '' && $family instanceof Family ? $family->getMailingAddressParts() : [
                'Address1' => (string) $person->getAddress1(),
                'Address2' => (string) $person->getAddress2(),
                'City' => (string) $person->getCity(),
                'State' => (string) $person->getState(),
                'Zip' => (string) $person->getZip(),
                'Country' => (string) $person->getCountry(),
            ];

            return ['person' => $person, 'salutation' => $person->getFullName(), 'address' => $address, 'envelope' => (string) ($person->getEnvelope() ?? '')];
        }

        return $family instanceof Family
            ? ['person' => null, 'salutation' => $family->getName(), 'address' => $family->getMailingAddressParts(), 'envelope' => (string) $family->getEnvelope()]
            : ['person' => null, 'salutation' => $deceasedName ?? gettext('Dear Friend'), 'address' => [], 'envelope' => ''];
    }

    /**
     * A statement with no gifts, for a family whose year has none.
     */
    public static function emptyStatement(Family $family, string $salutation): array
    {
        return Bootstrapper::inChurchLocale(static fn (): array => self::buildEmptyStatement($family, $salutation));
    }

    private static function buildEmptyStatement(Family $family, string $salutation): array
    {
        return [
            'salutation' => $salutation,
            'address' => $family->getMailingAddressLines(),
            'envelope' => '',
            'total' => CurrencyFormatter::format(0),
            'goods_services' => CurrencyFormatter::format(0),
            'deductible' => CurrencyFormatter::format(0),
            'disclosure' => self::plainTerms(),
            'terms_set' => self::statementTermsSet(),
            'gifts' => [],
        ];
    }

    /**
     * The data the giving-statement template renders.
     *
     * @param array<int, array<string, mixed>> $families as returned by {@see self::families()}
     */
    public static function document(array $families, string $dateStart, string $dateEnd, bool $remittance = false, ?string $asOf = null): array
    {
        $graphic = MpdfRenderer::graphicLetterhead();
        $asOf ??= DateTimeUtils::getTodayDate();
        $yearToDate = self::isYearToDate($dateStart, $dateEnd, $asOf);
        if ($yearToDate) {
            $dateEnd = $asOf;
        }
        $start = DateTimeUtils::formatDate($dateStart);
        $end = DateTimeUtils::formatDate($dateEnd);
        $title = match (true) {
            $yearToDate && self::isCanadianChurch() => sprintf(gettext('Year-to-date giving statement as of %s — not an official donation receipt'), $end),
            $yearToDate => sprintf(gettext('Year-to-date giving statement as of %s'), $end),
            self::isCanadianChurch() => gettext('Giving statement — not an official donation receipt'),
            default => gettext('Giving Statement'),
        };

        return [
            'letterhead' => $graphic !== null ? 'graphic' : 'address',
            'letterhead_image' => $graphic,
            'title' => $title,
            'as_of' => $yearToDate ? $end : null,
            'date_range' => $dateStart === $dateEnd ? $start : sprintf(gettext('%s through %s'), $start, $end),
            'opening' => trim(SystemConfig::getStatementWording('sGivingStatementOpening') . ' ' . ($dateStart === $dateEnd ? $start : sprintf(gettext('%s through %s'), $start, $end)) . '.'),
            'closing' => SystemConfig::getStatementWording('sGivingStatementClosing'),
            'questions' => SystemConfig::getStatementWording('sGivingStatementQuestions'),
            'sincerely' => SystemConfig::getValue('sConfirmSincerely'),
            'signer' => SystemConfig::getValue('sTaxSigner'),
            'signature' => TaxSignatureService::hasUploaded() && ($image = TaxSignatureService::image()) !== null ? 'data:image/png;base64,' . base64_encode($image) : null,
            'empty_message' => gettext('No contributions were recorded for this period.'),
            'remittance' => $remittance,
            'families' => $families,
        ];
    }

    /**
     * Rows for the CSV export, one per gift. The name, address and envelope columns are those of
     * the gift's statement letter, so a mail merge matches the printed letters; fam_ID is the
     * gift's family. Anonymous gifts, on no statement, follow as Anonymous with no address.
     *
     * @param array<string, Pledge[]> $groups
     * @param Pledge[] $anonymous
     * @return array{0: string[], 1: array<int, array<int, string|int|float|null>>}
     */
    public static function csv(array $groups, array $anonymous = [], int $explicitPersonId = 0): array
    {
        return Bootstrapper::inChurchLocale(static fn (): array => self::buildCsv($groups, $anonymous, $explicitPersonId));
    }

    /**
     * @param array<string, Pledge[]> $groups
     * @param Pledge[] $anonymous
     * @return array{0: string[], 1: array<int, array<int, string|int|float|null>>}
     */
    private static function buildCsv(array $groups, array $anonymous, int $explicitPersonId = 0): array
    {
        $headers = [
            'fam_ID', 'fam_Name', 'fam_Address1', 'fam_Address2', 'fam_City', 'fam_State', 'fam_Zip', 'fam_Country', 'fam_envelope',
            'plg_date', 'plg_amount', 'plg_method', 'plg_comment', 'plg_CheckNo', 'fun_Name', 'plg_PledgeOrPayment', 'plg_NonDeductible',
            'plg_PerID', 'given_by', 'statement',
        ];

        $sets = [];
        foreach ($groups as $key => $payments) {
            $statement = str_starts_with((string) $key, 'person-')
                ? PersonQuery::create()->findPk((int) substr((string) $key, 7))?->getFullName()
                : $payments[0]->getFamily()?->getName();
            $sets[] = [$payments, self::recipient((string) $key, $payments, $explicitPersonId), $statement];
        }
        if ($anonymous !== []) {
            $sets[] = [$anonymous, ['salutation' => gettext('Anonymous'), 'address' => [], 'envelope' => ''], ''];
        }

        $rows = [];
        foreach ($sets as [$payments, $recipient, $statement]) {
            $mailing = $recipient['address'];
            foreach ($payments as $pledge) {
                $rows[] = [
                    $pledge->getFamId(),
                    $recipient['salutation'],
                    $mailing['Address1'] ?? '',
                    $mailing['Address2'] ?? '',
                    $mailing['City'] ?? '',
                    $mailing['State'] ?? '',
                    $mailing['Zip'] ?? '',
                    $mailing['Country'] ?? '',
                    $recipient['envelope'],
                    $pledge->getDate('Y-m-d'),
                    $pledge->getAmount(),
                    $pledge->getMethod(),
                    $pledge->getComment(),
                    $pledge->getCheckNo() ?? '',
                    $pledge->getDonationFund()?->getName() ?? gettext('Undesignated'),
                    $pledge->getPledgeOrPayment(),
                    $pledge->getNondeductible() ?? 0,
                    $pledge->getPerId(),
                    $pledge->getDonor()?->getFullName() ?? '',
                    $statement ?? '',
                ];
            }
        }

        return [$headers, $rows];
    }

    /**
     * Summary the preview page shows before anything is downloaded: how many statements the run
     * makes (one per family or person, by the statement mode), how many go to inactive families,
     * its gifts and their total.
     *
     * @param array<string, Pledge[]> $groups
     * @param Pledge[] $anonymous
     * @return array{statements: int, inactive: int, gifts: int, allocations: int, total: string, anonymous: array{gifts: int, allocations: int, total: string}, csvGifts: int, csvAllocations: int, csvTotal: string, giftsInKind: array{gifts: int, estimate: string}, recipients: array<int, array{key: string, name: string, inactive: bool, deceased: bool, gifts: int, allocations: int, total: string}>}
     */
    public static function summary(array $groups, array $anonymous = []): array
    {
        $personIds = [];
        foreach (array_keys($groups) as $key) {
            if (str_starts_with((string) $key, 'person-')) {
                $personIds[] = (int) substr((string) $key, 7);
            }
        }
        $personNames = [];
        $personDeceased = [];
        if ($personIds !== []) {
            foreach (PersonQuery::create()->filterById($personIds)->find() as $person) {
                $pid = (int) $person->getId();
                $personNames[$pid] = $person->getFullName();
                $personDeceased[$pid] = $person->isDeceased();
            }
        }

        $gifts = 0;
        $allocations = 0;
        $cents = 0;
        $inactive = 0;
        $recipients = [];
        foreach ($groups as $key => $payments) {
            $counts = self::countGiftsAndAllocations($payments);
            $rowCents = self::totals($payments)['total'];
            $isInactive = $payments[0]->getFamily()?->isActive() === false;
            $keyStr = (string) $key;
            $isPerson = str_starts_with($keyStr, 'person-');
            $personId = $isPerson ? (int) substr($keyStr, 7) : 0;
            $name = $isPerson
                ? ($personNames[$personId] ?? $keyStr)
                : ($payments[0]->getFamily()?->getName() ?? $keyStr);
            $isDeceased = $isPerson && ($personDeceased[$personId] ?? false);

            $gifts += $counts['gifts'];
            $allocations += $counts['allocations'];
            $cents += $rowCents;
            if ($isInactive) {
                $inactive++;
            }
            $recipients[] = [
                'key' => $keyStr,
                'name' => $name,
                'inactive' => $isInactive,
                'deceased' => $isDeceased,
                'gifts' => $counts['gifts'],
                'allocations' => $counts['allocations'],
                'total' => CurrencyFormatter::format($rowCents / 100),
            ];
        }
        usort($recipients, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $anonCounts = self::countGiftsAndAllocations($anonymous);
        $anonCents = $anonymous !== [] ? self::totals($anonymous)['total'] : 0;
        $inKind = array_values(array_filter(array_merge(...array_values($groups)), static fn (Pledge $pledge): bool => $pledge->isGiftInKind()));
        $inKindCents = array_sum(array_map(static fn (Pledge $pledge): int => (int) round((float) $pledge->getAmount() * 100), $inKind));
        $anonInKindCents = array_sum(array_map(static fn (Pledge $pledge): int => $pledge->isGiftInKind() ? (int) round((float) $pledge->getAmount() * 100) : 0, $anonymous));

        return [
            'statements' => count($groups),
            'inactive' => $inactive,
            'gifts' => $gifts,
            'allocations' => $allocations,
            'total' => CurrencyFormatter::format($cents / 100),
            'anonymous' => [
                'gifts' => $anonCounts['gifts'],
                'allocations' => $anonCounts['allocations'],
                'total' => CurrencyFormatter::format($anonCents / 100),
            ],
            'csvGifts' => $gifts + $anonCounts['gifts'],
            'csvAllocations' => $allocations + $anonCounts['allocations'],
            'csvTotal' => CurrencyFormatter::format(($cents + $anonCents + $inKindCents + $anonInKindCents) / 100),
            'giftsInKind' => ['gifts' => self::countGiftsAndAllocations($inKind)['gifts'], 'estimate' => CurrencyFormatter::format($inKindCents / 100)],
            'recipients' => $recipients,
        ];
    }

    /**
     * Count distinct gifts (grouped by group key, falling back to row id) and total fund-split allocations.
     *
     * @param Pledge[] $payments
     * @return array{gifts: int, allocations: int}
     */
    private static function countGiftsAndAllocations(array $payments): array
    {
        $giftKeys = [];
        foreach ($payments as $payment) {
            $groupKey = (string) $payment->getGroupKey();
            $giftKeys[$groupKey !== '' ? $groupKey : 'id:' . $payment->getId()] = true;
        }

        return ['gifts' => count($giftKeys), 'allocations' => count($payments)];
    }

    public static function canadianSampleDocument(): array
    {
        $document = self::sampleDocument();
        $family = $document['families'][0];
        $family['salutation'] = 'Élodie Marie Tremblay (fictional)';
        $family['address'] = "123 rue Exemple\nMontréal, QC H2X 1Y4\nCanada";
        $family['serial'] = '2025-459';
        $family['total'] = CurrencyFormatter::format(150);
        foreach ($family['gifts'] as $index => &$gift) {
            $gift['memo'] = '';
            $gift['amount'] = CurrencyFormatter::format($index === 0 ? 100 : 50);
        }
        unset($gift);
        return array_merge($document, [
            'canadian' => true, 'sample' => true, 'families' => [$family],
            'title' => CanadianDonationReceipt::LABEL_TITLE,
            'labels' => ['tax_purposes' => CanadianDonationReceipt::LABEL_TAX_PURPOSES],
            'legal_name' => 'Sample Canadian Charity (fictional)',
            'registered_address' => "456 Sample Street\nOttawa, ON K1A 0A1\nCanada",
            'registration' => '123456789RR0001', 'locality' => 'Ottawa',
            'gift_year' => 2025, 'issue_date' => DateTimeUtils::formatDate('2026-01-15'),
            'advantage' => CurrencyFormatter::format(0),
            'signature' => null, 'sincerely' => gettext('Sincerely'),
            'signer' => 'Sample Authorized Signer (fictional)',
            'setup_problems' => self::canadianSetupProblems(),
        ]);
    }

    /**
     * Church Info a giving statement's letterhead still lacks. The church name names
     * the organization acknowledging the gift, so statements are refused without it
     * (statementsBlocked); a missing address is reported but does not block.
     *
     * @return string[]
     */
    public static function statementSetupProblems(): array
    {
        $problems = [];
        if (self::statementsBlocked()) {
            $problems[] = gettext('Church Name');
        }
        if (trim(ChurchMetaData::getChurchAddress()) === '' || trim(ChurchMetaData::getChurchCity()) === '') {
            $problems[] = gettext('Church Address');
        }

        return $problems;
    }

    public static function statementsBlocked(): bool
    {
        return trim(ChurchMetaData::getChurchName()) === '';
    }

    /** What a Canadian church still has to fill in before official receipts can be generated. */
    public static function canadianSetupProblems(): array
    {
        $details = self::charityDetails();
        $problems = [];
        foreach (['legal_name' => gettext('Charity Legal Name'), 'registered_address' => gettext('Charity Registered Address'), 'locality' => gettext('Receipt Issue Locality')] as $key => $label) {
            if ($details[$key] === '') {
                $problems[] = $label;
            }
        }
        $registration = strtoupper(preg_replace('/\s+/u', '', $details['registration']));
        if ($registration === '') {
            $problems[] = gettext('Charity Registration Number');
        } elseif (!preg_match('/^[0-9]{9}RR[0-9]{4}$/D', $registration)) {
            $problems[] = gettext('Registration number in the form 123456789RR0001');
        }
        if (trim(SystemConfig::getValue('sTaxSigner')) === '') {
            $problems[] = gettext('Signer');
        }
        if (!TaxSignatureService::hasUploaded()) {
            $problems[] = gettext('Signature image (Admin, Report Settings)');
        }
        if (!in_array(strtoupper(trim(SystemConfig::getValue('sCurrencySymbol'))), self::CAD_SYMBOLS, true)) {
            $problems[] = gettext('Currency symbol $ or CAD');
        }

        return $problems;
    }

    public const TERMS_US = 'US';
    public const TERMS_CANADA = 'CA';
    public const TERMS_OTHER = 'other';

    /**
     * Which statement terms the church's country selects (#13312): the fixed IRS wording for the
     * US, the fixed CRA wording for Canada, and a customizable default for every other country.
     * Keyed off the church country on Church Info, never the UI language. A church with no
     * country set keeps the US wording it prints today.
     */
    public static function statementTermsSet(): string
    {
        $country = trim(ChurchMetaData::getChurchCountry());
        $iso = Countries::toISO($country);
        if ($iso === 'CA') {
            return self::TERMS_CANADA;
        }
        if ($country === '' || $iso === 'US' || !array_key_exists($iso, Countries::getAll())) {
            return self::TERMS_US;
        }

        return self::TERMS_OTHER;
    }

    /** The statement terms of a church outside the US and Canada: its own text, or the built-in default. */
    public static function otherCountryTerms(): string
    {
        $custom = trim(SystemConfig::getValue('sGivingStatementTerms'));

        return $custom !== '' ? $custom : gettext('Thank you for your generous gifts. This statement lists the gifts recorded for the period shown.');
    }

    public static function canadaStatementTerms(): string
    {
        return gettext('This is not an official receipt for income tax purposes. Official donation receipts are issued separately.');
    }

    /** The terms printed on a statement that has no goods or services in return, for the church's country. */
    private static function plainTerms(): string
    {
        return match (self::statementTermsSet()) {
            self::TERMS_CANADA => self::canadaStatementTerms(),
            self::TERMS_OTHER => self::otherCountryTerms(),
            default => gettext('No goods or services were provided in exchange for these contributions, other than intangible religious benefits.'),
        };
    }

    /** Canadian receipts apply when Church Info names Canada as the church country. */
    public static function isCanadianChurch(): bool
    {
        return Countries::toISO(ChurchMetaData::getChurchCountry()) === 'CA';
    }

    /** Charity fields on Statement Settings. The legal name is its own fact (not the church's display name); the rest fall back to Church Info. */
    public static function charityDetails(): array
    {
        $pick = static fn (string $key, string $fallback): string => trim(SystemConfig::getValue($key)) ?: trim($fallback);

        return [
            'legal_name' => trim(SystemConfig::getValue('sCharityLegalName')),
            'registered_address' => $pick('sCharityRegisteredAddress', ChurchMetaData::getChurchFullAddress()),
            'registration' => $pick('sCharityRegistrationNumber', ChurchMetaData::getChurchTaxId()),
            'locality' => $pick('sReceiptIssueLocality', ChurchMetaData::getChurchCity()),
        ];
    }

    public static function canadianOptions(array $input): array
    {
        if (!self::isCanadianChurch()) {
            throw new InvalidArgumentException(gettext('Canadian official receipts require Canada as the church country on Church Info.'));
        }
        foreach (['funds', 'classList', 'DateStart', 'DateEnd', 'deposit'] as $key) {
            if (!empty($input[$key])) {
                throw new InvalidArgumentException(gettext('Canadian receipts require the entire calendar year and all funds, without other filters.'));
            }
        }
        if (self::exactCents(self::scalar($input['minimum'] ?? '0')) !== 0 || self::scalar($input['datetype'] ?? 'Payment') !== 'Payment'
            || self::scalar($input['remittance'] ?? 'no') !== 'no' || self::scalar($input['output'] ?? 'pdf') !== 'pdf') {
            throw new InvalidArgumentException(gettext('Canadian receipts require the entire calendar year and all funds, without other filters.'));
        }
        $year = filter_var($input['calendarYear'] ?? null, FILTER_VALIDATE_INT);
        if ($year === false || $year < 1991 || $year > (int) DateTimeUtils::getToday()->format('Y')) {
            throw new InvalidArgumentException(gettext('Choose a valid donation calendar year.'));
        }
        $ids = self::intList($input['family'] ?? []);
        if ($ids === []) {
            throw new InvalidArgumentException(gettext('Select the families to review.'));
        }
        return ['year' => $year, 'familyIds' => $ids];
    }

    /**
     * One page of the families chosen for Canadian receipts. The whole selection
     * travels as one comma-separated value and keeps its order, and the page size
     * travels with it, so each page of a run holds the same families even after
     * the setting changes.
     *
     * @param array<string, mixed> $input
     * @return array{selection: int[], page: int, pages: int, size: int, familyIds: int[]}
     */
    public static function canadianPage(array $input): array
    {
        $selection = self::intList($input['selection'] ?? []) ?: self::intList($input['family'] ?? []);
        $carried = InputUtils::filterInt(self::scalar($input['pageSize'] ?? '0'));
        $configured = InputUtils::filterInt(SystemConfig::getValue('iCanadianReceiptPageSize'));
        $size = min($carried > 0 ? $carried : ($configured > 0 ? $configured : self::CANADIAN_PAGE_SIZE), self::CANADIAN_PAGE_MAX);
        $pages = max(1, (int) ceil(count($selection) / $size));
        $page = min($pages, max(1, InputUtils::filterInt(self::scalar($input['page'] ?? '1'))));

        return [
            'selection' => $selection,
            'page' => $page,
            'pages' => $pages,
            'size' => $size,
            'familyIds' => array_slice($selection, ($page - 1) * $size, $size),
        ];
    }

    /**
     * The selected families with everything the review step shows: the address,
     * a suggested donor name, the money gift count and total (gifts in kind counted apart), and any problem that
     * would stop that family's receipt, receipts already in the register included,
     * and the family's issued annual receipt for the year, if it has one.
     * The date check waits for issuance.
     *
     * @param array<string, mixed> $options
     */
    public static function canadianReview(array $options, ?int $ignoreReceiptId = null): array
    {
        $groups = self::canadianPayments($options['year'], $options['familyIds']);
        $found = self::canadianFamilies($options['familyIds']);
        $holders = self::envelopeHolders($found);
        $issued = CanadianDonationReceiptService::issuedAnnualReceipts($options['familyIds'], $options['year'], $ignoreReceiptId);
        $families = [];
        foreach ($options['familyIds'] as $id) {
            $family = $found[$id] ?? null;
            if (!$family instanceof Family) {
                throw new InvalidArgumentException(gettext('A selected family no longer exists.'));
            }
            $payments = $groups[$id] ?? [];
            $cents = 0;
            $inKindCents = 0;
            $inKindGifts = 0;
            foreach ($payments as $payment) {
                try {
                    if ($payment->isGiftInKind()) {
                        $inKindCents += self::exactCents($payment->getAmount());
                        ++$inKindGifts;
                        continue;
                    }
                    $cents += self::exactCents($payment->getAmount());
                } catch (InvalidArgumentException) {
                    // canadianFamilyProblems() reports the invalid amount.
                }
            }
            $register = CanadianDonationReceiptService::conflicts($id, $options['year'], $payments, $ignoreReceiptId);
            $families[] = [
                'id' => $id,
                'name' => $family->getName(),
                'inactive' => !$family->isActive(),
                'snapshot' => self::canadianSnapshot($family, $payments),
                'address' => $family->getMailingAddressLines(),
                'suggestedName' => self::canadianSuggestedName($family),
                'gifts' => count($payments) - $inKindGifts,
                'giftRows' => self::canadianGiftRows($payments),
                'cents' => $cents,
                'total' => CurrencyFormatter::format($cents / 100),
                'giftsInKind' => ['gifts' => $inKindGifts, 'estimate' => CurrencyFormatter::format($inKindCents / 100)],
                'problems' => array_values(array_unique(array_merge(self::canadianFamilyProblems($family, $payments, null, $holders), $register))),
                'registerProblems' => $register,
                'issued' => $issued[$id] ?? null,
            ];
        }
        return $families;
    }

    /**
     * Each payment row the receipt would cover, as the review step lists it.
     *
     * @param Pledge[] $payments
     *
     * @return list<array{url: string, date: string, method: string, fund: string, memo: string, amount: string}>
     */
    private static function canadianGiftRows(array $payments): array
    {
        return array_map(static fn (Pledge $payment): array => [
            'url' => FinancialService::viewUrl((string) $payment->getGroupKey(), Pledge::TYPE_PAYMENT),
            'date' => DateTimeUtils::formatDate($payment->getDate('Y-m-d')),
            'method' => PortalGivingHistoryService::methodLabel($payment->getMethod()) . ($payment->getCheckNo() ? ' #' . $payment->getCheckNo() : ''),
            'fund' => $payment->getDonationFund()?->getName() ?? gettext('Undesignated'),
            'memo' => trim((string) $payment->getComment()),
            'amount' => $payment->isGiftInKind()
                ? sprintf(gettext("%s (giver's estimate)"), CurrencyFormatter::format($payment->getAmount()))
                : CurrencyFormatter::format($payment->getAmount()),
        ], $payments);
    }

    /** @return array<int, Family> the selected families by ID, in one query */
    private static function canadianFamilies(array $ids): array
    {
        $families = [];
        foreach (FamilyQuery::create()->filterById($ids)->find() as $family) {
            $families[(int) $family->getId()] = $family;
        }

        return $families;
    }

    /**
     * How many families hold each selected envelope number, across all families,
     * in one grouped query.
     *
     * @param array<int, Family> $families
     *
     * @return array<int, int>
     */
    private static function envelopeHolders(array $families): array
    {
        $envelopes = array_values(array_filter(array_map(static fn (Family $family): int => (int) $family->getEnvelope(), $families), static fn (int $envelope): bool => $envelope > 0));
        $counts = [];
        if ($envelopes === []) {
            return $counts;
        }
        foreach (FamilyQuery::create()->filterByEnvelope($envelopes)->select(['Envelope'])->withColumn('COUNT(*)', 'Holders')->groupByEnvelope()->find() as $row) {
            $counts[(int) $row['Envelope']] = (int) $row['Holders'];
        }

        return $counts;
    }

    /**
     * Fingerprint of what the treasurer reviewed, every listed gift field included, so a download can tell the gifts or address changed since.
     *
     * @param Pledge[] $payments
     */
    private static function canadianSnapshot(Family $family, array $payments): string
    {
        return hash('sha256', json_encode([
            $family->getMailingAddressLines(),
            array_map(static fn (Pledge $payment): array => [$payment->getId(), $payment->getAmount(), $payment->getNondeductible(), $payment->getDate('Y-m-d'), $payment->getComment(), $payment->getMethod(), $payment->getCheckNo(), $payment->getFundId()], $payments),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Living heads of household and spouses, as the treasurer's starting point
     * for the verified donor name. The treasurer can edit it.
     */
    public static function canadianSuggestedName(Family $family): string
    {
        $names = [];
        foreach (array_merge($family->getHeadPeople(), $family->getSpousePeople()) as $person) {
            $name = trim($person->getFullName());
            if (!$person->isDeceased() && $name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        return implode(' & ', $names);
    }

    /**
     * Why this family cannot get a receipt, as readable sentences. Empty when it can.
     *
     * @param Pledge[] $payments the family's payments in the receipt year
     */
    public static function canadianFamilyProblems(Family $family, array $payments, ?string $issueDate = null, ?array $envelopeHolders = null): array
    {
        $problems = [];
        if ($payments === []) {
            $problems[] = gettext('There are no payments in the selected calendar year.');
        }
        $parts = $family->getMailingAddressParts();
        if (trim((string) ($parts['Country'] ?? '')) === '') {
            $parts['Country'] = trim(SystemConfig::getValue('sDefaultCountry'));
        }
        foreach (['Address1', 'City', 'State', 'Zip', 'Country'] as $part) {
            if (trim((string) ($parts[$part] ?? '')) === '') {
                $problems[] = gettext('The mailing address is incomplete. A street, city, province, and postal code are required.');
                break;
            }
        }
        $envelope = (int) $family->getEnvelope();
        $holders = $envelopeHolders[$envelope] ?? ($envelopeHolders === null && $envelope > 0 ? FamilyQuery::create()->filterByEnvelope($envelope)->count() : 0);
        if ($envelope > 0 && $holders > 1) {
            $problems[] = gettext('Shared-envelope conflict: another family currently has this envelope number.');
        }
        foreach ($payments as $payment) {
            try {
                $cents = self::exactCents($payment->getAmount());
                $advantage = self::exactCents($payment->getNondeductible());
            } catch (InvalidArgumentException $error) {
                $problems[] = $error->getMessage();
                continue;
            }
            if ($cents <= 0) {
                $problems[] = gettext('A payment is zero or negative.');
            }
            if ($advantage !== 0) {
                $problems[] = gettext('A payment has a non-deductible amount. Canadian receipts here support gifts with no advantage only.');
            }
            if ($payment->isGiftInKind()) {
                $problems[] = gettext('Gift of property: official receipts for gifts in kind are not supported yet.');
            }
            if ($payment->getProblem()) {
                $problems[] = gettext('A payment is marked as a problem.');
            }
            if (in_array($payment->getMethod(), ['CREDITCARD', 'BANKDRAFT'], true) && !self::depositClosed($payment)) {
                $problems[] = gettext('A credit card or bank draft payment is in a deposit that is not closed yet. Close the deposit once the payment has cleared.');
            }
            if ($payment->getMethod() === 'TRANSFER' && !self::depositClosed($payment)) {
                $problems[] = gettext('A bank transfer payment is in a deposit that is not closed yet. Close the deposit once the payment has cleared.');
            }
            $paidOn = $payment->getDate('Y-m-d');
            if (!is_string($paidOn)) {
                $problems[] = gettext('A payment has no date.');
            } elseif ($issueDate !== null && $paidOn > $issueDate) {
                $problems[] = gettext('A payment is dated after the issue date.');
            }
        }
        return array_values(array_unique($problems));
    }

    /**
     * Electronic gifts count as cleared once their deposit is closed.
     */
    private static function depositClosed(Pledge $payment): bool
    {
        $deposit = $payment->getDepId() ? DepositQuery::create()->findPk($payment->getDepId()) : null;

        return $deposit !== null && (bool) $deposit->getClosed();
    }

    /**
     * @return array<int, Pledge[]> the year's payments for the families, by family ID
     */
    private static function canadianPayments(int $year, array $familyIds): array
    {
        $groups = [];
        foreach (PledgeQuery::create()->filterForTaxReport("$year-01-01", "$year-12-31", [], $familyIds)->find() as $payment) {
            $groups[(int) $payment->getFamId()][] = $payment;
        }
        return $groups;
    }

    /**
     * Everything an official receipt run needs, checked: the charity details and
     * signature, and for each selected family the verified donor name, mailing
     * address, envelope and the year's payments. Any problem with any family
     * stops the whole run, so nothing is issued from a partly valid selection.
     *
     * @return array{year: int, issueDate: string, legal: array<string, string>, closing: string, questions: string, sincerely: string, signature: string, includeMemo: bool, families: array<int, array{family: Family, name: string, address: string, envelope: int, payments: Pledge[]}>}
     */
    public static function canadianBatch(array $input, ?int $ignoreReceiptId = null): array
    {
        $options = self::canadianOptions($input);
        foreach (['donorNames', 'donorVerified', 'mixedDonors'] as $key) {
            if (!is_array($input[$key] ?? null)) {
                throw new InvalidArgumentException(gettext('Verify the full donor name and address for every family. Mixed-donor payment sets must be handled outside this feature.'));
            }
        }
        foreach (['signerAuthorized', 'monetaryOnly', 'receivedDatesVerified'] as $key) {
            if (($input[$key] ?? '') !== '1') {
                throw new InvalidArgumentException(gettext('Complete every receipt acknowledgment before downloading.'));
            }
        }
        $currency = strtoupper(trim(SystemConfig::getValue('sCurrencySymbol')));
        // canadianOptions() already requires a Canadian church, so a plain $ means CAD here.
        if (!in_array($currency, self::CAD_SYMBOLS, true)) {
            throw new InvalidArgumentException(gettext('The system currency symbol must be $ or identify CAD for Canadian receipts.'));
        }
        $legal = self::charityDetails();
        $legal['signer'] = trim(SystemConfig::getValue('sTaxSigner'));
        if (in_array('', $legal, true)) {
            throw new InvalidArgumentException(gettext('Complete the charity legal name, registered address, registration number, issue locality, and printed signer.'));
        }
        $legal['registration'] = strtoupper(preg_replace('/\s+/u', '', $legal['registration']));
        if (!preg_match('/^[0-9]{9}RR[0-9]{4}$/D', $legal['registration'])) {
            throw new InvalidArgumentException(gettext('The Canadian registration number must have the format 123456789RR0001. This does not verify registration status.'));
        }
        if (!TaxSignatureService::hasUploaded() || ($image = TaxSignatureService::image()) === null) {
            throw new InvalidArgumentException(gettext('Upload the authorized tax signature in Report Settings.'));
        }
        $year = $options['year'];
        $issueDate = DateTimeUtils::getTodayDate();
        $groups = self::canadianPayments($year, $options['familyIds']);
        $found = self::canadianFamilies($options['familyIds']);
        $holders = self::envelopeHolders($found);
        $families = [];
        foreach (self::canadianReview($options, $ignoreReceiptId) as $review) {
            $id = $review['id'];
            $name = trim(self::scalar($input['donorNames'][$id] ?? ''));
            if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name) < 1 || mb_strlen($name) > 300
                || ($input['donorVerified'][$id] ?? '') !== '1' || ($input['mixedDonors'][$id] ?? '') !== 'no') {
                throw new InvalidArgumentException(sprintf(gettext('%s: enter the verified full donor name(s), confirm the donors, and confirm one donor set. Mixed-donor payment sets must be handled outside this feature.'), $review['name']));
            }
            $payments = $groups[$id] ?? [];
            $family = $found[$id];
            if (!is_array($input['snapshot'] ?? null) || ($input['snapshot'][$id] ?? null) !== $review['snapshot']) {
                throw new InvalidArgumentException(sprintf(gettext('%s: the gifts or mailing address changed since the review. Choose Check Again and confirm the donor again.'), $review['name']));
            }
            $problems = array_merge(self::canadianFamilyProblems($family, $payments, $issueDate, $holders), $review['registerProblems']);
            if ($problems !== []) {
                throw new InvalidArgumentException(sprintf(gettext('%s: %s No receipt was generated.'), $review['name'], implode(' ', array_unique($problems))));
            }
            $families[$id] = ['family' => $family, 'name' => $name, 'address' => $review['address'], 'envelope' => (int) $family->getEnvelope(), 'payments' => $payments];
        }

        [$closing, $questions, $sincerely] = Bootstrapper::inChurchLocale(static fn (): array => [
            SystemConfig::getStatementWording('sGivingStatementClosing'),
            SystemConfig::getStatementWording('sGivingStatementQuestions'),
            SystemConfig::getStatementWording('sReceiptClosing'),
        ]);

        return [
            'year' => $year,
            'issueDate' => $issueDate,
            'legal' => $legal,
            'closing' => $closing,
            'questions' => $questions,
            'sincerely' => $sincerely,
            'signature' => $image,
            'includeMemo' => ($input['includeMemo'] ?? '') === '1',
            'families' => $families,
        ];
    }

    /** Payment amounts as exact cents; an amount with more than two decimals is refused. */
    public static function cents(mixed $value): int
    {
        return self::exactCents($value);
    }

    private static function exactCents(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^(-?)([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', $value, $match)) {
            throw new InvalidArgumentException(gettext('A payment has an invalid monetary amount.'));
        }
        $cents = (int) $match[2] * 100 + (int) str_pad($match[3] ?? '', 2, '0');
        return ($match[1] === '-' ? -1 : 1) * $cents;
    }

    public static function fileLabel(int $year, string $familyName = ''): string
    {
        return $familyName === '' ? 'GivingStatements-' . $year : 'GivingStatement-' . $year . '-' . $familyName;
    }

    /**
     * Amounts are summed in cents so a long list of gifts never drifts by a fraction of a cent. A gift
     * in kind adds nothing: a statement describes it and gives it no value.
     *
     * @param Pledge[] $payments
     * @return array{total: int, nonDeductible: int}
     */
    private static function totals(array $payments): array
    {
        $total = 0;
        $nonDeductible = 0;
        foreach ($payments as $pledge) {
            if ($pledge->isGiftInKind()) {
                continue;
            }
            $total += (int) round((float) $pledge->getAmount() * 100);
            $nonDeductible += (int) round((float) $pledge->getNondeductible() * 100);
        }

        return ['total' => $total, 'nonDeductible' => $nonDeductible];
    }

    /** Query values arrive as strings or arrays; anything that is not a scalar reads as empty. */
    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }


    /**
     * @return int[]
     */
    private static function intList(mixed $values): array
    {
        $ids = [];
        foreach ((array) $values as $value) {
            foreach (explode(',', self::scalar($value)) as $part) {
                $id = InputUtils::filterInt($part);
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }
}
