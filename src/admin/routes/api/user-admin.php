<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\AccountDeletedEmail;
use ChurchCRM\Emails\users\ResetPasswordEmail;
use ChurchCRM\Emails\users\UnlockedEmail;
use ChurchCRM\Exceptions\StaffPasskeyManagementBlockedException;
use ChurchCRM\Exceptions\StaffPasskeyOwnerProtectedException;
use ChurchCRM\model\ChurchCRM\UserConfigQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\Service\StaffPasskeyService;
use ChurchCRM\Service\UserRoleService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Api\UserMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\LoggerUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

$app->group('/api/user/{userId:[0-9]+}', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Post(
     *     path="/api/user/{userId}/password/reset",
     *     summary="Reset a user's password to a random value and email it to them (Admin role required)",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Password reset and email sent"),
     *     @OA\Response(response=403, description="Admin role required"),
     *     @OA\Response(
     *         response=409,
     *         description="Email delivery is disabled or SMTP is not configured, so the reset was refused",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="error", type="string")
     *         )
     *     ),
     *     @OA\Response(
     *         response=500,
     *         description="Password was rotated but the email could not be delivered; the user is effectively locked out",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="error", type="string")
     *         )
     *     )
     * )
     */
    $group->post('/password/reset', function (Request $request, Response $response, array $args): Response {
        $ownerReason = OwnerService::protectedReason($request->getAttribute('user'), AuthenticationManager::getCurrentUser());
        if ($ownerReason !== null) {
            return SlimUtils::renderErrorJSON($response, $ownerReason, [], 403);
        }
        if (!SystemConfig::isEmailEnabled()) {
            // Don't reset if we can't deliver the new credentials — the user
            // would be locked out. Admin should use "Change Password" instead
            // or configure email first.
            return SlimUtils::renderJSON(
                $response->withStatus(409),
                ['success' => false, 'error' => gettext('Email is disabled. Configure email before resetting passwords, or use Change Password.')]
            );
        }
        $user = $request->getAttribute('user');
        $password = $user->resetPasswordToRandom();
        $user->save();
        OwnerService::notifySecurityChange($user, gettext('Your ChurchCRM password has been changed') . '.');
        $user->createTimeLineNote('password-reset');
        $email = new ResetPasswordEmail($user, $password);
        if (!$email->send()) {
            // Password is already rotated in the DB and the user did not receive
            // it — they are effectively locked out. Surface a 500 to the admin
            // UI so it's clear the action failed and manual follow-up is needed.
            // A staff passkey would otherwise still open a session.
            StaffPasskeyService::containFailedPasswordReset($user);
            LoggerUtils::getAppLogger()->error('Password reset email failed', ['userId' => $user->getId(), 'error' => $email->getError()]);
            return SlimUtils::renderJSON(
                $response->withStatus(500),
                ['success' => false, 'error' => gettext('Password was reset but the email could not be sent. The user is locked out — share the new password manually or use Change Password.')]
            );
        }

        return SlimUtils::renderSuccessJSON($response);
    });

    /**
     * @OA\Post(
     *     path="/api/user/{userId}/disableTwoFactor",
     *     summary="Disable two-factor authentication for a user (Admin role required)",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="2FA disabled for the user"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/disableTwoFactor', function (Request $request, Response $response, array $args): Response {
        $ownerReason = OwnerService::protectedReason($request->getAttribute('user'), AuthenticationManager::getCurrentUser());
        if ($ownerReason !== null) {
            return SlimUtils::renderErrorJSON($response, $ownerReason, [], 403);
        }
        $user = $request->getAttribute('user');
        $wasEnabled = $user->is2FactorAuthEnabled();
        $user->disableTwoFactorAuthentication();
        if ($wasEnabled) {
            OwnerService::notifySecurityChange($user, gettext('Two-factor authentication was turned off for your ChurchCRM account.'));
        }
        $user->createTimeLineNote('2fa-disabled');

        return SlimUtils::renderSuccessJSON($response);
    });

    /**
     * @OA\Post(
     *     path="/api/user/{userId}/setTwoFactorRequired",
     *     summary="Require or stop requiring 2FA for one user (Admin role required)",
     *     description="Works alongside bRequire2FA. A user who has not enrolled gets the same grace period and enrollment redirect as under bRequire2FA, starting today.",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"required"}, @OA\Property(property="required", type="boolean"))),
     *     @OA\Response(response=200, description="Requirement saved",
     *         @OA\JsonContent(@OA\Property(property="required", type="boolean"))
     *     ),
     *     @OA\Response(response=400, description="required is missing or not a boolean"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/setTwoFactorRequired', function (Request $request, Response $response, array $args): Response {
        $input = $request->getParsedBody();
        $required = is_array($input) ? ($input['required'] ?? null) : null;
        if (!is_bool($required)) {
            return SlimUtils::renderErrorJSON($response, gettext('Say whether 2FA is required.'), [], 400);
        }
        $user = $request->getAttribute('user');
        $ownerReason = OwnerService::protectedReason($user, AuthenticationManager::getCurrentUser());
        if ($ownerReason !== null) {
            return SlimUtils::renderErrorJSON($response, $ownerReason, [], 403);
        }
        $user->setTwoFactorRequirement($required);

        return SlimUtils::renderJSON($response, ['required' => (bool) $user->getTwoFactorAuthRequired()]);
    })->add(new CSRFMiddleware());

    /**
     * @OA\Post(
     *     path="/api/user/{userId}/login/reset",
     *     summary="Reset failed login counter and send unlock email (Admin role required)",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Login counter reset and unlock email sent"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/login/reset', function (Request $request, Response $response, array $args): Response {
        $user = $request->getAttribute('user');
        SignInThrottle::unlockAccount($user);
        $user->createTimeLineNote('login-reset');
        $email = new UnlockedEmail($user);
        if (!$email->send()) {
            LoggerUtils::getAppLogger()->warning('Account unlocked email failed', ['userId' => $user->getId(), 'error' => $email->getError()]);
        }

        return SlimUtils::renderSuccessJSON($response);
    });

    /**
     * @OA\Delete(
     *     path="/api/user/{userId}/",
     *     summary="Delete a user account (Admin role required)",
     *     description="Removes the login only; the person and everything they entered stay. With disableSignIn true, also turns on Disable sign-in for the person so they cannot use the Member Portal.",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=false, @OA\JsonContent(@OA\Property(property="disableSignIn", type="boolean", default=false))),
     *     @OA\Response(response=200, description="User deleted",
     *         @OA\JsonContent(@OA\Property(property="user", type="string", description="Deleted username"))
     *     ),
     *     @OA\Response(response=403, description="Admin role required, your own account, or the last administrator")
     * )
     */
    $group->delete('/', function (Request $request, Response $response, array $args): Response {
        $user = $request->getAttribute('user');
        $currentUser = AuthenticationManager::getCurrentUser();

        // Never delete yourself or the last administrator (#8672).
        $blockedReason = (new UserService())->getUserDeletionBlockedReason($user, $currentUser);
        if ($blockedReason !== null) {
            return SlimUtils::renderErrorJSON($response, $blockedReason, [], 403);
        }

        // Deleting the login removes staff access only. With disableSignIn,
        // also turn on Disable sign-in so the person can't keep using the
        // Member Portal with an email link, device or passkey (#8672).
        $input = $request->getParsedBody();
        $disableSignIn = is_array($input) && ($input['disableSignIn'] ?? false) === true;
        $person = $user->getPerson();
        if ($disableSignIn && $person !== null && $currentUser !== null) {
            try {
                (new PersonSignInService())->disable($person, $currentUser, gettext('Login deleted'));
            } catch (DomainException $e) {
                if ($e->getCode() !== 409) {
                    return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 403);
                }
            }
        }

        $userName = $user->getName();
        UserConfigQuery::create()->filterByPeronId($user->getId())->delete();

        $user->delete();
        if (SystemConfig::getBooleanValue('bSendUserDeletedEmail')) {
            $email = new AccountDeletedEmail($user);
            if (!$email->send()) {
                LoggerUtils::getAppLogger()->warning('Account deleted email failed', ['error' => $email->getError()]);
            }
        }

        return SlimUtils::renderJSON($response, ['user' => $userName]);
    });

    /**
     * @OA\Get(
     *     path="/api/user/{userId}/permissions",
     *     summary="Get permission flags for a user (Admin role required)",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="User permission data",
     *         @OA\JsonContent(
     *             @OA\Property(property="user", type="string"),
     *             @OA\Property(property="userId", type="integer"),
     *             @OA\Property(property="addEvent", type="boolean")
     *         )
     *     ),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    /**
     * @OA\Get(
     *     path="/api/user/{userId}/passkeys",
     *     summary="List a user's staff passkeys (Admin role required)",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="The user's staff passkeys")
     * )
     */
    $group->get('/passkeys', function (Request $request, Response $response, array $args): Response {
        $user = $request->getAttribute('user');

        return SlimUtils::renderJSON($response, [
            'passkeys' => (new StaffPasskeyService())->listForUser((int) $user->getId()),
        ]);
    });

    /**
     * @OA\Delete(
     *     path="/api/user/{userId}/passkeys/{passkeyId}",
     *     summary="Remove one staff passkey from a user (Admin role required)",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="passkeyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Passkey removed"),
     *     @OA\Response(response=404, description="That passkey is not on this account")
     * )
     */
    $group->delete('/passkeys/{passkeyId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $user = $request->getAttribute('user');
        $actor = AuthenticationManager::getCurrentUser();
        $ownerReason = OwnerService::protectedReason($user, $actor);
        if ($ownerReason !== null) {
            return SlimUtils::renderJSON($response, ['success' => false, 'message' => $ownerReason], 403);
        }
        $service = new StaffPasskeyService();
        if ((int) $actor->getId() === (int) $user->getId()) {
            $problem = $service->removeBlock($actor);
            if ($problem !== null) {
                return SlimUtils::renderJSON($response, ['success' => false, 'message' => $problem], 403);
            }
        }
        try {
            $removed = $service->remove((int) $user->getId(), (int) $args['passkeyId'], $actor);
        } catch (StaffPasskeyManagementBlockedException | StaffPasskeyOwnerProtectedException $e) {
            return SlimUtils::renderJSON($response, ['success' => false, 'message' => $e->getMessage()], 403);
        }
        if (!$removed) {
            return SlimUtils::renderJSON($response, ['success' => false, 'message' => gettext('That passkey is not on this account.')], 404);
        }

        return SlimUtils::renderSuccessJSON($response);
    })->add(new CSRFMiddleware());

    $group->get('/permissions', function (Request $request, Response $response, array $args): Response {
        $user = $request->getAttribute('user');

        return SlimUtils::renderJSON($response, ['user' => $user->getName(), 'userId' => $user->getId(), 'addEvent' => $user->isAddEvent()]);
    });
})->add(AdminRoleAuthMiddleware::class)->add(UserMiddleware::class);

/**
 * @OA\Get(
 *     path="/api/users/access-preview",
 *     summary="What a person could do with an unsaved set of roles (Admin role required)",
 *     description="Decided by the authorization service, as the app enforces it. Leave out userId for an account not created yet.",
 *     tags={"Admin"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="userId", in="query", required=false, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="roles[]", in="query", required=false, @OA\Schema(type="array", @OA\Items(type="string"))),
 *     @OA\Parameter(name="accessAreas", in="query", required=false, description="Preview custom role checkboxes", @OA\Schema(type="integer", enum={1})),
 *     @OA\Response(response=200, description="Permission rows grouped by area",
 *         @OA\JsonContent(@OA\Property(property="groups", type="array", @OA\Items(type="object")))
 *     ),
 *     @OA\Response(response=403, description="Admin role required")
 * )
 */
$app->get('/api/users/access-preview', function (Request $request, Response $response): Response {
    $params = $request->getQueryParams();
    $userId = (int) ($params['userId'] ?? 0);
    $target = $userId > 0 ? UserQuery::create()->findPk($userId) : null;
    $roles = new UserRoleService();

    return SlimUtils::renderJSON($response, [
        'groups' => $roles->preview($target, $roles->selection($params['roles'] ?? []), [], accessAreas: ($params['accessAreas'] ?? null) === '1'),
    ]);
})->add(AdminRoleAuthMiddleware::class);
