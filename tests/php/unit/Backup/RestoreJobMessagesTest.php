<?php

declare(strict_types=1);

use ChurchCRM\Backup\RestoreDatabaseStatementException;
use ChurchCRM\Backup\RestoreJob;
use ChurchCRM\Backup\RestoreMissingTablesException;
use ChurchCRM\Backup\RestoreNewerBackupException;
use ChurchCRM\Backup\RestoreRolledBackException;
use ChurchCRM\Backup\RestoreTriggerCharsetException;
use ChurchCRM\Utils\SQLImportException;
use Tester\Assert;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

$job = (new ReflectionClass(RestoreJob::class))->newInstanceWithoutConstructor();
$message = static fn (Throwable $ex): string => (new ReflectionMethod(RestoreJob::class, 'getUserFacingError'))->invoke($job, $ex);

$otherDatabase = $message(new RestoreDatabaseStatementException('The dump runs USE oldchurch', RestoreDatabaseStatementException::OTHER_DATABASE, 'oldchurch', 'churchcrm'));
foreach (['"oldchurch"', '"churchcrm"', 'leave out --databases', 'Add CREATE DATABASE / USE statement', 'database was not changed'] as $words) {
    Assert::contains($words, $otherDatabase);
}
Assert::contains('leave out --add-drop-database', $message(new RestoreDatabaseStatementException('', RestoreDatabaseStatementException::REPLACES_DATABASE)));
Assert::contains('leave out --routines and --events', $message(new RestoreDatabaseStatementException('', RestoreDatabaseStatementException::ROUTINES)));
Assert::contains('PREPARE', $message(new RestoreDatabaseStatementException('', RestoreDatabaseStatementException::DYNAMIC_SQL)));

$collation = $message(new RestoreRolledBackException('Import failed', 0, new SQLImportException('CREATE DATABASE x', "SQLSTATE[HY000]: General error: 1273 Unknown collation: 'utf8mb4_0900_ai_ci'")));
Assert::contains('replace "utf8mb4_0900_ai_ci" with "utf8mb4_unicode_ci"', $collation);
Assert::contains('previous data was put back', $collation);
Assert::contains('complete ChurchCRM backup', $message(new RestoreRolledBackException('Import failed', 0, new SQLImportException('SELECT 1', 'Table missing'))));

$newer = $message(new RestoreRolledBackException('Import failed', 0, new RestoreNewerBackupException('7.9.4', '7.9.3')));
Assert::contains('backup is from ChurchCRM 7.9.4, and this server runs ChurchCRM 7.9.3', $newer);
Assert::contains('Upgrade ChurchCRM to 7.9.4 or later', $newer);

$trigger = $message(new RestoreRolledBackException('Could not set the live schema aside', 0, new RestoreTriggerCharsetException('family_cyrillic', 'cp1251')));
foreach (['"family_cyrillic"', 'character set cp1251', 'this database, not the backup file', 'database was not changed'] as $words) {
    Assert::contains($words, $trigger);
}
Assert::false(str_contains($trigger, 'complete ChurchCRM backup'));

$partial = $message(new RestoreRolledBackException('Import failed', 0, new RestoreMissingTablesException(['family_fam', 'pledge_plg'])));
Assert::match('Restore failed: the backup does not have these tables: family_fam, pledge_plg. It looks like only part of the database was exported. Your previous data was put back, so ChurchCRM works as before. Make the backup again with every table (Admin → Backup Database, or export the whole database in phpMyAdmin), then try again.', $partial);
$tables = array_map(static fn (int $n): string => "table_$n", range(1, 12));
Assert::contains('table_1, table_2, table_3, table_4, table_5, table_6, table_7, table_8, table_9, table_10 and 2 more.', $message(new RestoreRolledBackException('Import failed', 0, new RestoreMissingTablesException($tables))));
