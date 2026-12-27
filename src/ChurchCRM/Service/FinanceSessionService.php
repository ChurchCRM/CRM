<?php

namespace ChurchCRM\Service;

use ChurchCRM\Utils\FiscalYearUtils;

/**
 * Per-user finance working state: the picked fiscal year and the deposit in hand.
 */
class FinanceSessionService
{
    private const string END_YEAR_KEY = 'iFinanceEndYear';
    private const string REPORT_FISCAL_YEAR_KEY = 'idefaultFY';
    private const string DEPOSIT_KEY = 'iCurrentDeposit';

    /** Fiscal year, named by the calendar year it ends in, picked on the dashboard or reports index. */
    public static function rememberedEndYear(): ?int
    {
        $year = (int) ($_SESSION[self::END_YEAR_KEY] ?? 0);

        return $year > 0 && $year <= FiscalYearUtils::endYearForId(FiscalYearUtils::getCurrentFiscalYearId()) ? $year : null;
    }

    public static function rememberEndYear(int $year): void
    {
        $_SESSION[self::END_YEAR_KEY] = $year;
    }

    /** Fiscal year ID of the last pledge report download. */
    public static function reportFiscalYearId(): ?int
    {
        return isset($_SESSION[self::REPORT_FISCAL_YEAR_KEY]) ? (int) $_SESSION[self::REPORT_FISCAL_YEAR_KEY] : null;
    }

    public static function rememberReportFiscalYearId(int $fiscalYearId): void
    {
        $_SESSION[self::REPORT_FISCAL_YEAR_KEY] = $fiscalYearId;
    }

    /** The deposit the user last opened or saved; it may since have been closed or deleted. */
    public static function selectedDepositId(): ?int
    {
        return isset($_SESSION[self::DEPOSIT_KEY]) ? (int) $_SESSION[self::DEPOSIT_KEY] : null;
    }

    public static function selectDeposit(?int $depositId): void
    {
        $_SESSION[self::DEPOSIT_KEY] = $depositId;
    }
}
