<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Exceptions\FamilyMergeBlockedException;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\Service\FamilyMergeService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\InputUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Served at /admin/api/*. AdminRoleAuthMiddleware gates every route in this app.
$app->get('/api/family-merge/preview', 'previewFamilyMergeAPI');
$app->post('/api/family-merge', 'mergeFamilyRecordsAPI')->add(new CSRFMiddleware());

/**
 * @OA\Get(
 *     path="/api/family-merge/preview",
 *     operationId="previewFamilyMerge",
 *     summary="What merging a duplicate family into a kept family would do (Admin role)",
 *     description="Values that differ (each with a pick key), values the kept family takes because its own are empty, the duplicate family's members (who all move), members of the two families who look like the same person (they stay separate records), counts of what moves by kind, warnings, blockers, and the planHash a merge must send back.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="winner", in="query", required=true, @OA\Schema(type="integer", example=12)),
 *     @OA\Parameter(name="duplicate", in="query", required=true, @OA\Schema(type="integer", example=34)),
 *     @OA\Response(response=200, description="The merge plan",
 *         @OA\JsonContent(
 *             @OA\Property(property="blockers", type="array", @OA\Items(type="string")),
 *             @OA\Property(property="conflicts", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="key", type="string", example="family:Envelope"),
 *                 @OA\Property(property="label", type="string", example="Envelope"),
 *                 @OA\Property(property="winner", type="string"),
 *                 @OA\Property(property="duplicate", type="string")
 *             )),
 *             @OA\Property(property="fills", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="label", type="string"),
 *                 @OA\Property(property="value", type="string")
 *             )),
 *             @OA\Property(property="members", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="id", type="integer"),
 *                 @OA\Property(property="name", type="string"),
 *                 @OA\Property(property="role", type="string"),
 *                 @OA\Property(property="url", type="string")
 *             )),
 *             @OA\Property(property="samePeople", type="array", @OA\Items(type="object")),
 *             @OA\Property(property="moves", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="label", type="string", example="Pledges and payments"),
 *                 @OA\Property(property="count", type="integer", example=3)
 *             )),
 *             @OA\Property(property="warnings", type="array", @OA\Items(type="string")),
 *             @OA\Property(property="planHash", type="string")
 *         )
 *     ),
 *     @OA\Response(response=400, description="Missing ids"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=403, description="Admin role required"),
 *     @OA\Response(response=404, description="Family not found")
 * )
 */
function previewFamilyMergeAPI(Request $request, Response $response): Response
{
    $params = $request->getQueryParams();
    $winnerId = InputUtils::filterInt($params['winner'] ?? null);
    $duplicateId = InputUtils::filterInt($params['duplicate'] ?? null);
    if ($winnerId <= 0 || $duplicateId <= 0) {
        return SlimUtils::renderErrorJSON($response, gettext('Choose the family to keep and the duplicate.'), [], 400, null, $request);
    }
    $winner = FamilyQuery::create()->findPk($winnerId);
    $duplicate = FamilyQuery::create()->findPk($duplicateId);
    if ($winner === null || $duplicate === null) {
        return SlimUtils::renderErrorJSON($response, gettext('Family not found'), [], 404, null, $request);
    }

    return SlimUtils::renderJSON($response, (new FamilyMergeService())->preview($winner, $duplicate));
}

/**
 * @OA\Post(
 *     path="/api/family-merge",
 *     operationId="mergeFamilyRecords",
 *     summary="Merge a duplicate family into the family that is kept, then remove the duplicate family (Admin role)",
 *     description="The duplicate family's members move into the kept family, and its pledges and payments, notes, properties, custom fields and email history re-point to the kept family, in one transaction. The member people are not merged. The duplicate family is then deleted. One-way. Each conflicting value keeps the kept family's value unless its pick key is sent as 'duplicate'. planHash must be the one GET /admin/api/family-merge/preview returned; when the families have changed since, nothing happens. A note on the kept family records the merge.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true, @OA\JsonContent(
 *         required={"winnerId","duplicateId","planHash"},
 *         @OA\Property(property="winnerId", type="integer", example=12),
 *         @OA\Property(property="duplicateId", type="integer", example=34),
 *         @OA\Property(property="picks", type="object", description="Conflict key => 'duplicate'", example={"family:Envelope": "duplicate", "custom:c5": "duplicate"}),
 *         @OA\Property(property="planHash", type="string", description="planHash from GET /admin/api/family-merge/preview")
 *     )),
 *     @OA\Response(response=200, description="Merged",
 *         @OA\JsonContent(
 *             @OA\Property(property="success", type="boolean", example=true),
 *             @OA\Property(property="url", type="string", example="/people/family/12"),
 *             @OA\Property(property="moved", type="array", @OA\Items(type="object",
 *                 @OA\Property(property="label", type="string", example="Members"),
 *                 @OA\Property(property="count", type="integer", example=3)
 *             ))
 *         )
 *     ),
 *     @OA\Response(response=400, description="Missing ids or planHash"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=403, description="Admin role required, or an invalid CSRF token"),
 *     @OA\Response(response=409, description="The merge is blocked, or the families changed since the confirmation; nothing changed")
 * )
 */
function mergeFamilyRecordsAPI(Request $request, Response $response): Response
{
    $body = (array) $request->getParsedBody();
    $winnerId = InputUtils::filterInt($body['winnerId'] ?? null);
    $duplicateId = InputUtils::filterInt($body['duplicateId'] ?? null);
    $planHash = $body['planHash'] ?? null;
    if ($winnerId <= 0 || $duplicateId <= 0 || !is_string($planHash) || $planHash === '') {
        return SlimUtils::renderErrorJSON($response, gettext('Choose the family to keep and the duplicate.'), [], 400, null, $request);
    }
    $picks = array_filter((array) ($body['picks'] ?? []), is_string(...));

    try {
        $moved = (new FamilyMergeService())->merge(
            $winnerId,
            $duplicateId,
            $picks,
            $planHash,
            (int) AuthenticationManager::getCurrentUser()->getId(),
        );
    } catch (FamilyMergeBlockedException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409, null, $request);
    } catch (\InvalidArgumentException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, null, $request);
    }

    return SlimUtils::renderJSON($response, [
        'success' => true,
        'url' => Family::getFamilyViewURIForId($winnerId),
        'moved' => $moved,
    ]);
}
