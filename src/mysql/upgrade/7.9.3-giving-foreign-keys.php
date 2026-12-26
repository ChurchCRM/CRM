<?php

// Run the audit before changing either table. The previous anonymous-giving migration
// establishes family 0 as NULL; every other missing parent requires a reviewed repair.
(static function ($connection): void {
    $references = [
        ['pledge_plg', 'plg_GroupKey', 'plg_FamID', 'family_fam', 'fam_ID', 'fk_plg_family'],
        ['pledge_plg', 'plg_GroupKey', 'plg_PerID', 'person_per', 'per_ID', 'fk_plg_donor'],
        ['pledge_plg', 'plg_GroupKey', 'plg_fundID', 'donationfund_fun', 'fun_ID', 'fk_plg_fund'],
        ['pledge_plg', 'plg_GroupKey', 'plg_depID', 'deposit_dep', 'dep_ID', 'fk_plg_deposit'],
        ['pledge_denominations_pdem', 'pdem_plg_GroupKey', 'plg_depID', 'deposit_dep', 'dep_ID', 'fk_pdem_deposit'],
    ];
    $blocked = false;
    $zeroFamilyExists = (bool) $connection->query('SELECT COUNT(*) FROM family_fam WHERE fam_ID = 0')->fetchColumn();
    $zeroDepositExists = (bool) $connection->query('SELECT COUNT(*) FROM deposit_dep WHERE dep_ID = 0')->fetchColumn();
    foreach ($references as [$table, $group, $column, $parent, $key]) {
        $started = hrtime(true);
        $from = "FROM `$table` c LEFT JOIN `$parent` p ON c.`$column` = p.`$key`";
        $missing = "c.`$column` IS NOT NULL AND p.`$key` IS NULL";
        $counts = $connection->query("SELECT COUNT(CASE WHEN c.`$column` = 0 THEN 1 END) AS sentinel_count,
            COUNT(CASE WHEN $missing THEN 1 END) AS dangling_count $from")->fetch(PDO::FETCH_ASSOC);
        error_log(sprintf('Giving FK audit %s.%s: %s zero IDs, %s dangling IDs (%.3fs)', $table, $column,
            $counts['sentinel_count'], $counts['dangling_count'], (hrtime(true) - $started) / 1e9));

        $needsRepair = $missing;
        if ($column === 'plg_FamID') {
            $needsRepair = $zeroFamilyExists ? "($missing) OR c.`$column` = 0" : "($missing) AND c.`$column` <> 0";
        } elseif ($table === 'pledge_plg' && $column === 'plg_depID') {
            // Legacy pledges used 0 for no deposit (as in the historical Cypress seed).
            $needsRepair = $zeroDepositExists
                ? "($missing) OR (c.`$column` = 0 AND c.plg_PledgeOrPayment = 'Pledge')"
                : "($missing) AND NOT (c.`$column` = 0 AND c.plg_PledgeOrPayment = 'Pledge')";
        }
        $groups = $connection->query("SELECT c.`$group` AS group_key, c.`$column` AS reference_id, COUNT(*) AS row_count
            $from WHERE $needsRepair GROUP BY c.`$group`, c.`$column`");
        foreach ($groups->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $blocked = true;
            // Server-local diagnostics identify records without sending giving details through telemetry.
            error_log("Giving FK repair required: $table.$column -> $parent.$key " . json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    // Automatic-payment tables were removed by the historical upgrade. These IDs are evidence.
    $historical = $connection->query('SELECT COUNT(CASE WHEN plg_aut_ID <> 0 THEN 1 END) AS payment_ids,
        COUNT(CASE WHEN plg_aut_ResultID <> 0 THEN 1 END) AS result_ids FROM pledge_plg')->fetch(PDO::FETCH_ASSOC);
    error_log(sprintf('Giving FK audit: %s rows with historical automatic-payment IDs, %s rows with historical payment result IDs; retain these values.',
        $historical['payment_ids'], $historical['result_ids']));
    $denominationGroups = $connection->query('SELECT d.pdem_plg_GroupKey AS group_key, d.plg_depID AS deposit_id, COUNT(*) AS row_count
        FROM pledge_denominations_pdem d
        WHERE NOT EXISTS (SELECT 1 FROM pledge_plg p WHERE p.plg_GroupKey = d.pdem_plg_GroupKey
            AND p.plg_PledgeOrPayment = \'Payment\' AND p.plg_depID <=> d.plg_depID)
        GROUP BY d.pdem_plg_GroupKey, d.plg_depID');
    foreach ($denominationGroups->fetchAll(PDO::FETCH_ASSOC) as $row) {
        error_log('Giving denomination review: reconcile this group and deposit against the cash-count records ' . json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE));
    }
    $denominationZero = $connection->query('SELECT COUNT(*) FROM pledge_denominations_pdem WHERE pdem_denominationID = 0')->fetchColumn();
    error_log("Giving FK audit: $denominationZero denomination rows with zero denomination ID; review against historical cash-count records.");
    $zeroDenominationGroups = $connection->query('SELECT pdem_plg_GroupKey AS group_key, plg_depID AS deposit_id, COUNT(*) AS row_count
        FROM pledge_denominations_pdem WHERE pdem_denominationID = 0 GROUP BY pdem_plg_GroupKey, plg_depID');
    foreach ($zeroDenominationGroups->fetchAll(PDO::FETCH_ASSOC) as $row) {
        error_log('Giving denomination review: verify historical denomination ID ' . json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    if ($blocked) {
        throw new RuntimeException('Giving foreign keys require repair. See the server error log for each affected group and reference. Reconcile IDs against original giving and deposit records; no giving record was changed. Then run DELETE FROM database_upgrade_progress WHERE target_version = \'7.9.3\' AND script_path = \'/mysql/upgrade/7.9.3-giving-foreign-keys.php\' and retry the upgrade.');
    }

    // Validate conversions under strict mode, including if a writer races the preflight.
    $sqlMode = $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    $foreignKeyChecks = (int) $connection->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn();
    $connection->exec('SET SESSION sql_mode = ' . $connection->quote(implode(',', array_unique(array_filter(array_merge(explode(',', $sqlMode), ['STRICT_ALL_TABLES']))))));
    $connection->exec('SET SESSION foreign_key_checks = 1');
    try {
        $started = hrtime(true);
        $normalized = $connection->exec('UPDATE pledge_plg SET plg_FamID = NULL WHERE plg_FamID = 0');
        error_log(sprintf('Giving FK migration: normalized %d anonymous family IDs (%.3fs)', $normalized, (hrtime(true) - $started) / 1e9));

        $started = hrtime(true);
        $normalized = $connection->exec("UPDATE pledge_plg SET plg_depID = NULL WHERE plg_depID = 0 AND plg_PledgeOrPayment = 'Pledge'");
        error_log(sprintf('Giving FK migration: normalized %d undeposited pledge IDs (%.3fs)', $normalized, (hrtime(true) - $started) / 1e9));

        $changes = ['pledge_plg' => [], 'pledge_denominations_pdem' => []];
        $columns = $connection->query("SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'pledge_plg' AND COLUMN_NAME IN ('plg_FamID', 'plg_fundID')")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!str_contains($columns['plg_FamID'], 'unsigned')) {
            $changes['pledge_plg'][] = 'MODIFY plg_FamID mediumint(9) unsigned DEFAULT NULL';
        }
        if (str_contains($columns['plg_fundID'], 'unsigned')) {
            $changes['pledge_plg'][] = 'MODIFY plg_fundID tinyint(3) DEFAULT NULL';
        }
        $existing = $connection->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ('pledge_plg', 'pledge_denominations_pdem')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($references as [$table, , $column, $parent, $key, $name]) {
            if (!in_array($name, $existing, true)) {
                $changes[$table][] = "ADD CONSTRAINT `$name` FOREIGN KEY (`$column`) REFERENCES `$parent` (`$key`) ON DELETE RESTRICT";
            }
        }
        foreach ($changes as $table => $clauses) {
            if ($clauses !== []) {
                $started = hrtime(true);
                $connection->exec("ALTER TABLE `$table` " . implode(', ', $clauses));
                error_log(sprintf('Giving FK migration: ALTER TABLE %s (%.3fs)', $table, (hrtime(true) - $started) / 1e9));
            }
        }
    } finally {
        $connection->exec('SET SESSION sql_mode = ' . $connection->quote($sqlMode));
        $connection->exec('SET SESSION foreign_key_checks = ' . $foreignKeyChecks);
    }
})($connection);
