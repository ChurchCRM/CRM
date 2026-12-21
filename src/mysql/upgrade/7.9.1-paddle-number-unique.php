<?php

use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

// Each buyer number belongs to one buyer per fundraiser. Where an install already
// gave a number to several buyers, the first one saved keeps it and each later one
// gets a free number in that fundraiser: the next above the highest while it fits
// in pn_Num, otherwise the lowest unused from 1. Sales and purchases record the
// person, not the number, so every buyer keeps their history.
(static function (): void {
    $db = Propel::getConnection();
    $logger = LoggerUtils::getAppLogger();
    $maxNumber = 16777215; // unsigned MEDIUMINT

    if ((int) $db->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME = 'paddlenum_pn' AND INDEX_NAME = 'paddlenum_pn_fr_num_uidx'"
    )->fetchColumn()) {
        return;
    }

    $duplicates = $db->query(
        'SELECT p.pn_fr_ID FROM paddlenum_pn p
         WHERE EXISTS (SELECT 1 FROM paddlenum_pn held WHERE held.pn_fr_ID = p.pn_fr_ID
             AND held.pn_Num = p.pn_Num AND held.pn_ID < p.pn_ID)
         ORDER BY p.pn_fr_ID'
    )->fetchAll(\PDO::FETCH_COLUMN);
    $logger->info('Buyer numbers: duplicate audit', ['count' => count($duplicates)]);
    $fundraiserIds = array_values(array_unique($duplicates));

    if ($fundraiserIds !== []) {
        // The fundraiser row lock that buyer number saves take, so no save changes
        // the numbers between this read and the renumbering.
        $lock = $db->prepare('SELECT fr_ID FROM fundraiser_fr WHERE fr_ID = :fundraiserId FOR UPDATE');
        // A locking read sees the latest committed rows, not the transaction's first snapshot.
        $paddles = $db->prepare(
            'SELECT pn_ID AS paddleId, pn_fr_ID AS fundraiserId, pn_Num AS oldNumber, pn_per_ID AS personId
             FROM paddlenum_pn WHERE pn_fr_ID = :fundraiserId ORDER BY pn_ID FOR UPDATE'
        );
        $renumber = $db->prepare('UPDATE paddlenum_pn SET pn_Num = :newNumber WHERE pn_ID = :paddleId');
        $renumbered = [];
        $db->beginTransaction();
        try {
            foreach ($fundraiserIds as $fundraiserId) {
                $lock->execute([':fundraiserId' => $fundraiserId]);
                $lock->fetchAll();
                $paddles->execute([':fundraiserId' => $fundraiserId]);
                $rows = $paddles->fetchAll(\PDO::FETCH_ASSOC);

                $used = [];
                $duplicates = [];
                foreach ($rows as $row) {
                    if ($row['oldNumber'] === null) {
                        continue;
                    }
                    if (isset($used[(int) $row['oldNumber']])) {
                        $duplicates[] = $row;
                    } else {
                        $used[(int) $row['oldNumber']] = true;
                    }
                }
                if ($duplicates === []) {
                    continue;
                }

                $next = max(array_keys($used)) + 1;
                $lowest = 1;
                foreach ($duplicates as $row) {
                    if ($next <= $maxNumber) {
                        $newNumber = $next++;
                    } else {
                        while ($lowest <= $maxNumber && isset($used[$lowest])) {
                            $lowest++;
                        }
                        if ($lowest > $maxNumber) {
                            throw new \RuntimeException(sprintf(
                                'Buyer numbers: fundraiser %d has no free buyer number left for the %d buyers who share one. '
                                . 'Delete unused buyer numbers in that fundraiser, then run the upgrade again.',
                                $fundraiserId,
                                count($duplicates),
                            ));
                        }
                        $newNumber = $lowest;
                    }
                    $used[$newNumber] = true;
                    $renumbered[] = [...$row, 'newNumber' => $newNumber];
                }
            }

            foreach ($renumbered as $row) {
                $renumber->execute([':newNumber' => $row['newNumber'], ':paddleId' => $row['paddleId']]);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }

        foreach ($renumbered as $row) {
            $logger->warning('Buyer numbers: this buyer shared a buyer number and now holds a new one', $row);
        }
    }

    $db->exec('ALTER TABLE `paddlenum_pn` ADD UNIQUE KEY `paddlenum_pn_fr_num_uidx` (`pn_fr_ID`, `pn_Num`)');
})();
