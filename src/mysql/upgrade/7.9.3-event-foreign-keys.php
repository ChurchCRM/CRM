<?php

use ChurchCRM\Service\UpgradeDataRepairRequiredException;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

$connection = Propel::getWriteConnection('default');
$logger = LoggerUtils::getAppLogger();

$execute = static function (string $sql) use ($connection, $logger): void {
    $start = microtime(true);
    $connection->exec($sql);
    $logger->info('Event FK migration statement', ['sql' => $sql, 'seconds' => microtime(true) - $start]);
};

// Table, column, parent table/key, delete action, nullable, supporting index.
$references = [
    ['event_attend', 'event_id', 'events_event', 'event_id', 'CASCADE', false, null],
    ['event_attend', 'person_id', 'person_per', 'per_ID', 'RESTRICT', false, 'event_attend_person_idx'],
    ['event_audience', 'event_id', 'events_event', 'event_id', 'CASCADE', false, null],
    ['event_audience', 'group_id', 'group_grp', 'grp_ID', 'CASCADE', false, 'event_audience_group_idx'],
    ['calendar_events', 'calendar_id', 'calendars', 'calendar_id', 'CASCADE', false, null],
    ['calendar_events', 'event_id', 'events_event', 'event_id', 'CASCADE', false, 'calendar_events_event_idx'],
    ['events_event', 'event_type', 'event_types', 'type_id', 'RESTRICT', true, 'events_event_type_idx'],
    ['events_event', 'location_id', 'locations', 'location_id', 'RESTRICT', true, 'events_event_location_idx'],
    ['events_event', 'primary_contact_person_id', 'person_per', 'per_ID', 'SET NULL', true, 'events_event_primary_contact_idx'],
    ['events_event', 'secondary_contact_person_id', 'person_per', 'per_ID', 'SET NULL', true, 'events_event_secondary_contact_idx'],
    ['event_types', 'type_grpid', 'group_grp', 'grp_ID', 'SET NULL', true, 'event_types_group_idx'],
    ['kioskassginment_kasm', 'kasm_kdevId', 'kioskdevice_kdev', 'kdev_ID', 'CASCADE', false, 'kiosk_assignment_device_idx'],
    ['kioskassginment_kasm', 'kasm_EventId', 'events_event', 'event_id', 'RESTRICT', true, 'kiosk_assignment_event_idx'],
    ['eventcountnames_evctnm', 'evctnm_eventtypeid', 'event_types', 'type_id', 'CASCADE', false, null],
    ['eventcounts_evtcnt', 'evtcnt_eventid', 'events_event', 'event_id', 'CASCADE', false, null],
];

// The audience cleanup commits only with a clean audit, so a refusal keeps rows an administrator may be restoring.
$connection->beginTransaction();
try {
    // An audience link has no history once either parent is gone.
    $execute('DELETE a FROM event_audience a LEFT JOIN events_event e ON a.event_id = e.event_id WHERE e.event_id IS NULL');
    $execute('DELETE a FROM event_audience a LEFT JOIN group_grp g ON a.group_id = g.grp_ID WHERE g.grp_ID IS NULL');

    // Audit every relationship before any DDL. A zero on an optional link means no parent.
    // Missing nonzero parents require a church administrator to identify the intended record.
    $problems = [];
    foreach ([...$references, ['eventcounts_evtcnt', 'evtcnt_countid', 'eventcountnames_evctnm', 'evctnm_countid', null, false, null]] as [$table, $column, $parent, $key, $action, $nullable]) {
        $join = "FROM `$table` c LEFT JOIN `$parent` p ON c.`$column` = p.`$key`";
        $missing = "c.`$column` <> 0 AND p.`$key` IS NULL";
        $auditStart = microtime(true);
        $counts = $connection->query("SELECT COUNT(CASE WHEN c.`$column` = 0 THEN 1 END) AS sentinel,
            COUNT(CASE WHEN $missing THEN 1 END) AS dangling,
            COUNT(CASE WHEN c.`$column` IS NULL THEN 1 END) AS nulls $join")->fetch(\PDO::FETCH_ASSOC);
        $logger->info("Event FK audit $table.$column", $counts + ['seconds' => microtime(true) - $auditStart]);
        if ($action === null) {
            // A deleted definition leaves its recorded count and name as history.
            if ((int) $counts['dangling'] > 0 || (int) $counts['sentinel'] > 0) {
                $snapshots = $connection->query("SELECT c.evtcnt_eventid, c.evtcnt_countid $join WHERE $missing OR c.`$column` = 0 LIMIT 20")->fetchAll(\PDO::FETCH_ASSOC);
                $logger->info('Preserving recorded counts with missing definitions', ['examples' => $snapshots]);
            }
            continue;
        }
        if ((int) $counts['dangling'] > 0 || (!$nullable && ((int) $counts['sentinel'] > 0 || (int) $counts['nulls'] > 0))) {
            $predicate = $nullable ? $missing : "($missing OR c.`$column` = 0 OR c.`$column` IS NULL)";
            $values = $connection->query("SELECT DISTINCT c.`$column` $join WHERE $predicate LIMIT 20")->fetchAll(\PDO::FETCH_COLUMN);
            $problems[] = "$table.$column -> $parent.$key: " . json_encode($counts) . '; example invalid IDs ' . json_encode($values);
        }
    }
    if ($problems !== []) {
        throw new UpgradeDataRepairRequiredException('Event foreign keys require data repair. Restore the missing parents or correct the listed references; preserve attendance and count history. Then load any ChurchCRM page: the upgrade checks again. ' . implode(' | ', $problems));
    }
    $connection->commit();
} catch (\Throwable $e) {
    $connection->rollBack();
    throw $e;
}

$columnInfo = $connection->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
$indexExists = $connection->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
$constraintExists = $connection->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');

$modifications = [];
$sentinels = [];
$constraints = [];
foreach ($references as [$table, $column, $parent, $key, $action, $nullable, $index]) {
    $constraint = "fk_{$table}_{$column}";
    $constraintExists->execute([$table, $constraint]);
    if ((int) $constraintExists->fetchColumn() > 0) {
        continue;
    }

    $columnInfo->execute([$parent, $key]);
    $parentType = $columnInfo->fetchColumn();
    $columnInfo->execute([$table, $column]);
    $child = $columnInfo->fetch(\PDO::FETCH_ASSOC);
    $nullability = $nullable ? 'YES' : 'NO';
    if ($child['COLUMN_TYPE'] !== $parentType || $child['IS_NULLABLE'] !== $nullability || !in_array($child['COLUMN_DEFAULT'], [null, 'NULL'], true)) {
        $definition = $nullable ? 'DEFAULT NULL' : 'NOT NULL';
        $modifications[$table][] = "MODIFY COLUMN `$column` $parentType $definition";
    }
    if ($nullable) {
        $sentinels[$table][] = $column;
    }

    if ($index !== null) {
        $indexExists->execute([$table, $index]);
        if ((int) $indexExists->fetchColumn() === 0) {
            $constraints[$table][] = "ADD INDEX `$index` (`$column`)";
        }
    }
    $constraints[$table][] = "ADD CONSTRAINT `$constraint` FOREIGN KEY (`$column`) REFERENCES `$parent` (`$key`) ON DELETE $action";
}

// Group alterations on each table to limit table copies and write-lock windows.
foreach ($modifications as $table => $clauses) {
    $execute("ALTER TABLE `$table` " . implode(', ', $clauses));
}
foreach ($sentinels as $table => $columns) {
    $assignments = array_map(static fn ($column) => "`$column` = NULLIF(`$column`, 0)", $columns);
    $predicates = array_map(static fn ($column) => "`$column` = 0", $columns);
    $execute("UPDATE `$table` SET " . implode(', ', $assignments) . ' WHERE ' . implode(' OR ', $predicates));
}
foreach ($constraints as $table => $clauses) {
    $execute("ALTER TABLE `$table` " . implode(', ', $clauses));
}
