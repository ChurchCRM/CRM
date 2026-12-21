<?php

use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

// Each buyer number belongs to one buyer per fundraiser. Where an install already
// gave a number to several buyers, the first one saved keeps it and each later one
// gets the next free number in that fundraiser. Sales and purchases record the
// person, not the number, so every buyer keeps their history.
(static function (): void {
    $db = Propel::getConnection();
    $logger = LoggerUtils::getAppLogger();

    if ((int) $db->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME = 'paddlenum_pn' AND INDEX_NAME = 'paddlenum_pn_fr_num_uidx'"
    )->fetchColumn()) {
        return;
    }

    $duplicates = $db->query(
        'SELECT p.pn_ID AS paddleId, p.pn_fr_ID AS fundraiserId, p.pn_Num AS oldNumber, p.pn_per_ID AS personId
         FROM paddlenum_pn p
         WHERE EXISTS (SELECT 1 FROM paddlenum_pn held WHERE held.pn_fr_ID = p.pn_fr_ID
             AND held.pn_Num = p.pn_Num AND held.pn_ID < p.pn_ID)
         ORDER BY p.pn_fr_ID, p.pn_ID'
    )->fetchAll(\PDO::FETCH_ASSOC);
    $logger->info('Buyer numbers: duplicate audit', ['count' => count($duplicates)]);

    if ($duplicates !== []) {
        $highest = $db->prepare('SELECT MAX(pn_Num) FROM paddlenum_pn WHERE pn_fr_ID = :fundraiserId');
        $renumber = $db->prepare('UPDATE paddlenum_pn SET pn_Num = :newNumber WHERE pn_ID = :paddleId');
        $next = [];
        $db->beginTransaction();
        try {
            foreach ($duplicates as $row) {
                $fundraiserId = (int) $row['fundraiserId'];
                if (!isset($next[$fundraiserId])) {
                    $highest->execute([':fundraiserId' => $fundraiserId]);
                    $next[$fundraiserId] = (int) $highest->fetchColumn() + 1;
                }
                $renumber->execute([':newNumber' => $next[$fundraiserId], ':paddleId' => $row['paddleId']]);
                $logger->warning('Buyer numbers: this buyer shared a buyer number and now holds a new one', [
                    ...$row, 'newNumber' => $next[$fundraiserId],
                ]);
                $next[$fundraiserId]++;
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    $db->exec('ALTER TABLE `paddlenum_pn` ADD UNIQUE KEY `paddlenum_pn_fr_num_uidx` (`pn_fr_ID`, `pn_Num`)');
})();
