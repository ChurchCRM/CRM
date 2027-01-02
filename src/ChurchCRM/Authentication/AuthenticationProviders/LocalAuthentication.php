<?php

namespace ChurchCRM\Authentication\AuthenticationProviders;

use ChurchCRM\dto\Cart;
use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\Authentication\Requests\LocalTwoFactorTokenRequest;
use ChurchCRM\Authentication\Requests\LocalUsernamePasswordRequest;
use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\FirstWalkService;
use ChurchCRM\Service\StaffPasskeyService;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\UserSetting;
use ChurchCRM\Service\FinanceSessionService;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use Endroid\QrCode\QrCode;
use PragmaRX\Google2FA\Google2FA;

class LocalAuthentication implements IAuthenticationProvider
{
    private ?int $currentUserId = null;
    private ?User $currentUser = null;
    private const int PENDING_TWO_FACTOR_TTL = 600;

    private ?bool $bPendingTwoFactorAuth = null;
    private ?int $tPendingTwoFactorStarted = null;
    private bool $authenticated = false;
    private ?int $tLastOperationTimestamp = null;
    private ?string $passwordStamp = null;

    public function __serialize(): array
    {
        // Only the user id is stored. The User row holds the password hash, API key and
        // 2FA secret, which must not be written to session files.
        return [
            'currentUserId' => $this->currentUserId,
            'bPendingTwoFactorAuth' => $this->bPendingTwoFactorAuth,
            'tPendingTwoFactorStarted' => $this->tPendingTwoFactorStarted,
            'authenticated' => $this->authenticated,
            'tLastOperationTimestamp' => $this->tLastOperationTimestamp,
            'passwordStamp' => $this->passwordStamp,
        ];
    }

    public function __unserialize(array $data): void
    {
        // Restore the properties from serialized data
        $this->currentUserId = $data['currentUserId'] ?? null;
        $this->bPendingTwoFactorAuth = $data['bPendingTwoFactorAuth'] ?? null;
        $this->tPendingTwoFactorStarted = $data['tPendingTwoFactorStarted'] ?? null;
        $this->authenticated = $data['authenticated'] ?? false;
        $this->tLastOperationTimestamp = $data['tLastOperationTimestamp'] ?? null;
        $this->passwordStamp = $data['passwordStamp'] ?? null;
    }

    public function getPasswordChangeURL(): string
    {
        return SystemURLs::getRootPath() . self::STAFF_PASSWORD_PATH;
    }

    public const STAFF_PASSWORD_PATH = '/account/password';
    public const STAFF_TWO_FACTOR_PATH = '/account/2fa';

    public static function getTwoFactorQRCode($username, $secret): QrCode
    {
        $google2fa = new Google2FA();
        // Unicode isolates keep an RTL church name and the LTR "(ChurchCRM)" from reordering each other
        $issuer = "\u{2068}" . SystemConfig::getValue('sChurchName') . "\u{2069} \u{2066}(ChurchCRM)\u{2069}";
        $g2faUrl = $google2fa->getQRCodeUrl(
            $issuer,
            $username,
            $secret
        );

        return new QrCode(
            data: $g2faUrl,
            size: 300
        );
    }

    public function getCurrentUser(): ?User
    {
        if ($this->currentUserId === null) {
            return null;
        }
        if (!$this->currentUser instanceof User || $this->currentUser->getId() !== $this->currentUserId) {
            $this->currentUser = UserQuery::create()->findPk($this->currentUserId);
        }

        return $this->currentUser;
    }

    /**
     * A session is valid only while the stored password hash is the one it signed in with,
     * so any password change ends every other session of the account. Only a digest of the
     * hash is kept in the session.
     */
    public function rememberPassword(User $user): void
    {
        $this->passwordStamp = hash('sha256', $user->getPassword());
    }

    /** SHA-256 of the password hash this session signed in with, or null. */
    public function getPasswordStamp(): ?string
    {
        return $this->passwordStamp;
    }

    private function setCurrentUser(?User $user): void
    {
        $this->currentUser = $user;
        $this->currentUserId = $user?->getId();
    }

    public function endSession(): void
    {
        $user = $this->getCurrentUser();
        $depositId = FinanceSessionService::selectedDepositId();
        if ($user instanceof User && $depositId !== null) {
            $user->setCurrentDeposit($depositId);
            $user->save();
        }
        $this->setCurrentUser(null);
        $this->authenticated = false;
        $this->bPendingTwoFactorAuth = false;
    }

    private function prepareSuccessfulLoginOperations(string $loginNote = 'login'): void
    {
        // Regenerate session ID to prevent session fixation attacks.
        // delete_old_session=true ensures the old session file is removed.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $this->authenticated = true;
        (new OwnerService())->claimForOnlyLogin($this->currentUser);

        // Set the LastLogin and Increment the LoginCount
        $date = new \DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone());
        // The login count marks a first sign-in, so it stays at zero until the tour has started.
        $retryTourAtNextSignIn = (int) $this->currentUser->getLoginCount() === 0
            && !FirstWalkService::startForNewAccount($this->currentUser);
        $this->currentUser->setLastLogin($date->format('Y-m-d H:i:s'));
        if (!$retryTourAtNextSignIn) {
            $this->currentUser->setLoginCount($this->currentUser->getLoginCount() + 1);
        }
        $this->currentUser->setFailedLogins(0);
        $this->currentUser->save();
        $this->currentUser->createTimeLineNote($loginNote);
        StaffPasskeyService::rememberSignIn($this->currentUser);

        if ($this->currentUser->getSetting(UserSetting::UI_LOCALE) === null) {
            $locale = LocaleService::preferredLocale($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
            if ($locale !== null) {
                UserService::saveLocale($this->currentUser->getId(), $locale, onlyIfUnset: true);
            }
        }

        Cart::emptyAll();

        // Initialize session variables (global message will be set only when needed)
        $this->tLastOperationTimestamp = time();
        $this->rememberPassword($this->currentUser);

        FinanceSessionService::selectDeposit($this->currentUser->getCurrentDeposit());
    }

    /**
     * Opens a fully authenticated session after a user-verified passkey.
     * The authenticator already verified the user, so the authenticator-app
     * step is not pending. A forced password change or an overdue
     * authenticator-app enrollment still applies on the next request.
     */
    public function completeVerifiedSignIn(User $user): void
    {
        $this->setCurrentUser($user);
        $this->bPendingTwoFactorAuth = false;
        $this->tPendingTwoFactorStarted = null;
        $this->prepareSuccessfulLoginOperations('login-passkey');
    }

    public function authenticate(AuthenticationRequest $AuthenticationRequest): AuthenticationResult
    {
        if (!($AuthenticationRequest instanceof LocalUsernamePasswordRequest || $AuthenticationRequest instanceof LocalTwoFactorTokenRequest)) {
            throw new \Exception('Unable to process request as LocalUsernamePasswordRequest or LocalTwoFactorTokenRequest');
        }

        $authenticationResult = new AuthenticationResult();
        $logCtx = ['username' => $AuthenticationRequest->username];
        if ($AuthenticationRequest instanceof LocalUsernamePasswordRequest) {
            LoggerUtils::getAuthLogger()->debug('Processing local login', $logCtx);
            // Only a completed login may leave a user on the provider. A failed or
            // pending attempt must not, or validateUserSessionIsActive() could treat
            // the half-authenticated session as a logged-in one.
            $this->setCurrentUser(null);
            $this->authenticated = false;
            $this->bPendingTwoFactorAuth = false;
            // Every refusal shows the same message, so the page cannot tell an
            // unknown, locked or throttled account from a wrong password.
            $refusal = gettext('Invalid login or password');
            $user = UserQuery::create()->findOneByUserName($AuthenticationRequest->username);
            if (SignInThrottle::isIpThrottled()) {
                SignInThrottle::spendPasswordCheckTime($AuthenticationRequest->password);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->message = $refusal;
                LoggerUtils::getAuthLogger()->warning('Login refused: too many failed logins from this address', $logCtx);
            } elseif ($user === null) {
                SignInThrottle::spendPasswordCheckTime($AuthenticationRequest->password);
                SignInThrottle::recordFailure(null);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->message = $refusal;
                LoggerUtils::getAuthLogger()->warning('Login attempt for non-existent user', $logCtx);
            } elseif ($user->isLocked()) {
                SignInThrottle::spendPasswordCheckTime($AuthenticationRequest->password);
                SignInThrottle::recordFailure(null);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->message = $refusal;
                LoggerUtils::getAuthLogger()->warning('Authentication attempt for locked account', $logCtx);
            } elseif (!$user->isPasswordValid($AuthenticationRequest->password)) {
                SignInThrottle::recordFailure($user);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->message = $refusal;
                LoggerUtils::getAuthLogger()->warning('Invalid login attempt', $logCtx);
            } elseif (($blockedReason = $user->getSignInBlockedReason()) !== null) {
                LoggerUtils::getAuthLogger()->warning('Login refused: account cannot sign in', $logCtx + ['reason' => $blockedReason]);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->message = gettext('Invalid login or password');
            } elseif ($user->is2FactorAuthEnabled()) {
                // User has enrolled in 2FA — redirect to verification step
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->nextStepURL = SystemURLs::getRootPath() . '/session/two-factor';
                $this->setCurrentUser($user);
                // Stamp the password this attempt just verified, so a password
                // change during the two-factor window ends the attempt instead
                // of letting it complete against the new password.
                $this->rememberPassword($user);
                $this->bPendingTwoFactorAuth = true;
                $this->tPendingTwoFactorStarted = time();
                LoggerUtils::getAuthLogger()->info('User partially authenticated, pending 2FA', $logCtx);
            } elseif ($user->isTwoFactorAuthMandated() && !$user->is2FactorAuthEnabled()) {
                // Mandate is active but user has not enrolled. Stamp the grace period start (if not already
                // set) as a side-effect of getTwoFactorGraceStatus(), then let the user log in.
                // validateUserSessionIsActive() handles blocking once the window has expired.
                $this->setCurrentUser($user);
                $this->prepareSuccessfulLoginOperations();
                $authenticationResult->isAuthenticated = true;
                $this->currentUser->getTwoFactorGraceStatus(); // side-effect: lazy-stamps start timestamp
                LoggerUtils::getAuthLogger()->info('User logged in under 2FA mandate; grace period check applied', $logCtx);
            } else {
                $this->setCurrentUser($user);
                $this->prepareSuccessfulLoginOperations();
                $authenticationResult->isAuthenticated = true;
                LoggerUtils::getAuthLogger()->info('User successfully logged in without 2FA', $logCtx);
            }
        } elseif ($AuthenticationRequest instanceof LocalTwoFactorTokenRequest && $this->bPendingTwoFactorAuth && $this->getCurrentUser() instanceof User) {
            if (time() - ($this->tPendingTwoFactorStarted ?? 0) > self::PENDING_TWO_FACTOR_TTL) {
                LoggerUtils::getAuthLogger()->warning('2FA step expired; password required again', $logCtx);
                $this->bPendingTwoFactorAuth = false;
                $this->tPendingTwoFactorStarted = null;
                $this->setCurrentUser(null);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->nextStepURL = AuthenticationManager::getStaffSignInURL();
                return $authenticationResult;
            }
            // The attempt is stamped with the password it verified. If that
            // password changed while the attempt waited for its second factor,
            // the attempt is over: the new password has to sign in itself.
            if ($this->passwordStamp !== null && !hash_equals($this->passwordStamp, hash('sha256', $this->currentUser->getPassword()))) {
                LoggerUtils::getAuthLogger()->info('Password changed during two-factor sign-in; expiring pending attempt', $logCtx);
                $this->bPendingTwoFactorAuth = false;
                $this->tPendingTwoFactorStarted = null;
                $this->passwordStamp = null;
                $this->setCurrentUser(null);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->nextStepURL = AuthenticationManager::getStaffSignInURL();

                return $authenticationResult;
            }
            // Guard: if the account is already locked (e.g. from a prior OTP failure in
            // this session) or the address is throttled, reject without counting.
            if ($this->currentUser->isLocked() || SignInThrottle::isIpThrottled()) {
                // Clear the pending-2FA state so the session cannot resume OTP
                // brute-forcing after an admin resets usr_FailedLogins.
                // The user is re-read from the database on every request, which would
                // pick up the fresh state and make isLocked() return false again —
                // clearing these flags closes that re-entry window.
                $this->bPendingTwoFactorAuth = false;
                $this->setCurrentUser(null);
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->nextStepURL = AuthenticationManager::getStaffSignInURL();
                return $authenticationResult;
            }
            if (($blockedReason = $this->currentUser->getSignInBlockedReason()) !== null) {
                LoggerUtils::getAuthLogger()->warning('2FA login refused: account cannot sign in', $logCtx + ['reason' => $blockedReason]);
                $this->bPendingTwoFactorAuth = false;
                $this->currentUser = null;
                $authenticationResult->isAuthenticated = false;
                $authenticationResult->message = gettext('Invalid login or password');
                $authenticationResult->nextStepURL = AuthenticationManager::getStaffSignInURL();
                return $authenticationResult;
            }
            if ($this->currentUser->isTwoFACodeValid($AuthenticationRequest->TwoFACode)) {
                $this->prepareSuccessfulLoginOperations();
                $authenticationResult->isAuthenticated = true;
                $this->bPendingTwoFactorAuth = false;
                LoggerUtils::getAuthLogger()->info('User successfully logged in with 2FA', $logCtx);
            } elseif ($this->currentUser->isTwoFaRecoveryCodeValid($AuthenticationRequest->TwoFACode)) {
                $this->prepareSuccessfulLoginOperations();
                $authenticationResult->isAuthenticated = true;
                $this->bPendingTwoFactorAuth = false;
                LoggerUtils::getAuthLogger()->info('User successfully logged in with 2FA Recovery Code', $logCtx);
            } else {
                // Count OTP failures toward account lockout, mirroring the wrong-password branch.
                // Without this, an attacker with a valid password can brute-force the 6-digit
                // TOTP space without limit (GHSA-f2fq-4rmp-9x8c).
                SignInThrottle::recordFailure($this->currentUser);
                LoggerUtils::getAuthLogger()->info('Invalid 2FA code provided by partially authenticated user', $logCtx);
                $authenticationResult->isAuthenticated = false;
                if ($this->currentUser->isLocked()) {
                    // Account is now locked — clear the pending-2FA state so the session
                    // cannot resume OTP brute-forcing after an admin counter reset,
                    // then redirect back to login.
                    $this->bPendingTwoFactorAuth = false;
                    $this->setCurrentUser(null);
                    $authenticationResult->nextStepURL = AuthenticationManager::getStaffSignInURL();
                } else {
                    $recoveryParam = $AuthenticationRequest->isRecoveryMode ? '&recovery' : '';
                    $authenticationResult->nextStepURL = SystemURLs::getRootPath() . '/session/two-factor?invalid=1' . $recoveryParam;
                }
            }
        }

        return $authenticationResult;
    }

    /**
     * The page a user must finish before anything else, or null: a forced password
     * change, then a mandatory 2FA enrollment whose grace period is over. Sessions,
     * API keys and the public login all apply it.
     */
    public static function forcedStepPath(User $user): ?string
    {
        if ($user->getNeedPasswordChange()) {
            return self::STAFF_PASSWORD_PATH;
        }
        $graceStatus = $user->getTwoFactorGraceStatus();

        return $graceStatus === 'expired' || $graceStatus === 'immediate' ? self::STAFF_TWO_FACTOR_PATH : null;
    }

    public static function forcedStepMessage(string $forcedStepPath): string
    {
        return $forcedStepPath === self::STAFF_PASSWORD_PATH
            ? gettext('You must set a new password before continuing.')
            : gettext('Set up two-factor authentication to continue.');
    }

    public function validateUserSessionIsActive(bool $updateLastOperationTimestamp): AuthenticationResult
    {
        $authenticationResult = new AuthenticationResult();

        // A session is only authenticated once a login fully completed. Holding a
        // user is not enough: a failed password or a pending 2FA step leaves the
        // provider in the session too.
        if (!$this->authenticated || $this->currentUserId === null) {
            $authenticationResult->isAuthenticated = false;
            LoggerUtils::getAuthLogger()->debug('No active user session.');

            return $authenticationResult;
        }

        // The session stores only the user id, so the user is read from the database
        // on the first call of each request. A deleted user ends the session, and the
        // caller picks the sign-in page: /portal/login for a portal page.
        $user = $this->getCurrentUser();
        if (!$user instanceof User) {
            LoggerUtils::getAuthLogger()->debug(
                'User with active session no longer exists in the database.  Expiring session',
                ['userId' => $this->currentUserId]
            );
            AuthenticationManager::endSession(true);
            $authenticationResult->isAuthenticated = false;

            return $authenticationResult;
        }
        // Every sign-in path stamps the session with the password it verified,
        // so a session with no stamp predates the stamp. It cannot show it
        // signed in with the current password, and adopting the current
        // password here would let it survive a password change made in
        // another session, so it signs in again instead.
        if ($this->passwordStamp === null || !hash_equals($this->passwordStamp, hash('sha256', $user->getPassword()))) {
            LoggerUtils::getAuthLogger()->info('Password changed since sign-in, or session predates the password stamp; expiring session', ['userId' => $this->currentUserId]);
            AuthenticationManager::endSession(true);
            $authenticationResult->isAuthenticated = false;

            return $authenticationResult;
        }
        $logCtx = [
            'username'     => $user->getUserName(),
            'userFullName' => $user->getName(),
        ];
        LoggerUtils::getAuthLogger()->debug('Processing session for user', $logCtx);

        // Next, check for login timeout.  If login has expired, redirect to login page
        if (SystemConfig::getIntValue('iSessionTimeout') > 0) {
            if ((time() - $this->tLastOperationTimestamp) > SystemConfig::getIntValue('iSessionTimeout')) {
                LoggerUtils::getAuthLogger()->debug('User session timed out', $logCtx);
                $authenticationResult->isAuthenticated = false;

                return $authenticationResult;
            }
            if ($updateLastOperationTimestamp) {
                $this->tLastOperationTimestamp = time();
            }
        }

        // The forced pages themselves must pass, or the redirect loops. Only the path is
        // compared, without the query string or a trailing slash (#8405), so a query
        // that names a forced page cannot skip the step.
        $requestPath = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
        $forcedStep = self::forcedStepPath($user);
        if ($forcedStep !== null && $requestPath !== SystemURLs::getRootPath() . $forcedStep) {
            LoggerUtils::getAuthLogger()->info('User must finish a forced step; redirecting', $logCtx + ['step' => $forcedStep]);
            $authenticationResult->nextStepURL = SystemURLs::getRootPath() . $forcedStep;
        }
        // A 2FA grace period that is still running lets the user through; the banner in Header.php warns them.

        // Finally, if the above tests pass, this user "is authenticated"
        $authenticationResult->isAuthenticated = true;
        LoggerUtils::getAuthLogger()->debug('Session validated for user', $logCtx);

        return $authenticationResult;
    }
}
