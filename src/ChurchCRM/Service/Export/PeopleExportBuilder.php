<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\ConfirmReportService;
use ChurchCRM\Service\CsvExportService;
use ChurchCRM\Service\DirectoryReportService;
use ChurchCRM\Service\FamilyLabelService;
use ChurchCRM\Service\LabelSheetService;
use ChurchCRM\Service\MailingLabelService;
use ChurchCRM\Service\PeopleReportService;
use ChurchCRM\Utils\InputUtils;

final class PeopleExportBuilder
{
    /**
     * @param array<string, mixed> $payload
     */
    public function produce(string $kind, array $payload): ExportArtifact
    {
        $date = date(SystemConfig::getValue('sDateFilenameFormat'));

        return match ($kind) {
            ExportKind::PEOPLE_DIRECTORY => ExportFiles::pdf(
                (new DirectoryReportService())->pdf($payload['options'], $payload['layout']),
                'Directory-' . $date
            ),
            ExportKind::PEOPLE_REPORT_CSV => $this->reportCsv($payload),
            ExportKind::PEOPLE_LABELS => $this->mailingLabels($payload, $date),
            ExportKind::PEOPLE_NAME_TAGS => $this->nameTags($payload, $date),
            ExportKind::PEOPLE_NEWSLETTER_LABELS => $this->familyLabels($payload, true, 'NewsLetterLabels-' . $date),
            ExportKind::PEOPLE_CONFIRM_LABELS => $this->familyLabels($payload, false, 'ConfirmDataLabels-' . $date),
            ExportKind::PEOPLE_CONFIRMATION => $this->confirmation($payload),
            ExportKind::ADMIN_PEOPLE_CSV => $this->adminCsv($payload, $date),
            ExportKind::ADMIN_CHMEETINGS => (new ChMeetingsExportService())->artifact(),
            default => throw new \InvalidArgumentException('Unknown export.'),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function reportCsv(array $payload): ExportArtifact
    {
        $service = new PeopleReportService();
        $slug = (string) ($payload['slug'] ?? '');
        $report = $service->getReport($slug);
        if ($report === null) {
            throw new \RuntimeException('Unknown people report.');
        }
        $resolved = $service->resolveParams($slug, is_array($payload['query'] ?? null) ? $payload['query'] : []);
        $rows = ($resolved['missing'] ?? []) === [] ? $service->run($slug, $resolved['values']) : [];
        $lines = [];
        foreach ($rows as $row) {
            $line = [];
            foreach (array_keys($report['columns']) as $column) {
                $line[] = (string) ($row[$column] ?? '');
            }
            $lines[] = $line;
        }

        return ExportFiles::csv(array_values($report['columns']), $lines, 'people-report-' . $slug . '.csv');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mailingLabels(array $payload, string $date): ExportArtifact
    {
        $mode = ($payload['mode'] ?? '') === 'fam' ? 'fam' : 'indiv';
        $bulk = match ($payload['bulk'] ?? '') {
            'quiet' => MailingLabelService::BULK_QUIET,
            'noted' => MailingLabelService::BULK_NOTED,
            default => MailingLabelService::BULK_NONE,
        };
        $report = (string) ($payload['report'] ?? '');
        if ($report !== '') {
            $entries = (new PeopleReportService())->labelEntries($report, is_array($payload['query'] ?? null) ? $payload['query'] : [], $mode);
        } else {
            $entries = [];
            foreach ($this->ints($payload['cartIds'] ?? []) as $id) {
                $entries[$id] = [$mode];
            }
        }
        $labels = Bootstrapper::inChurchLocale(
            static fn (): array => MailingLabelService::labels($entries, $bulk, !empty($payload['toParents']), !empty($payload['onlyFull'])),
        );
        if (!empty($payload['csv'])) {
            ['headers' => $headers, 'rows' => $rows] = MailingLabelService::csv($labels, $bulk);

            return ExportFiles::csv($headers, $rows, 'Labels-' . $date . '.csv');
        }
        $cells = array_map(static fn (array $label): array => ['text' => MailingLabelService::text($label, $bulk)], $labels);

        return $this->sheet($payload, $cells, 'Labels-' . $date);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function nameTags(array $payload, string $date): ExportArtifact
    {
        $type = (string) ($payload['type'] ?? '');
        $layout = LabelSheetService::layout($type);
        $cells = FamilyLabelService::nameTagCells($this->ints($payload['cartIds'] ?? []), $layout['width'], $layout['height'], (int) ($payload['size'] ?? 0));

        return $this->sheet($payload, $cells, 'NameTags-' . $date, 1, 1);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function familyLabels(array $payload, bool $newsletter, string $label): ExportArtifact
    {
        $cells = Bootstrapper::inChurchLocale(
            static fn (): array => FamilyLabelService::familyCells($newsletter, !empty($payload['familyName'])),
        );

        return $this->sheet($payload, $cells, $label, 1, 1);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $cells
     */
    private function sheet(array $payload, array $cells, string $label, ?int $startCol = null, ?int $startRow = null): ExportArtifact
    {
        $pdf = (new LabelSheetService())->renderPdf(
            (string) ($payload['type'] ?? ''),
            $cells,
            $startCol ?? max(1, (int) ($payload['startCol'] ?? 1)),
            $startRow ?? max(1, (int) ($payload['startRow'] ?? 1)),
            (string) ($payload['font'] ?? 'Helvetica'),
            (int) ($payload['size'] ?? 10)
        );

        return ExportFiles::pdf($pdf, $label);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function confirmation(array $payload): ExportArtifact
    {
        $groupIds = $payload['groupIds'] ?? null;
        $cartIds = $payload['cartIds'] ?? null;
        $result = (new ConfirmReportService())->generateDownloadPDF(
            null,
            is_array($groupIds) ? $this->ints($groupIds) : null,
            is_array($cartIds) ? $this->ints($cartIds) : null
        );

        return ExportFiles::pdf($result['bytes'], $result['label']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function adminCsv(array $payload, string $date): ExportArtifact
    {
        ['headers' => $headers, 'rows' => $rows] = (new CsvExportService())->export($payload['input']);

        return ExportFiles::csv($headers, $rows, 'churchcrm-export-' . $date . '.csv');
    }

    /**
     * @return list<int>
     */
    private function ints(mixed $values): array
    {
        $ids = [];
        foreach ((array) $values as $value) {
            $id = InputUtils::filterInt($value);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
