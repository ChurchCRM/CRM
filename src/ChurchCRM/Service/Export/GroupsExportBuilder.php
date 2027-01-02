<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\Service\ClassAttendanceService;
use ChurchCRM\Service\ClassListService;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\GroupReportService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Service\PhotoBookService;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;

final class GroupsExportBuilder
{
    /**
     * @param array<string, mixed> $payload
     */
    public function produce(string $kind, array $payload): ExportArtifact
    {
        $date = date(SystemConfig::getValue('sDateFilenameFormat'));

        return match ($kind) {
            ExportKind::GROUPS_DIRECTORY => $this->directory($payload, $date),
            ExportKind::GROUPS_PHOTO_BOOK => $this->photoBook($payload, $date),
            ExportKind::GROUPS_CLASS_LIST => $this->classList($payload, $date),
            ExportKind::GROUPS_CLASS_ATTENDANCE => $this->attendance($payload, $date),
            ExportKind::GROUPS_SS_EMAIL => (new SundaySchoolExportService())->emailCsv(),
            ExportKind::GROUPS_SS_CLASSLIST => (new SundaySchoolExportService())->classListCsv(),
            default => throw new \InvalidArgumentException('Unknown export.'),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function directory(array $payload, string $date): ExportArtifact
    {
        $cart = $payload['cartIds'] ?? null;
        $report = (new GroupReportService())->build(
            (int) ($payload['groupId'] ?? 0),
            (int) ($payload['roleId'] ?? 0),
            array_map(strval(...), (array) ($payload['fields'] ?? [])),
            array_map(strval(...), (array) ($payload['propertyIds'] ?? [])),
            is_array($cart) ? $this->ints($cart) : null
        );
        if ($report === null) {
            throw new \RuntimeException('Group not found.');
        }
        $pdf = (new MpdfRenderer())->renderToString('group-directory', $report);
        $fileLabel = trim('GroupDirectory ' . $report['group_name'] . ' ' . $date);

        return ExportFiles::pdf($pdf, $fileLabel);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function photoBook(array $payload, string $date): ExportArtifact
    {
        $groupIds = $this->ints($payload['groupIds'] ?? []);
        $pdf = (new MpdfRenderer())->renderToString('photo-book', fn (): array => [
            'sections' => PhotoBookService::sections($groupIds),
        ]);
        $groupName = count($groupIds) === 1 ? (string) GroupQuery::create()->findOneById($groupIds[0])?->getName() : '';

        return ExportFiles::pdf($pdf, trim('PhotoBook ' . $groupName . ' ' . $date));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function classList(array $payload, string $date): ExportArtifact
    {
        $pdf = (new MpdfRenderer())->renderToString('class-list', fn (): array => [
            'classes' => ClassListService::classes($this->ints($payload['classIds'] ?? [])),
            'fiscal_year' => FinancialService::formatFiscalYear(FiscalYearUtils::getCurrentFiscalYearId()),
        ]);

        return ExportFiles::pdf($pdf, trim('ClassList ' . $date));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function attendance(array $payload, string $date): ExportArtifact
    {
        $groupIds = $this->ints($payload['groupIds'] ?? []);
        $first = (string) ($payload['first'] ?? '');
        $last = (string) ($payload['last'] ?? '');
        $noSchool = array_map(strval(...), (array) ($payload['noSchool'] ?? []));
        $withPictures = !empty($payload['pictures']);
        $fiscalYearId = (int) ($payload['fiscalYearId'] ?? 0) ?: FiscalYearUtils::getCurrentFiscalYearId();
        $meetingDay = (string) ($payload['meetingDay'] ?? 'Sunday');
        $pdf = (new MpdfRenderer())->renderToString('class-attendance', function () use ($payload, $groupIds, $first, $last, $noSchool, $withPictures, $fiscalYearId, $meetingDay): array {
            $sundays = ClassAttendanceService::sundays($first, $last, $noSchool, $meetingDay);

            return [
                'classes' => ClassAttendanceService::classes(
                    $groupIds,
                    !empty($payload['allRoles']),
                    $withPictures,
                    (int) ($payload['extraStudents'] ?? 0),
                    (int) ($payload['extraTeachers'] ?? 0)
                ),
                'sundays' => $sundays,
                'months' => ClassAttendanceService::months($sundays),
                'widths' => ClassAttendanceService::columnWidths(count($sundays), $withPictures),
                'with_pictures' => $withPictures,
                'fiscal_year' => FinancialService::formatFiscalYear($fiscalYearId),
            ];
        }, true);

        return ExportFiles::pdf($pdf, 'ClassAttendance ' . $date);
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
