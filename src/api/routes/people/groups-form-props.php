<?php

use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\LoggerUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

$app->group('/groups/{groupId:[0-9]+}/formprops', function (RouteCollectorProxy $group): void {
    $group->put('/{propId:[0-9]+}/order', 'reorderGroupFormProp');
    $group->delete('/{propId:[0-9]+}', 'deleteGroupFormProp');
})->add(ManageGroupOrSundaySchoolRoleAuthMiddleware::class);

/**
 * @OA\Put(
 *     path="/groups/{groupId}/formprops/{propId}/order",
 *     summary="Move a group form property up or down (ManageGroup role required)",
 *     tags={"Groups"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="groupId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="propId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\RequestBody(
 *         required=true,
 *         @OA\JsonContent(
 *             required={"direction"},
 *             @OA\Property(property="direction", type="string", enum={"up", "down"})
 *         )
 *     ),
 *     @OA\Response(response=200, description="Property reordered"),
 *     @OA\Response(response=400, description="Invalid direction or field"),
 *     @OA\Response(response=403, description="ManageGroup role required"),
 *     @OA\Response(response=404, description="Group not found")
 * )
 * @param array<string, mixed> $args
 */
function reorderGroupFormProp(Request $request, Response $response, array $args): Response
{
    $iGroupID = (int) $args['groupId'];
    $iPropID = (int) $args['propId'];

    $group = GroupQuery::create()->findPk($iGroupID);
    if ($group === null || !$group->getHasSpecialProps()) {
        throw new HttpNotFoundException($request, gettext('Group not found or has no special properties'));
    }

    $body = $request->getParsedBody();
    $direction = $body['direction'] ?? '';
    if ($direction !== 'up' && $direction !== 'down') {
        throw new HttpBadRequestException($request, gettext("Direction must be 'up' or 'down'."));
    }

    // Find the current property via ORM
    $currentProp = GroupPropMasterQuery::create()
        ->filterByGrpId($iGroupID)
        ->filterByPropId($iPropID)
        ->findOne();

    if ($currentProp === null) {
        throw new HttpNotFoundException($request, gettext('Property not found'));
    }

    $swapPropID = ($direction === 'up') ? $iPropID - 1 : $iPropID + 1;

    // Find the adjacent property to swap with
    $swapProp = GroupPropMasterQuery::create()
        ->filterByGrpId($iGroupID)
        ->filterByPropId($swapPropID)
        ->findOne();

    if ($swapProp === null) {
        throw new HttpBadRequestException($request, gettext('Cannot move property in that direction'));
    }

    // A criteria update addresses the rows by grp_ID and prop_ID.
    // Use a temporary value (-1) to avoid collisions during the swap.
    GroupPropMasterQuery::create()->filterByGrpId($iGroupID)->filterByPropId($swapPropID)->update(['PropId' => -1]);
    GroupPropMasterQuery::create()->filterByGrpId($iGroupID)->filterByPropId($iPropID)->update(['PropId' => $swapPropID]);
    GroupPropMasterQuery::create()->filterByGrpId($iGroupID)->filterByPropId(-1)->update(['PropId' => $iPropID]);

    return SlimUtils::renderJSON($response, ['success' => true]);
}

/**
 * @OA\Delete(
 *     path="/groups/{groupId}/formprops/{propId}",
 *     summary="Delete a group form property and its column (ManageGroup role required)",
 *     tags={"Groups"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="groupId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="propId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\RequestBody(
 *         required=true,
 *         @OA\JsonContent(
 *             required={"field"},
 *             @OA\Property(property="field", type="string", description="Column field name (e.g. c1, c2)", example="c1")
 *         )
 *     ),
 *     @OA\Response(response=200, description="Property deleted"),
 *     @OA\Response(response=400, description="Invalid field name"),
 *     @OA\Response(response=403, description="ManageGroup role required"),
 *     @OA\Response(response=404, description="Group not found")
 * )
 * @param array<string, mixed> $args
 */
function deleteGroupFormProp(Request $request, Response $response, array $args): Response
{
    $iGroupID = (int) $args['groupId'];
    $iPropID = (int) $args['propId'];

    $group = GroupQuery::create()->findPk($iGroupID);
    if ($group === null || !$group->getHasSpecialProps()) {
        throw new HttpNotFoundException($request, gettext('Group not found or has no special properties'));
    }

    $body = $request->getParsedBody();
    $sField = $body['field'] ?? '';

    // Validate field name to prevent DDL injection (columns follow pattern c1, c2, etc.)
    if (!preg_match('/^c\d+$/', $sField)) {
        throw new HttpBadRequestException($request, gettext('Invalid field identifier'));
    }

    // The field must belong to the property being deleted, never to another one
    $prop = GroupPropMasterQuery::create()
        ->filterByGrpId($iGroupID)
        ->filterByPropId($iPropID)
        ->filterByField($sField)
        ->findOne();

    if ($prop === null) {
        throw new HttpNotFoundException($request, gettext('Property not found'));
    }

    // Older numbering could give two properties the same column; keep it while another one uses it
    $sharing = GroupPropMasterQuery::create()->filterByGrpId($iGroupID)->filterByField($sField)->count();
    if ($sharing === 1) {
        (new CustomFieldService())->dropFieldColumn('groupprop_' . $iGroupID, $sField);
    }

    // If this field is a custom list type (type 12), delete the associated list.
    // After the drop, so a failed drop keeps the options.
    if ((int) $prop->getTypeId() === 12) {
        $listId = (int) $prop->getSpecial();
        // Only remove a list this field owns: never a reserved list (1-9, such as the group
        // types in list 3), a group's role list, or a list another custom field still uses.
        $usedByOtherGroupField = false;
        foreach (GroupPropMasterQuery::create()->filterByTypeId(12)->filterBySpecial($listId)->find() as $other) {
            if ((int) $other->getGrpId() !== $iGroupID || (int) $other->getPropId() !== $iPropID) {
                $usedByOtherGroupField = true;
                break;
            }
        }
        $sharedElsewhere = $usedByOtherGroupField
            || PersonCustomMasterQuery::create()->filterByTypeId(12)->filterBySpecial($listId)->count() > 0
            || FamilyCustomMasterQuery::create()->filterByTypeId(12)->filterByCustomSpecial($listId)->count() > 0
            || GroupQuery::create()->filterByRoleListId($listId)->count() > 0;
        if ($listId > 9 && !$sharedElsewhere) {
            ListOptionQuery::create()
                ->filterById($listId)
                ->delete();
        }
    }

    GroupPropMasterQuery::create()
        ->filterByGrpId($iGroupID)
        ->filterByPropId($iPropID)
        ->delete();

    // groupprop_master has no primary key, so renumber with a criteria update.
    $remainingProps = GroupPropMasterQuery::create()
        ->filterByGrpId($iGroupID)
        ->orderByPropId()
        ->find();

    $newId = 1;
    foreach ($remainingProps as $remaining) {
        $currentId = (int) $remaining->getPropId();
        if ($currentId !== $newId) {
            GroupPropMasterQuery::create()
                ->filterByGrpId($iGroupID)
                ->filterByPropId($currentId)
                ->update(['PropId' => $newId]);
        }
        $newId++;
    }

    LoggerUtils::getAppLogger()->info('Deleted group form property: group=' . $iGroupID . ', prop=' . $iPropID . ', field=' . $sField);

    return SlimUtils::renderJSON($response, ['success' => true]);
}
