<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\Exceptions\PersonMergeBlockedException;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\InputUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Served at /admin/api/*. AdminRoleAuthMiddleware gates every route in this app.
$app->post('/api/person-merge', 'mergePersonRecordsAPI')->add(new CSRFMiddleware());

/**
 * @OA\Post(
 *     path="/api/person-merge",
 *     operationId="mergePersonRecords",
 *     summary="Merge a duplicate person into the record that is kept, then remove the duplicate (Admin role)",
 *     description="Everything attached to the duplicate moves to the kept person and the duplicate is deleted. One-way. Each conflicting value keeps the kept person's value unless its pick key is sent as 'duplicate'. A note on the kept person records the merge.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true, @OA\JsonContent(
 *         required={"winnerId","duplicateId"},
 *         @OA\Property(property="winnerId", type="integer", example=12),
 *         @OA\Property(property="duplicateId", type="integer", example=34),
 *         @OA\Property(property="picks", type="object", description="Conflict key => 'duplicate'", example={"person:Email": "duplicate", "group:5": "duplicate"}),
 *         @OA\Property(property="confirmNoHead", type="boolean", description="Required when the merge leaves a family with no Head of Household", example=false)
 *     )),
 *     @OA\Response(response=200, description="Merged",
 *         @OA\JsonContent(
 *             @OA\Property(property="success", type="boolean", example=true),
 *             @OA\Property(property="url", type="string", example="/people/view/12"),
 *             @OA\Property(property="moved", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="label", type="string", example="Notes"),
 *                 @OA\Property(property="count", type="integer", example=3)
 *             ))
 *         )
 *     ),
 *     @OA\Response(response=400, description="Missing ids"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=403, description="Admin role required, or an invalid CSRF token"),
 *     @OA\Response(response=409, description="The merge is blocked, or the records changed since the confirmation; nothing changed")
 * )
 */
function mergePersonRecordsAPI(Request $request, Response $response): Response
{
    $body = (array) $request->getParsedBody();
    $winnerId = InputUtils::filterInt($body['winnerId'] ?? null);
    $duplicateId = InputUtils::filterInt($body['duplicateId'] ?? null);
    if ($winnerId <= 0 || $duplicateId <= 0) {
        return SlimUtils::renderErrorJSON($response, gettext('Choose the person to keep and the duplicate.'), [], 400, null, $request);
    }
    $picks = array_filter((array) ($body['picks'] ?? []), 'is_string');

    try {
        $moved = (new PersonMergeService())->merge(
            $winnerId,
            $duplicateId,
            $picks,
            ($body['confirmNoHead'] ?? false) === true,
            (int) AuthenticationManager::getCurrentUser()->getId(),
        );
    } catch (PersonMergeBlockedException | PersonDeletionBlockedException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409, null, $request);
    } catch (\InvalidArgumentException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, null, $request);
    }

    return SlimUtils::renderJSON($response, [
        'success' => true,
        'url' => Person::getViewURIForId($winnerId),
        'moved' => $moved,
    ]);
}
