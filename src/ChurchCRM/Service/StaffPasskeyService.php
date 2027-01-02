<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\Authentication\WebAuthn\PasskeyChallengeStore;
use ChurchCRM\Authentication\WebAuthn\PasskeyCodec;
use ChurchCRM\Authentication\WebAuthn\StaffPasskeySite;
use ChurchCRM\Authentication\WebAuthn\WebAuthnClient;
use ChurchCRM\Emails\users\StaffPasskeyChangedEmail;
use ChurchCRM\Exceptions\StaffPasskeyManagementBlockedException;
use ChurchCRM\Exceptions\StaffPasskeyOwnerProtectedException;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserPasskey;
use ChurchCRM\model\ChurchCRM\UserPasskeyQuery;
use ChurchCRM\model\ChurchCRM\Map\UserTableMap;
use ChurchCRM\model\ChurchCRM\PersonSignin;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\OwnerService;
use Propel\Runtime\Connection\ConnectionInterface;
use ChurchCRM\Portal\Auth\PasskeySignInOutcome;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use DateTimeImmutable;
use DateTimeInterface;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Passkeys for staff and administrator accounts.
 *
 * A verified passkey (user verification required) completes sign-in without
 * the authenticator-app step. It does not turn two-factor authentication off,
 * and it does not satisfy bRequire2FA or a per-user authenticator requirement.
 * Those still mean the account must enroll an authenticator app. Username
 * and password keep working, and still ask for that app when one is enrolled.
 *
 * Credentials live in user_passkey_upk, never in person_passkey_ppk, so a
 * Member Portal passkey cannot open a staff session.
 */
final class StaffPasskeyService
{
    public const RECENT_SIGN_IN_MINUTES = 15;
    public const BUCKET_FAILURES_IP = 'staff-passkey.ip';
    public const SESSION_SIGNED_IN_AT = 'staffSignedInAt';
    public const SESSION_SIGNED_IN_USER = 'staffSignedInUserId';
    public const SESSION_SIGNED_IN_VERSION = 'staffSignedInSessionVersion';

    private const SESSION_KEY = 'StaffPasskeyChallenge';
    private const CONFIRMED_UNTIL = 'staffPasskeyConfirmedUntil';
    private const CONFIRMED_USER = 'staffPasskeyConfirmedUserId';
    private const CONFIRMED_VERSION = 'staffPasskeyConfirmedSessionVersion';
    private const FAILURES_PER_IP_PER_HOUR = 20;
    private const HOUR = 3600;
    private const DB_TIME = 'Y-m-d H:i:s';

    private ?User $signedInUser = null;

    /**
     * A passkey never stands in for authenticator-app enrollment.
     * Password sign-in still requires the app when one is enrolled, and a
     * mandate whose grace has ended still sends the user to set the app up.
     */
    public static function satisfiesAuthenticatorRequirement(): bool
    {
        return false;
    }

    /** The locked user row may still receive a passkey. */
    public static function enrollmentAllowed(?User $user): bool
    {
        return $user instanceof User
            && !$user->isLocked()
            && $user->getSignInBlockedReason() === null
            && !$user->getNeedPasswordChange();
    }

    /**
     * The session stamp is the SHA-256 of the password hash it signed in with.
     * A missing stamp, or a hash that no longer matches, refuses enrollment.
     */
    public static function passwordStampMatches(?string $stamp, string $passwordHash): bool
    {
        return $stamp !== null
            && $stamp !== ''
            && hash_equals($stamp, hash('sha256', $passwordHash));
    }

    /** The locked account may still finish a passkey sign-in. */
    public static function signInAllowed(?User $user): bool
    {
        return $user instanceof User
            && !$user->isLocked()
            && $user->getSignInBlockedReason() === null;
    }

    /**
     * Record a verified assertion only while that credential row still exists.
     * Last-used is stored to the second, so a second use in the same second
     * changes no column. The row still has to be there after the write.
     */
    public static function recordAssertionUse(int $passkeyId, int $previous, int $counter, ?ConnectionInterface $con = null): bool
    {
        if ($counter !== 0 && UserPasskeyQuery::create()
            ->filterById($passkeyId)
            ->filterBySignCount($previous)
            ->update(['SignCount' => $counter], $con) !== 1) {
            return false;
        }

        UserPasskeyQuery::create()
            ->filterById($passkeyId)
            ->update(['LastUsedAt' => self::now()->format(self::DB_TIME)], $con);

        return UserPasskeyQuery::create()->filterById($passkeyId)->exists($con);
    }

    public static function rememberSignIn(User $user): void
    {
        $_SESSION[self::SESSION_SIGNED_IN_AT] = time();
        $_SESSION[self::SESSION_SIGNED_IN_USER] = (int) $user->getId();
        $_SESSION[self::SESSION_SIGNED_IN_VERSION] = self::sessionVersion((int) $user->getId());
    }

    public function hasRecentSignIn(User $user): bool
    {
        $at = $_SESSION[self::SESSION_SIGNED_IN_AT] ?? 0;
        $id = $_SESSION[self::SESSION_SIGNED_IN_USER] ?? null;
        $version = $_SESSION[self::SESSION_SIGNED_IN_VERSION] ?? null;

        return (int) $id === (int) $user->getId()
            && is_int($at)
            && $at >= time() - self::RECENT_SIGN_IN_MINUTES * 60
            && is_int($version)
            && $version === self::sessionVersion((int) $user->getId());
    }

    /** The member session version Disable sign-in advances. A missing row is version 0. */
    public static function sessionVersion(int $personId): int
    {
        $state = PersonSigninQuery::create()->findPk($personId);

        return $state instanceof PersonSignin ? (int) $state->getSessionVersion() : 0;
    }

    /**
     * The ceremony may finish only while the person's session version is still
     * the one recorded when enrollment started. Disable sign-in advances it.
     */
    public static function enrollmentVersionCurrent(int $personId, int $ceremonyVersion, ConnectionInterface $connection): bool
    {
        $turnedOff = Propel::disableInstancePooling();
        try {
            $state = PersonSigninQuery::create()->filterByPersonId($personId)->lockForUpdate()->findOne($connection);
            $current = $state instanceof PersonSignin ? (int) $state->getSessionVersion() : 0;

            return $ceremonyVersion === $current;
        } finally {
            if ($turnedOff) {
                Propel::enableInstancePooling();
            }
        }
    }

    /**
     * A password reset whose email failed leaves the user without the new password.
     * Lock the account and drop staff passkeys so neither path can open a session.
     */
    public static function containFailedPasswordReset(User $user): void
    {
        SignInThrottle::lockAccount($user, SignInThrottle::lockoutSeconds());
        UserPasskeyQuery::create()->filterByUserId((int) $user->getId())->delete();
    }

    /** Why this user may not add or remove a passkey, or null when the password step is the only thing left. */
    public function managementBlock(User $user): ?string
    {
        if (LocalAuthentication::forcedStepPath($user) === LocalAuthentication::STAFF_PASSWORD_PATH) {
            return gettext('Set a new password before managing passkeys.');
        }

        return null;
    }

    public function needsStepUp(User $user): bool
    {
        return !$this->hasRecentSignIn($user) && !$this->hasFreshPasswordConfirmation($user);
    }

    public function addBlock(ServerRequestInterface $request, User $user): ?string
    {
        $management = $this->managementBlock($user);
        if ($management !== null) {
            return $management;
        }
        if (!StaffPasskeySite::isTurnedOn()) {
            return gettext('Passkeys are turned off.');
        }
        $site = StaffPasskeySite::requestProblem($request);
        if ($site !== null) {
            return $site;
        }
        if ($this->needsStepUp($user)) {
            return gettext('Enter your password to add or remove a passkey.');
        }

        return null;
    }

    public function removeBlock(User $user): ?string
    {
        $management = $this->managementBlock($user);
        if ($management !== null) {
            return $management;
        }
        if ($this->needsStepUp($user)) {
            return gettext('Enter your password to add or remove a passkey.');
        }

        return null;
    }

    /** Remembers a correct password for the recent-sign-in window. A wrong one counts as a failed sign-in. */
    public function confirmPassword(User $user, string $password): ?string
    {
        $management = $this->managementBlock($user);
        if ($management !== null) {
            return $management;
        }
        if ($password === '' || SignInThrottle::isIpThrottled() || $user->isLocked() || !$user->isPasswordValid($password)) {
            if ($password !== '' && !SignInThrottle::isIpThrottled() && !$user->isLocked()) {
                SignInThrottle::recordFailure($user);
            }
            LoggerUtils::getAuthLogger()->warning('Staff passkey change refused: password did not match', ['username' => $user->getUserName()]);

            return gettext('That password did not match.');
        }

        $_SESSION[self::CONFIRMED_UNTIL] = time() + self::RECENT_SIGN_IN_MINUTES * 60;
        $_SESSION[self::CONFIRMED_USER] = (int) $user->getId();
        $_SESSION[self::CONFIRMED_VERSION] = self::sessionVersion((int) $user->getId());

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function addOptions(User $user): array
    {
        $userId = (int) $user->getId();
        $userHandle = null;
        $exclude = [];
        foreach (UserPasskeyQuery::create()->filterByUserId($userId)->find() as $passkey) {
            $userHandle ??= PasskeyCodec::fromBase64Url((string) $passkey->getUserHandle());
            $credentialId = PasskeyCodec::fromBase64Url((string) $passkey->getCredentialId());
            if ($credentialId !== null) {
                $exclude[] = $credentialId;
            }
        }
        $userHandle ??= random_bytes(32);

        $name = trim((string) $user->getUserName());
        $created = WebAuthnClient::creationOptions($userHandle, $name !== '' ? $name : $user->getFullName(), $user->getFullName(), $exclude);
        $this->challenges()->rememberAdd($userId, $created['challenge'], $userHandle, self::sessionVersion($userId));

        return $created['publicKey'];
    }

    /**
     * @param list<string> $transports
     */
    public function add(User $user, string $clientDataJson, string $attestationObject, array $transports, string $userAgent, ?string $passwordStamp): ?string
    {
        $userId = (int) $user->getId();
        $challenge = $this->challenges()->takeAdd($userId);
        if ($challenge === null) {
            return gettext('That took too long. Please try again.');
        }

        try {
            $created = WebAuthnClient::processCreate($clientDataJson, $attestationObject, $challenge['challenge']);
        } catch (Throwable $e) {
            LoggerUtils::getAuthLogger()->info('A staff passkey could not be added', ['userId' => $userId, 'exception' => $e->getMessage()]);

            return gettext('The passkey could not be added. Please try again.');
        }

        $credentialId = (string) $created->credentialId;
        $credentialHash = hash('sha256', $credentialId);
        $now = self::now();
        $label = RememberedDeviceService::labelFor($userAgent);
        $knownTransports = WebAuthnClient::knownTransports($transports);

        $connection = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $locked = self::lockUser($userId, $connection);
            if (!self::enrollmentAllowed($locked)
                || !self::passwordStampMatches($passwordStamp, (string) $locked->getPassword())
                || !self::enrollmentVersionCurrent($userId, (int) $challenge['sessionVersion'], $connection)
            ) {
                $connection->rollBack();

                return $locked instanceof User && $locked->getNeedPasswordChange()
                    ? gettext('Set a new password before managing passkeys.')
                    : gettext('The passkey could not be added. Please try again.');
            }
            if (UserPasskeyQuery::create()->filterByCredentialHash($credentialHash)->exists($connection)) {
                $connection->rollBack();

                return gettext('This passkey is already on record.');
            }
            (new UserPasskey())
                ->setUserId($userId)
                ->setCredentialId(PasskeyCodec::toBase64Url($credentialId))
                ->setCredentialHash($credentialHash)
                ->setPublicKey((string) $created->credentialPublicKey)
                ->setSignCount((string) ($created->signatureCounter ?? 0))
                ->setUserHandle(PasskeyCodec::toBase64Url($challenge['userHandle'] ?? ''))
                ->setTransports($knownTransports === [] ? null : implode(',', $knownTransports))
                ->setLabel($label)
                ->setCreatedAt($now)
                ->save($connection);
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            LoggerUtils::getAuthLogger()->info('A staff passkey could not be added', ['userId' => $userId, 'exception' => $e->getMessage()]);

            return gettext('The passkey could not be added. Please try again.');
        }

        $this->recordChange($user, 'passkey-added', 'added', $label, $now);
        LoggerUtils::getAuthLogger()->info('Staff passkey added', ['userId' => $userId, 'label' => $label]);

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function signInOptions(): array
    {
        $options = WebAuthnClient::requestOptions();
        $this->challenges()->rememberSignIn($options['challenge']);

        return $options['publicKey'];
    }

    /**
     * Verifies a staff passkey and, when it belongs to an account that may
     * sign in, opens that session. User verification was required, so the
     * authenticator-app step is not asked for. A Member Portal credential is
     * not in this table, and fails the same way an unknown key does.
     */
    public function signIn(
        string $credentialId,
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        string $userHandle,
    ): PasskeySignInOutcome {
        $ipKey = RateLimiter::clientIpKey();
        $failures = new RateLimiter(self::BUCKET_FAILURES_IP, self::FAILURES_PER_IP_PER_HOUR, self::HOUR);
        if ($failures->tooManyAttempts($ipKey)) {
            $this->auditThrottled($ipKey);

            return PasskeySignInOutcome::FAILED;
        }

        $challenge = $this->challenges()->takeSignIn($clientDataJson);
        if ($challenge === null) {
            return PasskeySignInOutcome::EXPIRED;
        }

        $passkey = $credentialId === '' ? null : UserPasskeyQuery::create()->findOneByCredentialHash(hash('sha256', $credentialId));
        if (!$passkey instanceof UserPasskey) {
            $failures->hit($ipKey);
            LoggerUtils::getAuthLogger()->info('Staff passkey sign-in refused: unknown credential');

            return PasskeySignInOutcome::FAILED;
        }

        $user = UserQuery::create()->findPk((int) $passkey->getUserId());
        if (!$user instanceof User) {
            $failures->hit($ipKey);
            LoggerUtils::getAuthLogger()->info('Staff passkey sign-in refused: account is gone', ['passkeyId' => $passkey->getId()]);

            return PasskeySignInOutcome::FAILED;
        }

        $previous = (int) $passkey->getSignCount();
        try {
            if (!WebAuthnClient::userHandleMatches((string) $passkey->getUserHandle(), $userHandle)) {
                throw new \RuntimeException('user handle did not match');
            }
            $counter = WebAuthnClient::verifiedSignCount(
                $clientDataJson,
                $authenticatorData,
                $signature,
                (string) $passkey->getPublicKey(),
                $challenge,
                $previous
            );
        } catch (Throwable $e) {
            $failures->hit($ipKey);
            LoggerUtils::getAuthLogger()->info('A staff passkey assertion was not accepted', [
                'userId' => (int) $user->getId(),
                'passkeyId' => $passkey->getId(),
                'exception' => $e->getMessage(),
            ]);

            return PasskeySignInOutcome::FAILED;
        }

        $connection = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        $locked = null;
        try {
            $locked = self::lockUser((int) $user->getId(), $connection);
            if (!self::signInAllowed($locked)) {
                $connection->rollBack();
                $failures->hit($ipKey);
                LoggerUtils::getAuthLogger()->warning('Staff passkey sign-in refused: account cannot sign in', [
                    'username' => $locked instanceof User ? $locked->getUserName() : $user->getUserName(),
                    'locked' => $locked instanceof User && $locked->isLocked(),
                    'reason' => $locked instanceof User ? $locked->getSignInBlockedReason() : null,
                ]);

                return PasskeySignInOutcome::FAILED;
            }
            if (!self::recordAssertionUse((int) $passkey->getId(), $previous, $counter, $connection)) {
                $connection->rollBack();
                $failures->hit($ipKey);
                LoggerUtils::getAuthLogger()->info('Staff passkey sign-in refused: credential was removed or the sign count was already used', ['passkeyId' => $passkey->getId()]);

                return PasskeySignInOutcome::FAILED;
            }
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            $failures->hit($ipKey);
            LoggerUtils::getAuthLogger()->info('Staff passkey sign-in refused: account could not be confirmed', [
                'userId' => (int) $user->getId(),
                'passkeyId' => $passkey->getId(),
                'exception' => $e->getMessage(),
            ]);

            return PasskeySignInOutcome::FAILED;
        }
        $this->signedInUser = $locked;

        return PasskeySignInOutcome::SIGNED_IN;
    }

    public function signedInUser(): ?User
    {
        return $this->signedInUser;
    }

    /**
     * @return list<array{id: int, label: string, addedAt: string, lastUsedAt: string}>
     */
    public function listForUser(int $userId): array
    {
        $rows = [];
        $passkeys = UserPasskeyQuery::create()
            ->filterByUserId($userId)
            ->orderByCreatedAt(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->find();
        foreach ($passkeys as $passkey) {
            $rows[] = [
                'id' => (int) $passkey->getId(),
                'label' => (string) ($passkey->getLabel() ?? ''),
                'addedAt' => self::formatTime($passkey->getCreatedAt()),
                'lastUsedAt' => self::formatTime($passkey->getLastUsedAt()),
            ];
        }

        return $rows;
    }

    /**
     * Removes one of the user's passkeys. An administrator passes themselves
     * as the actor; the account holder passes their own user. False when it
     * isn't theirs. A forced password change on the account holder throws.
     */
    public function remove(int $userId, int $passkeyId, User $actor): bool
    {
        $connection = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $locked = self::lockUser($userId, $connection);
            if ((int) $actor->getId() !== $userId) {
                $ownerReason = OwnerService::protectedReason($locked, $actor);
                if ($ownerReason !== null) {
                    $connection->rollBack();
                    throw new StaffPasskeyOwnerProtectedException($ownerReason);
                }
            }
            if ((int) $actor->getId() === $userId) {
                $block = $locked instanceof User ? $this->managementBlock($locked) : null;
                if ($block !== null) {
                    $connection->rollBack();
                    throw new StaffPasskeyManagementBlockedException($block);
                }
            }
            $passkey = UserPasskeyQuery::create()
                ->filterByUserId($userId)
                ->filterById($passkeyId)
                ->lockForUpdate()
                ->findOne($connection);
            if (!$passkey instanceof UserPasskey) {
                $connection->rollBack();

                return false;
            }
            $label = $passkey->getLabel();
            // A concurrent person merge can re-key this row. Delete only while
            // it still belongs to this user, and report success only then.
            if (UserPasskeyQuery::create()->filterByUserId($userId)->filterById($passkeyId)->delete($connection) !== 1) {
                $connection->rollBack();

                return false;
            }
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $owner = UserQuery::create()->findPk($userId);
        if ($owner instanceof User) {
            $byAdmin = (int) $actor->getId() !== $userId;
            $this->recordChange(
                $owner,
                $byAdmin ? 'passkey-removed-admin' : 'passkey-removed',
                $byAdmin ? 'removed-by-admin' : 'removed',
                $label,
                self::now(),
            );
        }
        LoggerUtils::getAuthLogger()->info('Staff passkey removed', [
            'userId' => $userId,
            'actorId' => (int) $actor->getId(),
            'label' => $label,
        ]);

        return true;
    }

    private function hasFreshPasswordConfirmation(User $user): bool
    {
        $until = $_SESSION[self::CONFIRMED_UNTIL] ?? 0;
        $confirmedUserId = $_SESSION[self::CONFIRMED_USER] ?? null;
        $version = $_SESSION[self::CONFIRMED_VERSION] ?? null;

        return is_int($until) && $until >= time() && (int) $confirmedUserId === (int) $user->getId()
            && is_int($version)
            && $version === self::sessionVersion((int) $user->getId());
    }

    /**
     * Lock the user row and read it past Propel's instance pool, so a User
     * loaded earlier in the request cannot hide a password, lock, or
     * forced-password change. Pooling is restored only when this call turned it off.
     */
    private static function lockUser(int $userId, ConnectionInterface $connection): ?User
    {
        $turnedOff = Propel::disableInstancePooling();
        try {
            $locked = UserQuery::create()->filterByPersonId($userId)->lockForUpdate()->findOne($connection);

            return $locked instanceof User ? $locked : null;
        } finally {
            if ($turnedOff) {
                Propel::enableInstancePooling();
            }
        }
    }

    private function challenges(): PasskeyChallengeStore
    {
        return new PasskeyChallengeStore(self::SESSION_KEY);
    }

    private function auditThrottled(string $ipKey): void
    {
        if (!(new RateLimiter(EmailSignInService::BUCKET_THROTTLE_AUDIT, 1, self::HOUR))->attempt('staff-passkey:' . $ipKey)) {
            return;
        }
        LoggerUtils::getAuthLogger()->warning('Staff passkey sign-in throttled for this address');
    }

    /**
     * The passkey row is already committed. A timeline failure must not hide
     * that, and must not skip the email. A mail failure must not fail the caller.
     */
    private function recordChange(User $user, string $noteType, string $kind, ?string $label, DateTimeImmutable $at): void
    {
        try {
            $user->createTimeLineNote($noteType, $label);
        } catch (Throwable $e) {
            LoggerUtils::getAppLogger()->warning('Could not record the staff passkey change', [
                'userId' => (int) $user->getId(),
                'exception' => $e->getMessage(),
            ]);
        }

        try {
            $this->sendNotice($user, $kind, $label, $at);
        } catch (Throwable $e) {
            LoggerUtils::getAppLogger()->error('Could not send the staff passkey notice', [
                'userId' => (int) $user->getId(),
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function sendNotice(User $user, string $kind, ?string $label, DateTimeImmutable $at): void
    {
        if (trim((string) $user->getEmail()) === '') {
            return;
        }

        (new StaffPasskeyChangedEmail($user, $kind, $label, $at))->send();
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone());
    }

    private static function formatTime(mixed $value): string
    {
        return $value instanceof DateTimeInterface ? DateTimeUtils::formatDate($value->format(self::DB_TIME), true) : '';
    }
}
