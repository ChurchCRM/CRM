<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\InputUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

$app->group('/api/properties', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Post(
     *     path="/admin/api/properties/definitions",
     *     summary="Create many property definitions of one record type and property type, one name per line",
     *     description="Blank lines, names over 200 characters and names already used for that record type (ignoring case) are skipped.",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"class","propertyTypeId","names"},
     *         @OA\Property(property="class", type="string", enum={"p","f","g"}, description="Record type: person, family or group", example="p"),
     *         @OA\Property(property="propertyTypeId", type="integer", description="Property type of the same record type", example=1),
     *         @OA\Property(property="names", type="string", description="One property name per line", example="Speaks Spanish\nNeeds a ride")
     *     )),
     *     @OA\Response(response=200, description="Properties created", @OA\JsonContent(
     *         @OA\Property(property="created", type="integer", example=2),
     *         @OA\Property(property="skipped", type="integer", example=0),
     *         @OA\Property(property="msg", type="string", example="Properties created: 2. Lines skipped: 0")
     *     )),
     *     @OA\Response(response=400, description="Unknown record type, or a property type of another record type"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Forbidden: admin only")
     * )
     */
    $group->post('/definitions', function (Request $request, Response $response): Response {
        $body = (array) $request->getParsedBody();
        $class = (string) ($body['class'] ?? '');
        if (!in_array($class, [PropertyService::CLASS_PERSON, PropertyService::CLASS_FAMILY, PropertyService::CLASS_GROUP], true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Unknown record type'), [], 400);
        }
        // people.settings.manage opens person and family properties only (#14933); group properties stay with administrators.
        if ($class === PropertyService::CLASS_GROUP && !AuthenticationManager::getCurrentUser()->isAdmin()) {
            return SlimUtils::renderErrorJSON($response, gettext('Access Denied'), [], 403);
        }

        try {
            $result = PropertyService::createMany($class, InputUtils::filterInt($body['propertyTypeId'] ?? 0), (string) ($body['names'] ?? ''));
        } catch (\InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }

        return SlimUtils::renderJSON($response, $result + [
            'msg' => sprintf(gettext('Properties created: %1$d. Lines skipped: %2$d'), $result['created'], $result['skipped']),
        ]);
    });

    /**
     * @OA\Delete(
     *     path="/admin/api/properties/definition/{propertyId}",
     *     summary="Delete a property definition and all its assignments",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="propertyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Property definition deleted"),
     *     @OA\Response(response=404, description="Property not found"),
     *     @OA\Response(response=409, description="Property is in use by a system setting"),
     *     @OA\Response(response=403, description="Forbidden: admin only")
     * )
     */
    $group->delete('/definition/{propertyId}', function (Request $request, Response $response, array $args): Response {
        $propertyId = (int) $args['propertyId'];

        $property = PropertyQuery::create()->findPk($propertyId);
        if ($property === null) {
            throw new HttpNotFoundException($request, gettext('Property not found'));
        }
        // people.settings.manage opens person and family properties only (#14933); group properties stay with administrators.
        if ((string) $property->getProClass() === PropertyService::CLASS_GROUP && !AuthenticationManager::getCurrentUser()->isAdmin()) {
            return SlimUtils::renderErrorJSON($response, gettext('Access Denied'), [], 403);
        }

        try {
            $deleted = PropertyService::deleteDefinition($propertyId);
        } catch (DomainException $error) {
            return SlimUtils::renderErrorJSON($response, $error->getMessage(), [], 409);
        }
        if (!$deleted) {
            throw new HttpNotFoundException($request, gettext('Property not found'));
        }

        return SlimUtils::renderJSON($response, ['success' => true, 'msg' => gettext('Property deleted successfully.')]);
    });
})->add(new CSRFMiddleware());
