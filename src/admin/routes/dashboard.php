<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\Service\FormerSelfServiceUserNoticeService;
use ChurchCRM\Service\MemberSignInSettingsService;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\view\PageHeader;
use ChurchCRM\Utils\RequestUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/setup', function (Request $request, Response $response) {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $personCount = PersonQuery::create()->count();
    $familyCount = FamilyQuery::create()->count();
    $dashboardUrl = DashboardLandingService::urlFor(AuthenticationManager::getCurrentUser());
    $windowOpen = InstallSetupService::isWindowOpen();
    $needsChurchSetup = InstallSetupService::needsChurchSetup();
    $flash = FlashService::take();

    return $renderer->render($response, 'setup.php', [
        'sRootPath'           => SystemURLs::getRootPath(),
        'sPageTitle'          => gettext('Set Up Your Data'),
        'sPageSubtitle'       => gettext('Get ChurchCRM ready for your church'),
        'sPageHeaderButtons'  => $needsChurchSetup ? '' : PageHeader::buttons([
            ['label' => gettext('Admin Dashboard'), 'url' => '/admin/', 'icon' => 'fa-gauge'],
            ...($windowOpen ? [[
                'label' => gettext('Finish setup'),
                'js'    => true,
                'id'    => 'finishSetup',
                'class' => 'btn-success',
                'icon'  => 'fa-flag-checkered',
                'data'  => ['dashboard-url' => $dashboardUrl],
            ]] : []),
        ]),
        'sGlobalMessage'      => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
        'needsChurchSetup'    => $needsChurchSetup,
        'demoLoaded'          => InstallSetupService::isDemoDataLoaded(),
        'givingIncomplete'    => InstallSetupService::isDemoGivingIncomplete(),
        'canMoveFromChurchInfo' => InstallSetupService::canMoveFromChurchInfo(),
        'hasExistingData'     => $personCount > 1 || $familyCount > 0,
        'personCount'         => $personCount,
        'familyCount'         => $familyCount,
        'windowOpen'          => $windowOpen,
        'dashboardUrl'        => $dashboardUrl,
        'hasTeam'             => UserQuery::create()->count() > 1,
        'financeEnabled'      => SystemConfig::getBooleanValue('bEnabledFinance'),
        'eventsEnabled'       => SystemConfig::getBooleanValue('bEnabledEvents'),
        'adminContactUrl'     => '/people/person/' . AuthenticationManager::getCurrentUser()->getId() . '/edit',
    ]);
});

// The admin dashboard and all other /admin routes require an authenticated administrator.
$app->get('/', function (Request $request, Response $response) {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $hasEmail       = SystemConfig::hasValidMailServerSettings();

    // Scheduled-task health (#9724). The timer jobs only run on a page load
    // unless the administrator has installed the cron entry, so surface it here
    // rather than letting birthday emails silently stop going out.
    $timerJobsLastRun = SystemService::getLastTimerJobsRun();


    $pageArgs = [
        'sRootPath'        => SystemURLs::getRootPath(),
        'sPageTitle'       => gettext('Admin Dashboard'),
        'sPageSubtitle'    => gettext('Manage settings, users and system health'),
        'aBreadcrumbs'     => PageHeader::breadcrumbs([
            [gettext('Admin')],
        ]),
        'timerJobsStale'       => SystemService::isTimerJobsRunStale(),
        'timerJobsStaleHours'  => SystemService::getTimerJobsStaleHours(),
        'timerJobsLastRun'     => $timerJobsLastRun?->format('Y-m-d H:i:s'),
        'timerJobsCronCommand' => '/usr/bin/php ' . SystemURLs::getDocumentRoot() . '/cli/timerjobs.php',
        'formerPortalAccounts' => (new MemberSignInSettingsService())->formerAccountsToNotify(),
        'formerUsersOffer'     => (new FormerSelfServiceUserNoticeService())->summary(),
        'hasEmail'             => $hasEmail,
        'userStats'            => (new UserService())->getUserStats(),
        'hasHttps'             => RequestUtils::isHttps(),
        'adminHasEmail'        => !empty(AuthenticationManager::getCurrentUser()->getEmail()),
        'latestRelease'        => ChurchCRMReleaseManager::checkSystemUpdateAvailable()['latestVersion']?->__toString(),
        'csrfToken'            => CSRFUtils::generateToken(),
    ];

    return $renderer->render($response, 'dashboard.php', $pageArgs);
});
