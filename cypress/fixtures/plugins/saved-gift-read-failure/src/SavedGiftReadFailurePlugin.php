<?php

namespace ChurchCRM\Plugins\SavedGiftReadFailure;

use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Utils\LoggerUtils;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Propel\Runtime\Propel;

/**
 * Once armed, the next donation.received points the request's database
 * connection at a closed port, so every later query in that request fails.
 * Armed with a failing log, error records in that request throw as well.
 */
class SavedGiftReadFailurePlugin extends AbstractPlugin
{
    public function getId(): string
    {
        return 'saved-gift-read-failure';
    }

    public function getName(): string
    {
        return 'Saved Gift Read Failure';
    }

    public function getDescription(): string
    {
        return 'Cypress fixture plugin.';
    }

    public function boot(): void
    {
        HookManager::addAction(Hooks::DONATION_RECEIVED, function (): void {
            if ($this->getConfigValue('armed') !== '1') {
                return;
            }
            $this->setConfigValue('armed', '');
            if ($this->getConfigValue('logFails') === '1') {
                $this->setConfigValue('logFails', '');
                LoggerUtils::getAppLogger()->pushHandler(new class (Level::Error) extends AbstractProcessingHandler {
                    protected function write(LogRecord $record): void
                    {
                        throw new \RuntimeException('The log file cannot be written');
                    }
                });
            }
            $manager = Propel::getServiceContainer()->getConnectionManager(PledgeTableMap::DATABASE_NAME);
            $manager->setConfiguration(['dsn' => 'mysql:host=127.0.0.1;port=1;dbname=unreachable'] + $manager->getConfiguration());
        });
    }

    public function arm(bool $logFails): void
    {
        $this->setConfigValue('logFails', $logFails ? '1' : '');
        $this->setConfigValue('armed', '1');
    }
}
