<?php

use ChurchCRM\Portal\Auth\LoginAsPerson;
use ChurchCRM\Portal\Auth\PortalSessionMiddleware;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\RequirePortalCapability;
use ChurchCRM\Portal\PortalApiMiddleware;
use ChurchCRM\Portal\PortalPledgeService;
use ChurchCRM\Portal\PortalSelfService;
use ChurchCRM\Portal\PortalSelfServiceException;
use ChurchCRM\Service\GivingScope;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Laminas\Diactoros\Response as Psr7Response;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteCollectorProxy;

/*
 * `/api/portal/giving/*` — the member's pledges (RFC 0004 §2.2), with the rules
 * of portal-me.php: the actor is the session's person, no person or family id
 * is accepted, an API key is refused, and every write carries the CSRF token.
 * An id outside the member's scope answers 404; one they may see but not change
 * answers 403. Dates are ISO Y-m-d.
 */

$pledgeService = static function (Request $request): PortalPledgeService {
    $actor = $request->getAttribute(PortalSelfService::ACTOR_ATTRIBUTE);

    return new PortalPledgeService($actor, GivingScope::forPortal($actor));
};

$pledgeError = static fn (Response $response, PortalSelfServiceException $e): Response => SlimUtils::renderErrorJSON(
    $response,
    $e->getMessage(),
    [],
    $e->getStatus()
);

/** @return array<string, mixed> */
$pledgeBody = static fn (Request $request): array => (array) ($request->getParsedBody() ?? []);

$app->group('/portal/giving', function (RouteCollectorProxy $group) use ($pledgeService, $pledgeError, $pledgeBody): void {
    /**
     * @OA\Get(
     *     path="/portal/giving/pledges",
     *     operationId="portalGivingPledges",
     *     summary="The signed-in member's pledges, with pledged, given and remaining",
     *     description="A head of household sees the household's pledges and their own; anyone else sees only their own (D3). Also lists the funds the church offers.",
     *     tags={"Member Portal"},
     *     @OA\Response(response=200, description="Pledge cards, offered funds and whether the member can pledge for the household"),
     *     @OA\Response(response=403, description="Not signed in as a person, or an API key was sent"),
     *     @OA\Response(response=404, description="Giving is off in the Member Portal")
     * )
     */
    $group->get('/pledges', function (Request $request, Response $response) use ($pledgeService): Response {
        $service = $pledgeService($request);

        return SlimUtils::renderJSON($response, [
            'pledges'               => $service->cards(),
            'funds'                 => $service->funds(),
            'canPledgeForHousehold' => $service->canPledgeForHousehold(),
        ]);
    });

    /**
     * @OA\Post(
     *     path="/portal/giving/pledges",
     *     operationId="portalGivingAddPledge",
     *     summary="Add a pledge to one fund for one fiscal year",
     *     tags={"Member Portal"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"fund","amount","schedule","start"},
     *         @OA\Property(property="fund", type="integer", description="An active fund the church offers in the portal"),
     *         @OA\Property(property="owner", type="string", enum={"me","household"}, description="household for a head of household only"),
     *         @OA\Property(property="amount", type="number", description="Amount per gift, 0.01 to 999,999.99"),
     *         @OA\Property(property="schedule", type="string", enum={"Once","Weekly","Monthly","Quarterly"}),
     *         @OA\Property(property="start", type="string", format="date", description="In this fiscal year or the next"),
     *         @OA\Property(property="end", type="string", format="date", nullable=true, description="No later than that fiscal year's end")
     *     )),
     *     @OA\Response(response=201, description="The new pledge card"),
     *     @OA\Response(response=400, description="A field is missing or out of range"),
     *     @OA\Response(response=403, description="A household pledge from someone who is not head of household"),
     *     @OA\Response(response=409, description="The owner already has a pledge for this fund this year")
     * )
     */
    $group->post('/pledges', function (Request $request, Response $response) use ($pledgeService, $pledgeError, $pledgeBody): Response {
        try {
            return SlimUtils::renderJSON($response, ['pledge' => $pledgeService($request)->create($pledgeBody($request))], 201);
        } catch (PortalSelfServiceException $e) {
            return $pledgeError($response, $e);
        }
    });

    /**
     * @OA\Put(
     *     path="/portal/giving/pledges/{id}",
     *     operationId="portalGivingEditPledge",
     *     summary="Change a pledge's amount per gift, schedule, start or end; the total is recomputed",
     *     tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         @OA\Property(property="amount", type="number"),
     *         @OA\Property(property="schedule", type="string"),
     *         @OA\Property(property="start", type="string", format="date"),
     *         @OA\Property(property="end", type="string", format="date", nullable=true)
     *     )),
     *     @OA\Response(response=200, description="The pledge card after the change"),
     *     @OA\Response(response=400, description="A field is missing or out of range"),
     *     @OA\Response(response=403, description="The member can see this pledge but not change it"),
     *     @OA\Response(response=404, description="No such pledge in the member's scope"),
     *     @OA\Response(response=409, description="The owner already has a pledge for the new fiscal year")
     * )
     */
    $group->put('/pledges/{id:[0-9]+}', function (Request $request, Response $response, array $args) use ($pledgeService, $pledgeError, $pledgeBody): Response {
        try {
            return SlimUtils::renderJSON($response, ['pledge' => $pledgeService($request)->update((int) $args['id'], $pledgeBody($request))]);
        } catch (PortalSelfServiceException $e) {
            return $pledgeError($response, $e);
        }
    });

    /**
     * @OA\Post(
     *     path="/portal/giving/pledges/{id}/end",
     *     operationId="portalGivingEndPledge",
     *     summary="End a pledge; what was given stays and the total shrinks to the gifts up to the end",
     *     tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(@OA\JsonContent(@OA\Property(property="date", type="string", format="date", description="Default today"))),
     *     @OA\Response(response=200, description="The pledge card after the change"),
     *     @OA\Response(response=400, description="The date is before the start or after the fiscal year"),
     *     @OA\Response(response=403, description="The member can see this pledge but not change it"),
     *     @OA\Response(response=404, description="No such pledge in the member's scope")
     * )
     */
    $group->post('/pledges/{id:[0-9]+}/end', function (Request $request, Response $response, array $args) use ($pledgeService, $pledgeError, $pledgeBody): Response {
        $date = $pledgeBody($request)['date'] ?? null;
        try {
            return SlimUtils::renderJSON($response, ['pledge' => $pledgeService($request)->end((int) $args['id'], is_string($date) && $date !== '' ? $date : null)]);
        } catch (PortalSelfServiceException $e) {
            return $pledgeError($response, $e);
        }
    });

    /**
     * @OA\Delete(
     *     path="/portal/giving/pledges/{id}",
     *     operationId="portalGivingDeletePledge",
     *     summary="Delete a pledge nothing has been given toward",
     *     tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Deleted"),
     *     @OA\Response(response=403, description="The member can see this pledge but not change it"),
     *     @OA\Response(response=404, description="No such pledge in the member's scope"),
     *     @OA\Response(response=409, description="Gifts have been given toward it; end it instead")
     * )
     */
    $group->delete('/pledges/{id:[0-9]+}', function (Request $request, Response $response, array $args) use ($pledgeService, $pledgeError): Response {
        try {
            $pledgeService($request)->delete((int) $args['id']);

            return SlimUtils::renderSuccessJSON($response);
        } catch (PortalSelfServiceException $e) {
            return $pledgeError($response, $e);
        }
    });

    /**
     * @OA\Get(
     *     path="/portal/giving/pledges/{id}/gifts",
     *     operationId="portalGivingPledgeGifts",
     *     summary="The recorded payments counted toward a pledge",
     *     tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Date, amount and method of each gift"),
     *     @OA\Response(response=404, description="No such pledge in the member's scope")
     * )
     */
    $group->get('/pledges/{id:[0-9]+}/gifts', function (Request $request, Response $response, array $args) use ($pledgeService, $pledgeError): Response {
        try {
            return SlimUtils::renderJSON($response, ['gifts' => $pledgeService($request)->gifts((int) $args['id'])]);
        } catch (PortalSelfServiceException $e) {
            return $pledgeError($response, $e);
        }
    });
})->add(function (Request $request, RequestHandlerInterface $handler): Response {
    // Login as Person (T21): pledges show only to an administrator with Finance, and
    // never change, even where the church lets Login as Person make changes.
    if (LoginAsPerson::isActive()) {
        if (LoginAsPerson::administrator()?->isFinanceEnabled() !== true) {
            return SlimUtils::renderErrorJSON(new Psr7Response(), gettext('Giving is not available in the Member Portal.'), [], 404);
        }
        if (LoginAsPerson::isWriteMethod($request->getMethod())) {
            return SlimUtils::renderErrorJSON(new Psr7Response(), gettext('Pledges cannot be changed while you are signed in as another person.'), ['reason' => 'login_as_person'], 409);
        }
    }

    return $handler->handle($request);
})->add(RequirePortalCapability::any(CorePortalCapabilities::GIVING_PLEDGES))
    ->add(new CSRFMiddleware())->add(new PortalApiMiddleware())->add(new PortalSessionMiddleware());
