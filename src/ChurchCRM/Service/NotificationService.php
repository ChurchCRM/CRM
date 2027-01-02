<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\dto\Notification\UiNotification;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Remote\CentralServices;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\InstallCache;
use ChurchCRM\Utils\LoggerUtils;

/**
 * Generic notification registry.
 *
 * Remote notifications are cached install-wide (InstallCache), like the
 * release summary in ChurchCRMReleaseManager: one fetch serves every user
 * until the payload's TTL expires. Sign-in never fetches them; the first
 * read after the cache expires does.
 *
 * On every page load, Header.php calls loadSessionNotifications() which
 * hydrates the in-memory registry from both sources.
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
            self::loadOwnerNotification();
            self::loadLegacyPermissionsNotification();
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
        if ($isAdmin && UpgradeService::isContainerInstall()) {
            $message = sprintf(gettext('Version %s is available. Pull the new image to update this container install.'), $version);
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
            SystemURLs::getRootPath() . ($isAdmin ? '/admin/system/upgrade' : '/system/releases'),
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

    /** Asks administrators to choose the Owner while there is none who can sign in. */
    private static function loadOwnerNotification(): void
    {
        if (!AuthenticationManager::getCurrentUser()->isAdmin() || !(new OwnerService())->isVacant()) {
            return;
        }

        self::add(new UiNotification(
            'choose-owner',
            '',
            gettext('Choose the Owner'),
            gettext('ChurchCRM needs one person who is responsible for it.'),
            SystemURLs::getRootPath() . '/admin/system/owner',
            'warning',
            'crown',
            actionLabel: gettext('Choose the Owner'),
        ));
    }

    /** Tells administrators who still has permission switches from before roles, until nobody does. */
    private static function loadLegacyPermissionsNotification(): void
    {
        if (!AuthenticationManager::getCurrentUser()->isAdmin() || !(new AuthorizationService())->legacyFallbackEnabled()) {
            return;
        }
        $count = count((new UserService())->getLegacySwitchUserIds());
        if ($count === 0) {
            return;
        }

        // No dismissal: it is a security clean-up, and it goes away when the work is done.
        self::add(new UiNotification(
            'legacy-permissions',
            '',
            gettext('Move people to roles'),
            sprintf(ngettext('%d person still has old permissions.', '%d people still have old permissions.', $count), $count),
            SystemURLs::getRootPath() . '/admin/system/access/migrate',
            'warning',
            'user-shield',
            actionLabel: gettext('Move to roles'),
        ));
    }

    // ─── Source 2: Remote GitHub JSON (install-wide cache) ─────────────

    private const string REMOTE_CACHE = 'remote-notifications';
    private const int REMOTE_DEFAULT_TTL = 300;

    /**
     * Where remote notifications are read from. When
     * CHURCHCRM_CENTRAL_SERVICES_FIXTURES is set, a notifications.json in
     * that directory stands in for the remote file (the same fixture
     * pattern as CHURCHCRM_PLUGIN_FIXTURES for the plugin registry), so
     * the test stack makes no outbound call. Production never sets it.
     */
    public static function notificationsSource(): string
    {
        $dir = getenv('CHURCHCRM_CENTRAL_SERVICES_FIXTURES');

        return $dir !== false && is_file($dir . '/notifications.json') ? $dir . '/notifications.json' : CentralServices::NOTIFICATIONS_URL;
    }

    /**
     * Fetch notifications from the remote GitHub-hosted JSON file into the
     * install-wide cache. Called lazily on first read when the cache is
     * missing or expired — never from sign-in and never per session, so
     * two users signing in within the TTL cause one fetch. A failed fetch
     * caches an empty payload for the default TTL so a down remote host
     * is not retried on every page load. An invalid payload is cached the
     * same way.
     *
     * @return array<mixed>|null the payload, even when the cache cannot be written
     */
    public static function fetchRemoteNotifications(): ?array
    {
        $source = self::notificationsSource();
        $cached = InstallCache::get(self::REMOTE_CACHE, $source);
        if ($cached !== null) {
            return $cached;
        }
        $empty = ['TTL' => self::REMOTE_DEFAULT_TTL, 'messages' => []];

        try {
            $context = stream_context_create(['http' => ['timeout' => 5]]);
            $contents = @file_get_contents($source, false, $context);
            if ($contents === false) {
                LoggerUtils::getAppLogger()->warning('Failed to fetch remote notifications', ['url' => $source]);
                InstallCache::put(self::REMOTE_CACHE, $empty, self::REMOTE_DEFAULT_TTL, $source);

                return $empty;
            }
            $data = json_decode($contents, true);
            if (!is_array($data) || !isset($data['TTL'])) {
                InstallCache::put(self::REMOTE_CACHE, $empty, self::REMOTE_DEFAULT_TTL, $source);

                return $empty;
            }
            $ttl = is_numeric($data['TTL']) && (int) $data['TTL'] > 0 ? (int) $data['TTL'] : self::REMOTE_DEFAULT_TTL;
            if (!isset($data['messages']) || !is_array($data['messages'])) {
                $data['messages'] = [];
            }
            InstallCache::put(self::REMOTE_CACHE, $data, $ttl, $source);

            return $data;
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->warning('Error processing remote notifications', ['error' => $e->getMessage()]);
            InstallCache::put(self::REMOTE_CACHE, $empty, self::REMOTE_DEFAULT_TTL, $source);

            return $empty;
        }
    }

    /**
     * Walk cached remote messages and push version/role-matching ones into the registry.
     */
    private static function loadRemoteNotifications(): void
    {
        $cached = InstallCache::get(self::REMOTE_CACHE, self::notificationsSource());
        if ($cached === null) {
            // Legacy sessions populated before the install-wide cache still render.
            if (isset($_SESSION['SystemNotifications']->messages)) {
                $cached = ['messages' => array_map(
                    static fn ($message): array => is_object($message) ? get_object_vars($message) : (array) $message,
                    (array) $_SESSION['SystemNotifications']->messages
                )];
            } else {
                $cached = self::fetchRemoteNotifications();
            }
        }
        if ($cached === null || !isset($cached['messages']) || !is_array($cached['messages'])) {
            return;
        }

        $currentUser = AuthenticationManager::getCurrentUser();
        $installedVersion = $_SESSION['sSoftwareInstalledVersion'] ?? '';

        foreach ($cached['messages'] as $message) {
            if (is_object($message)) {
                $message = get_object_vars($message);
            }
            if (!is_array($message)) {
                continue;
            }
            $pattern = $message['targetVersionPattern'] ?? $message['targetVersion'] ?? '';
            if (!is_string($pattern)) {
                $pattern = '';
            }
            if ($pattern !== '' && !self::matchesVersionPattern($pattern, is_string($installedVersion) ? $installedVersion : '')) {
                continue;
            }
            if (!empty($message['adminOnly']) && !$currentUser->isAdmin()) {
                continue;
            }

            $id = isset($message['id']) && is_string($message['id']) ? $message['id'] : '';
            $dismissKey = self::dismissalSettingKey($id);

            self::add(new UiNotification(
                $id,
                $dismissKey,
                isset($message['title']) && is_string($message['title']) ? $message['title'] : '',
                isset($message['message']) && is_string($message['message']) ? $message['message'] : '',
                isset($message['link']) && is_string($message['link']) ? $message['link'] : '',
                isset($message['type']) && is_string($message['type']) ? $message['type'] : 'info',
                self::iconForRemote(isset($message['icon']) && is_string($message['icon']) ? $message['icon'] : ''),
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
