<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Exceptions\RegisterEntryRefusedException;
use ChurchCRM\model\ChurchCRM\LifecycleRecord;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\LifecycleRegisterService;
use ChurchCRM\Slim\Middleware\Api\PersonMiddleware;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\ChurchRegisterWriteRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

/**
 * @param list<array{type: string, message: string}> $notices
 */
function registerPayload(LifecycleRegisterService $service, Person $person, array $notices = []): array
{
    return [
        'entries' => $service->entriesForPerson((int) $person->getId()),
        'types' => $service->typeChoices(),
        'notices' => $notices,
    ];
}

/**
 * @OA\Get(
 *     path="/person/{personId}/register",
 *     operationId="getPersonRegisterEntries",
 *     summary="A person's church register entries, newest first",
 *     description="Baptism, marriage, funeral and other register entries where the person is the subject or the marriage partner, plus the active register types.",
 *     tags={"People"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer", example=1)),
 *     @OA\Response(response=200, description="Entries and register types"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=404, description="Person not found")
 * )
 * @OA\Post(
 *     path="/person/{personId}/register",
 *     operationId="addPersonRegisterEntry",
 *     summary="Record a church register entry on a person",
 *     description="A marriage entry needs a partner (partnerId or partnerName). Saving a marriage fills a blank family wedding date when both partners are in the same family; notices say what happened. Send a new createToken for each entry and the same one when retrying: a repeated token adds nothing.",
 *     tags={"People"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer", example=1)),
 *     @OA\RequestBody(required=true, @OA\JsonContent(required={"typeId","date"},
 *         @OA\Property(property="typeId", type="integer"),
 *         @OA\Property(property="date", type="string", format="date"),
 *         @OA\Property(property="createToken", type="string", maxLength=36),
 *         @OA\Property(property="partnerId", type="integer", nullable=true),
 *         @OA\Property(property="partnerName", type="string", maxLength=150),
 *         @OA\Property(property="officiantId", type="integer", nullable=true),
 *         @OA\Property(property="officiantName", type="string", maxLength=150),
 *         @OA\Property(property="witnesses", type="string", maxLength=500),
 *         @OA\Property(property="place", type="string", maxLength=255),
 *         @OA\Property(property="volume", type="string", maxLength=20),
 *         @OA\Property(property="page", type="string", maxLength=20),
 *         @OA\Property(property="entryNumber", type="string", maxLength=20),
 *         @OA\Property(property="remarks", type="string", maxLength=1000)
 *     )),
 *     @OA\Response(response=201, description="The person's entries after the change, with notices"),
 *     @OA\Response(response=400, description="Invalid type, date, partner or field length"),
 *     @OA\Response(response=403, description="Permission to record church register entries required")
 * )
 * @OA\Put(
 *     path="/person/{personId}/register/{entryId}",
 *     operationId="updatePersonRegisterEntry",
 *     summary="Change a register entry on a person (subject or marriage partner)",
 *     tags={"People"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="entryId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="The person's entries after the change, with notices"),
 *     @OA\Response(response=400, description="Invalid input"),
 *     @OA\Response(response=403, description="Permission to record church register entries required"),
 *     @OA\Response(response=404, description="Entry not found on this person")
 * )
 * @OA\Delete(
 *     path="/person/{personId}/register/{entryId}",
 *     operationId="removePersonRegisterEntry",
 *     summary="Remove a register entry; the family wedding date and date deceased are left as they are",
 *     tags={"People"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="entryId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="The person's entries after the change"),
 *     @OA\Response(response=403, description="Permission to record church register entries required"),
 *     @OA\Response(response=404, description="Entry not found on this person")
 * )
 */
$app->group('/person/{personId:[0-9]+}/register', function (RouteCollectorProxy $group): void {
    $group->get('', function (Request $request, Response $response): Response {
        return SlimUtils::renderJSON($response, registerPayload(new LifecycleRegisterService(), $request->getAttribute('person')));
    });

    $group->post('', function (Request $request, Response $response): Response {
        /** @var Person $person */
        $person = $request->getAttribute('person');
        $service = new LifecycleRegisterService();
        try {
            $notices = $service->add($person, (array) $request->getParsedBody(), (int) AuthenticationManager::getCurrentUser()->getId());
        } catch (RegisterEntryRefusedException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }

        return SlimUtils::renderJSON($response, registerPayload($service, $person, $notices), 201);
    })->add(ChurchRegisterWriteRoleAuthMiddleware::class);

    $group->put('/{entryId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        /** @var Person $person */
        $person = $request->getAttribute('person');
        $service = new LifecycleRegisterService();
        try {
            $notices = $service->changeForPerson(
                $person,
                (int) $args['entryId'],
                fn (LifecycleRecord $record): array => $service->update($record, (array) $request->getParsedBody(), (int) AuthenticationManager::getCurrentUser()->getId())
            );
        } catch (RegisterEntryRefusedException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }
        if ($notices === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Register entry not found'), [], 404);
        }

        return SlimUtils::renderJSON($response, registerPayload($service, $person, $notices));
    })->add(ChurchRegisterWriteRoleAuthMiddleware::class);

    $group->delete('/{entryId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        /** @var Person $person */
        $person = $request->getAttribute('person');
        $service = new LifecycleRegisterService();
        $removed = $service->changeForPerson($person, (int) $args['entryId'], function (LifecycleRecord $record) use ($service): bool {
            $service->remove($record);

            return true;
        });
        if ($removed === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Register entry not found'), [], 404);
        }

        return SlimUtils::renderJSON($response, registerPayload($service, $person));
    })->add(ChurchRegisterWriteRoleAuthMiddleware::class);
})->add(new CSRFMiddleware())->add(new PersonMiddleware());
