<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\NewAccountEmail;
use ChurchCRM\Emails\users\ResetPasswordTokenEmail;
use ChurchCRM\model\ChurchCRM\Map\UserSettingTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Token;
use ChurchCRM\model\ChurchCRM\TokenQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserConfig;
use ChurchCRM\model\ChurchCRM\UserConfigQuery;
use ChurchCRM\model\ChurchCRM\UserConfigDefaultQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\UserSetting;
use ChurchCRM\model\ChurchCRM\UserSettingQuery;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Propel;

class UserService
{
    /**
     * Matches the usr_UserName column width in orm/schema.xml / Install.sql.
     */
    public const MAX_USERNAME_LENGTH = 50;

    public static function saveLocale(int $userId, string $locale, bool $onlyIfUnset = false): void
    {
        $connection = Propel::getWriteConnection(UserSettingTableMap::DATABASE_NAME);
        $connection->transaction(function () use ($connection, $userId, $locale, $onlyIfUnset): void {
            // Lock the user row so the first preference and an explicit choice can be saved in either order.
            UserQuery::create()->filterByPersonId($userId)->select(['PersonId'])->lockForUpdate()->findOne($connection);
            $setting = UserSettingQuery::create()->findPk([$userId, UserSetting::UI_LOCALE], $connection);
            if ($setting !== null && $onlyIfUnset) {
                return;
            }

            $setting ??= (new UserSetting())->setUserId($userId)->setName(UserSetting::UI_LOCALE);
            $setting->setValue($locale)->save($connection);
        });
    }

    /**
     * Get all users
     * @return User[]|ObjectCollection
     */
    public function getAllUsers()
    {
        return UserQuery::create()->find();
    }

    /**
     * Get user dashboard statistics efficiently with minimal DB queries
     */
    public function getUserStats(): array
    {
        // Get total count and all failed login counts in one query
        $users = UserQuery::create()
            ->select(['failedLogins', 'twoFactorAuthSecret'])
            ->find();

        $totalUsers = $users->count();
        $lockedUsers = count($this->getLockedUsers());
        $usersWithTwoFactor = 0;

        foreach ($users as $user) {
            if (!empty($user['twoFactorAuthSecret'])) {
                $usersWithTwoFactor++;
            }
        }

        return [
            'total' => $totalUsers,
            'active' => $totalUsers - $lockedUsers,
            'locked' => $lockedUsers,
            'twoFactor' => $usersWithTwoFactor
        ];
    }

    /**
     * Get user by ID (User PK = PersonId)
     * @return User|null
     */
    public function getUserById(int $userId)
    {
        return UserQuery::create()->findOneById($userId);
    }

    /**
     * Check if a user is locked due to failed login attempts
     */
    public function isUserLocked(User $user): bool
    {
        return $user->isLocked();
    }

    /**
     * True when the person is an administrator who can sign in and no other
     * administrator can. Such a person must not be made deceased or inactive,
     * nor have their sign-in disabled.
     */
    public function isLastSignInCapableAdmin(int $personId): bool
    {
        $isTargetAdmin = false;
        $otherAdmins = 0;

        foreach (UserQuery::create()->filterByAdmin(true)->find() as $admin) {
            if (!$admin->canSignIn()) {
                continue;
            }
            if ($admin->getPersonId() === $personId) {
                $isTargetAdmin = true;
            } else {
                $otherAdmins++;
            }
        }

        return $isTargetAdmin && $otherAdmins === 0;
    }

    /**
     * True when deleting this administrator's login would leave no
     * administrator, or none who can sign in. Shared by Delete User and by
     * deleting a person who has a login.
     */
    public function isLastAdmin(int $personId): bool
    {
        $target = UserQuery::create()->findPk($personId);
        if ($target === null || !$target->isAdmin()) {
            return false;
        }

        $otherAdmins = UserQuery::create()
            ->filterByAdmin(true)
            ->filterByPersonId($personId, Criteria::NOT_EQUAL)
            ->count();

        return $otherAdmins === 0 || $this->isLastSignInCapableAdmin($personId);
    }

    /**
     * Why an administrator may not delete this login, or null when allowed.
     */
    public function getUserDeletionBlockedReason(User $target, ?User $actor): ?string
    {
        if ($actor !== null && (int) $actor->getId() === (int) $target->getId()) {
            return gettext('You cannot delete your own account.');
        }
        if ($this->isLastAdmin((int) $target->getPersonId())) {
            return gettext('The last administrator cannot be deleted.');
        }

        return null;
    }

    /**
     * Users whose account is locked right now
     * @return User[]
     */
    public function getLockedUsers(): array
    {
        $maxFailedLogins = SignInThrottle::maxFailedLogins();
        if ($maxFailedLogins < 1) {
            return [];
        }
        $candidates = UserQuery::create()
            ->filterByFailedLogins(['min' => $maxFailedLogins])
            ->find();

        return array_values(array_filter($candidates->getData(), fn (User $user): bool => $user->isLocked()));
    }

    /**
     * Get users with two-factor authentication enabled
     * @return User[]|ObjectCollection
     */
    public function getUsersWithTwoFactor()
    {
        return UserQuery::create()
            ->where('User.TwoFactorAuthSecret IS NOT NULL')
            ->find();
    }

    /**
     * Get user settings configuration from SystemConfig
     * @return array Array of setting configurations
     */
    public function getUserSettingsConfig(): array
    {
        $groups = [
            gettext('Accounts & Sign-in') => [
                'iSessionTimeout' => gettext('Session Timeout (seconds)'),
                'iMaxFailedLogins' => gettext('Failed Sign-ins Before Lockout'),
                'iLoginLockoutMinutes' => gettext('Lockout Period (minutes)'),
                'iMaxFailedLoginsPerIP' => gettext('Failed Sign-ins per IP Address'),
                'bSendUserDeletedEmail' => gettext('Email Users When Their Account Is Deleted'),
            ],
            gettext('Passwords') => [
                'iMinPasswordLength' => gettext('Minimum Password Length'),
                'iMinPasswordChange' => gettext('Minimum Characters Changed'),
                'aDisallowedPasswords' => gettext('Disallowed Passwords'),
            ],
            gettext('Two-Factor Authentication') => [
                'bRequire2FA' => gettext('Require Two-Factor Authentication'),
                'i2FAGracePeriodDays' => gettext('Grace Period (days)'),
            ],
        ];

        $settings = [];
        foreach ($groups as $heading => $labels) {
            $settings[] = ['name' => 'heading' . count($settings), 'type' => 'heading', 'label' => $heading];
            foreach (SystemConfig::getSettingsConfig(array_keys($labels)) as $setting) {
                $setting['label'] = $labels[$setting['name']];
                if ($setting['name'] === 'i2FAGracePeriodDays') {
                    $setting['dependsOn'] = 'bRequire2FA';
                }
                $settings[] = $setting;
            }
        }

        return $settings;
    }

    /**
     * Get all people who do not yet have a user account, ordered by last name.
     * Replaces the legacy raw SQL:
     *   SELECT * FROM person_per LEFT JOIN user_usr ON per_ID = usr_per_ID
     *   WHERE usr_per_ID IS NULL ORDER BY per_LastName
     *
     * @return Person[]|ObjectCollection
     */
    public function getAssignablePeople()
    {
        // Fetch IDs of all persons who already have a user account.
        // select()->find()->toArray() returns a flat array of scalar values for a
        // single-column select — consistent with the SundaySchoolService pattern.
        $existingUserPersonIds = UserQuery::create()
            ->select(['PersonId'])
            ->find()
            ->toArray();

        // Fetch persons NOT in that set; skip the NOT_IN filter when there are
        // no existing users (empty IN list produces invalid SQL on some drivers).
        $query = PersonQuery::create()->orderByLastName();
        if (!empty($existingUserPersonIds)) {
            $query->filterById($existingUserPersonIds, Criteria::NOT_IN);
        }
        return $query->find();
    }

    /**
     * @param array<string, mixed> $body
     */
    public function normalizeAccessMode(array $body): array
    {
        return array_merge(
            ['admin' => ($body['accessMode'] ?? 'custom') === 'admin' ? 1 : 0],
            $this->extractModulePerms($body)
        );
    }

    /**
     * Reads individual module permissions from the form body.
     * All default to 0 if absent. Adding a new permission only requires adding it here.
     *
     * @param array<string, mixed> $body
     */
    private function extractModulePerms(array $body): array
    {
        return [
            'addRecords'        => isset($body['AddRecords'])        ? 1 : 0,
            'editRecords'       => isset($body['EditRecords'])       ? 1 : 0,
            'deleteRecords'     => isset($body['DeleteRecords'])     ? 1 : 0,
            'manageGroups'      => isset($body['ManageGroups'])      ? 1 : 0,
            'finance'           => isset($body['Finance'])           ? 1 : 0,
            'manageFundraisers' => isset($body['ManageFundraisers']) ? 1 : 0,
            'manageMinistries'  => isset($body['ManageMinistries'])  ? 1 : 0,
            'manageMyMinistries' => isset($body['ManageMyMinistries']) ? 1 : 0,
            'notes'             => isset($body['Notes'])             ? 1 : 0,
            'addEvent'          => isset($body['AddEvent'])          ? 1 : 0,
        ];
    }

    /**
     * Create a new user account for the given person.
     *
     * Validates username length (3-50 chars) and uniqueness, then creates the
     * account with a random password. Sends a NewAccountEmail when email is
     * configured and $sendWelcomeEmail is true.
     *
     * @param int                  $personId         Person this account belongs to
     * @param array<string, mixed> $perms            Normalized perms from normalizeAccessMode()
     * @param string               $userName         Desired login name
     * @param bool                 $sendWelcomeEmail False for accounts nobody is told about, such as demo data
     * @return User The newly created user
     * @throws \RuntimeException on validation failure (duplicate username, too short/long)
     */
    public function createUser(int $personId, array $perms, string $userName, bool $sendWelcomeEmail = true): User
    {
        if ($personId <= 0) {
            throw new \RuntimeException(gettext('A valid person must be selected.'));
        }

        if (PersonQuery::create()->findPk($personId) === null) {
            throw new \RuntimeException(gettext('The selected person was not found.'));
        }

        if (UserQuery::create()->findPk($personId) !== null) {
            throw new \RuntimeException(gettext('This person already has a user account.'));
        }

        if (strlen($userName) < 3) {
            throw new \RuntimeException(gettext('Login must be at least 3 characters!'));
        }

        if (strlen($userName) > self::MAX_USERNAME_LENGTH) {
            throw new \RuntimeException(sprintf(gettext('Login must be %d characters or fewer!'), self::MAX_USERNAME_LENGTH));
        }

        $dupCount = UserQuery::create()
            ->filterByUserName($userName)
            ->filterByPersonId($personId, Criteria::NOT_EQUAL)
            ->count();

        if ($dupCount > 0) {
            throw new \RuntimeException(gettext('Login already in use, please select a different login!'));
        }

        $rawPassword = User::randomPassword();
        $defaultFY   = FiscalYearUtils::getCurrentFiscalYearId();

        $con = \Propel\Runtime\Propel::getWriteConnection('default');
        $con->beginTransaction();
        try {
            $newUser = new User();
            $newUser->setPersonId($personId)
                ->setNeedPasswordChange(true)
                ->setLastLogin(date('Y-m-d H:i:s'))
                ->setAddRecords($perms['addRecords'])
                ->setEditRecords($perms['editRecords'])
                ->setDeleteRecords($perms['deleteRecords'])
                ->setManageGroups($perms['manageGroups'])
                ->setFinance($perms['finance'])
                ->setManageFundraisers($perms['manageFundraisers'])
                ->setManageMinistries($perms['manageMinistries'])
                ->setManageMyMinistries($perms['manageMyMinistries'])
                ->setNotes($perms['notes'])
                ->setAdmin($perms['admin'])
                ->setDefaultFY($defaultFY)
                ->setUserName($userName);
            $newUser->updatePassword($rawPassword);
            $newUser->save();
            // Always write an explicit TRUE/FALSE bAddEvent row for the new user
            // so they never silently inherit the shared default value.
            $this->saveAddEventPermission($personId, (bool) ($perms['addEvent'] ?? false));
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }

        if ($sendWelcomeEmail && SystemConfig::isEmailEnabled()) {
            $email = new NewAccountEmail($newUser, $rawPassword);
            if (!$email->send()) {
                LoggerUtils::getAppLogger()->warning(
                    'New account email failed',
                    ['user' => $userName, 'error' => $email->getError()]
                );
            }
        }

        return $newUser;
    }

    /**
     * Atomically update a user account and persist their per-user config.
     *
     * Both operations are wrapped in a single DB transaction: if saving the
     * config fails after the account has been updated, the account update is
     * rolled back so the DB is never left in a partial state.
     *
     * @param int                  $personId      Person whose user account to update
     * @param array<string, mixed> $perms         Normalized perms from normalizeAccessMode()
     * @param string               $userName      New login name
     * @param array                $newValue      Keyed by ucfg_id — new setting value
     * @param array                $newPermission Keyed by ucfg_id — 'TRUE' or 'FALSE'
     * @param array                $types         Keyed by ucfg_id — field type string
     * @throws \RuntimeException on validation failure
     */
    public function updateUserWithConfig(
        int    $personId,
        array  $perms,
        string $userName,
        array  $newValue,
        array  $newPermission,
        array  $types
    ): void {
        $con = \Propel\Runtime\Propel::getWriteConnection('default');
        $con->beginTransaction();
        try {
            $this->updateUser($personId, $perms, $userName);
            if ($types !== []) {
                $this->saveUserConfig($personId, $newValue, $newPermission, $types);
            }
            // Write bAddEvent last so the Permissions-card checkbox always wins
            // over the raw User Config table permission dropdown for the same row.
            $this->saveAddEventPermission($personId, (bool) ($perms['addEvent'] ?? false));
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }
    }

    /**
     * Update an existing user account.
     *
     * Validates username length and uniqueness (excluding the user being updated),
     * then persists permission changes.
     *
     * @param int                  $personId Person whose user account to update
     * @param array<string, mixed> $perms    Normalized perms from normalizeAccessMode()
     * @param string               $userName New login name
     * @return User The updated user
     * @throws \RuntimeException on validation failure
     */
    public function updateUser(int $personId, array $perms, string $userName): User
    {
        if (strlen($userName) < 3) {
            throw new \RuntimeException(gettext('Login must be at least 3 characters!'));
        }

        if (strlen($userName) > self::MAX_USERNAME_LENGTH) {
            throw new \RuntimeException(sprintf(gettext('Login must be %d characters or fewer!'), self::MAX_USERNAME_LENGTH));
        }

        $dupCount = UserQuery::create()
            ->filterByUserName($userName)
            ->filterByPersonId($personId, Criteria::NOT_EQUAL)
            ->count();

        if ($dupCount > 0) {
            throw new \RuntimeException(gettext('Login already in use, please select a different login!'));
        }

        $user = UserQuery::create()->findPk($personId);
        if ($user === null) {
            throw new \RuntimeException(gettext('User not found'));
        }

        if (!$perms['admin'] && $this->isLastSignInCapableAdmin($personId)) {
            throw new \RuntimeException(gettext("Can't remove administrator access from the only administrator who can sign in"));
        }

        $user->setAddRecords($perms['addRecords'])
            ->setEditRecords($perms['editRecords'])
            ->setDeleteRecords($perms['deleteRecords'])
            ->setManageGroups($perms['manageGroups'])
            ->setFinance($perms['finance'])
            ->setManageFundraisers($perms['manageFundraisers'])
            ->setManageMinistries($perms['manageMinistries'])
            ->setManageMyMinistries($perms['manageMyMinistries'])
            ->setNotes($perms['notes'])
            ->setAdmin($perms['admin'])
            ->setUserName($userName);
        $user->save();
        $user->reload();
        $user->createTimeLineNote('updated');

        return $user;
    }

    /**
     * Get the raw bAddEvent (Manage Events) permission for a user.
     *
     * Reads the per-user UserConfig row directly — no admin bypass — so the
     * Permissions-card checkbox reflects the stored grant, not the effective
     * computed value (which always returns true for admins).
     *
     * @param int $personId Person ID of the user to query
     * @return bool True if the bAddEvent permission row is set to 'TRUE'
     */
    public function getAddEventPermission(int $personId): bool
    {
        $row = UserConfigQuery::create()
            ->filterByPeronId($personId)
            ->filterByName('bAddEvent')
            ->findOne();
        return $row !== null && $row->getPermission() === 'TRUE';
    }

    /**
     * Upsert the per-user bAddEvent (Manage Events) UserConfig permission row.
     *
     * No-op when the Events module is disabled system-wide or when the global default
     * row is missing. Clones field metadata from the default
     * row on first write — identical to the saveUserConfig() clone pattern.
     *
     * @param int  $personId Person ID of the user
     * @param bool $enabled  Whether to grant (TRUE) or deny (FALSE) the permission
     */
    private function saveAddEventPermission(int $personId, bool $enabled): void
    {
        // No early-return on isEventsEnabled() — always write the explicit row
        // so the user never inherits the shared default value later
        // when the Events module is re-enabled.
        $default = UserConfigDefaultQuery::create()
            ->filterByName('bAddEvent')
            ->findOne();
        if ($default === null) {
            return;
        }
        $permission = $enabled ? 'TRUE' : 'FALSE';
        $row = UserConfigQuery::create()
            ->filterByPeronId($personId)
            ->filterById($default->getId())
            ->findOne();
        if ($row === null) {
            $row = new UserConfig();
            $row->setPeronId($personId)
                ->setId($default->getId())
                ->setName($default->getName())
                ->setValue($default->getValue())
                ->setType($default->getType())
                ->setTooltip($default->getTooltip())
                ->setCat($default->getCat());
        }
        $row->setPermission($permission);
        $row->save();
    }

    /**
     * Get merged default + per-user config rows for the editor view.
     *
     * Returns each global default config row with the user's override values
     * applied where they exist. Replaces the N+1 raw SQL pattern in the legacy editor.
     *
     * Each row in the returned array has keys:
     *   id, name, value, type, tooltip, permission
     *
     * @param int $personId Person ID of the user whose config to fetch
     */
    public function getUserConfigRows(int $personId): array
    {
        // Load all default config rows in one query
        $defaults = UserConfigDefaultQuery::create()
            ->orderById()
            ->find();

        // Index the user's overrides by config id in one query
        $userOverrides = [];
        foreach (UserConfigQuery::create()->filterByPeronId($personId)->find() as $uc) {
            $userOverrides[$uc->getId()] = $uc;
        }

        $rows = [];
        foreach ($defaults as $default) {
            $id = $default->getId();
            if (isset($userOverrides[$id])) {
                $override = $userOverrides[$id];
                $rows[] = [
                    'id'         => $id,
                    'name'       => $default->getName(),
                    'value'      => $override->getValue(),
                    'type'       => $default->getType(),
                    'tooltip'    => $default->getTooltip(),
                    'permission' => $override->getPermission(),
                ];
            } else {
                $rows[] = [
                    'id'         => $id,
                    'name'       => $default->getName(),
                    'value'      => $default->getValue(),
                    'type'       => $default->getType(),
                    'tooltip'    => $default->getTooltip(),
                    'permission' => $default->getPermission(),
                ];
            }
        }

        return $rows;
    }

    /**
     * Persist per-user configuration settings.
     *
     * Mirrors the logic of the legacy save loop (from the now-deleted `src/UserEditor.php`) but uses ORM exclusively
     * and throws on error instead of echo/exit.
     *
     * Access is already restricted to admin-only callers via `AdminRoleAuthMiddleware`;
     * no per-row permission gate is applied here.
     *
     * @param int   $personId     User's person ID
     * @param array $newValue     Keyed by ucfg_id — new setting value
     * @param array $newPermission Keyed by ucfg_id — 'TRUE' or 'FALSE'
     * @param array $types        Keyed by ucfg_id — 'text','textarea','number','date','boolean'
     * @throws \RuntimeException if a default config row cannot be found
     */
    public function saveUserConfig(int $personId, array $newValue, array $newPermission, array $types): void
    {
        ksort($types);

        foreach ($types as $idRaw => $currentType) {
            $id = (int) $idRaw;

            // Filter value by type (mirrors legacy input filtering)
            $rawVal = $newValue[$id] ?? '';
            $value  = match ($currentType) {
                'number'           => InputUtils::legacyFilterInput($rawVal, 'float'),
                'date'             => InputUtils::legacyFilterInput($rawVal, 'date'),
                'boolean'          => ($rawVal != '1') ? '' : '1',
                default            => InputUtils::sanitizeText($rawVal),
            };

            $permission = ($newPermission[$id] ?? '') === 'TRUE' ? 'TRUE' : 'FALSE';

            // Try to find the user's existing row
            $userConfig = UserConfigQuery::create()
                ->filterById($id)
                ->filterByPeronId($personId)
                ->findOne();

            if ($userConfig === null) {
                // First time: clone from default row
                $defaultConfig = UserConfigDefaultQuery::create()
                    ->filterById($id)
                    ->findOne();

                if ($defaultConfig === null) {
                    throw new \RuntimeException(
                        sprintf('Default user config row not found for id %d', $id)
                    );
                }

                $userConfig = new UserConfig();
                $userConfig->setPeronId($personId)
                    ->setId($id)
                    ->setName($defaultConfig->getName())
                    ->setValue($value)
                    ->setType($defaultConfig->getType())
                    ->setTooltip($defaultConfig->getTooltip())
                    ->setPermission($permission)
                    ->setCat($defaultConfig->getCat());
                $userConfig->save();
            } else {
                $userConfig->setValue($value);
                $userConfig->setPermission($permission);
                $userConfig->save();
            }
        }
    }

    /**
     * A login name wins. Otherwise an email address identifies the account
     * only when exactly one account uses it; a shared address matches nothing.
     */
    private static function findResetCandidate(string $identifier): ?User
    {
        $user = UserQuery::create()->findOneByUserName($identifier);
        if ($user !== null || !filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            return $user;
        }

        $matches = UserQuery::create()
            ->usePersonQuery()
                ->filterByEmail($identifier)
            ->endUse()
            ->limit(2)
            ->find();

        return $matches->count() === 1 ? $matches->getFirst() : null;
    }

    /**
     * Emails a reset link when the login name or email belongs to an account that may
     * sign in and has an email. Callers answer the same way whatever happens.
     */
    public function requestPasswordReset(string $userName): void
    {
        $logger = LoggerUtils::getAuthLogger();
        $logCtx = ['username' => $userName];

        if (SignInThrottle::isIpThrottled()) {
            $logger->warning('Password reset request throttled for this address', $logCtx);

            return;
        }
        SignInThrottle::recordIpAttempt();

        $user = self::findResetCandidate($userName);
        if ($user === null || empty($user->getEmail())) {
            $logger->warning('Password reset requested for an unknown user or a user without an email', $logCtx);

            return;
        }
        if ($user->getSignInBlockedReason() !== null) {
            $logger->warning('Password reset requested for an account that cannot sign in', $logCtx);

            return;
        }
        if (!SignInThrottle::allowPasswordResetEmail($user)) {
            $logger->warning('Password reset request throttled for this account', $logCtx);

            return;
        }

        TokenQuery::create()
            ->filterByType(Token::TYPE_PASSWORD)
            ->filterByValidUntilDate(new \DateTime(), Criteria::LESS_THAN)
            ->delete();

        $token = new Token();
        $token->build(Token::TYPE_PASSWORD, $user->getId());
        // A later request's link always expires later, so "expires sooner" means "older".
        $latest = TokenQuery::create()
            ->filterByType(Token::TYPE_PASSWORD)
            ->filterByReferenceId($user->getId())
            ->orderByValidUntilDate(Criteria::DESC)
            ->findOne();
        if ($latest !== null && $token->getValidUntilDate() <= $latest->getValidUntilDate()) {
            $token->setValidUntilDate((clone $latest->getValidUntilDate())->modify('+1 second'));
        }
        $rawToken = $token->getToken();
        $token->setToken(Token::passwordResetStorageKey($rawToken));
        $token->save();
        $email = new ResetPasswordTokenEmail($user, $rawToken);
        if (!$email->send()) {
            $token->delete();
            $logger->error('Password reset email failed', $logCtx + ['error' => $email->getError()]);

            return;
        }
        // Earlier links stop working only once the new one is delivered. Two
        // requests that raced to the same expiry keep the link with the larger
        // stored key, so exactly one of them survives.
        TokenQuery::create()
            ->filterByType(Token::TYPE_PASSWORD)
            ->filterByReferenceId($user->getId())
            ->filterByValidUntilDate($token->getValidUntilDate(), Criteria::LESS_THAN)
            ->delete();
        TokenQuery::create()
            ->filterByType(Token::TYPE_PASSWORD)
            ->filterByReferenceId($user->getId())
            ->filterByValidUntilDate($token->getValidUntilDate())
            ->filterByToken($token->getToken(), Criteria::LESS_THAN)
            ->delete();
        $logger->info('Password reset link sent', $logCtx);
    }
}
