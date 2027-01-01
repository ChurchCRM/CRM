<?php

/**
 * @phpIni disable_functions=curl_init
 */

declare(strict_types=1);

use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\BackupType;
use ChurchCRM\dto\ConfigItem;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Plugin\PluginMetadata;
use ChurchCRM\Plugins\ExternalBackup\ExternalBackupPlugin;
use ChurchCRM\Service\AdminService;
use ChurchCRM\Utils\PhpCurl;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
require_once APP_ROOT . '/plugins/core/external-backup/src/ExternalBackupPlugin.php';

Assert::false(function_exists('curl_init'));

const CURL_REQUIRED = 'This needs the cURL PHP extension. Ask your web host to enable it.';

Assert::same(CURL_REQUIRED, PhpCurl::requiredMessage());

$documentRoot = sys_get_temp_dir() . '/crm-backup-curl-' . bin2hex(random_bytes(4));
foreach (['Include', 'Images/Family', 'Images/Person'] as $dir) {
    mkdir($documentRoot . '/' . $dir, 0777, true);
}
SystemURLs::init('', [], APP_ROOT);
SystemConfig::init();
SystemURLs::init('', [], $documentRoot);
$_SERVER['REDIRECT_STATUS'] = '200';

$setConfig = static function (string $name, string $value): void {
    $configs = new ReflectionProperty(SystemConfig::class, 'configs');
    $items = $configs->getValue();
    $item = new ConfigItem($name, 'text', '');
    (new ReflectionProperty(ConfigItem::class, 'value'))->setValue($item, $value);
    $items[$name] = $item;
    $configs->setValue(null, $items);
};

$configs = new ReflectionProperty(SystemConfig::class, 'configs');
$items = $configs->getValue();
$items['sDateFilenameFormat'] = new ConfigItem('sDateFilenameFormat', 'text', 'Y-m-d H:i:s');
$configs->setValue(null, $items);

$backupDirs = static function (): array {
    $dirs = glob(sys_get_temp_dir() . '/churchcrm_backup_*') ?: [];
    sort($dirs);

    return $dirs;
};

$removeDir = static function (string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
};

$discovered = new ReflectionProperty(PluginManager::class, 'discoveredPlugins');
$loaded = new ReflectionProperty(PluginManager::class, 'loadedPlugins');
$previousDiscovered = $discovered->getValue();
$previousLoaded = $loaded->getValue();

try {
    $job = new BackupJob('probe', (string) BackupType::FULL_BACKUP);
    $thrown = Assert::exception(
        static fn (): bool => $job->copyToWebDAV('https://cloud.example.test/dav/', 'user', 'secret'),
        Exception::class,
        CURL_REQUIRED,
    );
    Assert::same(CURL_REQUIRED, $thrown->getMessage());
    $temp = $_SESSION['backup_job_temp_dir'] ?? null;
    if (is_string($temp)) {
        $removeDir($temp);
    }

    $plugin = new ExternalBackupPlugin(APP_ROOT . '/plugins/core/external-backup');
    $before = $backupDirs();
    $manual = $plugin->executeManualBackup((string) BackupType::FULL_BACKUP);
    Assert::false($manual['success']);
    Assert::same(CURL_REQUIRED, $manual['message']);
    Assert::same($before, $backupDirs());

    $connection = $plugin->testConnection();
    Assert::false($connection['success']);
    Assert::same(CURL_REQUIRED, $connection['message']);

    $withSettings = $plugin->testWithSettings([]);
    Assert::false($withSettings['success']);
    Assert::same(CURL_REQUIRED, $withSettings['message']);

    $setConfig('plugin.external-backup.autoInterval', '0');
    Assert::same(CURL_REQUIRED, ExternalBackupPlugin::rejectSettingValue('autoInterval', '24'));
    $setConfig('plugin.external-backup.autoInterval', '24');
    Assert::null(ExternalBackupPlugin::rejectSettingValue('autoInterval', '24'));
    Assert::same(CURL_REQUIRED, ExternalBackupPlugin::rejectSettingValue('autoInterval', '168'));
    Assert::null(ExternalBackupPlugin::rejectSettingValue('autoInterval', '0'));
    Assert::null(ExternalBackupPlugin::rejectSettingValue('autoInterval', ''));
    Assert::null(ExternalBackupPlugin::rejectSettingValue('endpoint', 'https://cloud.example.test/dav/'));

    $metadata = PluginMetadata::fromJsonFile(APP_ROOT . '/plugins/core/external-backup/plugin.json');
    Assert::type(PluginMetadata::class, $metadata);
    $mailchimp = PluginMetadata::fromJsonFile(APP_ROOT . '/plugins/core/mailchimp/plugin.json');
    $discovered->setValue(null, [
        'external-backup' => $metadata,
        'mailchimp' => $mailchimp,
    ]);
    Assert::same(CURL_REQUIRED, PluginManager::rejectSettingValue('external-backup', 'autoInterval', '48'));
    Assert::null(PluginManager::rejectSettingValue('external-backup', 'autoInterval', '24'));
    Assert::null(PluginManager::rejectSettingValue('mailchimp', 'apiKey', 'test-us21'));
    Assert::null(PluginManager::rejectSettingValue('missing-plugin', 'autoInterval', '24'));

    $setConfig('plugin.external-backup.enabled', '1');
    $setConfig('plugin.external-backup.endpoint', 'https://cloud.example.test/dav/');
    $setConfig('plugin.external-backup.username', 'user');
    $setConfig('plugin.external-backup.password', 'secret');
    $setConfig('plugin.external-backup.autoInterval', '24');
    $setConfig('plugin.external-backup.lastBackupTimestamp', '2000-01-01 00:00:00');
    $loaded->setValue(null, ['external-backup' => $plugin]);

    Assert::same(['lastBackup' => '2000-01-01 00:00:00'], $plugin->overdueAutomaticBackup());
    $overdue = array_find(
        (new AdminService())->getSystemWarnings(),
        static fn (array $warning): bool => ($warning['id'] ?? '') === 'cloud-backup-overdue-warning'
    );
    Assert::same('cloud-backup-overdue-warning', $overdue['id']);
    Assert::same('Cloud backup is overdue', $overdue['title']);
    Assert::same('warning', $overdue['severity']);
    Assert::contains('2000-01-01 00:00:00', $overdue['desc']);
    Assert::contains('/plugins/external-backup/settings', $overdue['link']);

    $setConfig('plugin.external-backup.lastBackupTimestamp', '');
    Assert::same(['lastBackup' => ''], $plugin->overdueAutomaticBackup());
    $never = array_find(
        (new AdminService())->getSystemWarnings(),
        static fn (array $warning): bool => ($warning['id'] ?? '') === 'cloud-backup-overdue-warning'
    );
    Assert::same('Automatic cloud backups are on, and none has succeeded yet.', $never['desc']);

    $recent = (new DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');
    $setConfig('plugin.external-backup.lastBackupTimestamp', $recent);
    $setConfig('plugin.external-backup.autoInterval', '168');
    Assert::null($plugin->overdueAutomaticBackup());
    Assert::null(array_find(
        (new AdminService())->getSystemWarnings(),
        static fn (array $warning): bool => ($warning['id'] ?? '') === 'cloud-backup-overdue-warning'
    ));

    $setConfig('plugin.external-backup.lastBackupTimestamp', '2000-01-01 00:00:00');
    $setConfig('plugin.external-backup.autoInterval', '24');
    $setConfig('plugin.external-backup.enabled', '0');
    Assert::null($plugin->overdueAutomaticBackup());
    $setConfig('plugin.external-backup.enabled', '1');
    $setConfig('plugin.external-backup.autoInterval', '0');
    Assert::null($plugin->overdueAutomaticBackup());

    $setConfig('plugin.external-backup.autoInterval', '24');
    $setConfig('plugin.external-backup.lastBackupTimestamp', '');
    $before = $backupDirs();
    Assert::false($plugin->executeAutomaticBackup());
    Assert::same($before, $backupDirs());
} finally {
    $discovered->setValue(null, $previousDiscovered);
    $loaded->setValue(null, $previousLoaded);
    $removeDir($documentRoot);
}
