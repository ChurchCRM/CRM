<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\view\PageHeader;
use ChurchCRM\Service\CustomFieldService;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// -----------------------------------------------------------------------
// GET /groups/{groupID}/members/{personID}/properties — render edit form.
//
// Auth note: The original GroupPropsEditor.php required isEditRecordsEnabled().
// This route lives in the groups MVC app, which is globally gated by
// ManageGroupRoleAuthMiddleware (isManageGroupsEnabled()).  We preserve the
// isEditRecordsEnabled() check here so the intent is explicit; the combined
// effective permission is ManageGroups AND EditRecords.  The only UI entry
// point (person-view.php) is already gated by isManageGroupsEnabled(), so
// the practical impact of the tighter combined check is nil.
// -----------------------------------------------------------------------
$app->get('/{groupID:[0-9]+}/members/{personID:[0-9]+}/properties', function (Request $request, Response $response, array $args): Response {
    if (!AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()) {
        AuthenticationManager::redirectHomeIfFalse(false, 'EditRecords');
        return $response;
    }

    $iGroupID  = (int) $args['groupID'];
    $iPersonID = (int) $args['personID'];
    $logger    = LoggerUtils::getAppLogger();

    $thisGroup  = GroupQuery::create()->findOneById($iGroupID);
    $thisPerson = PersonQuery::create()->findOneById($iPersonID);

    if ($thisGroup === null || $thisPerson === null) {
        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/groups/dashboard');
    }

    if (!AuthenticationManager::getCurrentUser()->canManageGroup($thisGroup)) {
        return ManageGroupOrSundaySchoolRoleAuthMiddleware::denyPage($response);
    }

    // Ensure groupprop_X table exists and person has a row.
    ensurePropTableAndRow($iGroupID, $iPersonID, $logger);

    // Load current values for this person.
    $aPersonProps = (new CustomFieldService())->getGroupPropertyValues($iGroupID, [$iPersonID])[$iPersonID] ?? [];

    $propMasterRows = GroupPropMasterQuery::create()->filterByGrpId($iGroupID)->orderByPropId()->find();

    $pageArgs = buildMemberPropsPageArgs(
        $iGroupID,
        $iPersonID,
        $thisGroup,
        $thisPerson,
        $propMasterRows,
        $aPersonProps,
        [],  // no validation errors on first pass
        false
    );

    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    return $renderer->render($response, 'group-member-properties.php', $pageArgs);
});

// -----------------------------------------------------------------------
// POST /groups/{groupID}/members/{personID}/properties — save values,
// redirect to person view on success.
// -----------------------------------------------------------------------
$app->post('/{groupID:[0-9]+}/members/{personID:[0-9]+}/properties', function (Request $request, Response $response, array $args): Response {
    if (!AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()) {
        AuthenticationManager::redirectHomeIfFalse(false, 'EditRecords');
        return $response;
    }

    $iGroupID  = (int) $args['groupID'];
    $iPersonID = (int) $args['personID'];
    $logger    = LoggerUtils::getAppLogger();

    $thisGroup  = GroupQuery::create()->findOneById($iGroupID);
    $thisPerson = PersonQuery::create()->findOneById($iPersonID);

    if ($thisGroup === null || $thisPerson === null) {
        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/groups/dashboard');
    }

    if (!AuthenticationManager::getCurrentUser()->canManageGroup($thisGroup)) {
        return ManageGroupOrSundaySchoolRoleAuthMiddleware::denyPage($response);
    }

    $body = (array) $request->getParsedBody();

    $propMasterRows = GroupPropMasterQuery::create()->filterByGrpId($iGroupID)->orderByPropId()->find();

    $aPropErrors  = [];
    $bErrorFlag   = false;
    $aPersonProps = [];

    foreach ($propMasterRows as $propRow) {
        $prop_Field = $propRow->getField();
        $type_ID    = $propRow->getTypeId();

        $currentFieldData = CustomFieldUtils::cleanInput($body[$prop_Field] ?? '');
        $bErrorFlag |= !CustomFieldUtils::validate($type_ID, $currentFieldData, $prop_Field, $aPropErrors);
        $aPersonProps[$prop_Field] = $currentFieldData;
    }

    if (!$bErrorFlag) {
        try {
            (new CustomFieldService())->saveGroupPropertyValues($iGroupID, $iPersonID, $aPersonProps);
            $updateResult = true;
        } catch (\PDOException | \Propel\Runtime\Exception\PropelException) {
            $updateResult = false;
        }

        if (!$updateResult) {
            $logger->error('Failed to update group member properties', [
                'person_id' => $iPersonID,
                'group_id'  => $iGroupID,
            ]);
            $aPropErrors['_db'] = gettext('An error occurred while saving. Please try again.');
        } else {
            return SlimUtils::renderRedirect($response, Person::getViewURIForId($iPersonID));
        }
    }

    // Validation failed or DB error — re-render with errors.
    // Reload current DB values for re-display.
    $aPersonProps = (new CustomFieldService())->getGroupPropertyValues($iGroupID, [$iPersonID])[$iPersonID] ?? [];

    $pageArgs = buildMemberPropsPageArgs(
        $iGroupID,
        $iPersonID,
        $thisGroup,
        $thisPerson,
        $propMasterRows,
        $aPersonProps,
        $aPropErrors,
        true
    );

    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    return $renderer->render($response, 'group-member-properties.php', $pageArgs);
});

// -----------------------------------------------------------------------
// Helper: ensure the per-group property table and a row for this person exist.
// -----------------------------------------------------------------------
function ensurePropTableAndRow(int $iGroupID, int $iPersonID, $logger): void
{
    $connection = Propel::getConnection();
    $table = 'groupprop_' . $iGroupID;
    $tableCheck = $connection->prepare(
        'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $tableCheck->execute([$table]);

    if ($tableCheck->fetch(\PDO::FETCH_NUM) === false) {
        try {
            (new CustomFieldService())->createGroupPropertyTable($iGroupID);
        } catch (\PDOException) {
            $logger->error('Failed to create group properties table', ['group_id' => $iGroupID]);
            return;
        }
    }

    $rowCheck = $connection->prepare('SELECT per_ID FROM `' . $table . '` WHERE per_ID = ?');
    $rowCheck->bindValue(1, $iPersonID, \PDO::PARAM_INT);
    $rowCheck->execute();
    if ($rowCheck->fetch(\PDO::FETCH_NUM) === false) {
        try {
            $insert = $connection->prepare('INSERT INTO `' . $table . '` (per_ID) VALUES (?)');
            $insert->bindValue(1, $iPersonID, \PDO::PARAM_INT);
            $insert->execute();
        } catch (\PDOException) {
            // The subsequent read determines whether a property row is available.
        }
    }
}

// -----------------------------------------------------------------------
// Helper: build $pageArgs for both GET and error-rerender POST.
// -----------------------------------------------------------------------
function buildMemberPropsPageArgs(
    int $iGroupID,
    int $iPersonID,
    object $thisGroup,
    object $thisPerson,
    object $propMasterRows,
    array $aPersonProps,
    array $aPropErrors,
    bool $isPostPass
): array {
    $aBreadcrumbs = PageHeader::breadcrumbs([
        [gettext('Groups'), '/groups/dashboard'],
        [InputUtils::escapeHTML($thisGroup->getName()), '/groups/view/' . $iGroupID],
        [gettext('Member Properties')],
    ]);

    return [
        'sRootPath'    => SystemURLs::getRootPath(),
        'sPageTitle'   => gettext('Group Member Properties Editor'),
        'sPageSubtitle' => gettext('Edit custom properties for a group member'),
        'aBreadcrumbs' => $aBreadcrumbs,
        'iGroupID'     => $iGroupID,
        'iPersonID'    => $iPersonID,
        'thisGroup'    => $thisGroup,
        'thisPerson'   => $thisPerson,
        'propMasterRows' => $propMasterRows,
        'aPersonProps' => $aPersonProps,
        'aPropErrors'  => $aPropErrors,
        'isPostPass'   => $isPostPass,
    ];
}
