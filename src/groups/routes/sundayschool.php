<?php

use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware;
use ChurchCRM\Utils\PdfResponse;
use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\KioskAssignmentQuery;
use ChurchCRM\model\ChurchCRM\Map\UserSettingTableMap;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\UserSetting;
use ChurchCRM\Service\ClassAttendanceService;
use ChurchCRM\Service\ClassListService;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Service\RecurrenceDateGenerator;
use ChurchCRM\Service\SundaySchoolService;
use ChurchCRM\Slim\Middleware\Request\Setting\SundaySchoolEnabledMiddleware;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\view\PageHeader;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/sundayschool', function (RouteCollectorProxy $group): void {

    // Redirect /groups/sundayschool to dashboard
    $group->get('', function (Request $request, Response $response) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/groups/sundayschool/dashboard')
            ->withStatus(302);
    });

    // Class ids named by ?GroupID=1,2 or, when none is named, every Sunday School class.
    $classIds = function (Request $request): array {
        $ids = array_values(array_filter(array_map(intval(...), explode(',', (string) ($request->getQueryParams()['GroupID'] ?? '')))));
        if ($ids !== []) {
            return $ids;
        }

        return array_map(intval(...), GroupQuery::create()->filterByType(4)->orderByName()->find()->getPrimaryKeys(false));
    };

    // Class list: teachers, then students with family contacts, for each class. One click, no form.
    $group->get('/reports/class-list', function (Request $request, Response $response) use ($classIds): Response {
        $viewer = AuthenticationManager::getCurrentUser();
        if (!$viewer->isManageGroupsEnabled()) {
            foreach (GroupQuery::create()->filterById($classIds($request))->find() as $requestedGroup) {
                if (!$viewer->canManageGroup($requestedGroup)) {
                    return ManageGroupOrSundaySchoolRoleAuthMiddleware::denyPage($response);
                }
            }
        }
        $pdf = (new MpdfRenderer())->renderToString('class-list', fn (): array => [
            'classes' => ClassListService::classes($classIds($request)),
            'fiscal_year' => FinancialService::formatFiscalYear(FiscalYearUtils::getCurrentFiscalYearId()),
        ]);
        $fileLabel = trim('ClassList ' . date(SystemConfig::getValue('sDateFilenameFormat')));
        return PdfResponse::create($response, $pdf, $fileLabel);
    });

    $meetingDay = static fn (array $params): string => in_array($params['MeetingDay'] ?? '', RecurrenceDateGenerator::WEEKDAYS, true)
        ? $params['MeetingDay']
        : 'Sunday';

    // Class attendance sheet: students and teachers of each chosen class against the class days of the school year.
    // Needs the group-management role of this app.
    $group->get('/reports/class-attendance', function (Request $request, Response $response) use ($meetingDay) {
        $query = $request->getQueryParams();
        $groupIds = array_slice(array_values(array_filter(array_map(intval(...), explode(',', (string) ($query['GroupID'] ?? ''))))), 0, 50);
        $first = DateTimeUtils::normalizeDate($query['FirstSunday'] ?? '');
        $last = DateTimeUtils::normalizeDate($query['LastSunday'] ?? '');
        if ($first === '' || $last === '' || $first === '1970-01-01' || $last === '1970-01-01' || $last < $first) {
            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/groups/sundayschool/reports?error=dates')
                ->withStatus(302);
        }

        $noSchool = [];
        for ($i = 1; $i <= 8; $i++) {
            $date = DateTimeUtils::normalizeDate($query['NoSchool' . $i] ?? '');
            if ($date !== '' && $date !== '1970-01-01') {
                $noSchool[] = $date;
            }
        }

        $withPictures = InputUtils::filterInt($query['pictures'] ?? '') === 1;
        $fiscalYearId = InputUtils::filterInt($query['FYID'] ?? '') ?: FiscalYearUtils::getCurrentFiscalYearId();

        $pdf = (new MpdfRenderer())->renderToString('class-attendance', function () use ($query, $groupIds, $first, $last, $noSchool, $withPictures, $fiscalYearId, $meetingDay): array {
            $sundays = ClassAttendanceService::sundays($first, $last, $noSchool, $meetingDay($query));

            return [
                'classes' => ClassAttendanceService::classes(
                    $groupIds,
                    InputUtils::filterInt($query['AllRoles'] ?? '') === 1,
                    $withPictures,
                    InputUtils::filterInt($query['ExtraStudents'] ?? ''),
                    InputUtils::filterInt($query['ExtraTeachers'] ?? '')
                ),
                'sundays' => $sundays,
                'months' => ClassAttendanceService::months($sundays),
                'widths' => ClassAttendanceService::columnWidths(count($sundays), $withPictures),
                'with_pictures' => $withPictures,
                'fiscal_year' => FinancialService::formatFiscalYear($fiscalYearId),
            ];
        }, true);

        $fileLabel = 'ClassAttendance ' . date(SystemConfig::getValue('sDateFilenameFormat'));
        return PdfResponse::create($response, $pdf, $fileLabel);
    });

    // Sunday School Dashboard
    $group->get('/dashboard', function (Request $request, Response $response): Response {
        $sundaySchoolService = new SundaySchoolService();

        try {
            $kidsWithoutClasses = $sundaySchoolService->getKidsWithoutClasses();
            $classStats         = $sundaySchoolService->getClassStats();
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('SundaySchool Dashboard: Error loading data', ['exception' => $e->getMessage()]);
            $kidsWithoutClasses = [];
            $classStats         = [];
        }

        $classes  = count($classStats);
        $teachers = 0;
        $kids     = 0;

        foreach ($classStats as $class) {
            $kids     += $class['kids'];
            $teachers += $class['teachers'];
        }

        // Batch-fetch gender/family stats in a single query instead of N+1
        try {
            $studentStats = $sundaySchoolService->getDashboardStudentStats();
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('SundaySchool Dashboard: Error loading student stats', ['exception' => $e->getMessage()]);
            $studentStats = ['maleKids' => 0, 'femaleKids' => 0, 'familyCount' => 0];
        }

        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        $pageArgs = [
            'sRootPath'          => SystemURLs::getRootPath(),
            'sPageTitle'         => gettext('Sunday School Dashboard'),
            'sPageSubtitle'      => gettext('Manage Sunday School classes, teachers, and student attendance'),
            'aBreadcrumbs'       => PageHeader::breadcrumbs([
                [gettext('Groups'), '/groups/dashboard'],
                [gettext('Sunday School')],
            ]),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Kiosk Manager'), 'url' => '/kiosk/admin', 'icon' => 'fa-tablet-screen-button'],
            ]),
            'classStats'         => $classStats,
            'kidsWithoutClasses' => $kidsWithoutClasses,
            'classes'            => $classes,
            'teachers'           => $teachers,
            'kids'               => $kids,
            'families'           => $studentStats['familyCount'],
            'maleKids'           => $studentStats['maleKids'],
            'femaleKids'         => $studentStats['femaleKids'],
            'canManageGroups'    => AuthenticationManager::getCurrentUser()->canManageSundaySchool(),
            'canManageAllGroups' => AuthenticationManager::getCurrentUser()->isManageGroupsEnabled(),
        ];

        return $renderer->render($response, 'sundayschool/dashboard.php', $pageArgs);
    });

    // Sunday School Class View
    $group->get('/class/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $sundaySchoolService = new SundaySchoolService();

        $iGroupId   = (int) $args['id'];
        $iGroupName = 'Unknown';

        $currentUser      = AuthenticationManager::getCurrentUser();
        $thisGroup = GroupQuery::create()->findPk($iGroupId);
        if ($thisGroup !== null) {
            if (!$currentUser->canManageGroup($thisGroup)) {
                return ManageGroupOrSundaySchoolRoleAuthMiddleware::denyPage($response);
            }
            $iGroupName = $thisGroup->getName();
        }

        // ---- Group metadata (properties, status, description) ---- //
        $bCanManageGroups = $currentUser->canManageSundaySchool();
        $bCanManageAllGroups = $currentUser->isManageGroupsEnabled();

        // Assigned properties (record2property_r2p, class = 'g')
        $rsAssignedRows        = [];
        $rsAssignedPropertyIds = [];
        foreach (RecordPropertyQuery::create()->filterByRecordId($iGroupId)->find() as $rec) {
            $propDef = $rec->getProperty();
            if ($propDef === null || $propDef->getProClass() !== 'g') {
                continue;
            }
            $propType = $propDef->getPropertyType();
            $rsAssignedRows[] = [
                'pro_ID'     => $rec->getPropertyId(),
                'pro_Name'   => $propDef->getProName(),
                'r2p_Value'  => $rec->getPropertyValue(),
                'pro_Prompt' => (string) $propDef->getProPrompt(),
                'active'     => $propDef->getProActive(),
                'prt_Name'   => $propType ? $propType->getPrtName() : '',
                'pro_prt_ID' => $propDef->getProPrtId(),
            ];
            $rsAssignedPropertyIds[] = $rec->getPropertyId();
        }
        usort($rsAssignedRows, fn (array $a, array $b): int => [$a['prt_Name'], $a['pro_Name']] <=> [$b['prt_Name'], $b['pro_Name']]);

        $allGroupPropertyDefs = PropertyQuery::create()->filterByProClass('g')->filterByProActive(true)->orderByProName()->find();

        // Group-specific custom properties (groupprop_master)
        $groupSpecificProps = [];
        $aPropTypes = [
            1 => gettext('True / False'), 2 => gettext('Date'), 3 => gettext('Text Field (50 char)'),
            4 => gettext('Text Field (100 char)'), 5 => gettext('Text Field (long)'), 6 => gettext('Year'),
            7 => gettext('Season'), 8 => gettext('Number'), 9 => gettext('Person from Group'),
            10 => gettext('Money'), 11 => gettext('Phone Number'), 12 => gettext('Custom Drop-Down List'),
        ];
        if ($thisGroup !== null && $thisGroup->getHasSpecialProps()) {
            $groupSpecificProps = GroupPropMasterQuery::create()
                ->filterByGrpId($iGroupId)
                ->orderByPropId()
                ->find();
        }

        // ---- Events linked to this group (via event_audience) ---- //
        $groupEvents = EventQuery::create()
            ->useEventAudienceQuery()
                ->filterByGroupId($iGroupId)
            ->endUse()
            ->orderByStart(Criteria::DESC)
            ->find();

        // Find today's active event for this group (for smart "Take Attendance" button)
        $todayStr = date('Y-m-d');
        $todayEvent = null;
        $todayEventAttendance = 0;
        foreach ($groupEvents as $evt) {
            if ((int) $evt->getInActive() === 1) {
                continue;
            }
            $evtDate = $evt->getStart() ? $evt->getStart()->format('Y-m-d') : '';
            if ($evtDate === $todayStr) {
                $todayEvent = $evt;
                $todayEventAttendance = EventAttendQuery::create()
                    ->filterByEventId($evt->getId())
                    ->filterByCheckinDate(null, Criteria::NOT_EQUAL)
                    ->count();
                break;
            }
        }

        // Pre-fetch kiosk assignments for all event IDs in one query
        $kioskEventSet = [];
        $eventIds = [];
        foreach ($groupEvents as $evt) {
            $eventIds[] = $evt->getId();
        }
        if ($eventIds !== []) {
            foreach (KioskAssignmentQuery::create()->filterByEventId($eventIds)->find() as $ka) {
                $kioskEventSet[(int) $ka->getEventId()] = true;
            }
        }

        $rsTeachers        = [];
        $thisClassChildren = [];

        try {
            $rsTeachers = $sundaySchoolService->getClassByRole($iGroupId, 'Teacher');
        } catch (Throwable $e) {
            LoggerUtils::getAppLogger()->error('SundaySchool ClassView: Error getting teachers', ['exception' => $e->getMessage()]);
        }

        try {
            $thisClassChildren = $sundaySchoolService->getKidsFullDetails($iGroupId);
        } catch (Throwable $e) {
            LoggerUtils::getAppLogger()->error('SundaySchool ClassView: Error getting kids full details', ['exception' => $e->getMessage()]);
        }

        $aHiddenColumns = array_values(array_intersect(
            UserSetting::SUNDAYSCHOOL_CLASS_COLUMNS,
            explode(',', (string) $currentUser->getSettingValue(UserSetting::SUNDAYSCHOOL_CLASS_HIDDEN_COLUMNS))
        ));

        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        $pageArgs = [
            'sRootPath'              => SystemURLs::getRootPath(),
            'sPageTitle'             => gettext('Sunday School') . ': ' . $iGroupName,
            'sPageSubtitle'          => gettext('View class roster, teacher assignments, and contact information'),
            'aBreadcrumbs'           => PageHeader::breadcrumbs([
                [gettext('Groups'), '/groups/dashboard'],
                [gettext('Sunday School'), '/groups/sundayschool/dashboard'],
                [$iGroupName, '/groups/view/' . $iGroupId],
            ]),
            'sPageHeaderButtons'     => PageHeader::buttons([
                ['label' => gettext('Group View'), 'url' => '/groups/view/' . $iGroupId, 'icon' => 'fa-users', 'adminOnly' => false],
                ['label' => gettext('Sunday School'), 'url' => '/groups/sundayschool/dashboard', 'icon' => 'fa-chalkboard-teacher', 'adminOnly' => false],
            ]),
            'iGroupId'               => $iGroupId,
            'iGroupName'             => $iGroupName,
            'thisGroup'              => $thisGroup,
            'bCanManageGroups'       => $bCanManageGroups,
            'bCanManageAllGroups'    => $bCanManageAllGroups,
            'rsAssignedRows'         => $rsAssignedRows,
            'rsAssignedPropertyIds'  => $rsAssignedPropertyIds,
            'allGroupPropertyDefs'   => $allGroupPropertyDefs,
            'groupSpecificProps'     => $groupSpecificProps,
            'aPropTypes'             => $aPropTypes,
            'groupEvents'            => $groupEvents,
            'todayEvent'             => $todayEvent,
            'todayEventAttendance'   => $todayEventAttendance,
            'kioskEventSet'          => $kioskEventSet,
            'rsTeachers'             => $rsTeachers,
            'thisClassChildren'      => $thisClassChildren,
            'aHiddenColumns'         => $aHiddenColumns,
            'canEmail'               => $currentUser->isEmailEnabled(),
            // Volunteer v2 (D23): null unless a volunteer team writes this class's teachers.
            'aTeacherLink'           => VolunteerClassLinkService::describeLink($iGroupId, $currentUser),
        ];

        return $renderer->render($response, 'sundayschool/class-view.php', $pageArgs);
    });

    // Sunday School Reports
    $group->get('/reports', function (Request $request, Response $response): Response {
        $currentUser = AuthenticationManager::getCurrentUser();

        $groups = GroupQuery::create()
            ->orderByName(Criteria::ASC)
            ->filterByType(4)
            ->find();

        $savedDate = static fn (string $name): string => DateTimeUtils::formatForDatePicker(
            DateTimeUtils::parseIsoDate($currentUser->getSettingValue($name), UserSetting::SUNDAYSCHOOL_ATTENDANCE_MIN_YEAR)
        );
        $calDates = [
            'firstSunday' => $savedDate(UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY),
            'lastSunday'  => $savedDate(UserSetting::SUNDAYSCHOOL_ATTENDANCE_LAST_SUNDAY),
        ];
        for ($i = 1; $i <= 8; $i++) {
            $calDates['noSchool' . $i] = $savedDate(UserSetting::SUNDAYSCHOOL_ATTENDANCE_NO_SCHOOL . $i);
        }

        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        $pageArgs = [
            'sRootPath'          => SystemURLs::getRootPath(),
            'sPageTitle'         => gettext('Attendance Sheet'),
            'sPageSubtitle'      => gettext('A weekly sign-in grid for the school year, one column for each class day'),
            'aBreadcrumbs'       => PageHeader::breadcrumbs([
                [gettext('Group Reports'), '/groups/reports'],
                [gettext('Attendance Sheet')],
            ]),
            'groups'             => $groups,
            'selectedGroupId'    => (int) ($request->getQueryParams()['GroupID'] ?? 0),
            'calDates'           => $calDates,
            'sDatePickerFormat'  => DateTimeUtils::datePickerFormat(),
            'weekdays'           => RecurrenceDateGenerator::WEEKDAYS,
        ];

        return $renderer->render($response, 'sundayschool/reports.php', $pageArgs);
    });

    $group->post('/reports', function (Request $request, Response $response) use ($meetingDay) {
        $post = $request->getParsedBody();
        $currentUser = AuthenticationManager::getCurrentUser();

        $iFYID = FiscalYearUtils::getCurrentFiscalYearId();

        // A non-blank value that does not parse keeps the saved date; only a blank field clears it.
        $saveDate = static function (string $name, string $raw) use ($currentUser): string {
            $raw = trim($raw);
            $date = DateTimeUtils::parseIsoDate(DateTimeUtils::normalizeDate($raw), UserSetting::SUNDAYSCHOOL_ATTENDANCE_MIN_YEAR);
            if ($raw !== '' && $date === '') {
                return DateTimeUtils::parseIsoDate($currentUser->getSettingValue($name), UserSetting::SUNDAYSCHOOL_ATTENDANCE_MIN_YEAR);
            }
            $currentUser->setSetting($name, $date);

            return $date;
        };

        $connection = Propel::getWriteConnection(UserSettingTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $dFirstSunday = $saveDate(UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY, (string) ($post['FirstSunday'] ?? ''));
            $dLastSunday = $saveDate(UserSetting::SUNDAYSCHOOL_ATTENDANCE_LAST_SUNDAY, (string) ($post['LastSunday'] ?? ''));
            for ($i = 1; $i <= 8; $i++) {
                $saveDate(UserSetting::SUNDAYSCHOOL_ATTENDANCE_NO_SCHOOL . $i, (string) ($post['NoSchool' . $i] ?? ''));
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        // Build group ID list
        $groupIds = [];
        if (!empty($post['GroupID'])) {
            foreach ($post['GroupID'] as $grp) {
                $groupIds[] = InputUtils::filterInt($grp);
            }
        }
        $aGrpID = implode(',', $groupIds);

        if ($groupIds === [] || $aGrpID === '0') {
            // Re-render form with error - redirect back to GET
            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/groups/sundayschool/reports?error=nogroup')
                ->withStatus(302);
        }

        $iExtraStudents = InputUtils::filterInt($post['ExtraStudents'] ?? '0');
        $iExtraTeachers = InputUtils::filterInt($post['ExtraTeachers'] ?? '0');

        $url = 'groups/sundayschool/reports/class-attendance?GroupID=' . $aGrpID
            . '&FYID=' . $iFYID
            . '&MeetingDay=' . $meetingDay($post)
            . '&FirstSunday=' . $dFirstSunday
            . '&LastSunday=' . $dLastSunday;
        for ($i = 1; $i <= 8; $i++) {
            $val = DateTimeUtils::normalizeDate($post['NoSchool' . $i] ?? '');
            if ($val) {
                $url .= '&NoSchool' . $i . '=' . $val;
            }
        }
        if ($iExtraStudents) {
            $url .= '&ExtraStudents=' . $iExtraStudents;
        }
        if ($iExtraTeachers) {
            $url .= '&ExtraTeachers=' . $iExtraTeachers;
        }
        RedirectUtils::redirect($url);

        return $response;
    });

})->add(new SundaySchoolEnabledMiddleware());
