<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Service\RateLimiter;
use ChurchCRM\Slim\Middleware\Request\Auth\EditRecordsRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\GeoUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Routing\RouteCollectorProxy;

// Each lookup runs the outbound provider chain, so only people who edit addresses may ask, within a per-user limit.
$app->group('/geocoder', function (RouteCollectorProxy $group): void {
    $group->post('/address', 'getGeoLocals');
    $group->post('/address/', 'getGeoLocals');
})->add(new EditRecordsRoleAuthMiddleware());

/**
 * @OA\Post(
 *     path="/geocoder/address",
 *     summary="Geocode an address — returns latitude and longitude",
 *     tags={"Map"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true,
 *         @OA\JsonContent(@OA\Property(property="address", type="string", description="Full address string to geocode"))
 *     ),
 *     @OA\Response(response=200, description="Latitude and longitude for the provided address",
 *         @OA\JsonContent(
 *             @OA\Property(property="Latitude", type="number", format="float"),
 *             @OA\Property(property="Longitude", type="number", format="float"),
 *             @OA\Property(property="Status", type="string", enum={"found", "not_found", "unavailable"}, description="not_found: the services answered and have no such address. unavailable: no service could answer, or geocoding is turned off; try again later. Latitude and Longitude are 0 in both cases.")
 *         )
 *     ),
 *     @OA\Response(response=400, description="Empty or invalid request body"),
 *     @OA\Response(response=403, description="EditRecords role required"),
 *     @OA\Response(response=429, description="Too many lookups from this user; nothing was looked up")
 * )
 */
function getGeoLocals(Request $request, Response $response, array $p_args): Response
{
    $limiter = new RateLimiter('geocoder.user', 30, 600);
    $user = (string) AuthenticationManager::getCurrentUser()->getId();
    if (!$limiter->attempt($user)) {
        return $response->withStatus(429)->withHeader('Retry-After', (string) max(1, $limiter->availableIn($user)));
    }

    $input = json_decode($request->getBody(), null, 512);
    if (empty($input)) {
        throw new HttpBadRequestException($request);
    }

    $outcome = GeoUtils::lookup((string) $input->address);
    $latLong = $outcome->result?->toLatLong() ?? ['Latitude' => 0.0, 'Longitude' => 0.0];

    return SlimUtils::renderJSON($response, $latLong + ['Status' => $outcome->status]);
}
