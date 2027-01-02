<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\Authentication\WebAuthn\StaffPasskeySite;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\NewAccountEmail;
use ChurchCRM\Emails\users\ResetPasswordTokenEmail;
use ChurchCRM\model\ChurchCRM\Map\UserConfigTableMap;
use ChurchCRM\model\ChurchCRM\Map\UserSettingTableMap;
use ChurchCRM\model\ChurchCRM\Map\UserTableMap;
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
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

class UserService
{
    /**
     * Matches the usr_UserName column width in orm/schema.xml / Install.sql.
     */
    public const MAX_USERNAME_LENGTH = 50;

    /** Each permission switch and the built-in role that mirrors it. */
    private const array SWITCH_ROLE_KEYS = [
        'admin' => 'legacy-administrator',
        'addRecords' => 'people.add',
        'editRecords' => 'people.edit',
        'deleteRecords' => 'people.delete',
        'manageGroups' => 'groups.manage',
        'finance' => 'finance',
        'manageFundraisers' => 'fundraisers.manage',
        'manageMinistries' => 'ministries.manage-all',
        'manageMyMinistries' => 'ministries.manage-mine',
        'notes' => 'notes',
        'addEvent' => 'events.add',
        'emailMailto' => 'email',
    ];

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
        $target = UserQuery::create()->findPk($personId);
        if ($target === null || !$target->isAdmin() || !$target->canSignIn()) {
            return false;
        }

        foreach (UserQuery::create()->filterByPersonId($personId, Criteria::NOT_EQUAL)->find() as $other) {
            if ($other->isAdmin() && $other->canSignIn()) {
                return false;
            }
        }

        return true;
    }

    /**
     * User names of the logins that would lose a permission or people-list export in Roles Only mode.
     *
     * @return array<int, string> user name by user id
     */
    public function getLoginsRelyingOnLegacyPermissions(): array
    {
        $authorization = new AuthorizationService();
        $userNames = [];
        foreach (UserQuery::create()->orderByUserName()->find() as $user) {
            if ($user->canSignIn()
                && $authorization->showsLegacyPermissions($user)
            ) {
                $userNames[(int) $user->getId()] = $user->getUserName();
            }
        }

        return $userNames;
    }

    /**
     * Logins with any permission switch from before roles still on.
     *
     * @return list<int>
     */
    public function getLegacySwitchUserIds(): array
    {
        $byConfig = UserConfigQuery::create()
            ->filterByName(['bAddEvent', 'bEmailMailto'])
            ->filterByPermission('TRUE')
            ->select(['PeronId'])
            ->find()
            ->toArray();

        return array_map(intval(...), UserQuery::create()
            ->filterByPersonId($byConfig)
            ->_or()->filterByAdmin(true)
            ->_or()->filterByAddRecords(true)
            ->_or()->filterByEditRecords(true)
            ->_or()->filterByDeleteRecords(true)
            ->_or()->filterByManageGroups(true)
            ->_or()->filterByFinance(true)
            ->_or()->filterByManageFundraisers(true)
            ->_or()->filterByManageMinistries(true)
            ->_or()->filterByManageMyMinistries(true)
            ->_or()->filterByNotes(true)
            // The Owner can do everything without a switch or a role.
            ->filterByIsOwner(false)
            ->orderByUserName()
            ->select(['PersonId'])
            ->find()
            ->toArray());
    }

    /**
     * Swaps a login's permission switches for the suggested roles the administrator confirmed.
     *
     * @param list<string> $roleKeys
     *
     * @throws \RuntimeException when the actor may not make the change
     */
    public function moveToRoles(User $actor, User $user, array $roleKeys): void
    {
        $con = Propel::getWriteConnection('default');
        $con->transaction(function () use ($con, $actor, $user, $roleKeys): void {
            $roleService = new UserRoleService();
            $roleService->replaceSwitches($actor, $user, $roleKeys, $con);
            $roleService->assertAdministrator($actor);
            UserTableMap::clearInstancePool();
            UserConfigTableMap::clearInstancePool();
            $this->updateUserWithConfig((int) $user->getId(), $this->legacyPermsKeeping([]), $user->getUserName(), [], [], []);
        });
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

        $canSignIn = $target->canSignIn();
        foreach (UserQuery::create()->filterByPersonId($personId, Criteria::NOT_EQUAL)->find() as $other) {
            if ($other->isAdmin() && (!$canSignIn || $other->canSignIn())) {
                return false;
            }
        }

        return true;
    }

    /**
     * Why an administrator may not delete this login, or null when allowed.
     */
    public function getUserDeletionBlockedReason(User $target, ?User $actor): ?string
    {
        if ($actor !== null && (int) $actor->getId() === (int) $target->getId()) {
            return gettext('You cannot delete your own account.');
        }
        $ownerReason = OwnerService::protectedReason($target, $actor);
        if ($ownerReason !== null) {
            return $ownerReason;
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
                'bStaffPasskeys' => gettext('Staff passkeys'),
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
                if ($setting['name'] === 'bStaffPasskeys') {
                    $problem = StaffPasskeySite::configProblem();
                    if ($problem !== null) {
                        $setting['note'] = $problem;
                    }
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
     * The account's permission switches after an editor save: each switch stays on
     * only when its mirror role key is kept. The editor never turns a switch on.
     *
     * @param list<string> $keptRoleKeys switches that are on as committed and stay on
     *
     * @return array<string, int>
     */
    public function legacyPermsKeeping(array $keptRoleKeys): array
    {
        $perms = [];
        foreach (self::SWITCH_ROLE_KEYS as $perm => $roleKey) {
            $perms[$perm] = in_array($roleKey, $keptRoleKeys, true) ? 1 : 0;
        }

        return $perms;
    }

    /**
     * Create a new user account for the given person.
     *
     * Validates username length (3-50 chars) and uniqueness, then creates the
     * account with a random password. Sends a NewAccountEmail when email is
     * configured and $sendWelcomeEmail is true.
     *
     * @param int    $personId         Person this account belongs to
     * @param string $userName         Desired login name
     * @param bool   $sendWelcomeEmail False for accounts nobody is told about, such as demo data
     * @param ?\Closure $deferEmail       Given the send instead of it running here, for a caller whose
     *                                    own transaction must commit before the email goes out
     * @return User The newly created user
     * @throws \RuntimeException on validation failure (duplicate username, too short/long)
     */
    public function createUser(int $personId, string $userName, bool $sendWelcomeEmail = true, ?\Closure $deferEmail = null): User
    {
        if ($personId <= 0) {
            throw new \RuntimeException(gettext('A valid person must be selected.'));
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
            // Removing the person (an import batch, a delete) locks this row first, so a login
            // created here is either in that removal's inventory or refused because the person is gone.
            if (PersonQuery::create()->filterById($personId)->lockForUpdate()->findOne($con) === null) {
                throw new \RuntimeException(gettext('The selected person was not found.'));
            }
            if (UserQuery::create()->findPk($personId, $con) !== null) {
                throw new \RuntimeException(gettext('This person already has a user account.'));
            }

            $newUser = new User();
            $newUser->setPersonId($personId)
                ->setNeedPasswordChange(true)
                ->setLastLogin(date('Y-m-d H:i:s'))
                ->setDefaultFY($defaultFY)
                ->setUserName($userName);
            $newUser->updatePassword($rawPassword);
            $newUser->save();
            // Always write an explicit bAddEvent row for the new user
            // so they never silently inherit the shared default value.
            $this->saveSwitchPermission($personId, 'bAddEvent', false);
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }

        if ($sendWelcomeEmail && SystemConfig::isEmailEnabled()) {
            $send = static function () use ($newUser, $rawPassword, $userName): void {
                $email = new NewAccountEmail($newUser, $rawPassword);
                if (!$email->send()) {
                    LoggerUtils::getAppLogger()->warning(
                        'New account email failed',
                        ['user' => $userName, 'error' => $email->getError()]
                    );
                }
            };
            // A deferred send runs after the account is committed, so it must not report the creation as failed.
            $deferEmail === null ? $send() : $deferEmail(static function () use ($send, $personId): void {
                try {
                    $send();
                } catch (\Throwable $e) {
                    // Class only: a message or trace could carry the password.
                    LoggerUtils::getAppLogger()->warning('New account email failed', ['userId' => $personId, 'exception' => $e::class]);
                }
            });
        }

        return $newUser;
    }

    /**
     * Everything the user editor saves for a new account. Run it inside the caller's transaction,
     * before anything else is read in it.
     *
     * @param list<string> $roles
     *
     * @return array{0: User, 1: array{added: list<string>, removed: list<string>, legacyRemoved: list<string>, legacyKept: list<string>}}
     * @throws \RuntimeException when the actor may not make the change
     */
    public function createFromEditor(
        UserRoleService $roleService,
        User $actor,
        int $personId,
        string $userName,
        array $roles,
        \Closure $deferEmail,
        ConnectionInterface $con
    ): array {
        $roleService->lockRoleSave($actor, null, $con);
        $roleService->assertAdministrator($actor);
        $newUser = $this->createUser($personId, $userName, true, $deferEmail);

        return [$newUser, $roleService->saveRoles($actor, $newUser, $roles, null, $con)];
    }

    /**
     * Everything the user editor saves for an existing account. Run it inside the caller's transaction.
     *
     * @param list<string> $roles
     * @param list<string>|null $legacy mirror role keys of the switches to keep; null keeps them all
     *
     * @return array{added: list<string>, removed: list<string>, legacyRemoved: list<string>, legacyKept: list<string>}
     * @throws \RuntimeException when the actor may not make the change
     */
    public function saveEditorChanges(
        UserRoleService $roleService,
        User $actor,
        User $user,
        string $userName,
        array $roles,
        ?array $legacy,
        array $newValue,
        array $newPermission,
        array $types,
        ConnectionInterface $con
    ): array {
        $changes = $roleService->saveRoles($actor, $user, $roles, $legacy, $con);
        $roleService->assertAdministrator($actor);
        // Rows loaded before the lock are stale, and Propel writes only what differs from them.
        UserTableMap::clearInstancePool();
        UserConfigTableMap::clearInstancePool();
        $ownerReason = OwnerService::protectedReason(UserQuery::create()->findPk($user->getId(), $con), $actor);
        if ($ownerReason !== null) {
            throw new \RuntimeException($ownerReason);
        }
        $this->updateUserWithConfig((int) $user->getId(), $this->legacyPermsKeeping($changes['legacyKept']), $userName, $newValue, $newPermission, $types);

        return $changes;
    }

    /**
     * Atomically update a user account and persist their per-user config.
     *
     * Both operations are wrapped in a single DB transaction: if saving the
     * config fails after the account has been updated, the account update is
     * rolled back so the DB is never left in a partial state.
     *
     * @param int                $personId      Person whose user account to update
     * @param array<string, int> $perms         Permission switches keyed like legacyPermsKeeping()
     * @param string             $userName      New login name
     * @param array              $newValue      Keyed by ucfg_id — new setting value
     * @param array              $newPermission Keyed by ucfg_id — 'TRUE' or 'FALSE'
     * @param array              $types         Keyed by ucfg_id — field type string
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
            $this->saveSwitchPermission($personId, 'bAddEvent', (bool) ($perms['addEvent'] ?? false));
            $this->saveSwitchPermission($personId, 'bEmailMailto', (bool) ($perms['emailMailto'] ?? false));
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
     * @param int                $personId Person whose user account to update
     * @param array<string, int> $perms    Permission switches keyed like legacyPermsKeeping()
     * @param string             $userName New login name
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
     * Upsert a per-user permission row (bAddEvent, bEmailMailto) cloned from its
     * default row, so the user never inherits the shared default later. No-op when
     * the default row is missing.
     */
    private function saveSwitchPermission(int $personId, string $name, bool $enabled): void
    {
        $default = UserConfigDefaultQuery::create()
            ->filterByName($name)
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
            ->filterByName(['bAddEvent', 'bEmailMailto'], Criteria::NOT_IN)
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
