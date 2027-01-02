<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Api\GroupMiddleware;
use ChurchCRM\Slim\Middleware\Api\PropertyMiddleware;
use ChurchCRM\Slim\Middleware\InputSanitizationMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

$app->group('/groups', function (RouteCollectorProxy $group): void {
    $groupPropertyMiddleware = new PropertyMiddleware('g');
    $groupMiddleware = new GroupMiddleware();

    $group->get('/properties', 'getAllGroupPropertyDefinitions');
    $group->get('/{groupID}/properties', 'getGroupAssignedProperties')->add($groupMiddleware);
    $group->post('/{groupID}/properties/{propertyId}', 'assignPropertyToGroup')
        ->add(new InputSanitizationMiddleware(['value' => 'text']))
        ->add($groupMiddleware)
        ->add($groupPropertyMiddleware);
    $group->delete('/{groupID}/properties/{propertyId}', 'unassignPropertyFromGroup')
        ->add($groupMiddleware)
        ->add($groupPropertyMiddleware);
})->add(ManageGroupOrSundaySchoolRoleAuthMiddleware::class);

/**
 * @OA\Get(
 *     path="/groups/properties",
 *     summary="Get all available group property definitions",
 *     tags={"Groups", "Properties"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Response(response=200, description="Array of group property definitions"),
 *     @OA\Response(response=403, description="ManageGroups role required")
 * )
 */
function getAllGroupPropertyDefinitions(Request $request, Response $response, array $args): Response
{
    $properties = PropertyQuery::create()
        ->filterByProClass('g')
        ->filterByProActive(true)
        ->find();

    return SlimUtils::renderJSON($response, $properties->toArray());
}

/**
 * @OA\Get(
 *     path="/groups/{groupID}/properties",
 *     summary="Get properties assigned to a specific group",
 *     tags={"Groups", "Properties"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="Array of assigned properties with edit/delete flags",
 *         @OA\JsonContent(type="array", @OA\Items(
 *             @OA\Property(property="id", type="integer"),
 *             @OA\Property(property="name", type="string"),
 *             @OA\Property(property="value", type="string"),
 *             @OA\Property(property="prompt", type="string"),
 *             @OA\Property(property="allowEdit", type="boolean"),
 *             @OA\Property(property="allowDelete", type="boolean")
 *         ))
 *     ),
 *     @OA\Response(response=403, description="ManageGroups role required"),
 *     @OA\Response(response=404, description="Group not found")
 * )
 */
function getGroupAssignedProperties(Request $request, Response $response, array $args): Response
{
    $group = $request->getAttribute('group');
    $canManage = AuthenticationManager::getCurrentUser()->isManageGroupsEnabled();

    $assignments = RecordPropertyQuery::create()
        ->filterByRecordId($group->getId())
        ->find();

    $result = [];
    foreach ($assignments as $assignment) {
        $def = $assignment->getProperty();
        if ($def->getProClass() !== 'g') {
            continue;
        }
        $result[] = [
            'id'          => $assignment->getPropertyId(),
            'name'        => gettext($def->getProName()),
            'value'       => $assignment->getPropertyValue(),
            'prompt'      => $def->getTranslatedPrompt(),
            'allowEdit'   => $canManage && $def->getProActive() && !empty(trim((string) $def->getProPrompt())),
            'allowDelete' => $canManage,
        ];
    }

    return SlimUtils::renderJSON($response, $result);
}

/**
 * @OA\Post(
 *     path="/groups/{groupID}/properties/{propertyId}",
 *     summary="Assign or update a property on a group (ManageGroups role required)",
 *     tags={"Groups", "Properties"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="propertyId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\RequestBody(
 *         @OA\JsonContent(@OA\Property(property="value", type="string", description="Property value (required only when the property has a prompt)"))
 *     ),
 *     @OA\Response(response=200, description="Property assigned successfully"),
 *     @OA\Response(response=403, description="ManageGroups role required"),
 *     @OA\Response(response=404, description="Group or property not found")
 * )
 */
function assignPropertyToGroup(Request $request, Response $response, array $args): Response
{
    return addProperty($request, $response, 'g', $request->getAttribute('group')->getId(), $request->getAttribute('property'));
}

/**
 * @OA\Delete(
 *     path="/groups/{groupID}/properties/{propertyId}",
 *     summary="Remove a property from a group (ManageGroups role required)",
 *     tags={"Groups", "Properties"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="propertyId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="Property removed successfully"),
 *     @OA\Response(response=404, description="Assignment not found"),
 *     @OA\Response(response=403, description="ManageGroups role required")
 * )
 */
function unassignPropertyFromGroup(Request $request, Response $response, array $args): Response
{
    $group    = $request->getAttribute('group');
    $property = $request->getAttribute('property');

    $existing = RecordPropertyQuery::create()
        ->filterByRecordId($group->getId())
        ->filterByPropertyId($property->getProId())
        ->findOne();

    if ($existing === null) {
        throw new HttpNotFoundException($request, gettext('Property assignment not found.'));
    }

    $existing->delete();
    if (!$existing->isDeleted()) {
        return SlimUtils::renderErrorJSON($response, gettext('The property could not be removed.'), [], 500);
    }

    return SlimUtils::renderJSON($response, ['success' => true, 'msg' => gettext('The property is successfully removed.')]);
}
