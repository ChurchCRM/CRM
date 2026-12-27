<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use PDO;
use Propel\Runtime\Connection\ConnectionWrapper;

final class LegacyZeroDateRepair
{
    // DATE and DATETIME columns carried by the ChurchInfo restore schema.
    private const array COLUMNS = [
        'events_event' => ['event_start', 'event_end'],
        'autopayment_aut' => ['aut_NextPayDate', 'aut_DateLastEdited'],
        'canvassdata_can' => ['can_date'],
        'deposit_dep' => ['dep_Date'],
        'donateditem_di' => ['di_EnteredDate'],
        'egive_egv' => ['egv_DateEntered', 'egv_DateLastEdited'],
        'email_recipient_pending_erp' => ['erp_failed_time'],
        'event_attend' => ['checkin_date', 'checkout_date'],
        'event_types' => ['type_defrecurDOY'],
        'family_fam' => ['fam_WeddingDate', 'fam_DateEntered', 'fam_DateLastEdited', 'fam_DateDeactivated'],
        'fundraiser_fr' => ['fr_date', 'fr_EnteredDate'],
        'istlookup_lu' => ['lu_LookupDateTime'],
        'note_nte' => ['nte_DateEntered', 'nte_DateLastEdited'],
        'person_per' => ['per_MembershipDate', 'per_DateEntered', 'per_DateLastEdited', 'per_FriendDate'],
        'pledge_plg' => ['plg_date', 'plg_DateLastEdited'],
        'register_reg' => ['reg_changedate'],
        'user_usr' => [
            'usr_LastLogin', 'usr_showSince', 'usr_CalStart', 'usr_CalEnd',
            'usr_CalNoSchool1', 'usr_CalNoSchool2', 'usr_CalNoSchool3', 'usr_CalNoSchool4',
            'usr_CalNoSchool5', 'usr_CalNoSchool6', 'usr_CalNoSchool7', 'usr_CalNoSchool8',
        ],
        'version_ver' => ['ver_date', 'ver_update_start', 'ver_update_end'],
    ];

    private const string ZERO_DATE = '^(0000-|[0-9]{4}-00-|[0-9]{4}-[0-9]{2}-00)';
    private const string STAGED_COLUMN = 'ChurchCRM zero-date repair: ';

    public static function run(ConnectionWrapper $connection): void
    {
        $tables = array_keys(self::COLUMNS);
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $statement = $connection->prepare(
            "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($placeholders) AND DATA_TYPE IN ('date', 'datetime', 'varchar')"
        );
        $statement->execute($tables);
        $schema = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$table, $column, $type, $nullable, $default, $comment]) {
            $schema[strtolower($table)][strtolower($column)] = [$type, $nullable === 'YES', $default, $comment];
        }

        foreach (self::COLUMNS as $table => $columnNames) {
            $predicates = [];
            foreach ($columnNames as $column) {
                $metadata = $schema[$table][strtolower($column)] ?? null;
                if ($metadata !== null && (self::isDateType($metadata[0]) || str_starts_with($metadata[3], self::STAGED_COLUMN))) {
                    // Compare text so strict mode never has to interpret an invalid date literal.
                    $predicates[$column] = "CAST(`$column` AS CHAR) REGEXP '" . self::ZERO_DATE . "'";
                }
            }
            if ($predicates === []) {
                continue;
            }

            $checks = array_map(static fn (string $test): string => "MAX($test)", $predicates);
            $hasZero = array_combine(array_keys($predicates), $connection->query(
                'SELECT ' . implode(', ', $checks) . " FROM `$table`"
            )->fetch(PDO::FETCH_NUM));

            $stage = [];
            $restore = [];
            $nullableTests = [];
            $stagedTests = [];
            foreach ($predicates as $column => $test) {
                [$type, $nullable, $default, $comment] = $schema[$table][strtolower($column)];
                $alreadyStaged = str_starts_with($comment, self::STAGED_COLUMN);
                $default = trim((string) $default, "'");
                $zeroDefault = preg_match('/' . self::ZERO_DATE . '/', $default);
                $defaultSql = $default === '' || $default === 'NULL' || $zeroDefault
                    ? 'NULL'
                    : $connection->quote($default);

                if ($alreadyStaged || (!$nullable && $hasZero[$column])) {
                    if ($alreadyStaged) {
                        [$type, $comment] = json_decode(substr($comment, strlen(self::STAGED_COLUMN)), true, flags: JSON_THROW_ON_ERROR);
                        if (!self::isDateType($type)) {
                            throw new \RuntimeException("Invalid temporal type for $table.$column");
                        }
                    } else {
                        // A strict table rebuild can validate temporal values. Copy dirty NOT NULL columns
                        // as text first, and retain their definitions for reruns after an interruption.
                        $marker = $connection->quote(self::STAGED_COLUMN . json_encode([$type, $comment], JSON_THROW_ON_ERROR));
                        $stage[] = "MODIFY COLUMN `$column` VARCHAR(26) CHARACTER SET ascii NULL DEFAULT $defaultSql COMMENT $marker";
                    }
                    $commentSql = $connection->quote($comment);
                    $restore[] = "MODIFY COLUMN `$column` $type NULL DEFAULT $defaultSql COMMENT $commentSql";
                    if ($hasZero[$column]) {
                        $stagedTests[$column] = $test;
                    }
                    continue;
                }
                if ($zeroDefault) {
                    $stage[] = "ALTER COLUMN `$column` DROP DEFAULT";
                }
                if ($hasZero[$column]) {
                    $nullableTests[$column] = $test;
                }
            }
            self::clearZeroDates($connection, $table, $nullableTests);
            if ($stage !== []) {
                $connection->exec("ALTER TABLE `$table` " . implode(', ', $stage));
            }
            self::clearZeroDates($connection, $table, $stagedTests);
            if ($restore !== []) {
                $connection->exec("ALTER TABLE `$table` " . implode(', ', $restore));
            }
        }
    }

    private static function isDateType(string $type): bool
    {
        return preg_match('/^(?:date|datetime(?:\([0-6]\))?)$/D', $type) === 1;
    }

    private static function clearZeroDates(ConnectionWrapper $connection, string $table, array $tests): void
    {
        if ($tests === []) {
            return;
        }
        $assignments = [];
        foreach ($tests as $column => $test) {
            $assignments[] = "`$column` = CASE WHEN $test THEN NULL ELSE `$column` END";
        }
        $connection->exec("UPDATE `$table` SET " . implode(', ', $assignments) . ' WHERE ' . implode(' OR ', $tests));
    }
}
