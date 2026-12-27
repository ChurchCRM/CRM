<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Service\AddressSuggestionService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\EditRecordsRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

$app->group('/address-suggestions', function (RouteCollectorProxy $group): void {
    $group->get('', 'getAddressSuggestionsAPI');
    $group->post('/{id:[0-9]+}/accept', 'acceptAddressSuggestionAPI')->add(new CSRFMiddleware());
    $group->post('/{id:[0-9]+}/dismiss', 'dismissAddressSuggestionAPI')->add(new CSRFMiddleware());
})->add(new EditRecordsRoleAuthMiddleware());

/**
 * @OA\Get(
 *     path="/address-suggestions",
 *     operationId="getAddressSuggestions",
 *     summary="Pending address corrections proposed by geocoding (EditRecords role required)",
 *     description="Empty while the bSuggestAddressCorrections setting is off.",
 *     tags={"People"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Response(response=200, description="The pending suggestions", @OA\JsonContent(
 *         @OA\Property(property="suggestions", type="array", @OA\Items(
 *             @OA\Property(property="id", type="integer"),
 *             @OA\Property(property="type", type="string", enum={"family", "person"}),
 *             @OA\Property(property="recordId", type="integer"),
 *             @OA\Property(property="name", type="string"),
 *             @OA\Property(property="address", type="string"),
 *             @OA\Property(property="url", type="string"),
 *             @OA\Property(property="provider", type="string"),
 *             @OA\Property(property="changes", type="array", @OA\Items(
 *                 @OA\Property(property="field", type="string", enum={"street", "city", "state", "zip", "country"}),
 *                 @OA\Property(property="label", type="string"),
 *                 @OA\Property(property="from", type="string"),
 *                 @OA\Property(property="to", type="string")
 *             ))
 *         ))
 *     )),
 *     @OA\Response(response=403, description="EditRecords role required")
 * )
 */
function getAddressSuggestionsAPI(Request $request, Response $response): Response
{
    return SlimUtils::renderJSON($response, ['suggestions' => (new AddressSuggestionService())->pending()]);
}

/**
 * @OA\Post(
 *     path="/address-suggestions/{id}/accept",
 *     operationId="acceptAddressSuggestion",
 *     summary="Apply a suggested address to its family or person (EditRecords role required)",
 *     tags={"People"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="The record was updated"),
 *     @OA\Response(response=403, description="EditRecords role required"),
 *     @OA\Response(response=404, description="No pending suggestion for the record's current address")
 * )
 * @param array<string, mixed> $args
 */
function acceptAddressSuggestionAPI(Request $request, Response $response, array $args): Response
{
    return resolveAddressSuggestion($request, $response, (int) $args['id'], true);
}

/**
 * @OA\Post(
 *     path="/address-suggestions/{id}/dismiss",
 *     operationId="dismissAddressSuggestion",
 *     summary="Reject a suggested address without changing the record (EditRecords role required)",
 *     tags={"People"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="The suggestion was closed"),
 *     @OA\Response(response=403, description="EditRecords role required"),
 *     @OA\Response(response=404, description="No pending suggestion for the record's current address")
 * )
 * @param array<string, mixed> $args
 */
function dismissAddressSuggestionAPI(Request $request, Response $response, array $args): Response
{
    return resolveAddressSuggestion($request, $response, (int) $args['id'], false);
}

function resolveAddressSuggestion(Request $request, Response $response, int $id, bool $accept): Response
{
    $service = new AddressSuggestionService();
    $userId = AuthenticationManager::getCurrentUser()->getId();

    try {
        $resolved = $accept ? $service->accept($id, $userId) : $service->reject($id, $userId);
    } catch (\Throwable $e) {
        return SlimUtils::renderErrorJSON($response, gettext('The address suggestion could not be saved'), [], 500, $e, $request);
    }

    if (!$resolved) {
        return SlimUtils::renderErrorJSON($response, gettext('This address suggestion is no longer pending'), [], 404, null, $request);
    }

    return SlimUtils::renderSuccessJSON($response);
}
