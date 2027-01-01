<?php

use ChurchCRM\Authorization\PermissionRegistry;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\UpgradeAPIService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/community-feedback', 'viewCommunityFeedback');
$app->get('/access-denied', 'viewAccessDenied');
$app->get('/releases', 'viewReleases');
$app->post('/releases/dismiss-update-notice', 'dismissUpdateNotice')->add(new CSRFMiddleware());

function viewAccessDenied(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer('templates/common/');

    $role = $request->getQueryParams()['role'] ?? '';
    $role = is_string($role) ? $role : '';
    $permissionDescription = PermissionRegistry::get($role)?->description() ?? match ($role) {
        'Admin' => gettext('Administrator privileges'),
        'Finance' => gettext('Finance access'),
        'ManageGroups' => gettext('Group management access'),
        'EditRecords' => gettext('Edit records permission'),
        'DeleteRecords' => gettext('Delete records permission'),
        'AddRecords' => gettext('Add records permission'),
        'Notes' => gettext('Notes access'),
        'AddEvent' => gettext('Add event permission'),
        'Authentication' => gettext('User authentication'),
        'ManageMinistries' => gettext('Ministry management access'),
        'VolunteerCoordinator' => gettext('Manage My Ministries access, with a ministry or team to manage'),
        'Email' => PermissionRegistry::get('email.mailto')->description(),
        'Manage places' => PermissionRegistry::get('places.manage')->description(),
        'ManageFundraisers' => PermissionRegistry::get('fundraisers.manage')->description(),
        'groups.roles.manage' => PermissionRegistry::get('groups.roles.manage')->description(),
        'people.settings.manage' => PermissionRegistry::get('people.settings.manage')->description(),
        'people.register.update' => PermissionRegistry::get('people.register.update')->description(),
        'people.register.read' => PermissionRegistry::get('people.register.read')->description(),
        'ViewEvents' => PermissionRegistry::get('events.read')->description(),
        'Staff' => gettext('User must be a staff user'),
        'PersonView' => gettext('View Person'),
        default => null,
    };

    $rootPath = SystemURLs::getRootPath();
    $issueReportPath = $rootPath . '/v2/access-denied';
    if ($permissionDescription !== null) {
        $issueReportPath .= '?role=' . rawurlencode($role);
    }

    $pageArgs = [
        'sRootPath' => $rootPath,
        'sPageTitle' => gettext('Access Denied'),
        'permissionDescription' => $permissionDescription,
        'issueReportPath' => $issueReportPath,
    ];

    return $renderer->render($response, 'access-denied.php', $pageArgs);
}

function viewCommunityFeedback(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer('templates/root/');

    $pageArgs = [
        'sRootPath'       => SystemURLs::getRootPath(),
        'sPageTitle'      => gettext('Review what we are considering'),
        'sPageSubtitle'   => gettext('What we are building comes first. Ideas that still need a vote are under that.'),
        'aBreadcrumbs'    => PageHeader::breadcrumbs([
            [gettext('Review what we are considering')],
        ]),
        'sDiscussionsUrl' => 'https://github.com/ChurchCRM/CRM/discussions',
    ];

    return $renderer->render($response, 'community-feedback.php', $pageArgs);
}

/**
 * Read-only release history for any authenticated staff member.
 * Uses the same preview data as the admin upgrade wizard.
 */
function viewReleases(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer('templates/root/');
    try {
        $preview = UpgradeAPIService::getUpgradePreview();
    } catch (\Throwable $e) {
        LoggerUtils::getAppLogger()->warning('Release history unavailable', ['error' => $e->getMessage()]);
        $preview = [
            'installedVersion' => '',
            'upgradePath' => [],
            'unavailable' => true,
        ];
    }

    return $renderer->render($response, 'releases.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext("What's New"),
        'aBreadcrumbs' => PageHeader::breadcrumbs([[gettext('Releases')]]),
        'preview' => $preview,
    ]);
}

/** Dismiss only the system-update notice until this staff session ends. */
function dismissUpdateNotice(Request $request, Response $response, array $args): Response
{
    $_SESSION['systemUpdateNoticeDismissed'] = true;
    return $response->withStatus(204);
}
