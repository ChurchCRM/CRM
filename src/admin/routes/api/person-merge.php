<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\Exceptions\PersonMergeBlockedException;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\InputUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Served at /admin/api/*. AdminRoleAuthMiddleware gates every route in this app.
$app->get('/api/person-merge/preview', 'previewPersonMergeAPI');
$app->post('/api/person-merge', 'mergePersonRecordsAPI')->add(new CSRFMiddleware());

/**
 * @OA\Get(
 *     path="/api/person-merge/preview",
 *     operationId="previewPersonMerge",
 *     summary="What merging a duplicate person into a kept person would do (Admin role)",
 *     description="Values that differ (each with a pick key), values the kept person takes because theirs are empty, counts of what moves by kind, the login outcome, warnings, blockers, the families left with no Head of Household for each family-role pick, and the planHash a merge must send back.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="winner", in="query", required=true, @OA\Schema(type="integer", example=12)),
 *     @OA\Parameter(name="duplicate", in="query", required=true, @OA\Schema(type="integer", example=34)),
 *     @OA\Response(response=200, description="The merge plan",
 *         @OA\JsonContent(
 *             @OA\Property(property="blockers", type="array", @OA\Items(type="string")),
 *             @OA\Property(property="conflicts", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="key", type="string", example="person:Email"),
 *                 @OA\Property(property="label", type="string", example="Email"),
 *                 @OA\Property(property="winner", type="string"),
 *                 @OA\Property(property="duplicate", type="string")
 *             )),
 *             @OA\Property(property="fills", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="label", type="string"),
 *                 @OA\Property(property="value", type="string")
 *             )),
 *             @OA\Property(property="moves", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="label", type="string", example="Notes"),
 *                 @OA\Property(property="count", type="integer", example=3)
 *             )),
 *             @OA\Property(property="account", type="array", @OA\Items(type="string")),
 *             @OA\Property(property="warnings", type="array", @OA\Items(type="string")),
 *             @OA\Property(property="planHash", type="string")
 *         )
 *     ),
 *     @OA\Response(response=400, description="Missing ids"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=403, description="Admin role required"),
 *     @OA\Response(response=404, description="Person not found")
 * )
 */
function previewPersonMergeAPI(Request $request, Response $response): Response
{
    $params = $request->getQueryParams();
    $winnerId = InputUtils::filterInt($params['winner'] ?? null);
    $duplicateId = InputUtils::filterInt($params['duplicate'] ?? null);
    if ($winnerId <= 0 || $duplicateId <= 0) {
        return SlimUtils::renderErrorJSON($response, gettext('Choose the person to keep and the duplicate.'), [], 400, null, $request);
    }
    $winner = PersonQuery::create()->findPk($winnerId);
    $duplicate = PersonQuery::create()->findPk($duplicateId);
    if ($winner === null || $duplicate === null) {
        return SlimUtils::renderErrorJSON($response, gettext('Person not found'), [], 404, null, $request);
    }

    return SlimUtils::renderJSON($response, (new PersonMergeService())->preview($winner, $duplicate, (int) AuthenticationManager::getCurrentUser()->getId()));
}

/**
 * @OA\Post(
 *     path="/api/person-merge",
 *     operationId="mergePersonRecords",
 *     summary="Merge a duplicate person into the record that is kept, then remove the duplicate (Admin role)",
 *     description="Everything attached to the duplicate moves to the kept person and the duplicate is deleted. One-way. Each conflicting value keeps the kept person's value unless its pick key is sent as 'duplicate'. planHash must be the one GET /admin/api/person-merge/preview returned; when the records have changed since, nothing happens. A note on the kept person records the merge.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true, @OA\JsonContent(
 *         required={"winnerId","duplicateId","planHash"},
 *         @OA\Property(property="winnerId", type="integer", example=12),
 *         @OA\Property(property="duplicateId", type="integer", example=34),
 *         @OA\Property(property="picks", type="object", description="Conflict key => 'duplicate'", example={"person:Email": "duplicate", "group:5": "duplicate"}),
 *         @OA\Property(property="planHash", type="string", description="planHash from GET /admin/api/person-merge/preview"),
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
 *     @OA\Response(response=400, description="Missing ids or planHash"),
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
    $planHash = $body['planHash'] ?? null;
    if ($winnerId <= 0 || $duplicateId <= 0 || !is_string($planHash) || $planHash === '') {
        return SlimUtils::renderErrorJSON($response, gettext('Choose the person to keep and the duplicate.'), [], 400, null, $request);
    }
    $picks = array_filter((array) ($body['picks'] ?? []), is_string(...));

    try {
        $moved = (new PersonMergeService())->merge(
            $winnerId,
            $duplicateId,
            $picks,
            ($body['confirmNoHead'] ?? false) === true,
            $planHash,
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
