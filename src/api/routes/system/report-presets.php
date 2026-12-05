<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Service\ReportPresetService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\StaffRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Routing\RouteCollectorProxy;
use Slim\Routing\RouteContext;

$app->group('/report-presets/{report:[a-z-]+}', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/report-presets/{report}",
     *     summary="List the current user's saved presets for one report",
     *     tags={"Reports"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="report", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Presets",
     *         @OA\JsonContent(@OA\Property(property="presets", type="array", @OA\Items(type="object")))
     *     ),
     *     @OA\Response(response=403, description="No access to this report"),
     *     @OA\Response(response=404, description="Unknown report")
     * )
     */
    $group->get('', function (Request $request, Response $response, array $args): Response {
        return SlimUtils::renderJSON($response, [
            'presets' => (new ReportPresetService())->list(AuthenticationManager::getCurrentUser(), $args['report']),
        ]);
    });

    /**
     * @OA\Post(
     *     path="/report-presets/{report}",
     *     summary="Save a preset; an existing name is replaced",
     *     description="Session callers send the X-CSRF-Token header.",
     *     tags={"Reports"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="report", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="name", type="string"),
     *             @OA\Property(property="options", type="object", description="Report form values by field name")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Saved preset id and the preset list"),
     *     @OA\Response(response=400, description="Invalid name or option"),
     *     @OA\Response(response=403, description="No access to this report"),
     *     @OA\Response(response=404, description="Unknown report")
     * )
     */
    $group->post('', function (Request $request, Response $response, array $args): Response {
        $body = (array) $request->getParsedBody();
        $user = AuthenticationManager::getCurrentUser();
        $service = new ReportPresetService();
        try {
            $id = $service->save(
                $user,
                $args['report'],
                is_string($body['name'] ?? null) ? $body['name'] : '',
                is_array($body['options'] ?? null) ? $body['options'] : []
            );
        } catch (InvalidArgumentException $exception) {
            return SlimUtils::renderErrorJSON($response, $exception->getMessage(), [], 400);
        }

        return SlimUtils::renderJSON($response, ['id' => $id, 'presets' => $service->list($user, $args['report'])]);
    });

    /**
     * @OA\Delete(
     *     path="/report-presets/{report}/{id}",
     *     summary="Delete one of the current user's presets",
     *     description="Session callers send the X-CSRF-Token header.",
     *     tags={"Reports"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="report", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="The remaining presets"),
     *     @OA\Response(response=403, description="No access to this report"),
     *     @OA\Response(response=404, description="No such preset")
     * )
     */
    $group->delete('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $user = AuthenticationManager::getCurrentUser();
        $service = new ReportPresetService();
        if (!$service->delete($user, $args['report'], (int) $args['id'])) {
            return SlimUtils::renderErrorJSON($response, gettext('Preset not found'), [], 404);
        }

        return SlimUtils::renderJSON($response, ['presets' => $service->list($user, $args['report'])]);
    });
})
    ->add(new CSRFMiddleware())
    ->add(function (Request $request, Handler $handler): Response {
        $report = RouteContext::fromRequest($request)->getRoute()->getArgument('report');
        $allowed = (new ReportPresetService())->canUse(AuthenticationManager::getCurrentUser(), $report);
        if ($allowed !== true) {
            return SlimUtils::renderErrorJSON(
                new \Laminas\Diactoros\Response(),
                $allowed === null ? gettext('Report not found') : gettext('User must be an Admin or have Finance permission'),
                [],
                $allowed === null ? 404 : 403
            );
        }

        return $handler->handle($request);
    })
    ->add(StaffRoleAuthMiddleware::class);
