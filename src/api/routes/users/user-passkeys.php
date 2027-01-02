<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\Authentication\WebAuthn\PasskeyCodec;
use ChurchCRM\Authentication\WebAuthn\StaffPasskeySite;
use ChurchCRM\Exceptions\StaffPasskeyManagementBlockedException;
use ChurchCRM\Service\StaffPasskeyService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

/**
 * The signed-in user's own staff passkeys. Adding one does not turn off
 * two-factor authentication. A forced password change is refused here; an
 * overdue authenticator-app enrollment may still add a passkey, and the
 * mandate stays in force.
 */
$app->group('/user/current/passkeys', function (RouteCollectorProxy $group): void {
    $group->get('', 'listOwnStaffPasskeys');
    $group->post('/confirm', 'confirmOwnStaffPasskey');
    $group->post('/options', 'ownStaffPasskeyOptions');
    $group->post('', 'addOwnStaffPasskey');
    $group->delete('/{passkeyId:[0-9]+}', 'removeOwnStaffPasskey');
})->add(new CSRFMiddleware());

/**
 * @OA\Get(
 *     path="/user/current/passkeys",
 *     summary="List the signed-in user's staff passkeys",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Response(response=200, description="Passkeys and whether another one can be added")
 * )
 */
function listOwnStaffPasskeys(Request $request, Response $response, array $args): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $service = new StaffPasskeyService();

    return SlimUtils::renderJSON($response, [
        'passkeys' => $service->listForUser((int) $user->getId()),
        'enabled' => StaffPasskeySite::isTurnedOn(),
        'available' => StaffPasskeySite::isAvailable($request),
        'needsPassword' => $service->managementBlock($user) === null && $service->needsStepUp($user),
        'problem' => $service->managementBlock($user) ?? (!StaffPasskeySite::isTurnedOn() ? gettext('Passkeys are turned off.') : StaffPasskeySite::requestProblem($request)),
    ]);
}

/**
 * @OA\Post(
 *     path="/user/current/passkeys/confirm",
 *     summary="Confirm the current password before adding or removing a staff passkey",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true, @OA\JsonContent(required={"password"}, @OA\Property(property="password", type="string"))),
 *     @OA\Response(response=200, description="Password accepted for the next few minutes"),
 *     @OA\Response(response=403, description="Password did not match, or a forced password change is in the way")
 * )
 */
function confirmOwnStaffPasskey(Request $request, Response $response, array $args): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $body = $request->getParsedBody();
    $password = is_array($body) && is_string($body['password'] ?? null) ? $body['password'] : '';
    $problem = (new StaffPasskeyService())->confirmPassword($user, $password);
    if ($problem !== null) {
        return SlimUtils::renderJSON($response, ['success' => false, 'message' => $problem], 403);
    }

    return SlimUtils::renderSuccessJSON($response);
}

/**
 * @OA\Post(
 *     path="/user/current/passkeys/options",
 *     summary="WebAuthn creation options for a new staff passkey",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Response(response=200, description="Public key creation options"),
 *     @OA\Response(response=403, description="Passkeys are unavailable, or a password is required first")
 * )
 */
function ownStaffPasskeyOptions(Request $request, Response $response, array $args): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $service = new StaffPasskeyService();
    $problem = $service->addBlock($request, $user);
    if ($problem !== null) {
        return SlimUtils::renderJSON($response, ['message' => $problem], 403);
    }

    return SlimUtils::renderJSON($response, ['publicKey' => $service->addOptions($user)]);
}

/**
 * @OA\Post(
 *     path="/user/current/passkeys",
 *     summary="Store a new staff passkey. Does not disable two-factor authentication",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\RequestBody(required=true, @OA\JsonContent(
 *         required={"clientDataJSON","attestationObject"},
 *         @OA\Property(property="clientDataJSON", type="string"),
 *         @OA\Property(property="attestationObject", type="string"),
 *         @OA\Property(property="transports", type="array", @OA\Items(type="string"))
 *     )),
 *     @OA\Response(response=200, description="Passkey stored"),
 *     @OA\Response(response=400, description="The ceremony was not accepted")
 * )
 */
function addOwnStaffPasskey(Request $request, Response $response, array $args): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $service = new StaffPasskeyService();
    $problem = $service->addBlock($request, $user);
    if ($problem !== null) {
        return SlimUtils::renderJSON($response, ['message' => $problem], 403);
    }

    $body = (array) $request->getParsedBody();
    $transports = is_array($body['transports'] ?? null) ? array_values(array_filter($body['transports'], 'is_string')) : [];
    $provider = AuthenticationManager::getAuthenticationProvider();
    $saved = $service->add(
        $user,
        (string) PasskeyCodec::fromBase64Url((string) ($body['clientDataJSON'] ?? '')),
        (string) PasskeyCodec::fromBase64Url((string) ($body['attestationObject'] ?? '')),
        $transports,
        $request->getHeaderLine('User-Agent'),
        $provider instanceof LocalAuthentication ? $provider->getPasswordStamp() : null
    );
    if ($saved !== null) {
        return SlimUtils::renderJSON($response, ['message' => $saved], 400);
    }

    return SlimUtils::renderJSON($response, [
        'message' => gettext('Your passkey was added. Next time, sign in with it on this device.'),
        'passkeys' => $service->listForUser((int) $user->getId()),
    ]);
}

/**
 * @OA\Delete(
 *     path="/user/current/passkeys/{passkeyId}",
 *     summary="Remove one of the signed-in user's staff passkeys",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="passkeyId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="Passkey removed"),
 *     @OA\Response(response=404, description="That passkey is not on this account")
 * )
 */
function removeOwnStaffPasskey(Request $request, Response $response, array $args): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $service = new StaffPasskeyService();
    $problem = $service->removeBlock($user);
    if ($problem !== null) {
        return SlimUtils::renderJSON($response, ['message' => $problem], 403);
    }
    try {
        $removed = $service->remove((int) $user->getId(), (int) $args['passkeyId'], $user);
    } catch (StaffPasskeyManagementBlockedException $e) {
        return SlimUtils::renderJSON($response, ['message' => $e->getMessage()], 403);
    }
    if (!$removed) {
        return SlimUtils::renderJSON($response, ['message' => gettext('That passkey is not on this account.')], 404);
    }

    return SlimUtils::renderJSON($response, [
        'message' => gettext('The passkey was removed.'),
        'passkeys' => $service->listForUser((int) $user->getId()),
    ]);
}
