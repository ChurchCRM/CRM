<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\CalendarQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\view\PageHeader;
use ChurchCRM\Volunteer\Service\VolunteerCalendarService;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /event/calendars — display the calendar page
$app->get('/calendars', function (Request $request, Response $response) {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $isAdmin  = AuthenticationManager::getCurrentUser()->isAdmin();

    $headerButtons = [
        ['label' => gettext('Calendars'), 'icon' => 'fa-layer-group', 'offcanvas' => '#calendarSidebar', 'adminOnly' => false],
        ['label' => gettext('Print'), 'icon' => 'fa-print', 'id' => 'calendarPrintLink', 'url' => '/event/calendars/print', 'adminOnly' => false],
    ];
    if ($isAdmin) {
        $headerButtons[] = ['label' => gettext('Calendar Settings'), 'icon' => 'fa-sliders', 'url' => '/admin/settings#calendarSettings', 'adminOnly' => true];
        $headerButtons[] = ['label' => gettext('Holiday Settings'), 'icon' => 'fa-calendar-days', 'url' => '/plugins/management/holidays', 'adminOnly' => true];
    }

    $siteTheme = SystemConfig::getValue('sCalendarTheme');
    $userTheme = AuthenticationManager::getCurrentUser()->getSettingValue('ui.calendar.theme');
    $calendarTheme = \ChurchCRM\Service\CalendarTheme::resolve(
        $userTheme ?: $siteTheme,
        SystemConfig::getValue('sCalendarColor')
    );

    $calendarJSArgs = [
        'isModifiable'               => AuthenticationManager::getCurrentUser()->isAddEvent(),
        'grantMinistries'            => (new VolunteerCalendarService())->grantableMinistries(AuthenticationManager::getCurrentUser()),
        'countCalendarAccessTokens'  => CalendarQuery::create()->filterByAccessToken(null, Criteria::NOT_EQUAL)->count(),
        'bEnableExternalCalendarAPI' => SystemConfig::getBooleanValue('bEnableExternalCalendarAPI'),
        'sTimeZone'                  => SystemConfig::getValue('sTimeZone'),
        'desktopDefaultView'         => SystemConfig::getValue('sCalendarDefaultView'),
        'mobileDefaultView'          => SystemConfig::getValue('sCalendarMobileDefaultView'),
        'theme'                      => $calendarTheme['theme'],
        'printView'                  => SystemConfig::getValue('sCalendarPrintView'),
        'printStyle'                 => SystemConfig::getValue('sCalendarPrintStyle'),
        'userCalendarSettings'       => [
            'view' => AuthenticationManager::getCurrentUser()->getSettingValue('ui.calendar.view'),
            'theme' => $userTheme,
            'printView' => AuthenticationManager::getCurrentUser()->getSettingValue('ui.calendar.printView'),
            'printStyle' => AuthenticationManager::getCurrentUser()->getSettingValue('ui.calendar.printStyle'),
        ],
        'strictMonth'                => SystemConfig::getBooleanValue('bCalendarStrictMonth'),
        'strictPrint'                => SystemConfig::getBooleanValue('bCalendarStrictPrint'),
    ];

    return $renderer->render($response, 'calendar.php', [
        'sRootPath'            => SystemURLs::getRootPath(),
        'sPageTitle'           => gettext('Calendar'),
        'sPageSubtitle'        => gettext('Manage events, birthdays, and anniversaries'),
        'aBreadcrumbs'         => PageHeader::breadcrumbs([
            [gettext('Calendar')],
        ]),
        'sPageHeaderButtons'   => PageHeader::buttons($headerButtons),
        'calendarTheme'        => $calendarTheme,
        'isAdmin'              => $isAdmin,
        'calendarJSArgs'       => $calendarJSArgs,
    ]);
});

// GET /event/calendars/print?month=YYYY-MM&calendars=user-1,system-0 — one month on a clean sheet.
// Without `calendars` the sheet carries every calendar the user can see.
$app->get('/calendars/print', function (Request $request, Response $response) {
    $query = $request->getQueryParams();

    $firstDay = DateTimeUtils::parseIsoDate(($query['month'] ?? '') . '-01')
        ?: DateTimeUtils::getToday()->format('Y-m-01');
    $month = new DateTimeImmutable($firstDay);

    $calendars = null;
    if (isset($query['calendars']) && is_string($query['calendars'])) {
        $calendars = array_values(preg_grep('/^(user|system)-\d+$/', explode(',', $query['calendars'])));
    }
    $view = ($query['view'] ?? '') === 'list' ? 'list' : 'grid';

    $printUrl = static function (string $targetMonth, string $targetView) use ($calendars): string {
        $params = ['month' => $targetMonth];
        if ($calendars !== null) {
            $params['calendars'] = implode(',', $calendars);
        }
        if ($targetView === 'list') {
            $params['view'] = 'list';
        }

        return SystemURLs::getRootPath() . '/event/calendars/print?' . http_build_query($params);
    };

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $calendarTheme = \ChurchCRM\Service\CalendarTheme::resolve(
        SystemConfig::getValue('sCalendarTheme'),
        SystemConfig::getValue('sCalendarColor')
    );

    return $renderer->render($response, 'calendar-print.php', [
        'sPageTitle'       => gettext('Calendar'),
        'calendarTheme'    => $calendarTheme,
        'view'             => $view,
        'gridViewUrl'      => $printUrl($month->format('Y-m'), 'grid'),
        'listViewUrl'      => $printUrl($month->format('Y-m'), 'list'),
        'previousMonthUrl' => $printUrl($month->modify('-1 month')->format('Y-m'), $view),
        'nextMonthUrl'     => $printUrl($month->modify('+1 month')->format('Y-m'), $view),
        'printArgs'        => [
            'month'     => $month->format('Y-m'),
            'calendars' => $calendars,
            'view'      => $view,
            'theme'     => $calendarTheme['theme'],
            'timeZone'  => DateTimeUtils::getConfiguredTimezone()->getName(),
            'strict'    => SystemConfig::getBooleanValue('bCalendarStrictPrint'),
        ],
    ]);
});
