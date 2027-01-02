<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Service\Export\ExportJobService;
use ChurchCRM\Slim\Middleware\Request\Auth\StaffRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

$app->group('/exports', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/exports",
     *     summary="List the signed-in user's exports",
     *     tags={"System"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="That user's exports only",
     *         @OA\JsonContent(@OA\Property(property="exports", type="array", @OA\Items(type="object")))
     *     ),
     *     @OA\Response(response=401, description="Not signed in"),
     *     @OA\Response(response=403, description="Not a staff user")
     * )
     */
    $group->get('', function (Request $request, Response $response): Response {
        $user = AuthenticationManager::getCurrentUser();

        return SlimUtils::renderJSON($response, [
            'exports' => (new ExportJobService())->listFor($user),
        ]);
    });

    /**
     * @OA\Get(
     *     path="/exports/notices",
     *     summary="Unseen ready or failed exports for the signed-in user",
     *     tags={"System"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Notices, and whether a job is still running",
     *         @OA\JsonContent(
     *             @OA\Property(property="inProgress", type="boolean"),
     *             @OA\Property(property="notices", type="array", @OA\Items(type="object"))
     *         )
     *     ),
     *     @OA\Response(response=401, description="Not signed in"),
     *     @OA\Response(response=403, description="Not a staff user")
     * )
     */
    $group->get('/notices', function (Request $request, Response $response): Response {
        return SlimUtils::renderJSON($response, (new ExportJobService())->notices(AuthenticationManager::getCurrentUser()));
    });

    /**
     * @OA\Get(
     *     path="/exports/{id}",
     *     summary="One export belonging to the signed-in user",
     *     tags={"System"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Status of that user's export"),
     *     @OA\Response(response=403, description="Staff only, or the user no longer has the export's permission"),
     *     @OA\Response(response=404, description="No such export for this user")
     * )
     */
    $group->get('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $service = new ExportJobService();
        $user = AuthenticationManager::getCurrentUser();
        $job = $service->owned((int) $args['id'], $user);
        if ($job === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Not found'), [], 404);
        }

        return SlimUtils::renderJSON($response, $service->present($job, $user));
    });

    /**
     * @OA\Get(
     *     path="/exports/{id}/file",
     *     summary="Download one ready export belonging to the signed-in user",
     *     tags={"System"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="The file. Private, and not stored by the browser."),
     *     @OA\Response(response=403, description="The user no longer has the export's permission"),
     *     @OA\Response(response=404, description="No such export for this user, or the file is not ready")
     * )
     */
    $group->get('/{id:[0-9]+}/file', function (Request $request, Response $response, array $args): Response {
        $service = new ExportJobService();
        $user = AuthenticationManager::getCurrentUser();
        $job = $service->owned((int) $args['id'], $user);
        if ($job === null || $job->getStatus() !== ExportJobService::READY) {
            return SlimUtils::renderErrorJSON($response, gettext('Not found'), [], 404);
        }
        if (!$service->permitted($job, $user)) {
            return SlimUtils::renderErrorJSON($response, gettext('Access Denied'), [], 403);
        }
        try {
            $bytes = $service->read($job);
        } catch (\Throwable) {
            return SlimUtils::renderErrorJSON($response, gettext('Not found'), [], 404);
        }
        // Someone who has the file needs no ready message.
        $service->markSeen($job);
        $type = (string) $job->getContentType();
        $response->getBody()->write($bytes);

        return $response
            ->withHeader('Content-Type', $type !== '' ? $type : 'application/octet-stream')
            ->withHeader('Content-Disposition', $service->contentDisposition($job))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    });

    /**
     * @OA\Post(
     *     path="/exports/{id}/seen",
     *     summary="Mark one of the signed-in user's export notices as seen",
     *     tags={"System"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Marked seen"),
     *     @OA\Response(response=404, description="No such export for this user")
     * )
     */
    $group->post('/{id:[0-9]+}/seen', function (Request $request, Response $response, array $args): Response {
        $service = new ExportJobService();
        $job = $service->owned((int) $args['id'], AuthenticationManager::getCurrentUser());
        if ($job === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Not found'), [], 404);
        }
        $service->markSeen($job);

        return SlimUtils::renderJSON($response, ['ok' => true]);
    });

    /**
     * @OA\Post(
     *     path="/exports/{id}/retry",
     *     summary="Run one of the signed-in user's failed exports again",
     *     tags={"System"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="JSON: the export is preparing again"),
     *     @OA\Response(response=404, description="No such export for this user"),
     *     @OA\Response(response=409, description="That export is already being prepared")
     * )
     */
    $group->post('/{id:[0-9]+}/retry', function (Request $request, Response $response, array $args): Response {
        $service = new ExportJobService();
        $user = AuthenticationManager::getCurrentUser();
        $job = $service->owned((int) $args['id'], $user);
        if ($job === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Not found'), [], 404);
        }
        $status = (string) $job->getStatus();
        if ($status === ExportJobService::PENDING || $status === ExportJobService::RUNNING) {
            return SlimUtils::renderErrorJSON($response, gettext('Preparing your export. You can keep working.'), [], 409);
        }
        $service->retry($job);

        return SlimUtils::renderJSON($response, [
            'exportId' => (int) $job->getId(),
            'status' => 'preparing',
            'message' => gettext('Preparing your export. You can keep working.'),
        ]);
    });

    /**
     * @OA\Delete(
     *     path="/exports/{id}",
     *     summary="Delete one of the signed-in user's exports",
     *     tags={"System"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Deleted"),
     *     @OA\Response(response=404, description="No such export for this user")
     * )
     */
    $group->delete('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $service = new ExportJobService();
        $user = AuthenticationManager::getCurrentUser();
        $job = $service->owned((int) $args['id'], $user);
        if ($job === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Not found'), [], 404);
        }
        $service->delete($job);

        return SlimUtils::renderJSON($response, ['exports' => $service->listFor($user)]);
    });
})->add(StaffRoleAuthMiddleware::class);
