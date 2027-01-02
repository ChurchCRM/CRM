<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\AdvancedDepositService;
use ChurchCRM\Service\DepositService;
use ChurchCRM\Service\EnvelopeReportService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Service\FamilyPledgeReportService;
use ChurchCRM\Service\GivingByPersonService;
use ChurchCRM\Service\MissingPledgesService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Service\PledgeComparisonService;
use ChurchCRM\Service\PledgeReminderService;
use ChurchCRM\Service\VotingMembersService;
use ChurchCRM\Service\ZeroGiversService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;

final class FinanceExportBuilder
{
    /**
     * @param array<string, mixed> $payload
     */
    public function produce(string $kind, array $payload): ExportArtifact
    {
        return match ($kind) {
            ExportKind::FINANCE_ADVANCED_DEPOSIT => $this->advancedDeposit($payload),
            ExportKind::FINANCE_ENVELOPES => $this->envelopes($payload),
            ExportKind::FINANCE_FAMILY_PLEDGE_SUMMARY => $this->familyPledge($payload),
            ExportKind::FINANCE_MISSING_PLEDGES => $this->missingPledges($payload),
            ExportKind::FINANCE_PLEDGE_COMPARISON => $this->pledgeComparison($payload),
            ExportKind::FINANCE_PLEDGE_REMINDERS => $this->pledgeReminders($payload),
            ExportKind::FINANCE_VOTING_MEMBERS => $this->votingMembers($payload),
            ExportKind::FINANCE_ZERO_GIVERS => $this->zeroGivers($payload),
            ExportKind::FINANCE_GIVING_BY_PERSON => $this->givingByPerson($payload),
            ExportKind::FINANCE_EXPENSES => $this->expenses($payload),
            ExportKind::FINANCE_DEPOSITS_CSV => $this->deposits($payload),
            default => throw new \InvalidArgumentException('Unknown export.'),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function advancedDeposit(array $payload): ExportArtifact
    {
        $input = is_array($payload['input'] ?? null) ? $payload['input'] : [];
        $criteria = AdvancedDepositService::criteriaFromQuery($input);
        $records = AdvancedDepositService::records($criteria);
        if (($payload['output'] ?? 'pdf') === 'csv') {
            [$headers, $rows] = AdvancedDepositService::csv($records);
            $filename = 'AdvancedDepositReport-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv';

            return ExportFiles::csv($headers, $rows, $filename);
        }
        $pdf = (new MpdfRenderer())->renderToString('advanced-deposit', fn (): array => AdvancedDepositService::document($records, $criteria));

        return ExportFiles::pdf($pdf, AdvancedDepositService::fileLabel());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function envelopes(array $payload): ExportArtifact
    {
        $show = (string) ($payload['show'] ?? 'families');
        $pdf = (new MpdfRenderer())->renderToString('envelope-numbers', [
            'rows' => EnvelopeReportService::assignments((int) ($payload['classificationId'] ?? 0), ($payload['sortBy'] ?? '') === 'name' ? 'name' : 'envelope', $show),
            'peopleOnReport' => $show !== 'families',
        ]);

        return ExportFiles::pdf($pdf, 'EnvelopeAssignments-' . date(SystemConfig::getValue('sDateFilenameFormat')));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function familyPledge(array $payload): ExportArtifact
    {
        $fiscalYearId = (int) ($payload['fiscalYearId'] ?? 0);
        $report = FamilyPledgeReportService::report(
            $fiscalYearId,
            $this->ints($payload['classificationIds'] ?? []),
            $this->ints($payload['familyIds'] ?? []),
            $this->ints($payload['fundIds'] ?? [])
        );
        $fy = FiscalYearUtils::getFiscalYearDatesById($fiscalYearId);
        $pdf = (new MpdfRenderer())->renderToString('family-pledge-summary', fn (): array => $report + [
            'fiscal_year' => FiscalYearUtils::formatFiscalYearLabel($fiscalYearId),
            'date_range' => DateTimeUtils::formatDate($fy['startDate']) . ' – ' . DateTimeUtils::formatDate($fy['endDate']),
        ]);

        return ExportFiles::pdf($pdf, 'FamilyPledgeSummary-' . date(SystemConfig::getValue('sDateFilenameFormat')));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function missingPledges(array $payload): ExportArtifact
    {
        $pledged = (int) ($payload['pledgedFyId'] ?? 0);
        $missing = (int) ($payload['missingFyId'] ?? 0);
        $families = MissingPledgesService::families($pledged, $missing);
        $fileLabel = MissingPledgesService::fileLabel($pledged, $missing);
        if (($payload['output'] ?? 'pdf') === 'csv') {
            [$headers, $rows] = MissingPledgesService::csv($families);

            return ExportFiles::csv($headers, $rows, $fileLabel . '.csv');
        }
        $pdf = (new MpdfRenderer())->renderToString(
            'missing-pledges',
            fn (): array => MissingPledgesService::document($families, $pledged, $missing)
        );

        return ExportFiles::pdf($pdf, $fileLabel);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function pledgeComparison(array $payload): ExportArtifact
    {
        $first = (int) ($payload['firstFyId'] ?? 0);
        $second = (int) ($payload['secondFyId'] ?? 0);
        $report = PledgeComparisonService::report($first, $second);
        $pdf = (new MpdfRenderer())->renderToString('pledge-comparison', fn (): array => $report + [
            'first_fiscal_year' => FiscalYearUtils::formatFiscalYearLabel($first),
            'second_fiscal_year' => FiscalYearUtils::formatFiscalYearLabel($second),
        ]);

        return ExportFiles::pdf($pdf, 'PledgeComparison-' . $first . '-' . $second);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function pledgeReminders(array $payload): ExportArtifact
    {
        $criteria = is_array($payload['criteria'] ?? null) ? $payload['criteria'] : [];
        $pdf = (new MpdfRenderer())->renderToString('pledge-reminders', PledgeReminderService::document($criteria));

        return ExportFiles::pdf($pdf, PledgeReminderService::fileLabel());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function votingMembers(array $payload): ExportArtifact
    {
        $criteria = VotingMembersService::criteria(is_array($payload['input'] ?? null) ? $payload['input'] : []);
        $pdf = (new MpdfRenderer())->renderToString('voting-members', VotingMembersService::report($criteria));
        $date = preg_replace('/[^A-Za-z0-9._-]/', '_', date(SystemConfig::getValue('sDateFilenameFormat')));

        return ExportFiles::pdf($pdf, 'VotingMembers-' . $date);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function zeroGivers(array $payload): ExportArtifact
    {
        $criteria = is_array($payload['criteria'] ?? null) ? $payload['criteria'] : [];
        $families = ZeroGiversService::families((string) ($criteria['dateStart'] ?? ''), (string) ($criteria['dateEnd'] ?? ''));
        if (($payload['output'] ?? 'pdf') === 'csv') {
            [$headers, $rows] = ZeroGiversService::csv($families);

            return ExportFiles::csv($headers, $rows, 'ZeroGivers-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv');
        }
        $pdf = (new MpdfRenderer())->renderToString('zero-givers', fn (): array => ZeroGiversService::document(
            $families,
            (string) ($criteria['dateStart'] ?? ''),
            (string) ($criteria['dateEnd'] ?? ''),
            (string) ($criteria['letterhead'] ?? '')
        ));

        return ExportFiles::pdf($pdf, ZeroGiversService::fileLabel());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function givingByPerson(array $payload): ExportArtifact
    {
        $fyId = (int) ($payload['fyId'] ?? 0);
        $fundId = isset($payload['fundId']) && $payload['fundId'] !== null && $payload['fundId'] !== '' ? (int) $payload['fundId'] : null;
        [$headers, $rows] = GivingByPersonService::csv(GivingByPersonService::rows($fyId, $fundId));

        return ExportFiles::csv($headers, $rows, GivingByPersonService::fileLabel($fyId, $fundId) . '.csv');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function expenses(array $payload): ExportArtifact
    {
        $query = is_array($payload['query'] ?? null) ? $payload['query'] : [];
        $methods = ExpenseService::methods();
        $rows = [];
        foreach ((new ExpenseService())->matching($query) as $expense) {
            $rows[] = [
                $expense->getId(),
                $expense->getDate('Y-m-d'),
                $expense->getPayee(),
                $expense->getExpenseCategory()->getName(),
                $expense->getDonationFund()?->getName(),
                $expense->getAmount(),
                ExpenseStatus::from($expense->getStatus())->label(),
                $expense->getDescription(),
                $methods[$expense->getMethod()] ?? '',
                $expense->getReference(),
            ];
        }

        return ExportFiles::csv([
            gettext('ID'), gettext('Date'), gettext('Payee'), gettext('Category'), gettext('Fund'),
            gettext('Amount'), gettext('Status'), gettext('Description'), gettext('Method'), gettext('Reference'),
        ], $rows, 'expenses.csv');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function deposits(array $payload): ExportArtifact
    {
        $rows = (new DepositService())->getDepositsForExport($this->ints($payload['ids'] ?? []));
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = array_values($row);
        }
        $headers = array_map(gettext(...), DepositService::EXPORT_HEADERS);

        return ExportFiles::csv($headers, $lines, 'ChurchCRM-Deposits-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv');
    }

    /**
     * @return list<int>
     */
    private function ints(mixed $values): array
    {
        $ids = [];
        foreach ((array) $values as $value) {
            if (is_scalar($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return $ids;
    }
}
