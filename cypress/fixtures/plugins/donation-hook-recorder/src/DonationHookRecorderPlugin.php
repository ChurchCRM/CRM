<?php

namespace ChurchCRM\Plugins\DonationHookRecorder;

use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use Propel\Runtime\Propel;

/**
 * Records each donation hook with what the listener could see when it ran:
 * whether the write transaction was still open, and the row as another
 * database connection reads it (null when that connection cannot see it).
 * Calls are saved on that other connection, so a rolled-back save keeps them.
 */
class DonationHookRecorderPlugin extends AbstractPlugin
{
    private ?\PDO $otherConnection = null;

    public function getId(): string
    {
        return 'donation-hook-recorder';
    }

    public function getName(): string
    {
        return 'Donation Hook Recorder';
    }

    public function getDescription(): string
    {
        return 'Cypress fixture plugin.';
    }

    public function boot(): void
    {
        HookManager::addAction(Hooks::DONATION_RECEIVED, function (Pledge $row): void {
            $this->record([
                'hook' => Hooks::DONATION_RECEIVED,
                'groupKey' => $row->getGroupKey(),
                'id' => (int) $row->getId(),
                'inTransaction' => $this->inTransaction(),
                'committed' => $this->readCommitted((int) $row->getId()),
            ]);
        });
        HookManager::addAction(Hooks::GIFT_RECORDED, function (string $groupKey, array $rows): void {
            $this->record([
                'hook' => Hooks::GIFT_RECORDED,
                'groupKey' => $groupKey,
                'ids' => array_map(static fn (Pledge $row): int => (int) $row->getId(), $rows),
                'inTransaction' => $this->inTransaction(),
                'committed' => array_map(fn (Pledge $row): ?array => $this->readCommitted((int) $row->getId()), $rows),
            ]);
        });
    }

    public function getCalls(): array
    {
        return json_decode($this->getConfigValue('calls'), true) ?: [];
    }

    private function record(array $call): void
    {
        $connection = $this->otherConnection();
        $name = $this->getConfigPrefix() . 'calls';
        $connection->beginTransaction();
        $statement = $connection->prepare('SELECT cfg_value FROM config_cfg WHERE cfg_name = ? FOR UPDATE');
        $statement->execute([$name]);
        $calls = json_decode((string) $statement->fetchColumn(), true) ?: [];
        $calls[] = $call;
        $connection->prepare('INSERT INTO config_cfg (cfg_name, cfg_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE cfg_value = VALUES(cfg_value)')
            ->execute([$name, json_encode($calls)]);
        $connection->commit();
    }

    private function inTransaction(): bool
    {
        return Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME)->inTransaction();
    }

    private function otherConnection(): \PDO
    {
        if ($this->otherConnection === null) {
            $config = Propel::getServiceContainer()->getConnectionManager(PledgeTableMap::DATABASE_NAME)->getConfiguration();
            $this->otherConnection = new \PDO($config['dsn'], $config['user'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        }

        return $this->otherConnection;
    }

    private function readCommitted(int $id): ?array
    {
        $statement = $this->otherConnection()->prepare('SELECT plg_GroupKey, plg_fundID, plg_amount FROM pledge_plg WHERE plg_plgID = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['groupKey' => $row['plg_GroupKey'], 'fundId' => (int) $row['plg_fundID'], 'amount' => (float) $row['plg_amount']];
    }
}
