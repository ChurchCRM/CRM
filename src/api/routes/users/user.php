<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\AuthenticationProviders\APITokenAuthentication;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserConfig;
use ChurchCRM\model\ChurchCRM\UserConfigQuery;
use ChurchCRM\model\ChurchCRM\UserConfigDefaultQuery;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Slim\Middleware\Api\UserMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\DateTimeUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

$app->group('/user/{userId:[0-9]+}', function (RouteCollectorProxy $group): void {
    $group->post('/apikey/regen', 'genAPIKey');
    $group->post('/apikey/revoke', 'revokeAPIKey');
    $group->post('/config/{key}', 'updateUserConfig');
})->add(UserMiddleware::class);

/**
 * @OA\Post(
 *     path="/user/{userId}/apikey/regen",
 *     summary="Regenerate the API key for a user",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\RequestBody(required=false,
 *         @OA\JsonContent(@OA\Property(property="expiresAt", type="string", format="date", nullable=true, description="Optional ISO date (YYYY-MM-DD) when the key expires"))
 *     ),
 *     @OA\Response(response=200, description="New API key",
 *         @OA\JsonContent(
 *             @OA\Property(property="apiKey", type="string"),
 *             @OA\Property(property="expiresAt", type="string", format="date", nullable=true)
 *         )
 *     ),
 *     @OA\Response(response=400, description="Invalid or past expiry date"),
 *     @OA\Response(response=403, description="Only the Owner can change the Owner's login")
 * )
 */
function genAPIKey(Request $request, Response $response, array $args): Response
{
    $user = $request->getAttribute('user');
    $ownerReason = OwnerService::protectedReason($user, AuthenticationManager::getCurrentUser());
    if ($ownerReason !== null) {
        return SlimUtils::renderErrorJSON($response, $ownerReason, [], 403);
    }

    $expiresAt = null;
    $input = $request->getParsedBody();
    if (is_array($input) && array_key_exists('expiresAt', $input) && $input['expiresAt'] !== null && $input['expiresAt'] !== '') {
        if (!is_string($input['expiresAt'])) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid expiry date'), [], 400);
        }
        $isoDate = DateTimeUtils::parseIsoDate($input['expiresAt']);
        if ($isoDate === '') {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid expiry date'), [], 400);
        }
        if ($isoDate < DateTimeUtils::getTodayDate()) {
            return SlimUtils::renderErrorJSON($response, gettext('Expiry date must be today or in the future'), [], 400);
        }
        $expiresAt = new \DateTimeImmutable($isoDate . ' 23:59:59', DateTimeUtils::getConfiguredTimezone());
    }

    $provider = AuthenticationManager::getAuthenticationProvider();
    if ($provider instanceof APITokenAuthentication) {
        $authExpiresAt = $provider->getCurrentUser()?->getApiKeyExpiresAt();
        if ($authExpiresAt !== null) {
            if ($expiresAt === null) {
                $expiresAt = $authExpiresAt;
            } elseif ($expiresAt > $authExpiresAt) {
                return SlimUtils::renderErrorJSON($response, gettext('An expiring API key cannot extend its own expiry date.'), [], 403);
            }
        }
    }

    $key = $user->issueApiKey($expiresAt);
    $user->save();
    $user->createTimeLineNote('api-key-regen');

    return SlimUtils::renderJSON($response, [
        'apiKey' => $key,
        'expiresAt' => $user->getApiKeyExpiresAt('Y-m-d'),
    ]);
}

/**
 * @OA\Post(
 *     path="/user/{userId}/apikey/revoke",
 *     summary="Revoke the API key for a user without changing their password",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Response(response=200, description="API key revoked"),
 *     @OA\Response(response=403, description="Only the Owner can change the Owner's login")
 * )
 */
function revokeAPIKey(Request $request, Response $response, array $args): Response
{
    /** @var User $user */
    $user = $request->getAttribute('user');
    $ownerReason = OwnerService::protectedReason($user, AuthenticationManager::getCurrentUser());
    if ($ownerReason !== null) {
        return SlimUtils::renderErrorJSON($response, $ownerReason, [], 403);
    }

    $hadKey = $user->getApiKey() !== null;
    $user->revokeApiKey();
    $user->save();
    if ($hadKey) {
        $user->createTimeLineNote('api-key-revoked');
    }

    return SlimUtils::renderSuccessJSON($response);
}

/**
 * @OA\Post(
 *     path="/user/{userId}/config/{key}",
 *     summary="Update a named config string for a user",
 *     tags={"Users"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="key", in="path", required=true, @OA\Schema(type="string")),
 *     @OA\RequestBody(required=true,
 *         @OA\JsonContent(@OA\Property(property="value", type="string"))
 *     ),
 *     @OA\Response(response=200, description="Updated config key/value pair"),
 *     @OA\Response(response=400, description="A string value is required"),
 *     @OA\Response(response=403, description="This setting is administrator-only, or the login is the Owner's"),
 *     @OA\Response(response=404, description="Unknown user configuration key")
 * )
 * @param array<string, mixed> $args
 */
function updateUserConfig(Request $request, Response $response, array $args): Response
{
    /** @var User $user */
    $user = $request->getAttribute('user');
    $ownerReason = OwnerService::protectedReason($user, AuthenticationManager::getCurrentUser());
    if ($ownerReason !== null) {
        return SlimUtils::renderErrorJSON($response, $ownerReason, [], 403);
    }
    $name = (string) $args['key'];
    $input = $request->getParsedBody();

    // Reject invalid payloads instead of passing arrays or missing values
    // into a string setting and surfacing PHP/ORM failures as HTTP 500.
    if (!is_array($input) || !array_key_exists('value', $input) || !is_string($input['value'])) {
        return SlimUtils::renderErrorJSON($response, gettext('A string value is required'), [], 400);
    }

    $config = UserConfigQuery::create()
        ->filterByPeronId($user->getId())
        ->filterByName($name)
        ->findOne();

    if ($config === null) {
        // Clone the default when the per-user row does not exist, but
        // authorize BEFORE cloning so a denied request cannot create a new
        // security-sensitive setting.
        $default = UserConfigDefaultQuery::create()
            ->filterByName($name)
            ->findOne();
        if ($default === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Unknown user configuration key'), [], 404);
        }
        $permission = $default->getPermission();
    } else {
        $permission = $config->getPermission();
    }

    if (!AuthenticationManager::getCurrentUser()->isAdmin() && $permission !== 'TRUE') {
        return SlimUtils::renderErrorJSON($response, gettext('Administrator permission required for this setting'), [], 403);
    }

    if ($config === null) {
        $config = new UserConfig();
        $config->setPeronId($user->getId())
            ->setId($default->getId())
            ->setName($default->getName())
            ->setValue($default->getValue())
            ->setType($default->getType())
            ->setCat($default->getCat())
            ->setTooltip($default->getTooltip())
            ->setPermission($default->getPermission());
    }

    $config->setValue($input['value']);
    $config->save();

    return SlimUtils::renderJSON($response, [$name => $input['value']]);
}
