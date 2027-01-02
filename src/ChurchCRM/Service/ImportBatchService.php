<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\EmailLogQuery;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventAudienceQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\FamilyCustomQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ImportBatch;
use ChurchCRM\model\ChurchCRM\ImportBatchQuery;
use ChurchCRM\model\ChurchCRM\ImportBatchRestore;
use ChurchCRM\model\ChurchCRM\ImportBatchRestoreQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\ImportBatchTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\VolunteerScheduleQuery;
use ChurchCRM\model\ChurchCRM\VolunteerTeamQuery;
use ChurchCRM\Portal\Auth\EmailChangeChannel;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Volunteer\Service\VolunteerAuthorizationService;
use DomainException;
use League\Csv\Writer;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

final class ImportBatchService
{
    public const int MAX_REPORT_BYTES = 60000;
    public const int MAX_MEDIUMTEXT_REPORT_BYTES = 8 * 1024 * 1024;

    public static function start(string $filename, ConnectionInterface $connection): int
    {
        $filename = basename(str_replace('\\', '/', mb_scrub($filename, 'UTF-8')));
        $batch = (new ImportBatch())
            ->setSourceFile(mb_substr($filename, 0, 255))
            ->setCreatedAt(DateTimeUtils::getNowDateTime());
        $batch->save($connection);

        return $batch->getId();
    }

    /**
     * @param array{rows?: int, expected?: array<string, int>, cents?: array<string, int>, skipped?: array<string, int|list<int>>, notes?: array<string, int|list<int>>, skippedRows?: array{header: list<string>, rows: array<int, list<string>>}} $report
     *        What the run told the person it did: file rows, records added per kind, giving totals in cents,
     *        rows not imported by reason (a count, or the CSV row numbers), the original cells of those rows,
     *        and rows that changed or reused existing records.
     */
    public static function finish(int $id, ConnectionInterface $connection, array $report = []): ?string
    {
        $counts = [];
        foreach (self::queries($id) as $kind => $query) {
            $counts[$kind] = $query->count($connection);
        }
        foreach (['skipped', 'notes'] as $section) {
            if (isset($report[$section])) {
                $report[$section] = array_filter($report[$section]);
            }
        }
        $encodedReport = null;
        if ($report !== []) {
            $maxBytes = isset($report['skippedRows'])
                ? self::reportMaxBytes()
                : self::MAX_REPORT_BYTES;
            $encodedReport = self::encodeReport($report, $maxBytes);
        }
        $countsJson = json_encode($counts, JSON_THROW_ON_ERROR);
        $batch = ImportBatchQuery::create()->findPk($id, $connection);
        try {
            self::persistBatchReport($id, $batch, $countsJson, $encodedReport, $connection);
        } catch (\Throwable $error) {
            if (
                $encodedReport === null
                || strlen($encodedReport) <= self::MAX_REPORT_BYTES
                || !self::reportTooLong($error)
            ) {
                throw $error;
            }
            $encodedReport = self::encodeReport($report, self::MAX_REPORT_BYTES);
            self::persistBatchReport($id, $batch, $countsJson, $encodedReport, $connection);
        }

        return $encodedReport;
    }

    /**
     * Write the finished batch without opening a nested Propel transaction.
     * A failed save() rolls that nested transaction back, which marks the outer
     * import transaction uncommitable, and leaves the object unable to save again.
     */
    private static function persistBatchReport(int $id, ImportBatch $batch, string $countsJson, ?string $encodedReport, ConnectionInterface $connection): void
    {
        ImportBatchQuery::create()
            ->filterById($id)
            ->doUpdate([
                'RecordCounts' => $countsJson,
                'Report' => $encodedReport,
            ], $connection);
        $batch->setRecordCounts($countsJson);
        $batch->setReport($encodedReport);
        $batch->resetModified();
    }

    /**
     * ColumnMap stores size, not MySQL sqlType. MEDIUMTEXT is generated with size 16777215.
     */
    private static function reportMaxBytes(): int
    {
        try {
            $tableMap = new ImportBatchTableMap();
            $tableMap->initialize();
            $size = $tableMap->getColumn(ImportBatchTableMap::COL_REPORT)->getSize();
            if ($size >= self::MAX_MEDIUMTEXT_REPORT_BYTES) {
                return self::MAX_MEDIUMTEXT_REPORT_BYTES;
            }
        } catch (\Throwable) {
            // Stay within TEXT when the table map cannot be read.
        }

        return self::MAX_REPORT_BYTES;
    }

    private static function reportTooLong(\Throwable $error): bool
    {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            if (!$current instanceof \PDOException) {
                continue;
            }
            $state = (string) ($current->errorInfo[0] ?? $current->getCode());
            $driverCode = (int) ($current->errorInfo[1] ?? 0);
            if ($state === '22001' || $driverCode === 1406) {
                return true;
            }
        }

        return false;
    }

    /**
     * Encode the batch report JSON while keeping the payload within the
     * import_batch.report column capacity. Drops the optional skippedRows CSV
     * payload first if needed so an oversized recovery artifact never rolls back
     * a valid import, collapses oversized row-number lists in skipped/notes to
     * counts if still too large, then trims unusedValues entries without changing
     * unusedValuesTotal.
     *
     * @param array<string, mixed> $report
     */
    public static function encodeReport(array $report, int $maxBytes = self::MAX_REPORT_BYTES): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        $encoded = json_encode($report, $flags);
        if (strlen($encoded) <= $maxBytes) {
            return $encoded;
        }

        if (isset($report['skippedRows'])) {
            unset($report['skippedRows']);
            $encoded = json_encode($report, $flags);
            if (strlen($encoded) <= $maxBytes) {
                return $encoded;
            }
        }

        $withoutUnused = $report;
        if (isset($withoutUnused['unusedValues']) && is_array($withoutUnused['unusedValues'])) {
            $withoutUnused['unusedValues'] = [];
        }
        if (strlen(json_encode($withoutUnused, $flags)) > $maxBytes) {
            $collapsed = false;
            foreach (['skipped', 'notes'] as $section) {
                if (!isset($report[$section]) || !is_array($report[$section])) {
                    continue;
                }
                foreach ($report[$section] as $reason => $value) {
                    if (is_array($value)) {
                        $report[$section][$reason] = count(self::rowNumbers($value));
                        $collapsed = true;
                    }
                }
            }
            if ($collapsed) {
                $encoded = json_encode($report, $flags);
                if (strlen($encoded) <= $maxBytes) {
                    return $encoded;
                }
            }
        }

        if (
            !isset($report['unusedValues'])
            || !is_array($report['unusedValues'])
            || $report['unusedValues'] === []
        ) {
            return strlen($encoded) <= $maxBytes ? $encoded : json_encode(self::reportWithinText($report), $flags);
        }

        $items = array_values($report['unusedValues']);
        $low = 0;
        $high = count($items);
        $candidate = $report;
        $candidate['unusedValues'] = [];
        $best = json_encode($candidate, $flags);

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            $candidate = $report;
            $candidate['unusedValues'] = array_slice($items, 0, $mid);
            $json = json_encode($candidate, $flags);
            if (strlen($json) <= $maxBytes) {
                $low = $mid;
                $best = $json;
            } else {
                $high = $mid - 1;
            }
        }

        return strlen($best) <= $maxBytes ? $best : json_encode(self::reportWithinText($report), $flags);
    }

    /**
     * Last resort when row lists and unused values still exceed the column.
     * Counts stay, and the download payload is dropped so the import can commit.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private static function reportWithinText(array $report): array
    {
        unset($report['skippedRows']);
        foreach (['skipped', 'notes'] as $section) {
            if (!isset($report[$section]) || !is_array($report[$section])) {
                continue;
            }
            foreach ($report[$section] as $reason => $value) {
                if (is_array($value)) {
                    $report[$section][$reason] = count(self::rowNumbers($value));
                }
            }
        }
        if (isset($report['unusedValues'])) {
            $report['unusedValues'] = [];
        }

        return $report;
    }

    public function verification(int $id): ?array
    {
        $connection = Propel::getReadConnection(ImportBatchTableMap::DATABASE_NAME);
        $batch = ImportBatchQuery::create()->findPk($id, $connection);
        if ($batch === null) {
            return null;
        }

        $records = self::records($id, $connection);
        $summary = self::summary($id, $records, $connection);
        $report = json_decode($batch->getReport($connection) ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $expected = ($report['expected'] ?? []) + json_decode($batch->getRecordCounts() ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $labels = self::labels();

        $counts = [];
        $differences = [];
        foreach ($summary['counts'] as $kind => $landed) {
            $added = isset($expected[$kind]) ? (int) $expected[$kind] : null;
            if ($landed === 0 && !$added) {
                continue;
            }
            $counts[$kind] = ['label' => $labels[$kind], 'expected' => $added, 'landed' => $landed];
            if ($added !== null && $landed < $added) {
                $diff = $added - $landed;
                $differences[] = sprintf(
                    ngettext(
                        '%1$s: %2$d added by this import is no longer in ChurchCRM. It was removed or merged after the import.',
                        '%1$s: %2$d added by this import are no longer in ChurchCRM. They were removed or merged after the import.',
                        $diff
                    ),
                    $labels[$kind],
                    $diff
                );
            } elseif ($added !== null && $landed > $added) {
                $diff = $landed - $added;
                $differences[] = sprintf(
                    ngettext(
                        '%1$s: %2$d more is in ChurchCRM than this import reported adding.',
                        '%1$s: %2$d more are in ChurchCRM than this import reported adding.',
                        $diff
                    ),
                    $labels[$kind],
                    $diff
                );
            }
        }

        $giving = [];
        foreach (['pledges' => gettext('Pledge Total'), 'payments' => gettext('Payment Total')] as $kind => $label) {
            $key = $kind . 'Total';
            $landed = 0;
            foreach ($records[$kind] as $row) {
                $landed += (int) round((float) $row->getAmount() * 100);
            }
            $added = $report['cents'][$kind] ?? null;
            if ($landed === 0 && !$added) {
                continue;
            }
            $giving[$key] = [
                'label' => $label,
                'expected' => $added === null ? null : CurrencyFormatter::format($added / 100),
                'landed' => CurrencyFormatter::format($landed / 100),
                'matches' => $added === null || $added === $landed,
            ];
            if (!$giving[$key]['matches']) {
                $differences[] = sprintf(gettext('%1$s: %2$s added by this import, %3$s in ChurchCRM now. Gifts were edited or removed after the import.'), $label, $giving[$key]['expected'], $giving[$key]['landed']);
            }
        }

        return [
            'batch' => $batch,
            'confirmation' => $summary['confirmation'],
            'removable' => array_sum($summary['counts']) > 0,
            'restorable' => self::restorablePeople($id, $connection),
            'rows' => $report['rows'] ?? null,
            'counts' => $counts,
            'giving' => $giving,
            'differences' => $differences,
            'skipped' => self::explain($report['skipped'] ?? []),
            'notes' => self::explain($report['notes'] ?? []),
            'skippedCsv' => self::skippedCsv($report, self::currentUserMaySeeFinance()) !== null,
            'updatedPeople' => self::updatedPeople((array) ($report['updatedPeople'] ?? []), $connection),
            'updatedPeopleTotal' => (int) ($report['notes']['updated'] ?? count((array) ($report['updatedPeople'] ?? []))),
            'unusedValues' => array_values(array_filter((array) ($report['unusedValues'] ?? []), is_array(...))),
            'unusedValuesTotal' => (int) ($report['unusedValuesTotal'] ?? count((array) ($report['unusedValues'] ?? []))),
            'families' => self::sampleFamilies($records, $connection),
            'attached' => $summary['attached'],
            'blockers' => self::blockerDetailsOrSummary($records, $id, $connection),
        ];
    }

    /**
     * @return array{filename: string, csv: string}|null
     */
    public function skippedDownload(int $id): ?array
    {
        $connection = Propel::getReadConnection(ImportBatchTableMap::DATABASE_NAME);
        $batch = ImportBatchQuery::create()->findPk($id, $connection);
        if ($batch === null) {
            return null;
        }
        $report = json_decode($batch->getReport($connection) ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($report)) {
            return null;
        }
        $allowFinance = self::currentUserMaySeeFinance();
        // Finance imports store giving totals. An administrator without Finance permission cannot download that batch.
        if (isset($report['cents']) && !$allowFinance) {
            return null;
        }
        $csv = self::skippedCsv($report, $allowFinance);
        if ($csv === null) {
            return null;
        }
        $base = pathinfo($batch->getSourceFile(), PATHINFO_FILENAME);
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?: 'import';

        return ['filename' => $base . '-skipped.csv', 'csv' => $csv];
    }

    /**
     * The original header and cells of rows that were not imported, in row order.
     * Header text is kept so the file maps again. Formula triggers are escaped the way other CSV downloads are.
     *
     * @param array{skippedRows?: array{header?: list<mixed>, rows?: array<int|string, mixed>, financeColumns?: list<mixed>}} $report
     */
    public static function skippedCsv(array $report, bool $includeFinanceColumns = false): ?string
    {
        $stored = $report['skippedRows'] ?? null;
        if (!is_array($stored) || !is_array($stored['header'] ?? null) || !is_array($stored['rows'] ?? null)) {
            return null;
        }
        if (!$includeFinanceColumns) {
            $stored = self::withoutFinanceColumns($stored);
        }
        $header = [];
        $seenHeaders = [];
        foreach ($stored['header'] as $column) {
            if (!is_scalar($column)) {
                return null;
            }
            $escaped = CsvExporter::escapeFormulaInjection((string) $column);
            if (isset($seenHeaders[$escaped])) {
                $suffix = 2;
                while (isset($seenHeaders[$escaped . ' (' . $suffix . ')'])) {
                    ++$suffix;
                }
                $escaped .= ' (' . $suffix . ')';
            }
            $seenHeaders[$escaped] = true;
            $header[] = $escaped;
        }
        if ($header === []) {
            return null;
        }
        $width = count($header);
        $written = false;
        $writer = Writer::fromString();
        $writer->setEscape('');
        $writer->insertOne($header);
        foreach (self::rowNumbers(array_keys($stored['rows'])) as $line) {
            $cells = $stored['rows'][$line] ?? $stored['rows'][(string) $line] ?? null;
            if (!is_array($cells)) {
                continue;
            }
            $record = [];
            for ($index = 0; $index < $width; $index++) {
                $value = $cells[$index] ?? '';
                $record[] = CsvExporter::escapeFormulaInjection(is_scalar($value) ? (string) $value : '');
            }
            $writer->insertOne($record);
            $written = true;
        }

        return $written ? $writer->toString() : null;
    }

    /**
     * @param list<mixed> $header
     * @param array<string, string> $mapping CSV header => CRM field
     * @return list<int>
     */
    public static function financeColumnIndexes(array $header, array $mapping = []): array
    {
        $indexes = [];
        foreach (array_values($header) as $index => $column) {
            if (!is_scalar($column)) {
                continue;
            }
            $name = (string) $column;
            if (($mapping[$name] ?? '') === 'Envelope' || self::headerIsEnvelope($name)) {
                $indexes[] = $index;
            }
        }

        return $indexes;
    }

    /**
     * @param array{header?: mixed, rows?: mixed, financeColumns?: mixed} $stored
     * @return array{header: list<mixed>, rows: array<int|string, mixed>}
     */
    public static function withoutFinanceColumns(array $stored): array
    {
        $header = is_array($stored['header'] ?? null) ? array_values($stored['header']) : [];
        $drop = [];
        foreach (is_array($stored['financeColumns'] ?? null) ? $stored['financeColumns'] : [] as $index) {
            if (is_int($index) || (is_string($index) && ctype_digit($index))) {
                $drop[(int) $index] = true;
            }
        }
        foreach ($header as $index => $column) {
            if (is_scalar($column) && self::headerIsEnvelope((string) $column)) {
                $drop[$index] = true;
            }
        }
        $keptHeader = [];
        foreach ($header as $index => $column) {
            if (!isset($drop[$index])) {
                $keptHeader[] = $column;
            }
        }
        $rows = [];
        foreach (is_array($stored['rows'] ?? null) ? $stored['rows'] : [] as $line => $cells) {
            if (!is_array($cells)) {
                continue;
            }
            $kept = [];
            foreach (array_values($cells) as $index => $cell) {
                if (!isset($drop[$index])) {
                    $kept[] = $cell;
                }
            }
            $rows[$line] = $kept;
        }

        return ['header' => $keptHeader, 'rows' => $rows];
    }

    private static function headerIsEnvelope(string $header): bool
    {
        return in_array(strtolower(trim($header)), ['envelope', 'envelope_number', 'envelope number'], true);
    }

    private static function currentUserMaySeeFinance(): bool
    {
        return AuthenticationManager::getCurrentUser()->isFinanceEnabled();
    }

    /**
     * @return list<string> imported values that stay on existing people because the earlier value cannot be put back
     */
    public function remove(int $id, string $confirmation): array
    {
        $connection = Propel::getWriteConnection(ImportBatchTableMap::DATABASE_NAME);
        // Read before the transaction opens, so its snapshot starts after the person locks wait.
        $people = array_map(intval(...), PersonQuery::create()->filterByImportBatchId($id)->select(['Id'])->find($connection)->toArray());
        // An import writes its snapshots once, so they can also be read here.
        $updates = [];
        foreach (ImportBatchRestoreQuery::create()->filterByBatchId($id)->orderByPersonId()->find($connection) as $snapshot) {
            $updates[(int) $snapshot->getPersonId()] = json_decode($snapshot->getSnapshot(), true, 512, JSON_THROW_ON_ERROR);
        }
        $restoresEnvelopes = EnvelopeService::importLocksEnvelopeSettings(
            AuthenticationManager::getCurrentUser()->isFinanceEnabled(),
            array_any($updates, static fn (array $changes): bool => isset($changes['person']['per_Envelope'])),
        );
        [$photos, $groupPropertyTables, $kept] = $connection->transaction(function () use ($id, $confirmation, $connection, $people, $updates, $restoresEnvelopes): array {
            if ($restoresEnvelopes) {
                EnvelopeService::lockEnvelopeSettings($connection);
            }
            $batch = ImportBatchQuery::create()->filterById($id)->lockForUpdate()->findOne($connection);
            if ($batch === null) {
                return [[], [], []];
            }
            // Removing the batch's payments records them in finance history: its families, then its
            // people with the acting person, before the rest (FinanceAuditService::lockActor() has the order).
            FamilyQuery::create()->filterByImportBatchId($id)->orderById()->lockForUpdate()->select(['Id'])->find($connection);
            PersonDeletionService::lockPeople([...$people, ...array_keys($updates), FinanceAuditService::currentActorId()], $connection);
            FinanceAuditService::lockActor(null, $connection);

            $records = self::records($id, $connection, lock: true);
            if (!hash_equals(self::summary($id, $records, $connection, lock: true)['confirmation'], $confirmation)) {
                throw new DomainException(gettext('The records in this import batch changed. Review the updated counts before removing it.'));
            }

            self::assertIndependent($records, $id, $connection);
            $kept = self::restoreUpdatedPeople($updates, $connection);
            $photos = [];
            $groupPropertyTables = [];
            $groupService = new GroupService();
            $records['attendance']->delete($connection);
            foreach ($records['memberships'] as $membership) {
                $membership->delete($connection);
                $groupService->removeUserFromGroup($membership->getGroupId(), $membership->getPersonId(), $connection);
            }
            $records['group_roles']->delete($connection);
            RecordPropertyQuery::create()->filterByImportBatchId($id)->delete($connection);
            self::removeFinance($records, $connection);
            foreach ($records['groups'] as $group) {
                $groupService->deleteGroup($group, $connection);
                if ($group->getHasSpecialProps()) {
                    $groupPropertyTables[] = (int) $group->getId();
                }
            }
            foreach ($records['people'] as $person) {
                $photos[] = $person->getPhoto();
                $person->delete($connection);
            }
            foreach ($records['families'] as $family) {
                $photos[] = $family->getPhoto();
                PersonDeletionService::assertFamilyNotesCanBeDeleted($family->getId(), $connection);
                PropertyService::deleteAssignments(PropertyService::CLASS_FAMILY, $family->getId(), $connection);
                FamilyCustomQuery::create()->filterByFamId($family->getId())->delete($connection);
                NoteQuery::create()->filterByFamId($family->getId())->delete($connection);
                $family->delete($connection);
            }
            $batch->delete($connection);

            return [$photos, $groupPropertyTables, $kept];
        });

        // DROP TABLE implicitly commits on MySQL and MariaDB.
        foreach ($groupPropertyTables as $groupId) {
            (new CustomFieldService())->dropGroupPropertyTable($groupId);
        }
        foreach ($photos as $photo) {
            $photo?->delete();
        }

        return $kept;
    }

    private static function restorablePeople(int $id, ConnectionInterface $connection): int
    {
        $personIds = ImportBatchRestoreQuery::create()->filterByBatchId($id)->select(['PersonId'])->find($connection)->toArray();

        return $personIds === [] ? 0 : PersonQuery::create()->filterById($personIds)->count($connection);
    }

    /**
     * A person's saved values an import can change: their record, custom fields and the given property values.
     * Locks them, so it reads the latest values and nobody else can change them before the transaction ends.
     *
     * @param int[] $propertyIds
     * @return array{person: array<string, mixed>, custom: array<string, mixed>, properties: array<int, string>}
     */
    public static function personState(int $personId, array $propertyIds, ConnectionInterface $connection): array
    {
        $fetch = static function (string $sql) use ($connection, $personId): array {
            $statement = $connection->prepare($sql);
            $statement->execute([$personId]);

            return $statement->fetch(\PDO::FETCH_ASSOC) ?: [];
        };
        $person = $fetch('SELECT * FROM `person_per` WHERE `per_ID` = ? FOR UPDATE');
        $custom = $fetch('SELECT * FROM `person_custom` WHERE `per_ID` = ? FOR UPDATE');
        unset($custom['per_ID']);
        $properties = [];
        if ($propertyIds !== []) {
            $rows = RecordPropertyQuery::create()->filterByRecordId($personId)->filterByPropertyId($propertyIds)
                ->lockForUpdate()->select(['PropertyId', 'PropertyValue'])->find($connection);
            foreach ($rows as $row) {
                $properties[(int) $row['PropertyId']] = (string) $row['PropertyValue'];
            }
        }

        return ['person' => $person, 'custom' => $custom, 'properties' => $properties];
    }

    /**
     * Keeps what the import changed on an existing person, as [before, after] pairs, so removing the batch can restore it.
     *
     * @param int[] $propertyIds
     */
    public static function recordUpdate(int $batchId, int $personId, array $before, array $propertyIds, ConnectionInterface $connection): void
    {
        $after = self::personState($personId, $propertyIds, $connection);
        $changes = ['person' => [], 'custom' => [], 'properties' => []];
        foreach (['person', 'custom'] as $section) {
            foreach ($after[$section] as $column => $now) {
                // A person with no custom row yet had no values.
                $value = $before[$section][$column] ?? null;
                if ($value !== $now) {
                    $changes[$section][$column] = [$value, $now];
                }
            }
        }
        foreach ($before['properties'] as $proId => $value) {
            $now = $after['properties'][$proId] ?? null;
            if ($now !== null && $value !== $now) {
                $changes['properties'][$proId] = [$value, $now];
            }
        }
        if ($changes === ['person' => [], 'custom' => [], 'properties' => []]) {
            return;
        }
        $changes['fields'] = self::customFieldDefinitions(array_keys($changes['custom']), $connection);
        (new ImportBatchRestore())
            ->setBatchId($batchId)
            ->setPersonId($personId)
            ->setSnapshot(json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
            ->save($connection);
    }

    /**
     * What each custom column holds. A new field can take the column name of a deleted one.
     *
     * @param string[] $columns
     * @return array<string, array{string, int, ?int}>
     */
    private static function customFieldDefinitions(array $columns, ConnectionInterface $connection): array
    {
        $definitions = [];
        if ($columns !== []) {
            foreach (PersonCustomMasterQuery::create()->filterById($columns)->find($connection) as $field) {
                $definitions[$field->getId()] = [$field->getName(), $field->getTypeId(), $field->getSpecial()];
            }
        }

        return $definitions;
    }

    /**
     * Puts back each value the import changed, unless someone has edited it since.
     *
     * @param array<int, array<string, array<int|string, mixed>>> $updates recorded changes by person id
     * @return list<string> imported values that stay because the earlier value cannot be put back
     */
    private static function restoreUpdatedPeople(array $updates, ConnectionInterface $connection): array
    {
        $kept = [];
        foreach ($updates as $personId => $changes) {
            $person = PersonQuery::create()->filterById($personId)->lockForUpdate()->findOne($connection);
            if ($person === null) {
                continue;
            }
            $current = self::personState($personId, array_keys($changes['properties']), $connection);
            $refusals = [];
            $oldEmail = (string) $person->getEmail();
            foreach ($changes['person'] as $column => [$old, $imported]) {
                if (!array_key_exists($column, $current['person']) || $current['person'][$column] !== $imported) {
                    continue;
                }
                $refusal = self::restoreRefusal($person, $column, $old, $connection);
                if ($refusal === null) {
                    $person->setByName($column, $old, PersonTableMap::TYPE_FIELDNAME);
                } else {
                    $refusals[] = $refusal;
                }
            }
            if ($person->isModified()) {
                $person->save($connection);
                (new SignInEmailPolicy())->recordChange($person, $oldEmail, EmailChangeChannel::IMPORT, AuthenticationManager::getCurrentUser());
            }
            $custom = [];
            $definitions = self::customFieldDefinitions(array_keys($changes['custom']), $connection);
            foreach ($changes['custom'] as $column => [$old, $imported]) {
                if (!array_key_exists($column, $current['custom']) || $current['custom'][$column] !== $imported) {
                    continue;
                }
                if (isset($definitions[$column]) && $definitions[$column] === ($changes['fields'][$column] ?? null)) {
                    $custom[$column] = $old;
                } else {
                    $refusals[] = gettext('A custom field was changed or replaced after the import.');
                }
            }
            (new CustomFieldService())->restorePersonColumns($personId, $custom, $connection);
            foreach ($changes['properties'] as $proId => [$old, $imported]) {
                if (($current['properties'][(int) $proId] ?? null) === $imported) {
                    RecordPropertyQuery::create()->filterByPropertyId((int) $proId)->filterByRecordId($personId)->update(['PropertyValue' => $old], $connection);
                }
            }
            foreach (array_unique($refusals) as $refusal) {
                $kept[] = $person->getFullName() . ': ' . $refusal;
            }
        }

        return $kept;
    }

    /**
     * Why the earlier value may not go back on this person, or null when it may. The same rules as the import's own write.
     */
    private static function restoreRefusal(Person $person, string $column, mixed $old, ConnectionInterface $connection): ?string
    {
        if ($column === 'per_Email' || $column === 'per_WorkEmail') {
            if (trim((string) $old) !== '' && !EmailAddress::isValid((string) $old)) {
                return gettext('The earlier email address is not valid.');
            }

            return $column === 'per_Email'
                ? (new SignInEmailPolicy())->changeRefusal($person, $old, AuthenticationManager::getCurrentUser())
                : null;
        }
        if ($column === 'per_Envelope') {
            if (!AuthenticationManager::getCurrentUser()->isFinanceEnabled()) {
                return gettext('Only someone with Finance permission can change an envelope number.');
            }
            if (EnvelopeService::personEnvelopesEnabled()) {
                try {
                    EnvelopeService::guardPerson((int) $person->getId(), (int) $old, $connection);
                } catch (\InvalidArgumentException) {
                    return gettext('The earlier envelope number is now assigned to someone else.');
                }
            }
        }

        return null;
    }

    public static function labels(): array
    {
        return [
            'families' => gettext('Families'),
            'people' => gettext('People'),
            'groups' => gettext('Groups'),
            'group_roles' => gettext('Group Roles'),
            'memberships' => gettext('Group Memberships'),
            'properties' => gettext('Property Assignments'),
            'attendance' => gettext('Attendance'),
            'pledges' => gettext('Pledges'),
            'payments' => gettext('Payments'),
            'funds' => gettext('Donation Funds'),
        ];
    }

    public static function explain(array $reasons): array
    {
        $labels = [
            'noName' => gettext('Rows with no first or last name'),
            'ambiguousPerson' => gettext('Rows that matched more than one person in ChurchCRM'),
            'usedExisting' => gettext('Possible duplicates you matched to an existing person'),
            'existingPerson' => gettext('Rows for a person already in ChurchCRM or earlier in the file'),
            'unavailablePerson' => gettext('Rows for a person who was removed or is deceased'),
            'unmatchedFamily' => gettext('Gifts with no matching family'),
            'duplicateGift' => gettext('Gifts already in ChurchCRM or repeated in the file'),
            'duplicateCheck' => gettext('Payments whose check number the family already used'),
            'includedDuplicateGift' => gettext('Likely duplicate gifts you chose to import'),
            'includedDuplicateCheck' => gettext('Payments you chose to import with a check number the family already used'),
            'refundGift' => gettext('Refunds and negative amounts'),
            'zeroGift' => gettext('Gifts with a zero amount'),
            'invalidRow' => gettext('Rows that could not be read'),
            'unmatchedPerson' => gettext('Rows that matched no person in ChurchCRM'),
            'unresolvedGroup' => gettext('Rows with no group to add the person to'),
            'existingMembership' => gettext('Group memberships already in ChurchCRM'),
            'teacher' => gettext('Class teacher rows, which are managed in Ministries'),
            'updated' => gettext('People already in ChurchCRM, updated from the file'),
            'keptSeparate' => gettext('Possible duplicates you kept as separate people'),
        ];
        $explained = [];
        foreach ($reasons as $reason => $count) {
            $rows = self::rowNumbers($count);
            $total = is_array($count) ? count($rows) : (int) $count;
            if (isset($labels[$reason]) && $total > 0) {
                $explained[$reason] = ['label' => $labels[$reason], 'count' => $total, 'rows' => $rows];
            }
        }

        return $explained;
    }

    /**
     * Lines to show for a skip reason.
     * A list means every line is in the download and can be imported again.
     * A count means a line already saved its person and only the group was skipped, so the
     * numbers are withheld: importing that row again could add a second person.
     *
     * @param array<int, true> $downloadable lines whose person was not saved
     * @return list<int>|int
     */
    public static function listedSkipLines(array $lines, array $downloadable): array|int
    {
        $lines = self::rowNumbers($lines);
        if ($lines === []) {
            return [];
        }
        $listed = array_values(array_filter($lines, static fn (int $line): bool => isset($downloadable[$line])));

        return count($listed) === count($lines) ? $listed : count($lines);
    }

    /** @return list<int> */
    private static function rowNumbers(mixed $count): array
    {
        if (!is_array($count)) {
            return [];
        }
        $rows = [];
        foreach ($count as $row) {
            $row = (int) $row;
            if ($row > 0) {
                $rows[$row] = $row;
            }
        }
        $rows = array_values($rows);
        sort($rows);

        return $rows;
    }

    private static function sampleFamilies(array $records, ConnectionInterface $connection): array
    {
        $families = $records['families']->getData();
        if ($families === []) {
            $familyIds = [];
            foreach (['payments', 'pledges', 'people'] as $kind) {
                foreach ($records[$kind] as $row) {
                    $familyIds[] = $row->getFamId();
                }
            }
            $familyIds = array_values(array_unique(array_filter($familyIds)));
            $families = $familyIds === [] ? [] : FamilyQuery::create()->filterById(array_slice($familyIds, 0, 5))->orderById()->find($connection)->getData();
        }

        return array_map(static fn ($family): array => [
            'name' => $family->getName(),
            'url' => $family->getViewURI(),
        ], array_slice($families, 0, 5));
    }

    private static function updatedPeople(array $entries, ConnectionInterface $connection): array
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $entries), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        return array_map(
            static fn ($person): array => [
                'name' => $person->getFullName(),
                'url' => $person->getViewURI(),
                'deceased' => $person->isDeceased(),
            ],
            PersonQuery::create()->filterById($ids)->orderById()->find($connection)->getData()
        );
    }

    private static function queries(int $id): array
    {
        return [
            'families' => FamilyQuery::create()->filterByImportBatchId($id)->orderById(),
            'people' => PersonQuery::create()->filterByImportBatchId($id)->orderById(),
            'groups' => GroupQuery::create()->filterByImportBatchId($id)->orderById(),
            'group_roles' => ListOptionQuery::create()->filterByImportBatchId($id)->orderById()->orderByOptionId(),
            'memberships' => Person2group2roleP2g2rQuery::create()->filterByImportBatchId($id)->orderByPersonId()->orderByGroupId(),
            'properties' => RecordPropertyQuery::create()->filterByImportBatchId($id)->orderByPropertyId()->orderByRecordId(),
            'attendance' => EventAttendQuery::create()->filterByImportBatchId($id)->orderByAttendId(),
            'pledges' => PledgeQuery::create()->filterByImportBatchId($id)->filterByPledgeOrPayment('Pledge')->orderById(),
            'payments' => PledgeQuery::create()->filterByImportBatchId($id)->filterByPledgeOrPayment('Payment')->orderById(),
            'funds' => DonationFundQuery::create()->filterByImportBatchId($id)->orderById(),
        ];
    }

    private static function records(int $id, ConnectionInterface $connection, bool $lock = false): array
    {
        $records = [];
        foreach (self::queries($id) as $kind => $query) {
            $records[$kind] = ($lock ? $query->lockForUpdate() : $query)->find($connection);
        }

        return $records;
    }

    private static function summary(int $id, array $records, ConnectionInterface $connection, bool $lock = false): array
    {
        $counts = [];
        $keys = [];
        foreach ($records as $kind => $rows) {
            $counts[$kind] = $rows->count();
            $keys[$kind] = $rows->getPrimaryKeys(false);
        }

        $attached = self::attached($id, $records, $connection, $lock);
        $keys['logins'] = array_map(
            static fn (array $login): array => [$login['personId'], $login['userName']],
            $attached['logins'],
        );
        $keys['custom_people'] = $attached['customPeople'];
        $keys['custom_families'] = $attached['customFamilies'];
        $keys['later_properties'] = $attached['laterProperties'];

        return [
            'counts' => $counts,
            'confirmation' => hash('sha256', json_encode([$id, $keys], JSON_THROW_ON_ERROR)),
            'attached' => [
                'logins' => array_map(
                    static fn (array $login): array => [
                        'userName' => $login['userName'],
                        'personName' => $login['personName'],
                    ],
                    $attached['logins'],
                ),
                'customValues' => count($attached['customPeople']) + count($attached['customFamilies']),
                'properties' => count($attached['laterProperties']),
            ],
        ];
    }

    /**
     * Rows that deleting these people and families removes, other than rows this batch created.
     *
     * A login is never part of an import. Custom field values have no batch id.
     * Person and family properties assigned outside the batch are deleted with their records.
     *
     * @param array<string, mixed> $records
     * @return array{
     *     logins: list<array{personId: int, userName: string, personName: string}>,
     *     customPeople: list<array{0: int, 1: string}>,
     *     customFamilies: list<array{0: int, 1: string}>,
     *     laterProperties: list<array{0: int, 1: int}>
     * }
     */
    private static function attached(int $id, array $records, ConnectionInterface $connection, bool $lock = false): array
    {
        $personIds = array_map(static fn ($personId): int => (int) $personId, $records['people']->getPrimaryKeys(false));
        $familyIds = array_map(static fn ($familyId): int => (int) $familyId, $records['families']->getPrimaryKeys(false));
        $names = [];
        foreach ($records['people'] as $person) {
            $names[(int) $person->getId()] = $person->getFullName();
        }

        $logins = [];
        if ($personIds !== []) {
            $userQuery = UserQuery::create()
                ->filterByPersonId($personIds, Criteria::IN)
                ->orderByUserName();
            if ($lock) {
                $userQuery->lockForUpdate();
            }
            foreach ($userQuery->select(['PersonId', 'UserName'])->find($connection) as $user) {
                $personId = (int) $user['PersonId'];
                $logins[] = [
                    'personId' => $personId,
                    'userName' => (string) $user['UserName'],
                    'personName' => $names[$personId] ?? '',
                ];
            }
        }

        $customFields = new CustomFieldService();
        // Parent person_per and family_fam rows are already locked FOR UPDATE in remove(),
        // and property writes lock the same parent row, so record2property_r2p needs no table-scan lock.
        $laterProperties = array_merge(
            self::laterPropertyKeys($id, PropertyService::CLASS_PERSON, $personIds, $connection),
            self::laterPropertyKeys($id, PropertyService::CLASS_FAMILY, $familyIds, $connection),
        );

        return [
            'logins' => $logins,
            'customPeople' => $customFields->storedPersonValueKeys($personIds, $connection, $lock),
            'customFamilies' => $customFields->storedFamilyValueKeys($familyIds, $connection, $lock),
            'laterProperties' => $laterProperties,
        ];
    }

    private static function laterPropertyKeys(int $batchId, string $class, array $recordIds, ConnectionInterface $connection): array
    {
        if ($recordIds === []) {
            return [];
        }

        $propertyIds = PropertyQuery::create()->filterByProClass($class)->select('ProId')->find($connection)->toArray();
        if ($propertyIds === []) {
            return [];
        }

        $query = self::outsideBatch(
            RecordPropertyQuery::create()
                ->filterByRecordId($recordIds, Criteria::IN)
                ->filterByPropertyId($propertyIds, Criteria::IN)
                ->orderByPropertyId()
                ->orderByRecordId(),
            $batchId,
        );
        $rows = $query->select(['PropertyId', 'RecordId'])->find($connection);

        $keys = [];
        foreach ($rows as $row) {
            $keys[] = [(int) $row['PropertyId'], (int) $row['RecordId']];
        }

        return $keys;
    }

    private static function assertIndependent(array $records, int $id, ConnectionInterface $connection): void
    {
        $blockers = self::blockers($records, $id, $connection);
        if ($blockers === []) {
            return;
        }

        throw new DomainException(
            gettext('Other records still use data from this import. Remove the dependent import batches or reassign those records first.')
            . ' '
            . sprintf(gettext('Still in use: %s.'), implode(', ', $blockers))
        );
    }

    /** Rows listed per blocker on the batch page; the total is always shown. */
    private const int MAX_BLOCKER_ITEMS = 50;

    /**
     * @param array<string, mixed> $records
     * @return list<string>
     */
    private static function blockers(array $records, int $id, ConnectionInterface $connection): array
    {
        $labels = [];
        foreach (self::blockerChecks($records, $id) as $check) {
            foreach ($check['queries']() as $query) {
                if ($query->exists($connection)) {
                    $labels[] = $check['type'] === 'fundraiser'
                        ? sprintf($check['label'], implode(', ', $query->orderByTitle()->find($connection)->getColumnValues('Title')))
                        : $check['label'];
                    break;
                }
            }
        }

        return $labels;
    }

    /**
     * The record details only help a person find what blocks removal. If they cannot be loaded, the
     * page still lists each kind of blocker, so the batch can be reviewed and confirmed.
     *
     * @param array<string, mixed> $records
     */
    private static function blockerDetailsOrSummary(array $records, int $id, ConnectionInterface $connection): array
    {
        try {
            return self::blockerDetails($records, $id, $connection);
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->warning('Import batch blocker details could not be loaded', ['batchId' => $id, 'exception' => $e]);
        }

        $summary = [];
        foreach (self::blockerChecks($records, $id) as $check) {
            foreach ($check['queries']() as $query) {
                if ($query->exists($connection)) {
                    $summary[$check['label']] = self::blockerWithoutItems($check, gettext('The record details could not be loaded.'));
                    break;
                }
            }
        }

        return ['records' => array_values($summary), 'batches' => []];
    }

    /**
     * A blocker shown by kind only: no record names, counts or links.
     *
     * @param array{type: string, label: string} $check
     */
    private static function blockerWithoutItems(array $check, string $help): array
    {
        return [
            'label' => $check['type'] === 'fundraiser' ? gettext('fundraisers that use these funds') : $check['label'],
            'items' => [],
            'total' => 0,
            'help' => $help,
        ];
    }

    /**
     * What stops this batch being removed, as records a person can open.
     *
     * @param array<string, mixed> $records
     * @return array{
     *     records: list<array{label: string, items: list<array{name: string, url: string}>, total: int, help: ?string}>,
     *     batches: list<array{name: string, url: string}>
     * }
     */
    private static function blockerDetails(array $records, int $id, ConnectionInterface $connection): array
    {
        $details = [];
        $batchIds = [];
        // The page is for administrators, who do not all have Finance access.
        $currentUser = AuthenticationManager::getCurrentUser();
        $canSeeGiving = $currentUser->isFinanceEnabled();
        $givingHelp = gettext('Ask someone with Finance permission to open these records.');
        // Each kind of record follows the gate of the page it links to.
        $denied = array_filter([
            'gift' => $canSeeGiving ? null : $givingHelp,
            'event' => $currentUser->canViewEvents() ? null : gettext('Ask someone with access to Events to open these records.'),
            'audience' => $currentUser->canViewEvents() ? null : gettext('Ask someone with access to Events to open these records.'),
            'eventType' => $currentUser->canManageEvents() ? null : gettext('Ask someone with Add Event permission to open these records.'),
            'group' => $currentUser->isManageGroupsEnabled() ? null : gettext('Ask someone with Manage Groups permission to open these records.'),
            'fundraiser' => SystemConfig::getBooleanValue('bEnabledFundraiser') && $currentUser->isManageFundraisersEnabled()
                ? null
                : gettext('Ask someone with access to Fundraisers to open these records.'),
        ]);
        $ministryHelp = gettext('Ask someone with access to these ministries to open these records.');
        if (!$currentUser->isVolunteerCoordinatorEnabled()) {
            $denied['ministry'] = $ministryHelp;
        }
        // Several rows can stand for one record: fund splits of a gift, or one event with several groups.
        $identity = ['gift' => 'GroupKey', 'audience' => 'EventId'];
        foreach (self::blockerChecks($records, $id) as $check) {
            $type = $check['type'];
            $rows = [];
            $keys = [];
            $total = 0;
            $withheld = 0;
            $exists = false;
            foreach ($check['queries']() as $query) {
                if (isset($denied[$type])) {
                    $exists = $exists || $query->exists($connection);

                    continue;
                }
                // A batch link says what the batch holds, so only records this user may see name one.
                if ($check['fromImports']) {
                    foreach ((clone $query)->select(['ImportBatchId'])->distinct()->find($connection) as $value) {
                        $batchId = (int) (is_array($value) ? $value['ImportBatchId'] : $value);
                        if ($batchId > 0) {
                            $batchIds[$batchId] = $batchId;
                        }
                    }
                }
                if (isset($identity[$type])) {
                    $column = $identity[$type];
                    $total += (clone $query)->select([$column])->distinct()->count($connection);
                    array_push($keys, ...(clone $query)->select([$column])->distinct()->limit(self::MAX_BLOCKER_ITEMS)->find($connection)->getData());

                    continue;
                }
                if ($type === 'ministry') {
                    $all = (clone $query)->count($connection);
                    $query = self::limitToManagedTeams($query, $currentUser);
                    $withheld += $all - (clone $query)->count($connection);
                }
                $total += (clone $query)->count($connection);
                array_push($rows, ...$query->limit(self::MAX_BLOCKER_ITEMS)->find($connection)->getData());
            }
            if (isset($denied[$type])) {
                if ($exists) {
                    $details[] = self::blockerWithoutItems($check, $denied[$type]);
                }

                continue;
            }
            if ($keys !== []) {
                $shown = array_slice(array_values(array_unique($keys)), 0, self::MAX_BLOCKER_ITEMS);
                $rows = match ($type) {
                    'gift' => PledgeQuery::create()->filterByGroupKey($shown)->find($connection)->getData(),
                    'audience' => EventAudienceQuery::create()->filterByEventId($shown)->find($connection)->getData(),
                };
            }
            if ($total === 0) {
                if ($withheld > 0) {
                    $details[] = self::blockerWithoutItems($check, $ministryHelp);
                }

                continue;
            }
            $items = self::blockerItems($type, $rows, $connection, $currentUser);
            $details[] = [
                'label' => $type === 'fundraiser'
                    ? sprintf($check['label'], implode(', ', array_column($items, 'name')))
                    : $check['label'],
                'items' => $items,
                'total' => $total,
                'help' => match (true) {
                    $withheld > 0 => $ministryHelp,
                    $type === 'email' => gettext('These emails are waiting to be sent or are being sent. Remove the batch after they have gone out. Emails that were already sent do not block removal.'),
                    default => null,
                },
            ];
        }

        $depositIds = [];
        foreach (['pledges', 'payments'] as $kind) {
            foreach ($records[$kind] as $row) {
                if ($row->getDepId()) {
                    $depositIds[(int) $row->getDepId()] = (int) $row->getDepId();
                }
            }
        }
        if ($depositIds !== []) {
            $details[] = [
                'label' => gettext('deposits that hold payments from this import'),
                'items' => $canSeeGiving ? array_values(array_map(static fn (int $depositId): array => [
                    'name' => sprintf(gettext('Deposit #%d'), $depositId),
                    'url' => SystemURLs::getRootPath() . '/finance/deposit/' . $depositId,
                ], $depositIds)) : [],
                'total' => $canSeeGiving ? count($depositIds) : 0,
                'help' => $canSeeGiving ? gettext('Move the payments out of these deposits before removing the batch.') : $givingHelp,
            ];
        }

        $batches = [];
        if ($batchIds !== []) {
            foreach (ImportBatchQuery::create()->filterById(array_values($batchIds))->orderById()->find($connection) as $batch) {
                $batches[] = [
                    'name' => $batch->getSourceFile() . ' (' . DateTimeUtils::formatDate($batch->getCreatedAt(), true) . ')',
                    'url' => SystemURLs::getRootPath() . '/admin/import/batches/' . $batch->getId(),
                ];
            }
        }

        return ['records' => $details, 'batches' => $batches];
    }

    /**
     * Narrows volunteer schedules or teams to the ones this user's ministry or team scope covers.
     */
    private static function limitToManagedTeams(ModelCriteria $query, User $user): ModelCriteria
    {
        $authorization = new VolunteerAuthorizationService();
        if ($authorization->isGlobalManager($user)) {
            return $query;
        }
        $teamIds = $authorization->getManagedTeamIds($user);

        return $query instanceof VolunteerScheduleQuery ? $query->filterByTeamId($teamIds) : $query->filterById($teamIds);
    }

    /**
     * One entry per kind of record that can hold a batch in place. Both the refusal message and the
     * batch page read this list, so they cannot disagree.
     *
     * @param array<string, mixed> $records
     * @return list<array{type: string, label: string, fromImports: bool, queries: \Closure}>
     */
    private static function blockerChecks(array $records, int $id): array
    {
        $familyIds = $records['families']->getPrimaryKeys(false);
        $personIds = $records['people']->getPrimaryKeys(false);
        $groupIds = $records['groups']->getPrimaryKeys(false);
        $fundIds = $records['funds']->getPrimaryKeys(false);
        $roleListIds = array_values(array_unique(array_column($records['group_roles']->getPrimaryKeys(false), 0)));
        $checks = [];
        $add = static function (string $type, string $label, bool $fromImports, \Closure ...$queries) use (&$checks): void {
            $checks[] = [
                'type' => $type,
                'label' => $label,
                'fromImports' => $fromImports,
                'queries' => static fn (): array => array_map(static fn (\Closure $query): ModelCriteria => $query(), $queries),
            ];
        };
        $gifts = static fn (string $type) => PledgeQuery::create()->filterByPledgeOrPayment($type);

        // Sent or failed email history cascades when a person or family is
        // deleted, but queued/sending composer emails are live work and block removal.
        if ($familyIds !== []) {
            $add('person', gettext('people in these families'), true, static fn (): ModelCriteria => self::outsideBatch(PersonQuery::create()->filterByFamId($familyIds), $id));
            $add('gift', gettext('pledges for these families'), true, static fn (): ModelCriteria => self::outsideBatch($gifts('Pledge')->filterByFamId($familyIds), $id));
            $add('gift', gettext('payments for these families'), true, static fn (): ModelCriteria => self::outsideBatch($gifts('Payment')->filterByFamId($familyIds), $id));
            $add('email', gettext('queued emails for these families'), false, static fn () => EmailLogQuery::create()->filterByFamId($familyIds)->filterByStatus(['queued', 'sending']));
        }

        if ($personIds !== []) {
            $add('membership', gettext('group memberships for these people'), true, static fn (): ModelCriteria => self::outsideBatch(Person2group2roleP2g2rQuery::create()->filterByPersonId($personIds), $id));
            $add(
                'event',
                gettext('events that list these people as a contact'),
                false,
                static fn () => EventQuery::create()->filterByPrimaryContactPersonId($personIds)->_or()->filterBySecondaryContactPersonId($personIds),
            );
            $add('email', gettext('queued emails for these people'), false, static fn () => EmailLogQuery::create()->filterByPerId($personIds)->filterByStatus(['queued', 'sending']));
        }

        if ($groupIds !== []) {
            $add('membership', gettext('group memberships in these groups'), true, static fn (): ModelCriteria => self::outsideBatch(Person2group2roleP2g2rQuery::create()->filterByGroupId($groupIds), $id));
            $add('audience', gettext('event audiences for these groups'), false, static fn () => EventAudienceQuery::create()->filterByGroupId($groupIds));
            $add('eventType', gettext('event types linked to these groups'), false, static fn () => EventTypeQuery::create()->filterByGroupId($groupIds));
            $add('ministry', gettext('volunteer schedules for these groups'), false, static fn () => VolunteerScheduleQuery::create()->filterByGroupId($groupIds));
            $add('ministry', gettext('volunteer teams for these groups'), false, static fn () => VolunteerTeamQuery::create()->filterByClassGroupId($groupIds));
        }

        if ($roleListIds !== []) {
            $add('group', gettext('groups that use these roles'), true, static fn (): ModelCriteria => self::outsideBatch(GroupQuery::create()->filterByRoleListId($roleListIds), $id));
        }

        if ($fundIds !== []) {
            $add('gift', gettext('pledges in these funds'), true, static fn (): ModelCriteria => self::outsideBatch($gifts('Pledge')->filterByFundId($fundIds), $id));
            $add('gift', gettext('payments in these funds'), true, static fn (): ModelCriteria => self::outsideBatch($gifts('Payment')->filterByFundId($fundIds), $id));
            $add('fundraiser', gettext('fundraisers that use these funds (%s)'), false, static fn () => FundRaiserQuery::create()->filterByFundId($fundIds));
        }

        return $checks;
    }

    /**
     * Names and links for blocking rows, looking related records up in bulk.
     *
     * @param list<object> $rows
     * @return list<array{name: string, url: string}>
     */
    private static function blockerItems(string $type, array $rows, ConnectionInterface $connection, User $user): array
    {
        $root = SystemURLs::getRootPath();
        $byId = static function (ModelCriteria $query, array $ids) use ($connection): array {
            $found = [];
            $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids))));
            if ($ids !== []) {
                foreach ($query->filterById($ids)->find($connection) as $record) {
                    $found[(int) $record->getId()] = $record;
                }
            }

            return $found;
        };

        $people = [];
        $families = [];
        $groups = [];
        $events = [];
        if ($type === 'membership' || $type === 'email') {
            $people = $byId(PersonQuery::create(), array_map(
                static fn ($row) => $type === 'email' ? $row->getPerId() : $row->getPersonId(),
                $rows,
            ));
        }
        // Group names belong to the Groups module.
        if ($type === 'membership' && $user->isManageGroupsEnabled()) {
            $groups = $byId(GroupQuery::create(), array_map(static fn ($row) => $row->getGroupId(), $rows));
        }
        if ($type === 'gift' || $type === 'email') {
            $families = $byId(FamilyQuery::create(), array_map(static fn ($row) => $row->getFamId(), $rows));
        }
        if ($type === 'audience') {
            $events = $byId(EventQuery::create(), array_map(static fn ($row) => $row->getEventId(), $rows));
        }

        $amounts = [];
        if ($type === 'gift') {
            foreach ($rows as $row) {
                $amounts[$row->getGroupKey()] = ($amounts[$row->getGroupKey()] ?? 0.0) + (float) $row->getAmount();
            }
        }

        $items = [];
        foreach ($rows as $row) {
            switch ($type) {
                case 'person':
                    $item = [$row->getFullName(), $row->getViewURI()];
                    break;
                case 'group':
                    $item = [$row->getName(), $row->getViewURI()];
                    break;
                case 'gift':
                    $family = $families[(int) $row->getFamId()] ?? null;
                    $item = [
                        implode(' · ', array_filter([
                            $family?->getName(),
                            DateTimeUtils::formatDate($row->getDate()),
                            CurrencyFormatter::format($amounts[$row->getGroupKey()]),
                        ])),
                        $root . '/finance/' . strtolower($row->getPledgeOrPayment()) . '/' . rawurlencode((string) $row->getGroupKey()),
                    ];
                    break;
                case 'membership':
                    $person = $people[(int) $row->getPersonId()] ?? null;
                    $group = $groups[(int) $row->getGroupId()] ?? null;
                    $item = [
                        implode(' · ', array_filter([$person?->getFullName(), $group?->getName()])),
                        $person?->getViewURI() ?? $group?->getViewURI(),
                    ];
                    break;
                case 'event':
                    $item = [$row->getTitle(), $row->getViewURI()];
                    break;
                case 'audience':
                    $event = $events[(int) $row->getEventId()] ?? null;
                    $item = [$event?->getTitle(), $event?->getViewURI()];
                    break;
                case 'eventType':
                    $item = [$row->getName(), $root . '/event/types/' . $row->getId()];
                    break;
                case 'ministry':
                    $item = [$row->getName(), $root . '/ministries/' . $row->getMinistryId()];
                    break;
                case 'fundraiser':
                    $item = [$row->getTitle(), $root . '/fundraiser/editor/' . $row->getId()];
                    break;
                case 'email':
                    $owner = $people[(int) $row->getPerId()] ?? null;
                    $family = $families[(int) $row->getFamId()] ?? null;
                    // The status, queued time and log id tell apart two messages with the same subject.
                    $item = [
                        implode(' · ', array_filter([
                            $owner?->getFullName() ?? $family?->getName(),
                            $row->getSubject(),
                            EmailLogService::statusLabel((string) $row->getStatus()),
                            DateTimeUtils::formatDate($row->getDateSent(), true),
                            '#' . $row->getId(),
                        ])),
                        // Only someone who may read the email log is sent to the matching entry.
                        $user->canReadCommunicationLog()
                            ? $root . '/admin/email/log?id=' . (int) $row->getId()
                            : ($owner?->getViewURI() ?? $family?->getViewURI()),
                    ];
                    break;
                default:
                    continue 2;
            }
            if ($item[1] !== null) {
                // Gifts and audience events are listed once each; other rows are already distinct.
                $key = in_array($type, ['gift', 'audience'], true) ? $item[1] : count($items);
                $items[$key] = ['name' => (string) $item[0], 'url' => $item[1]];
            }
        }

        return array_values($items);
    }

    private static function outsideBatch(ModelCriteria $query, int $id): ModelCriteria
    {
        return $query->combineFilters(Criteria::LOGICAL_OR)
            ->filterByImportBatchId(null, Criteria::ISNULL)
            ->filterByImportBatchId($id, Criteria::NOT_EQUAL)
            ->endCombineFilters();
    }

    private static function removeFinance(array $records, ConnectionInterface $connection): void
    {
        $audit = new FinanceAuditService();
        $removed = [];
        foreach (['pledges', 'payments'] as $kind) {
            foreach ($records[$kind] as $row) {
                if ($row->getDepId()) {
                    throw new DomainException(gettext('A payment from this import is linked to a deposit. Move it out of the deposit before removing the batch.'));
                }
                $removed[$row->getGroupKey()][] = FinanceAuditService::snapshotRow($row);
                $row->delete($connection);
            }
        }
        foreach ($removed as $key => $rows) {
            $audit->record(strtolower($rows[0]['type']) . '.delete', FinanceAuditService::ENTITY_PLEDGE_GROUP, (string) $key, $rows, null, null, $connection);
        }
        $records['funds']->delete($connection);
    }
}
