<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\CommunityFeedbackService;
use ChurchCRM\Service\NotificationService;
use ChurchCRM\Utils\InstallCache;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$root = sys_get_temp_dir() . '/central-services-' . bin2hex(random_bytes(4));
mkdir($root, 0o777, true);
SystemURLs::init('', [], $root);

$notice = [
    'id' => 'cache-test-notice',
    'title' => 'Cache test',
    'message' => 'Served from the install-wide cache.',
    'type' => 'info',
    'icon' => '',
    'link' => '',
];
file_put_contents($root . '/notifications.json', json_encode(['TTL' => 300, 'messages' => [$notice]]));
file_put_contents($root . '/feedback.json', json_encode(['items' => [[
    'id' => 'cache-test-topic',
    'title' => 'Cache topic',
    'summary' => 'Served from the install-wide cache.',
    'category' => 'Feature Proposal',
    'discussionUrl' => 'https://github.com/ChurchCRM/CRM/discussions/123',
    'expiresAt' => null,
]]]));
putenv('CHURCHCRM_CENTRAL_SERVICES_FIXTURES=' . $root);

$user = new class extends User {
    public function isAdmin(): bool
    {
        return false;
    }

    public function getSettingValue($name)
    {
        return '';
    }
};
$_SESSION = [
    'AuthenticationProvider' => new class($user) extends LocalAuthentication {
        public function __construct(private readonly User $user)
        {
        }

        public function getCurrentUser(): ?User
        {
            return $this->user;
        }
    },
];

$load = new ReflectionMethod(NotificationService::class, 'loadRemoteNotifications');
$registry = new ReflectionProperty(NotificationService::class, 'notifications');

try {
    Assert::same($root . '/notifications.json', NotificationService::notificationsSource());
    Assert::same($root . '/feedback.json', CommunityFeedbackService::feedbackSource());

    // First read fetches the fixture into the install-wide cache; nothing is stored per session.
    NotificationService::fetchRemoteNotifications();
    Assert::true(is_file($root . '/Include/cache/remote-notifications.php'));
    Assert::false(isset($_SESSION['SystemNotifications']));
    $registry->setValue(null, []);
    $load->invoke(null);
    Assert::count(1, NotificationService::getNotifications());
    Assert::same('cache-test-notice', NotificationService::getNotifications()[0]->getId());

    // A changed remote file is not re-read within the TTL: one fetch serves every user.
    $notice['id'] = 'changed-notice';
    file_put_contents($root . '/notifications.json', json_encode(['TTL' => 300, 'messages' => [$notice]]));
    NotificationService::fetchRemoteNotifications();
    $registry->setValue(null, []);
    $load->invoke(null);
    Assert::count(1, NotificationService::getNotifications());
    Assert::same('cache-test-notice', NotificationService::getNotifications()[0]->getId());

    // An invalid payload is cached as empty, so it is not fetched again within the TTL.
    InstallCache::forget('remote-notifications');
    file_put_contents($root . '/notifications.json', 'not json');
    Assert::same([], NotificationService::fetchRemoteNotifications()['messages']);
    Assert::same([], InstallCache::get('remote-notifications', NotificationService::notificationsSource())['messages']);

    // Community feedback shares the same install-wide cache, not the session.
    $payload = CommunityFeedbackService::getPayload();
    Assert::same(1, $payload['count']);
    Assert::same('cache-test-topic', $payload['items'][0]['id']);
    Assert::true(is_file($root . '/Include/cache/community-feedback.php'));
    Assert::false(isset($_SESSION['CommunityFeedbackCache']));

    file_put_contents($root . '/feedback.json', json_encode(['items' => []]));
    Assert::same(1, CommunityFeedbackService::getPayload()['count']);

    // When Include/cache/ is unwritable, InstallCache falls back to an install-scoped temp cache.
    InstallCache::forget('remote-notifications');
    InstallCache::forget('community-feedback');
    @unlink($root . '/Include/cache/remote-notifications.php');
    @unlink($root . '/Include/cache/community-feedback.php');
    @rmdir($root . '/Include/cache');
    file_put_contents($root . '/Include/cache', 'not-a-directory');
    file_put_contents($root . '/notifications.json', json_encode(['TTL' => 300, 'messages' => [$notice]]));
    NotificationService::fetchRemoteNotifications();
    $notice['id'] = 'should-not-refetch';
    file_put_contents($root . '/notifications.json', json_encode(['TTL' => 300, 'messages' => [$notice]]));
    $registry->setValue(null, []);
    $load->invoke(null);
    Assert::same('changed-notice', NotificationService::getNotifications()[0]->getId());
    InstallCache::forget('remote-notifications');
    @unlink($root . '/Include/cache');
} finally {
    putenv('CHURCHCRM_CENTRAL_SERVICES_FIXTURES');
    unset($_ENV['CHURCHCRM_CENTRAL_SERVICES_FIXTURES'], $_SERVER['CHURCHCRM_CENTRAL_SERVICES_FIXTURES']);
    @unlink($root . '/Include/cache/remote-notifications.php');
    @unlink($root . '/Include/cache/community-feedback.php');
    @rmdir($root . '/Include/cache');
    @rmdir($root . '/Include');
    @unlink($root . '/notifications.json');
    @unlink($root . '/feedback.json');
    @rmdir($root);
}
