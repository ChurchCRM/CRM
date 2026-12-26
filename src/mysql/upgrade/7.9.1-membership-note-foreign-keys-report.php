<?php

use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

// #13865: logs what 7.9.1-membership-note-foreign-keys.sql is about to repair, before
// it changes a row, so an administrator can review each record afterwards. Changes nothing.

(static function (): void {
    $connection = Propel::getConnection();
    $logger = LoggerUtils::getAppLogger();
    $prefix = 'Membership and note foreign keys: ';
    $rows = static fn (string $sql): array => $connection->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    $count = static fn (string $sql): int => (int) $connection->query($sql)->fetchColumn();

    $memberships = $rows(
        'SELECT m.`p2g2r_per_ID` AS person, m.`p2g2r_grp_ID` AS grp, p.`per_ID` IS NULL AS missingPerson, g.`grp_ID` IS NULL AS missingGroup
         FROM `person2group2role_p2g2r` m
         LEFT JOIN `person_per` p ON p.`per_ID` = m.`p2g2r_per_ID`
         LEFT JOIN `group_grp` g ON g.`grp_ID` = m.`p2g2r_grp_ID`
         WHERE p.`per_ID` IS NULL OR g.`grp_ID` IS NULL
         ORDER BY m.`p2g2r_grp_ID`, m.`p2g2r_per_ID`'
    );
    $notes = $rows(
        "SELECT n.`nte_ID` AS id, n.`nte_Type` AS type, n.`nte_per_ID` AS person, n.`nte_fam_ID` AS family,
                n.`nte_per_ID` <> 0 AND p.`per_ID` IS NULL AS missingPerson,
                n.`nte_fam_ID` <> 0 AND f.`fam_ID` IS NULL AS missingFamily
         FROM `note_nte` n
         LEFT JOIN `person_per` p ON p.`per_ID` = n.`nte_per_ID`
         LEFT JOIN `family_fam` f ON f.`fam_ID` = n.`nte_fam_ID`
         WHERE (n.`nte_per_ID` <> 0 AND p.`per_ID` IS NULL) OR (n.`nte_fam_ID` <> 0 AND f.`fam_ID` IS NULL)
         ORDER BY n.`nte_ID`"
    );
    $automatic = array_filter($notes, static fn (array $note): bool => in_array($note['type'], ['create', 'edit'], true));
    $kept = array_filter($notes, static fn (array $note): bool => !in_array($note['type'], ['create', 'edit'], true));

    $logger->info($prefix . 'references found before the foreign keys are added', [
        'membershipsWithMissingPerson' => count(array_filter($memberships, static fn (array $m): bool => (bool) $m['missingPerson'])),
        'membershipsWithMissingGroup' => count(array_filter($memberships, static fn (array $m): bool => (bool) $m['missingGroup'])),
        'propertyDefinitionsWithMissingGroup' => $count(
            'SELECT COUNT(*) FROM `groupprop_master` d LEFT JOIN `group_grp` g ON g.`grp_ID` = d.`grp_ID` WHERE g.`grp_ID` IS NULL'
        ),
        'notesWithPersonZero' => $count('SELECT COUNT(*) FROM `note_nte` WHERE `nte_per_ID` = 0'),
        'notesWithFamilyZero' => $count('SELECT COUNT(*) FROM `note_nte` WHERE `nte_fam_ID` = 0'),
        'notesWithNoOwner' => $count('SELECT COUNT(*) FROM `note_nte` WHERE IFNULL(`nte_per_ID`, 0) = 0 AND IFNULL(`nte_fam_ID`, 0) = 0'),
        'notesWithMissingPerson' => count(array_filter($notes, static fn (array $n): bool => (bool) $n['missingPerson'])),
        'notesWithMissingFamily' => count(array_filter($notes, static fn (array $n): bool => (bool) $n['missingFamily'])),
        'automaticNotesToRemove' => count($automatic),
        'notesToKeepWithoutOwner' => count($kept),
    ]);

    foreach ($memberships as $membership) {
        $logger->info($prefix . sprintf(
            'removing the membership of person %d in group %d: the %s no longer exists',
            $membership['person'],
            $membership['grp'],
            $membership['missingPerson'] ? 'person' : 'group',
        ));
    }

    foreach ($kept as $note) {
        foreach (['person' => 'nte_per_ID', 'family' => 'nte_fam_ID'] as $owner => $column) {
            if (!$note['missing' . ucfirst($owner)]) {
                continue;
            }
            $logger->warning($prefix . sprintf(
                'note %d (type %s) belongs to %s %d, which no longer exists. The upgrade keeps its text and clears that owner. To attach it again, run: UPDATE note_nte SET %s = <id> WHERE nte_ID = %d',
                $note['id'],
                $note['type'] ?? 'none',
                $owner,
                $note[$owner],
                $column,
                $note['id'],
            ));
        }
    }

    // Group property tables are created per group at run time and keep no foreign key.
    $tables = $connection->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME REGEXP '^groupprop_[0-9]+$'"
    )->fetchAll(\PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $groupId = (int) substr($table, strlen('groupprop_'));
        if ($count("SELECT COUNT(*) FROM `group_grp` WHERE `grp_ID` = $groupId") === 0) {
            $logger->warning($prefix . "table $table belongs to no group. Review its rows, then drop it.");
            continue;
        }
        $stale = $count(
            "SELECT COUNT(*) FROM `$table` t
             LEFT JOIN `person2group2role_p2g2r` m ON m.`p2g2r_grp_ID` = $groupId AND m.`p2g2r_per_ID` = t.`per_ID`
             LEFT JOIN `person_per` p ON p.`per_ID` = t.`per_ID`
             WHERE m.`p2g2r_per_ID` IS NULL OR p.`per_ID` IS NULL"
        );
        if ($stale > 0) {
            $logger->warning($prefix . "$table has $stale row(s) for people who are not members of group $groupId. Review them, then delete them.");
        }
    }
})();
