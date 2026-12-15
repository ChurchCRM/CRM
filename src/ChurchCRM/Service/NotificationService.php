<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Notification\UiNotification;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Remote\CentralServices;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\LoggerUtils;

/**
 * Generic notification registry.
 *
 * On login, AuthenticationManager refreshes the shared release cache and stores
 * $_SESSION['SystemNotifications'] (remote GitHub JSON fetch).
 *
 * On every page load, Header.php calls loadSessionNotifications() which
 * hydrates the in-memory registry from both sources.
 * No external HTTP calls happen in the render path.
 */
class NotificationService
{
    /** @var UiNotification[] */
    private static array $notifications = [];

    /**
     * Push a notification into the registry.
     * Automatically skips if the current user has dismissed it.
     */
    public static function add(UiNotification $notification): void
    {
        $currentUser = AuthenticationManager::getCurrentUser();

        $dismissKey = $notification->getDismissSettingKey();
        if ($notification->getId() !== 'system-update-available'
            && $dismissKey !== '' && $currentUser->getSettingValue($dismissKey) === 'true') {
            return;
        }

        self::$notifications[] = $notification;
    }

    /**
     * Return all active (non-dismissed) notifications.
     *
     * @return UiNotification[]
     */
    public static function getNotifications(): array
    {
        return self::$notifications;
    }

    public static function hasActiveNotifications(): bool
    {
        return count(self::$notifications) > 0;
    }

    public static function dismissalSettingKey(string $id): string
    {
        if ($id === '') {
            return '';
        }

        $prefix = 'notification.dismissed.';
        $key = $prefix . $id;
        // Keep existing dismissals; long remote IDs must fit user_settings.setting_name.
        return strlen($key) <= 50 ? $key : $prefix . substr(hash('sha256', $id), 0, 50 - strlen($prefix));
    }

    /**
     * Hydrate the registry from all cached notification sources.
     * Called on every page load from Header.php — reads caches only, no HTTP.
     */
    public static function loadSessionNotifications(bool $includeRemote = false): void
    {
        self::loadUpgradeNotification();
        self::loadDatabaseSupportNotification();
        if ($includeRemote) {
            self::loadRemoteNotifications();
        }
    }

    // ─── Source 1: System upgrade (shared release cache) ────────────────

    /**
     * Show the system upgrade notification to every logged-in user.
     * Only this notice is dismissed per session, not through user settings.
     */
    private static function loadUpgradeNotification(): void
    {
        if (($_SESSION['systemUpdateNoticeDismissed'] ?? false) === true) {
            return;
        }

        $update = ChurchCRMReleaseManager::getCachedUpdate();
        if ($update === null) {
            return;
        }

        $version = (string) $update;
        $isAdmin = AuthenticationManager::getCurrentUser()->isAdmin();
        $message = $isAdmin
            ? sprintf(gettext('Version %s is available. Please upgrade your installation.'), $version)
            : sprintf(gettext('Version %s is available. Please ask your administrator to upgrade your installation.'), $version);
        $container = UpgradeService::isContainerInstall();
        if ($container) {
            $message = $isAdmin
                ? sprintf(gettext('Version %s is available. Pull the new versioned image to update this container install.'), $version)
                : sprintf(gettext('Version %s is available. Please ask your administrator to update your installation.'), $version);
        }
        $message .= ' ' . gettext('Security updates and support are provided for the latest version only.');

        $details = '';
        $summary = ChurchCRMReleaseManager::getCachedReleaseSummary();
        if ($summary !== null) {
            $preview = sprintf(gettext('Releases behind: %d'), $summary['releasesBehind']);
            if ($summary['security']) {
                $preview .= ' ' . gettext('Missed releases include security fixes.');
            }
            $sections = [$preview, $message];
            foreach ($summary['releases'] as $release) {
                $sections[] = $release['version'] . "\n• " . implode("\n• ", $release['headlines']);
            }
            $message = $preview;
            $details = implode("\n\n", $sections);
        }

        $id = 'system-update-available';
        self::add(new UiNotification(
            $id,
            self::dismissalSettingKey($id),
            gettext('System Update Available'),
            $message,
            $container ? 'https://github.com/ChurchCRM/CRM/releases/latest' : SystemURLs::getRootPath() . ($isAdmin ? '/admin/system/upgrade' : '/v2/releases'),
            'warning',
            'refresh',
            details: $details,
        ));
    }

    /**
     * The database support warning for the current user, or null when the
     * database is on a supported version or the user is not an admin.
     * 'dismissed' is the current user's per-user dismissal state: while false
     * the warning shows in the notification center (Header.php) with the red
     * badge; once dismissed it no longer renders for that user. It clears for
     * everyone when the database reaches a supported version.
     *
     * @return array{id: string, title: string, message: string, dismissed: bool}|null
     */
    public static function getDatabaseSupportWarning(): ?array
    {
        $currentUser = AuthenticationManager::getCurrentUser();
        if (!$currentUser->isAdmin()) {
            return null;
        }
        $block = DatabaseVersionService::getBlockMessage();
        if ($block !== null) {
            $id = 'database-below-minimum';

            return [
                'id'        => $id,
                'title'     => gettext('Database below the minimum'),
                'message'   => $block,
                'dismissed' => $currentUser->getSettingValue(self::dismissalSettingKey($id)) === 'true',
            ];
        }
        $message = DatabaseVersionService::getSecurityRiskMessage();
        if ($message === null) {
            return null;
        }

        return [
            'id'        => 'database-out-of-support',
            'title'     => gettext('Database out of support'),
            'message'   => $message,
            'dismissed' => $currentUser->getSettingValue(self::dismissalSettingKey('database-out-of-support')) === 'true',
        ];
    }

    /**
     * Dismissible per user (#11942): the warning renders in the notification
     * center with the red badge (it is a security risk); dismissal removes it
     * for that user. It clears for everyone when the database is moved to a
     * supported version.
     */
    private static function loadDatabaseSupportNotification(): void
    {
        $warning = self::getDatabaseSupportWarning();
        if ($warning === null) {
            return;
        }

        self::add(new UiNotification(
            $warning['id'],
            self::dismissalSettingKey($warning['id']),
            $warning['title'],
            $warning['message'],
            '',
            'danger',
            'database',
        ));
    }

    // ─── Source 2: Remote GitHub JSON (session set at login) ────────────

    /**
     * Fetch notifications from the remote GitHub-hosted JSON file.
     * Called ONCE on login by AuthenticationManager — never in the render path.
     * Results are stored in $_SESSION['SystemNotifications'].
     */
    public static function fetchRemoteNotifications(): void
    {
        try {
            $url = CentralServices::NOTIFICATIONS_URL;
            // Runs inside the sign-in request, so never let a slow remote host hold up the redirect.
            $context = stream_context_create(['http' => ['timeout' => 5]]);
            $contents = @file_get_contents($url, false, $context);
            if ($contents === false) {
                LoggerUtils::getAppLogger()->warning('Failed to fetch remote notifications', ['url' => $url]);

                return;
            }
            $data = json_decode($contents, null, 512);
            if (isset($data->TTL)) {
                $_SESSION['SystemNotifications'] = $data;
            }
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning('Error processing remote notifications', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Walk cached remote messages and push version/role-matching ones into the registry.
     */
    private static function loadRemoteNotifications(): void
    {
        if (!isset($_SESSION['SystemNotifications']->messages)) {
            return;
        }

        $currentUser = AuthenticationManager::getCurrentUser();
        $installedVersion = $_SESSION['sSoftwareInstalledVersion'] ?? '';

        foreach ($_SESSION['SystemNotifications']->messages as $message) {
            $pattern = $message->targetVersionPattern ?? $message->targetVersion ?? '';
            if ($pattern !== '' && !self::matchesVersionPattern($pattern, $installedVersion)) {
                continue;
            }
            if (!empty($message->adminOnly) && !$currentUser->isAdmin()) {
                continue;
            }

            $id = $message->id ?? '';
            $dismissKey = self::dismissalSettingKey($id);

            self::add(new UiNotification(
                $id,
                $dismissKey,
                $message->title ?? '',
                $message->message ?? '',
                $message->link ?? '',
                $message->type ?? 'info',
                self::iconForRemote($message->icon ?? ''),
            ));
        }
    }

    /**
     * Remote notices name a Font Awesome icon. Names the bundled Font Awesome
     * build does not define render as an empty box, so map them to a defined
     * icon; anything unknown falls back to circle-info.
     */
    private static function iconForRemote(string $icon): string
    {
        $aliases = ['message-circle' => 'message'];
        $icon = $aliases[$icon] ?? $icon;

        return preg_match('/^[a-z0-9-]+$/', $icon) === 1 ? $icon : 'circle-info';
    }

    /**
     * Check if a version pattern matches the installed version.
     * Supports wildcards: "7.1.*" matches 7.1.x, "7.*" matches 7.x.y, "*" matches all.
     */
    private static function matchesVersionPattern(string $pattern, string $version): bool
    {
        if ($pattern === '*') {
            return true;
        }
        $regex = '/^' . str_replace(['.', '*'], ['\.', '\d+'], $pattern) . '$/';

        return (bool) preg_match($regex, $version);
    }
}
