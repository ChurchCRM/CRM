<?php

declare(strict_types=1);

use ChurchCRM\Service\LocationService;
use ChurchCRM\Slim\Middleware\Request\Auth\ManagePlacesRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

/**
 * @OA\Schema(
 *     schema="PlaceFields",
 *     type="object",
 *     @OA\Property(property="Name", type="string", minLength=1, maxLength=256),
 *     @OA\Property(property="Address", type="string", maxLength=255),
 *     @OA\Property(property="City", type="string", maxLength=255),
 *     @OA\Property(property="State", type="string", maxLength=45),
 *     @OA\Property(property="Zip", type="string", maxLength=45),
 *     @OA\Property(property="Country", type="string", maxLength=45),
 *     @OA\Property(property="Phone", type="string", maxLength=45, nullable=true),
 *     @OA\Property(property="Email", type="string", format="email", maxLength=255, nullable=true),
 *     @OA\Property(property="Timezone", type="string", maxLength=45, nullable=true, example="America/Los_Angeles"),
 *     @OA\Property(property="IsActive", type="boolean", default=true),
 *     @OA\Property(property="ShowAddress", type="boolean", default=true, description="Whether members may see the street address")
 * )
 * @OA\Schema(
 *     schema="Place",
 *     allOf={
 *         @OA\Schema(ref="#/components/schemas/PlaceFields"),
 *         @OA\Schema(
 *             type="object",
 *             @OA\Property(property="Id", type="integer"),
 *             @OA\Property(property="UseCount", type="integer", minimum=0),
 *             @OA\Property(property="LastUsedAt", type="string", nullable=true, example="2026-12-01 10:00:00",
 *                 description="Latest start time among records that reference this place, in church time")
 *         )
 *     }
 * )
 * @OA\Parameter(
 *     parameter="PlaceId", name="id", in="path", required=true, @OA\Schema(type="integer", minimum=1)
 * )
 */
$app->group('/locations', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/locations",
     *     operationId="listPlaces",
     *     summary="List places by descending use count, then by name",
     *     tags={"Places"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="active", in="query", description="Use 1 to list active places only", @OA\Schema(type="integer", enum={1})),
     *     @OA\Response(response=200, description="Places", @OA\JsonContent(
     *         type="object", @OA\Property(property="Locations", type="array", @OA\Items(ref="#/components/schemas/Place"))
     *     )),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Requires places.manage")
     * )
     */
    $group->get('', function (Request $request, Response $response): Response {
        $activeOnly = ($request->getQueryParams()['active'] ?? null) === '1';

        return SlimUtils::renderJSON($response, ['Locations' => (new LocationService())->list($activeOnly)]);
    });

    /**
     * @OA\Get(
     *     path="/locations/{id}",
     *     operationId="getPlace",
     *     summary="Get a place",
     *     tags={"Places"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(ref="#/components/parameters/PlaceId"),
     *     @OA\Response(response=200, description="Place", @OA\JsonContent(ref="#/components/schemas/Place")),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Requires places.manage"),
     *     @OA\Response(response=404, description="Place not found")
     * )
     */
    $group->get('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $place = (new LocationService())->get((int) $args['id']) ?? throw new HttpNotFoundException($request);

        return SlimUtils::renderJSON($response, $place);
    });

    /**
     * @OA\Post(
     *     path="/locations",
     *     operationId="createPlace",
     *     summary="Create a place",
     *     tags={"Places"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(allOf={
     *         @OA\Schema(ref="#/components/schemas/PlaceFields"), @OA\Schema(required={"Name"})
     *     })),
     *     @OA\Response(response=201, description="Place created", @OA\JsonContent(ref="#/components/schemas/Place")),
     *     @OA\Response(response=400, description="Invalid place data"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Requires places.manage")
     * )
     */
    $group->post('', function (Request $request, Response $response): Response {
        try {
            $place = (new LocationService())->create(placeInput($request));
        } catch (InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }

        return SlimUtils::renderJSON($response, $place, 201);
    });

    /**
     * @OA\Put(
     *     path="/locations/{id}",
     *     operationId="updatePlace",
     *     summary="Update the supplied fields of a place",
     *     tags={"Places"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(ref="#/components/parameters/PlaceId"),
     *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/PlaceFields")),
     *     @OA\Response(response=200, description="Place updated", @OA\JsonContent(ref="#/components/schemas/Place")),
     *     @OA\Response(response=400, description="Invalid place data"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Requires places.manage"),
     *     @OA\Response(response=404, description="Place not found")
     * )
     */
    $group->put('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        try {
            $place = (new LocationService())->update((int) $args['id'], placeInput($request))
                ?? throw new HttpNotFoundException($request);
        } catch (InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }

        return SlimUtils::renderJSON($response, $place);
    });

    /**
     * @OA\Delete(
     *     path="/locations/{id}",
     *     operationId="deletePlace",
     *     summary="Delete an unused place",
     *     tags={"Places"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(ref="#/components/parameters/PlaceId"),
     *     @OA\Response(response=204, description="Place deleted"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Requires places.manage"),
     *     @OA\Response(response=404, description="Place not found"),
     *     @OA\Response(response=409, description="Place is referenced by stored records")
     * )
     */
    $group->delete('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        try {
            if (!(new LocationService())->delete((int) $args['id'])) {
                throw new HttpNotFoundException($request);
            }
        } catch (DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        }

        return $response->withStatus(204);
    });
})->add(ManagePlacesRoleAuthMiddleware::class);

function placeInput(Request $request): array
{
    $input = $request->getParsedBody();
    if (!is_array($input) || ($input !== [] && array_is_list($input))) {
        throw new InvalidArgumentException(gettext('Send the place fields as an object.'));
    }

    return $input;
}
