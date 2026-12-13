<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Any signed-in staff user: the header update notice is shown to everyone.
 *
 * @OA\Post(
 *     path="/update-notice/click",
 *     summary="Record that the header update notice was followed",
 *     tags={"System"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true,
 *         @OA\JsonContent(@OA\Property(property="target", type="string", enum={"upgrade", "release_notes"}))
 *     ),
 *     @OA\Response(response=200, description="Recorded"),
 *     @OA\Response(response=400, description="Unknown target"),
 *     @OA\Response(response=403, description="Missing or invalid CSRF token on a session request")
 * )
 */
$app->post('/update-notice/click', function (Request $request, Response $response): Response {
    $target = ((array) $request->getParsedBody())['target'] ?? '';
    if (!is_string($target) || !in_array($target, TelemetryService::UPDATE_NOTICE_TARGETS, true)) {
        return SlimUtils::renderErrorJSON($response, 'Invalid target', [], 400);
    }

    $update = ChurchCRMReleaseManager::getCachedUpdate();
    if ($update !== null) {
        TelemetryService::captureUpdateNoticeClicked(
            $update->MAJOR . '.' . $update->MINOR . '.' . $update->PATCH,
            AuthenticationManager::getCurrentUser()->isAdmin(),
            $target,
        );
    }

    return SlimUtils::renderJSON($response, ['success' => true]);
})->add(new CSRFMiddleware());
