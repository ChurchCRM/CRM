<?php

use ChurchCRM\Service\UpgradeDataRepairRequiredException;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

(static function (): void {
    $db = Propel::getConnection();
    $logger = LoggerUtils::getAppLogger();
    $references = [
        ['person_per', 'per_ID', 'per_fam_ID', 'family_fam', 'fam_ID', 'optional'],
        ['person_custom', 'per_ID', 'per_ID', 'person_per', 'per_ID', 'custom'],
        ['family_custom', 'fam_ID', 'fam_ID', 'family_fam', 'fam_ID', 'custom'],
        ['whycame_why', 'why_ID', 'why_per_ID', 'person_per', 'per_ID', 'review'],
        ['property_pro', 'pro_ID', 'pro_prt_ID', 'propertytype_prt', 'prt_ID', 'review'],
        ['record2property_r2p', 'r2p_record_ID', 'r2p_pro_ID', 'property_pro', 'pro_ID', 'review'],
        ['user_usr', 'usr_per_ID', 'usr_per_ID', 'person_per', 'per_ID', 'review'],
        ['userconfig_ucfg', 'ucfg_id', 'ucfg_per_id', 'user_usr', 'usr_per_ID', 'preferences'],
        ['family_email_move_fem', 'fem_ID', 'fem_fam_ID', 'family_fam', 'fam_ID', 'history'],
        ['family_email_move_fem', 'fem_ID', 'fem_per_ID', 'person_per', 'per_ID', 'history'],
    ];

    $problems = [];
    $emptyCustomCleanup = [];
    foreach ($references as [$table, $id, $column, $parent, $parentId, $policy]) {
        $zeroCount = (int) $db->query("SELECT COUNT(*) FROM `$table` WHERE `$column` = 0")->fetchColumn();
        $missing = "c.`$column` IS NOT NULL AND p.`$parentId` IS NULL";
        if (in_array($policy, ['optional', 'preferences'], true)) {
            $missing .= " AND c.`$column` <> 0";
        }
        $rows = $db->query(
            "SELECT c.`$id` AS rowId, c.`$column` AS referenceId FROM `$table` c
             LEFT JOIN `$parent` p ON c.`$column` = p.`$parentId` WHERE $missing ORDER BY c.`$id`"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $logger->info('People foreign keys: reference audit', [
            'table' => $table, 'column' => $column, 'zeroCount' => $zeroCount, 'danglingCount' => count($rows),
        ]);
        $emptyCondition = null;
        if ($policy === 'custom') {
            $columns = $db->query(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME <> '$id'"
            )->fetchAll(\PDO::FETCH_COLUMN);
            $emptyCondition = implode(' AND ', array_map(static fn (string $name): string => 'c.`' . str_replace('`', '``', $name) . '` IS NULL', $columns)) ?: '1 = 1';
            $emptyCustomCleanup[] = "DELETE c FROM `$table` c LEFT JOIN `$parent` p ON c.`$column` = p.`$parentId` WHERE $missing AND $emptyCondition";
        }
        foreach ($rows as $row) {
            if ($emptyCondition !== null) {
                $check = $db->prepare("SELECT COUNT(*) FROM `$table` c WHERE c.`$id` = ? AND $emptyCondition");
                $check->execute([$row['rowId']]);
                if ((int) $check->fetchColumn() > 0) {
                    $logger->info('People foreign keys: removing empty custom field row without an owner', ['table' => $table, ...$row]);
                    continue;
                }
            }
            $message = match ($policy) {
                'history' => 'Historical email move retained; review the recorded owner if the address needs confirmation.',
                'preferences' => 'Removing the preference of a deleted login.',
                default => 'Restore the missing parent, correct the reference, or review and remove the orphan before retrying.',
            };
            if (in_array($policy, ['optional', 'review', 'custom'], true)) {
                $problems["$table.$column -> $parent.$parentId"][] = (int) $row['rowId'];
            }
            $logger->warning('People foreign keys: ' . $message, [
                'table' => $table, 'rowKey' => $id, 'referenceColumn' => $column,
                'parentTable' => $parent, 'parentKey' => $parentId, ...$row,
            ]);
        }
    }
    $negativeTypes = $db->query('SELECT prt_ID FROM propertytype_prt WHERE prt_ID < 0')->fetchAll(\PDO::FETCH_COLUMN);
    if ($negativeTypes !== []) {
        $logger->warning('People foreign keys: reassign negative property type IDs before retrying', ['ids' => $negativeTypes]);
        $problems['propertytype_prt.prt_ID < 0'] = array_map('intval', $negativeTypes);
    }
    if ($problems !== []) {
        $listed = [];
        foreach ($problems as $reference => $ids) {
            $listed[] = "$reference: " . count($ids) . ' row(s), first IDs ' . json_encode(array_slice($ids, 0, 20));
        }
        throw new UpgradeDataRepairRequiredException('People foreign keys require data repair. For each listed row, restore the missing parent, point the row at an existing record, or remove the row; the warnings above name every row. Then load any ChurchCRM page: the upgrade checks again. ' . implode(' | ', $listed));
    }
    foreach ($emptyCustomCleanup as $sql) {
        $db->exec($sql);
    }
})();
