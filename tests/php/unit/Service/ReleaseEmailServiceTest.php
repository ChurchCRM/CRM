<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\Service\ReleaseEmailService;
use ChurchCRM\Service\TelemetryService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', ['https://example.org/crm'], APP_ROOT);
$configure = static function (array $values = []): void {
    $values += ['bEnabledEmail' => '1', 'sSMTPHost' => 'smtp.example.org', 'sChurchEmail' => 'office@example.org'];
    SystemConfig::init(array_map(static fn ($name, $value) => (new Config())->setName($name)->setValue($value), array_keys($values), $values));
};
$configure();

$service = new class () extends ReleaseEmailService {
    public ?string $state = null;
    public array $recipients = ['admin@example.org', 'other@example.org'];
    public array $sent = [];
    public bool $claimSucceeds = true;

    public function remind(string $installed, string $latest, int $now): void
    {
        parent::remind($installed, $latest, $now);
    }

    protected function readState(): ?string
    {
        return $this->state;
    }

    protected function saveState(?string $previous, array $state): bool
    {
        if (!$this->claimSucceeds || $previous !== $this->state) {
            return false;
        }
        $this->state = json_encode($state, JSON_THROW_ON_ERROR);
        return true;
    }

    protected function adminEmails(): array
    {
        return $this->recipients;
    }

    protected function send(array $recipients, string $installed, string $latest): void
    {
        $this->sent[] = [$recipients, $installed, $latest];
    }
};

$start = 1800000000;
$week = 7 * 86400;
$service->remind('7.8.0', '7.9.0', $start);
$service->remind('7.8.0', '7.9.0', $start + $week - 1);
Assert::same([], $service->sent);

$configure(['sSMTPHost' => '']);
$service->remind('7.8.0', '7.9.0', $start + $week);
Assert::same([], $service->sent);
$configure(['bEnabledEmail' => '0']);
$service->remind('7.8.0', '7.9.0', $start + $week);
Assert::same([], $service->sent);
$configure(['bSMTPAuth' => '1', 'sSMTPUser' => 'office', 'sSMTPPass' => '']);
$service->remind('7.8.0', '7.9.0', $start + $week);
Assert::same([], $service->sent);
$configure(['bReleaseUpdateEmails' => '0']);
$service->remind('7.8.0', '7.9.0', $start + $week);
Assert::same([], $service->sent);
$configure();
$service->recipients = [];
$service->remind('7.8.0', '7.9.0', $start + $week);
Assert::same([], $service->sent);
$service->recipients = ['admin@example.org', 'other@example.org'];
$service->claimSucceeds = false;
$service->remind('7.8.0', '7.9.0', $start + $week);
Assert::same([], $service->sent);
$service->claimSucceeds = true;
$service->remind('7.8.0', '7.9.0', $start + $week);
Assert::same([[$service->recipients, '7.8.0', '7.9.0']], $service->sent);
$service->remind('7.8.0', '7.9.0', $start + 2 * $week);
Assert::count(1, $service->sent);

$service->remind('7.9.0', '7.9.0', $start + 2 * $week);
Assert::count(1, $service->sent);
$service->remind('7.9.0', '7.9.1', $start + 2 * $week);
$service->remind('7.9.0', '7.9.1', $start + 3 * $week - 1);
Assert::count(1, $service->sent);
$service->remind('7.9.0', '7.9.1', $start + 3 * $week);
Assert::count(2, $service->sent);
Assert::same('7.9.1', json_decode($service->state, true)['lastEmailedVersion']);

$service->state = null;
$service->sent = [];
$service->remind('7.8.0', '7.9.0', $start);
$service->remind('7.8.0', '7.9.1', $start + $week - 1);
$service->remind('7.8.0', '7.9.1', $start + $week);
Assert::same([], $service->sent, 'a newer release starts its own seven-day waiting period');
$service->remind('7.8.0', '7.9.1', $start + 2 * $week - 1);
Assert::count(1, $service->sent);

// These entry-point guards must work without a release connection or database.
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
(new ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
foreach (['demo', 'test'] as $profile) {
    $configure(['sInstallDataProfile' => $profile]);
    Assert::same($profile, TelemetryService::installProfile());
    ReleaseEmailService::run();
}
$configure(['sSMTPHost' => '']);
Assert::same('production', TelemetryService::installProfile());
ReleaseEmailService::run();
$configure(['bReleaseUpdateEmails' => '0']);
ReleaseEmailService::run();
