<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\Service\EnvelopeService;
use Propel\Runtime\Propel;
use ChurchCRM\Service\GradePromotionService;
use ChurchCRM\Service\MemberSignInSettingsService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

// Registered first so it takes precedence over the general setting route.
$app->post('/api/system/config/{configName:sAuthorizationMode|bExpenseAllowSelfApproval}[/]', 'setConfigValueByNameAPI')
    ->add(new CSRFMiddleware())
    ->add(AdminRoleAuthMiddleware::class);

// AdminAppRoleAuthMiddleware also allows delegated access to specific setting keys.
$app->group('/api/system/config/{configName}', function (RouteCollectorProxy $group): void {
    $group->get('', 'getConfigValueByNameAPI');
    $group->post('', 'setConfigValueByNameAPI');
    $group->get('/', 'getConfigValueByNameAPI');
    $group->post('/', 'setConfigValueByNameAPI');
});

/**
 * @OA\Get(
 *     path="/admin/api/system/config/{configName}",
 *     operationId="getSystemConfigValue",
 *     summary="Get the current value of a system setting",
 *     description="Returns the stored value, or the shipped default when none is stored. Password settings always return an empty value.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="configName", in="path", required=true, @OA\Schema(type="string"), example="iSMTPTimeout"),
 *     @OA\Response(response=200, description="Setting value",
 *         @OA\JsonContent(@OA\Property(property="value", type="string", example="10"))
 *     ),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=403, description="Admin role required"),
 *     @OA\Response(response=404, description="Configuration item not found")
 * )
 * @param array<string, mixed> $args
 */
function getConfigValueByNameAPI(Request $request, Response $response, array $args): Response
{
    $configName = $args['configName'];
    $configItem = SystemConfig::getConfigItem($configName);
    if ($configItem === null) {
        return SlimUtils::renderErrorJSON($response, gettext('Configuration item not found'), [], 404, null, $request);
    }

    // Never return password values to the browser
    if ($configItem->getType() === 'password') {
        return SlimUtils::renderJSON($response, ['value' => '']);
    }

    return SlimUtils::renderJSON($response, ['value' => SystemConfig::getValue($configName)]);
}

/**
 * @OA\Post(
 *     path="/admin/api/system/config/{configName}",
 *     operationId="setSystemConfigValue",
 *     summary="Set the value of a system setting",
 *     description="An empty value for a password setting keeps the stored password. For sLocationIQApiKey only, passing boolean clear: true clears the stored key (ignored for all other settings; non-true values such as false or form-encoded 'false' preserve the stored key). A number setting takes a number; it takes an empty value only when its shipped default is empty. A session request that sets sAuthorizationMode or bExpenseAllowSelfApproval needs an X-CSRF-Token header.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="configName", in="path", required=true, @OA\Schema(type="string"), example="iSMTPTimeout"),
 *     @OA\RequestBody(required=true,
 *         @OA\JsonContent(
 *             @OA\Property(property="value", type="string", example="10"),
 *             @OA\Property(property="clear", type="boolean", example=false, description="When strictly boolean true for sLocationIQApiKey, clears the stored key; ignored for all other settings and when not boolean true.")
 *         )
 *     ),
 *     @OA\Response(response=200, description="Setting saved (password settings return an empty value)",
 *         @OA\JsonContent(@OA\Property(property="value", type="string", example="10"))
 *     ),
 *     @OA\Response(response=400, description="A number setting was given a value that is not a number, a calendar setting is not an available choice, or a Member Portal sign-in setting failed its check (for example, member sign-in while email is off), or Roles Only was chosen while active logins still rely on legacy permissions"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=403, description="Admin role required, or the CSRF token is missing for sAuthorizationMode or bExpenseAllowSelfApproval"),
 *     @OA\Response(response=404, description="Configuration item not found")
 * )
 * @param array<string, mixed> $args
 */
function setConfigValueByNameAPI(Request $request, Response $response, array $args): Response
{
    $configName = $args['configName'];
    $configItem = SystemConfig::getConfigItem($configName);
    if ($configItem === null) {
        return SlimUtils::renderErrorJSON($response, gettext('Configuration item not found'), [], 404, null, $request);
    }

    if ($configName === 'sSetupLocale') {
        return SlimUtils::renderErrorJSON($response, gettext('The setup locale is set during installation.'), [], 400, null, $request);
    }

    if ($configName === 'sTaxSignatureAsset') {
        return SlimUtils::renderErrorJSON($response, gettext('Use signature upload or removal to change this setting.'), [], 400, null, $request);
    }

    $input = $request->getParsedBody();
    $value = $input['value'] ?? '';
    $clear = is_array($input) && ($input['clear'] ?? false) === true;
    $isPassword = $configItem->getType() === 'password';

    // Explicitly allow clearing sLocationIQApiKey while keeping blank saves as "unchanged" for all password settings.
    if ($isPassword && $configName === 'sLocationIQApiKey' && $clear) {
        SystemConfig::setValue($configName, '');

        return SlimUtils::renderJSON($response, ['value' => '']);
    }

    // Never overwrite a password with an empty value
    if ($isPassword && empty($value)) {
        return SlimUtils::renderJSON($response, ['value' => '']);
    }

    $blankAllowed = $value === '' && $configItem->getDefault() === '';
    if ($configItem->getType() === 'number' && !is_numeric($value) && !$blankAllowed) {
        return SlimUtils::renderErrorJSON($response, gettext('This setting must be a number'), [], 400, null, $request);
    }

    if ($configItem->getType() === 'choice' && (str_starts_with($configName, 'sCalendar') || in_array($configName, SystemConfig::CALENDAR_FEED_SETTINGS, true))) {
        $allowed = array_column(SystemConfig::getChoices($configName), 'value');
        if ((!is_string($value) && !is_int($value)) || !in_array((string) $value, $allowed, true)) {
            return SlimUtils::renderErrorJSON($response, sprintf(gettext('Invalid value for %s.'), $configName), [], 400, null, $request);
        }
    }

    if (MemberSignInSettingsService::owns($configName)) {
        try {
            $value = (new MemberSignInSettingsService())->normalize($configName, $value);
        } catch (\InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, null, $request);
        }
    }

    if ($configName === 'sAuthorizationMode') {
        if (!in_array($value, ['both', 'roles-only'], true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid permission model.'), [], 400, null, $request);
        }
        if ($value === 'roles-only' && !(new AuthorizationService())->can(AuthenticationManager::getCurrentUser(), 'system.admin', false)) {
            return SlimUtils::renderErrorJSON($response, gettext('Sign in with an administrator role or as the Owner before switching to roles only.'), [], 400, null, $request);
        }
        if ($value === 'both' && !(new AuthorizationService())->legacyFallbackEnabled()) {
            return SlimUtils::renderErrorJSON($response, gettext('This church uses roles only and cannot go back to the old permissions.'), [], 400, null, $request);
        }
        $losingAccess = $value === 'roles-only' ? (new UserService())->getLoginsRelyingOnLegacyPermissions() : [];
        if ($losingAccess !== []) {
            return SlimUtils::renderErrorJSON($response, sprintf(
                gettext('Logins that would lose access (%1$d): %2$s. Assign them roles or remove their legacy permissions before switching to roles only.'),
                count($losingAccess),
                implode(', ', array_slice($losingAccess, 0, 10)) . (count($losingAccess) > 10 ? ', …' : ''),
            ), [], 400, null, $request);
        }
    }

    if ($configName === 'sCharityRegistrationNumber' && !is_string($value)) {
        return SlimUtils::renderErrorJSON($response, gettext('The charity registration number must be text.'), [], 400, null, $request);
    }

    if ($configName === 'sPDFTempDir') {
        if (!is_string($value)) {
            return SlimUtils::renderErrorJSON($response, gettext('The PDF temporary directory must be an absolute directory path.'), [], 400, null, $request);
        }
        $value = trim($value);
        try {
            MpdfRenderer::temporaryDirectory($value);
        } catch (RuntimeException $error) {
            return SlimUtils::renderErrorJSON($response, $error->getMessage(), [], 400, null, $request);
        }
    }

    $envelopeSetting = $configName === 'bPersonEnvelopeNumbers' || $configName === 'bUseDonationEnvelopes';
    $envelopeConnection = null;
    if ($envelopeSetting) {
        $envelopeConnection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $envelopeConnection->beginTransaction();
        EnvelopeService::lockEnvelopeSettings($envelopeConnection);
    }

    if (EnvelopeService::activatingPersonEnvelopes($configName, $value)) {
        $conflicts = EnvelopeService::sharedGiverConflicts();
        if ($conflicts !== null) {
            $envelopeConnection?->rollBack();

            return SlimUtils::renderErrorJSON($response, $conflicts, [], 400, null, $request);
        }
    }

    $gradeDateBefore = in_array($configName, GradePromotionService::DATE_SETTINGS, true) ? SystemConfig::getValue($configName) : null;

    // Sanitization is applied centrally in SystemConfig::setValue() — no duplicate call here.
    try {
        SystemConfig::setValue($configName, $value);
        if ($envelopeConnection !== null && $envelopeConnection->inTransaction()) {
            $envelopeConnection->commit();
        }
    } catch (\Throwable $e) {
        if ($envelopeConnection !== null && $envelopeConnection->inTransaction()) {
            $envelopeConnection->rollBack();
        }
        if ($e instanceof DomainException && in_array($configName, PropertyService::PROPERTY_SETTINGS, true)) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 422);
        }
        throw $e;
    }

    if ($gradeDateBefore !== null && $gradeDateBefore !== SystemConfig::getValue($configName)) {
        GradePromotionService::recordDateSet();
    }

    // Never return the saved value for password types
    return SlimUtils::renderJSON($response, ['value' => $isPassword ? '' : SystemConfig::getValue($configName)]);
}
