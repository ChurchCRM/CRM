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
 * The upgrade target is administrator-only, matching the rendered menu;
 * release notes are captured for both roles. The version is the one rendered
 * in the tab, so a release-cache change between render and click does not
 * reattribute the click. Clients that send no version fall back to the
 * cached update.
 *
 * @OA\Post(
 *     path="/update-notice/click",
 *     summary="Record that the header update notice was followed",
 *     tags={"System"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true,
 *         @OA\JsonContent(
 *             @OA\Property(property="target", type="string", enum={"upgrade", "release_notes"}),
 *             @OA\Property(property="version", type="string", example="7.9.1", description="Version shown in the rendered notice, in x.y.z format. Omit to use the cached update version.")
 *         )
 *     ),
 *     @OA\Response(response=200, description="Recorded"),
 *     @OA\Response(response=400, description="Unknown target or malformed version"),
 *     @OA\Response(response=403, description="Upgrade target from a non-administrator, or missing or invalid CSRF token on a session request")
 * )
 */
$app->post('/update-notice/click', function (Request $request, Response $response): Response {
    $body = (array) $request->getParsedBody();
    $target = $body['target'] ?? '';
    if (!is_string($target) || !in_array($target, TelemetryService::UPDATE_NOTICE_TARGETS, true)) {
        return SlimUtils::renderErrorJSON($response, 'Invalid target', [], 400);
    }

    $isAdmin = AuthenticationManager::getCurrentUser()->isAdmin();
    if ($target === 'upgrade' && !$isAdmin) {
        return SlimUtils::renderErrorJSON($response, 'Upgrade is available to administrators only', [], 403);
    }

    if (array_key_exists('version', $body)) {
        $version = $body['version'];
        if (!is_string($version) || preg_match('/\A\d+\.\d+\.\d+\z/', $version) !== 1) {
            return SlimUtils::renderErrorJSON($response, 'Invalid version', [], 400);
        }
    } else {
        $update = ChurchCRMReleaseManager::getCachedUpdate();
        $version = $update === null ? null : $update->MAJOR . '.' . $update->MINOR . '.' . $update->PATCH;
    }

    if ($version !== null) {
        TelemetryService::captureUpdateNoticeClicked($version, $isAdmin, $target);
    }

    return SlimUtils::renderJSON($response, ['success' => true]);
})->add(new CSRFMiddleware());
