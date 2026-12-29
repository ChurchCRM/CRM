<?php

namespace ChurchCRM\Plugins\DepositHookRecorder;

use ChurchCRM\model\ChurchCRM\Deposit;
use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;

class DepositHookRecorderPlugin extends AbstractPlugin
{
    public function getId(): string
    {
        return 'deposit-hook-recorder';
    }

    public function getName(): string
    {
        return 'Deposit Hook Recorder';
    }

    public function getDescription(): string
    {
        return 'Cypress fixture plugin.';
    }

    public function boot(): void
    {
        HookManager::addAction(Hooks::DEPOSIT_CLOSED, function (Deposit $deposit): void {
            $calls = $this->getCalls();
            $calls[] = [
                'id' => (int) $deposit->getId(),
                'closed' => (bool) $deposit->getClosed(),
                'saved' => !$deposit->isModified(),
            ];
            $this->setConfigValue('calls', json_encode($calls));
        });
    }

    public function getCalls(): array
    {
        return json_decode($this->getConfigValue('calls'), true) ?: [];
    }
}
