<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\ChurchCRMRelease;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\NotificationService;
use ChurchCRM\Utils\VersionUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
SystemConfig::init([]);
putenv('CHURCHCRM_CONTAINER');
unset($_ENV['CHURCHCRM_CONTAINER'], $_SERVER['CHURCHCRM_CONTAINER']);
$installed = VersionUtils::getInstalledVersion();

$documentRoot = sys_get_temp_dir() . '/update-notice-' . bin2hex(random_bytes(4));
mkdir($documentRoot . '/Include/cache', 0o777, true);
copy(APP_ROOT . '/composer.json', $documentRoot . '/composer.json');
SystemURLs::init('/crm', [], $documentRoot);
$cacheFile = $documentRoot . '/Include/cache/releases.ser';
$cacheRelease = static fn (string $version): int|false => file_put_contents($cacheFile, serialize([new ChurchCRMRelease(['name' => $version])]));

$user = new class extends User {
    public bool $admin = false;
    public array $settings = [];

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    public function getSettingValue($name)
    {
        return $this->settings[$name] ?? '';
    }
};

$load = new ReflectionMethod(NotificationService::class, 'loadUpgradeNotification');
$registry = new ReflectionProperty(NotificationService::class, 'notifications');

$noticeFor = function (array $session) use ($user, $load, $registry): ?array {
    $_SESSION = $session + [
        'AuthenticationProvider' => new class($user) extends LocalAuthentication {
            public function __construct(private readonly User $user) {}

            public function getCurrentUser(): ?User
            {
                return $this->user;
            }
        },
    ];
    $registry->setValue(null, []);
    $load->invoke(null);
    $notices = NotificationService::getNotifications();

    return $notices === [] ? null : $notices[0]->jsonSerialize();
};

$newer = '999.0.0';
$support = 'Security updates and support are provided for the latest version only.';

try {
    Assert::null($noticeFor([]));

    $cacheRelease($installed);
    Assert::null($noticeFor([]));

    $cacheRelease($newer);
    $user->admin = true;
    $admin = $noticeFor([]);
    Assert::same('system-update-available', $admin['id']);
    Assert::same('/crm/admin/system/upgrade', $admin['url']);
    Assert::contains("Version $newer is available. Please upgrade your installation.", $admin['message']);
    Assert::contains($support, $admin['message']);

    $user->admin = false;
    $staff = $noticeFor([]);
    Assert::same('/crm/system/releases', $staff['url']);
    Assert::contains('Please ask your administrator to upgrade your installation.', $staff['message']);
    Assert::contains($support, $staff['message']);

    putenv('CHURCHCRM_CONTAINER=1');
    Assert::contains('Please ask your administrator to upgrade your installation.', $noticeFor([])['message']);
    $user->admin = true;
    $container = $noticeFor([]);
    Assert::same('/crm/admin/system/upgrade', $container['url']);
    Assert::contains("Version $newer is available. Pull the new image to update this container install.", $container['message']);
    Assert::contains($support, $container['message']);
    putenv('CHURCHCRM_CONTAINER');
    $user->admin = false;

    Assert::null($noticeFor(['systemUpdateNoticeDismissed' => true]));

    $user->settings[NotificationService::dismissalSettingKey('system-update-available')] = 'true';
    Assert::notSame(null, $noticeFor([]));
} finally {
    @unlink($cacheFile);
    rmdir($documentRoot . '/Include/cache');
    rmdir($documentRoot . '/Include');
    unlink($documentRoot . '/composer.json');
    rmdir($documentRoot);
}
