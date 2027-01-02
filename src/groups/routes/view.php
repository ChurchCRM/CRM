<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\VolunteerMinistryQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/view/not-found', 'viewGroupNotFound');
$app->get('/view/{groupID}', 'viewGroup');

function viewGroupNotFound(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(SystemURLs::getDocumentRoot() . '/v2/templates/common/');

    $pageArgs = [
        'sRootPath'  => SystemURLs::getRootPath(),
        'memberType' => 'Group',
        'id'         => (int) ($request->getQueryParams()['id'] ?? 0),
    ];

    return $renderer->render($response->withStatus(404), 'not-found-view.php', $pageArgs);
}

/**
 * @param array<string, mixed> $args
 */
function viewGroup(Request $request, Response $response, array $args): Response
{
    $iGroupID = (int) ($args['groupID'] ?? 0);

    if ($iGroupID < 1) {
        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/groups/dashboard');
    }

    $thisGroup = GroupQuery::create()->findOneById($iGroupID);
    if ($thisGroup === null) {
        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/groups/view/not-found?id=' . $iGroupID);
    }

    if (!AuthenticationManager::getCurrentUser()->canManageGroup($thisGroup)) {
        return ManageGroupOrSundaySchoolRoleAuthMiddleware::denyPage($response);
    }

    // ------------------------------------------------------------------ //
    // Group type name
    // ------------------------------------------------------------------ //
    if ($thisGroup->getType() > 0) {
        $groupTypeOption = ListOptionQuery::create()
            ->filterById(3)
            ->filterByOptionId($thisGroup->getType())
            ->findOne();
        $sGroupType = $groupTypeOption ? $groupTypeOption->getOptionName() : gettext('Unknown');
    } else {
        $sGroupType = gettext('Unassigned');
    }

    // ------------------------------------------------------------------ //
    // Default role name
    // ------------------------------------------------------------------ //
    $defaultRole = ListOptionQuery::create()
        ->filterById($thisGroup->getRoleListId())
        ->filterByOptionId($thisGroup->getDefaultRole())
        ->findOne();

    // ------------------------------------------------------------------ //
    // Assigned properties (record2property_r2p, class = 'g')
    // ------------------------------------------------------------------ //
    $assignedPropertyRecords = RecordPropertyQuery::create()
        ->filterByRecordId($iGroupID)
        ->find();

    $rsAssignedRows        = [];
    $rsAssignedPropertyIds = [];
    foreach ($assignedPropertyRecords as $rec) {
        $propDef = $rec->getProperty();
        if ($propDef === null || $propDef->getProClass() !== 'g') {
            continue;
        }
        $propType          = $propDef->getPropertyType();
        $rsAssignedRows[]  = [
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

    // All group property definitions (for the "Assign" dropdown)
    $allGroupPropertyDefs = PropertyQuery::create()
        ->filterByProClass('g')
        ->filterByProActive(true)
        ->orderByProName()
        ->find();

    // ------------------------------------------------------------------ //
    // Group-specific custom properties (groupprop_master)
    // ------------------------------------------------------------------ //
    $groupSpecificProps = [];
    if ($thisGroup->getHasSpecialProps()) {
        $groupSpecificProps = GroupPropMasterQuery::create()
            ->filterByGrpId($iGroupID)
            ->orderByPropId()
            ->find();
    }

    // Hardcoded type-ID → label map (mirrors Functions.php $aPropTypes)
    $aPropTypes = [
        1  => gettext('True / False'),
        2  => gettext('Date'),
        3  => gettext('Text Field (50 char)'),
        4  => gettext('Text Field (100 char)'),
        5  => gettext('Text Field (long)'),
        6  => gettext('Year'),
        7  => gettext('Season'),
        8  => gettext('Number'),
        9  => gettext('Person from Group'),
        10 => gettext('Money'),
        11 => gettext('Phone Number'),
        12 => gettext('Custom Drop-Down List'),
    ];

    // ------------------------------------------------------------------ //
    // Permissions
    // ------------------------------------------------------------------ //
    $currentUser      = AuthenticationManager::getCurrentUser();
    $bCanManageGroups = $currentUser->isManageGroupsEnabled();
    $bEmailEnabled    = $currentUser->isEmailEnabled();

    // ------------------------------------------------------------------ //
    // Volunteer v2 (D19): is this group a ministry's volunteer pool?
    //
    // The group stays fully visible and its MEMBERSHIP stays fully editable here —
    // adding and removing people is the Groups module's job whoever owns the group.
    // What moves to the ministry is the group's own identity: its name, its type and
    // its existence, which the API answers 409 for. The banner and the disabled
    // controls below are the screen saying so before the click rather than after.
    // ------------------------------------------------------------------ //
    $iMinistryId    = $thisGroup->getMinistryId() === null ? 0 : (int) $thisGroup->getMinistryId();
    $sMinistryName  = '';
    if ($iMinistryId > 0) {
        $ministry      = VolunteerMinistryQuery::create()->findPk($iMinistryId);
        $sMinistryName = $ministry === null ? '' : (string) $ministry->getName();
    }
    $bIsMinistryPool = $iMinistryId > 0;

    // ------------------------------------------------------------------ //
    // Flash message from the previous request (e.g. cart-to-group success)
    // ------------------------------------------------------------------ //
    $sGlobalMessage      = '';
    $sGlobalMessageClass = 'success';
    $flash = FlashService::take();
    if ($flash !== null) {
        $sGlobalMessage      = $flash['message'];
        $sGlobalMessageClass = $flash['class'];
        // Include/Footer.php interpolates these values directly into a JS
        // double-quoted string literal:
        //   showGlobalMessage("... $sGlobalMessage ...", "... $sGlobalMessageClass ...")
        // json_encode() escapes backslashes, double-quotes, newlines, and all
        // other JS-unsafe characters.  substr(..., 1, -1) removes the surrounding
        // JSON double-quote characters that json_encode() always adds.
        // Note: do NOT include PHP close-tags in // comments — a closing
        // tag ends the PHP block even when inside a single-line comment.
        // JSON_INVALID_UTF8_SUBSTITUTE replaces invalid byte sequences with U+FFFD
        // instead of letting json_encode() return false, which would cause a
        // fatal TypeError in substr() on PHP 8.1+.
        // JSON_UNESCAPED_UNICODE is intentionally omitted: U+2028 (LINE SEPARATOR)
        // and U+2029 (PARAGRAPH SEPARATOR) are ECMAScript line-terminators that
        // are illegal inside a JS string literal; leaving them as \uXXXX escapes
        // is safe and JS decodes them identically.
        $flags               = JSON_INVALID_UTF8_SUBSTITUTE;
        $sGlobalMessage      = substr(json_encode($sGlobalMessage,      $flags), 1, -1);
        $sGlobalMessageClass = substr(json_encode($sGlobalMessageClass, $flags), 1, -1);
    }

    // ------------------------------------------------------------------ //
    // Page header
    // ------------------------------------------------------------------ //
    $sPageTitle    = gettext('Group View') . ' : ' . InputUtils::escapeHTML($thisGroup->getName());
    $sPageSubtitle = gettext('View group members, roles, and properties');
    $aBreadcrumbs  = PageHeader::breadcrumbs([
        [gettext('Groups'), '/groups/dashboard'],
        [InputUtils::escapeHTML($thisGroup->getName())],
    ]);

    $headerButtons = [];
    if ($bCanManageGroups && !$bIsMinistryPool) {
        $headerButtons[] = [
            'label' => gettext('Edit Group'),
            'url'   => SystemURLs::getRootPath() . '/groups/editor/' . $iGroupID,
            'icon'  => 'fa-pen',
            'style' => 'outline-secondary',
        ];
    }
    $sPageHeaderButtons = $headerButtons !== [] ? PageHeader::buttons($headerButtons) : '';

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => $sPageTitle,
        'sPageSubtitle'      => $sPageSubtitle,
        'aBreadcrumbs'       => $aBreadcrumbs,
        'sPageHeaderButtons' => $sPageHeaderButtons,
        'iGroupID'           => $iGroupID,
        'thisGroup'          => $thisGroup,
        'sGroupType'         => $sGroupType,
        'defaultRole'        => $defaultRole,
        'bCanManageGroups'   => $bCanManageGroups,
        'bIsMinistryPool'    => $bIsMinistryPool,
        'iMinistryId'        => $iMinistryId,
        'sMinistryName'      => $sMinistryName,
        'bEmailEnabled'      => $bEmailEnabled,
        'rsAssignedRows'     => $rsAssignedRows,
        'rsAssignedPropertyIds' => $rsAssignedPropertyIds,
        'allGroupPropertyDefs'  => $allGroupPropertyDefs,
        'groupSpecificProps'    => $groupSpecificProps,
        'aPropTypes'            => $aPropTypes,
        'sGlobalMessage'        => $sGlobalMessage,
        'sGlobalMessageClass'   => $sGlobalMessageClass,
        // Volunteer v2 (D23): null unless a volunteer team writes this class's teachers.
        'aTeacherLink'          => $thisGroup->isSundaySchool()
            ? VolunteerClassLinkService::describeLink($iGroupID, $currentUser)
            : null,
    ];

    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    return $renderer->render($response, 'group-view.php', $pageArgs);
}

