<?php

use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

// The code stores "no family", "no event type" and other empty optional references as NULL, and
// reads the default user settings from userconfig_default, as Install.sql creates them. A
// database from 7.9.2 or older still has 0 in those columns and the defaults as person-0 rows
// of userconfig_ucfg. This brings it to the same shape. It adds no foreign keys and never
// refuses data, so it runs on any database, and again on one it already changed.

$connection = Propel::getWriteConnection('default');
$logger = LoggerUtils::getAppLogger();

$connection->exec("CREATE TABLE IF NOT EXISTS `userconfig_default` (
  `ucfg_id` int(11) NOT NULL default '0',
  `ucfg_name` varchar(50) NOT NULL default '',
  `ucfg_value` text,
  `ucfg_type` enum('text','number','date','boolean','textarea') NOT NULL default 'text',
  `ucfg_tooltip` text NOT NULL DEFAULT (''),
  `ucfg_permission` enum('FALSE','TRUE') NOT NULL default 'FALSE',
  `ucfg_cat` varchar(20) NOT NULL default '',
  PRIMARY KEY  (`ucfg_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$copied = $connection->exec('INSERT IGNORE INTO `userconfig_default` (`ucfg_id`, `ucfg_name`, `ucfg_value`, `ucfg_type`, `ucfg_tooltip`, `ucfg_permission`, `ucfg_cat`)
    SELECT `ucfg_id`, `ucfg_name`, `ucfg_value`, `ucfg_type`, `ucfg_tooltip`, `ucfg_permission`, `ucfg_cat` FROM `userconfig_ucfg` WHERE `ucfg_per_id` = 0');
$connection->exec('DELETE FROM `userconfig_ucfg` WHERE `ucfg_per_id` = 0');
$logger->info('Legacy schema parity: default user settings', ['copied' => $copied]);

$optionalReferences = [
    'person_per' => ['per_fam_ID'],
    'note_nte' => ['nte_per_ID', 'nte_fam_ID'],
    'fundraiser_fr' => ['fr_fund_ID'],
    'donateditem_di' => ['di_donor_ID', 'di_buyer_ID'],
    'paddlenum_pn' => ['pn_per_ID'],
    'events_event' => ['event_type', 'location_id', 'primary_contact_person_id', 'secondary_contact_person_id'],
    'event_types' => ['type_grpid'],
    'kioskassginment_kasm' => ['kasm_EventId'],
];
$definition = $connection->prepare('SELECT `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT` FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?');
foreach ($optionalReferences as $table => $columns) {
    $present = [];
    $modifications = [];
    foreach ($columns as $column) {
        $definition->execute([$table, $column]);
        $current = $definition->fetch(\PDO::FETCH_ASSOC);
        if ($current === false) {
            continue;
        }
        $present[] = $column;
        if ($current['IS_NULLABLE'] !== 'YES' || !in_array($current['COLUMN_DEFAULT'], [null, 'NULL'], true)) {
            $modifications[] = "MODIFY `$column` {$current['COLUMN_TYPE']} DEFAULT NULL";
        }
    }
    if ($modifications !== []) {
        $connection->exec("ALTER TABLE `$table` " . implode(', ', $modifications));
    }
    foreach ($present as $column) {
        $cleared = $connection->exec("UPDATE `$table` SET `$column` = NULL WHERE `$column` = 0");
        $logger->info('Legacy schema parity: empty reference', ['table' => $table, 'column' => $column, 'rows' => $cleared]);
    }
}
