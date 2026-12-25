<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\Authorization\CustomRoles;
use ChurchCRM\Authorization\Decision;
use ChurchCRM\Authorization\PermissionDefinition;
use ChurchCRM\Authorization\PermissionRegistry;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\RolesChangedEmail;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\RoleQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserConfigQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\UserRole;
use ChurchCRM\model\ChurchCRM\UserRoleQuery;
use ChurchCRM\Utils\LoggerUtils;
use DateTimeImmutable;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use RuntimeException;
use Throwable;

/**
 * Who may give which role to whom (RBAC architecture A6), what a set of
 * roles lets a person do, and the audited write of a role change.
 */
final class UserRoleService
{
    /** Role kinds a login can hold. */
    private const ASSIGNABLE_KINDS = ['builtin', CustomRoles::KIND];

    private AuthorizationService $authorization;

    /** @var array<int, array{owner: bool, keys: list<string>}> */
    private array $authority = [];

    /** @var list<int>|null sign-in capable administrators as of lockRoleSave(), until saveRoles() uses them */
    private ?array $lockedAdminIds = null;

    /** @var array{owner: bool, switches: list<string>}|null the locked target as committed; null for a new account */
    private ?array $lockedTarget = null;

    public function __construct()
    {
        $this->authorization = new AuthorizationService();
    }

    /**
     * The roles the user editor offers, in display order.
     *
     * @return array<string, array{group: string, name: string, description: string}>
     */
    public function catalog(): array
    {
        $catalog = $this->builtinCatalog();
        foreach (CustomRoles::all() as $key => $role) {
            $catalog[$key] = [
                'group' => gettext('Custom roles'),
                'name' => $role['name'],
                'description' => sprintf(gettext('Includes: %s'), implode(', ', array_map(
                    static fn (string $area): string => $catalog[$area]['name'],
                    $this->areasOf($key),
                ))),
            ];
        }

        return $catalog;
    }

    /**
     * The access areas a custom role is built from: the built-in roles, without the administrator ones.
     *
     * @return list<string>
     */
    public function areas(): array
    {
        return array_values(array_diff(array_keys($this->builtinCatalog()), ['administrator', 'legacy-administrator']));
    }

    /**
     * The access areas a role covers in full.
     *
     * @return list<string>
     */
    public function areasOf(string $role): array
    {
        $held = array_map(self::grantId(...), AuthorizationService::roleGrants($role));

        return array_values(array_filter(
            $this->areas(),
            static fn (string $area): bool => array_diff(array_map(self::grantId(...), BuiltinRoles::grants($area)), $held) === [],
        ));
    }

    /**
     * Role keys held by each login that holds any, in catalog order.
     *
     * @return array<int, list<string>>
     */
    public function rolesByUser(): array
    {
        $held = [];
        $rows = UserRoleQuery::create()
            ->useRoleQuery()
                ->filterByKind(self::ASSIGNABLE_KINDS)
            ->endUse()
            ->withColumn('Role.Key', 'RoleKey')
            ->select(['UserId', 'RoleKey'])
            ->find();
        foreach ($rows as $row) {
            $held[(int) $row['UserId']][] = $row['RoleKey'];
        }
        $order = array_keys($this->catalog());

        return array_map(static fn (array $keys): array => array_values(array_intersect($order, $keys)), $held);
    }

    /**
     * Why the actor may not define or change this custom role, or null when allowed.
     * A null key is a role not created yet.
     */
    public function editRefusal(User $actor, ?string $role): ?string
    {
        ['owner' => $owner, 'keys' => $keys] = $this->authorityOf($actor);
        if (!$this->authorization->decideAll($owner, $keys)['roles.assign']->allowed) {
            return gettext('You cannot give roles.');
        }
        if (!$owner && $role !== null && in_array($role, $keys, true)) {
            return gettext('You cannot change a role you hold.');
        }

        return null;
    }

    /**
     * Plain names of everything a role grants, whether or not its module is on.
     *
     * @return list<string>
     */
    public function permissionsOf(string $role): array
    {
        $scopes = [];
        foreach (AuthorizationService::roleGrants($role) as $grant) {
            $scopes[$grant['permission']][] = $grant['scope'];
        }
        $names = [];
        foreach ($this->permissionLabels() as $permission => [, $label]) {
            if (isset($scopes[$permission])) {
                $names[] = in_array(BuiltinRoles::SCOPE_ALL, $scopes[$permission], true)
                    ? $label
                    : $label . ' (' . gettext('Only in the ministries they coordinate') . ')';
            }
        }

        return $names;
    }

    /**
     * Access areas grouped for the role form. An area the actor may not add or remove carries the reason.
     *
     * @param list<string> $selected
     *
     * @return list<array{group: string, roles: list<array{key: string, name: string, description: string, sensitive: bool, checked: bool, reason: ?string}>}>
     */
    public function areaCards(User $actor, ?string $role, array $selected): array
    {
        $current = $role === null ? [] : $this->areasOf($role);
        $locked = $this->editRefusal($actor, $role);
        $catalog = $this->builtinCatalog();
        $groups = [];
        foreach ($this->areas() as $area) {
            $has = in_array($area, $current, true);
            $reason = $locked ?? $this->refusal($actor, null, $area, !$has);
            $groups[$catalog[$area]['group']][] = [
                'key' => $area,
                'name' => $catalog[$area]['name'],
                'description' => $catalog[$area]['description'],
                'sensitive' => $this->isSensitive($area),
                'checked' => $reason === null ? in_array($area, $selected, true) : $has,
                'reason' => $reason,
            ];
        }

        return array_map(
            static fn (string $group, array $roles): array => ['group' => $group, 'roles' => $roles],
            array_keys($groups),
            array_values($groups),
        );
    }

    /** @param array{permission: string, scope: string} $grant */
    private static function grantId(array $grant): string
    {
        return $grant['permission'] . '@' . $grant['scope'];
    }

    /**
     * @return array<string, array{group: string, name: string, description: string}>
     */
    private function builtinCatalog(): array
    {
        $people = gettext('People & Families');
        $finance = gettext('Finance');
        $volunteers = gettext('Volunteers');
        $administration = gettext('Administration');

        return [
            'people.add' => ['group' => $people, 'name' => gettext('People: Add'), 'description' => gettext('Add people and families, and make a family from the cart.')],
            'people.edit' => ['group' => $people, 'name' => gettext('People: Edit'), 'description' => gettext('Edit people and families, their properties, and why they came.')],
            'people.delete' => ['group' => $people, 'name' => gettext('People: Delete'), 'description' => gettext('Delete people and families.')],
            'notes' => ['group' => $people, 'name' => gettext('Notes'), 'description' => gettext('Read and write notes on people and families.')],
            'groups.manage' => ['group' => gettext('Groups'), 'name' => gettext('Groups: Manage'), 'description' => gettext('Create and run groups, group properties, and Sunday School.')],
            'finance' => ['group' => $finance, 'name' => gettext('Finance'), 'description' => gettext('Record deposits and pledges, and read finance reports.')],
            'fundraisers.manage' => ['group' => $finance, 'name' => gettext('Fundraisers: Manage'), 'description' => gettext('Run fundraisers, donated items, and paddle numbers.')],
            'events.add' => ['group' => gettext('Events'), 'name' => gettext('Events: Add'), 'description' => gettext('Add and edit events and calendars.')],
            'email' => ['group' => gettext('Email'), 'name' => gettext('Email'), 'description' => gettext('Email people and groups from ChurchCRM.')],
            'ministries.manage-all' => ['group' => $volunteers, 'name' => gettext('Ministries: Manage All'), 'description' => gettext('Manage every ministry and team.')],
            'ministries.manage-mine' => ['group' => $volunteers, 'name' => gettext('Ministries: Manage Mine'), 'description' => gettext('Manage the ministries they coordinate.')],
            BuiltinRoles::PLACES_MANAGER => ['group' => gettext('Places'), 'name' => gettext('Manage places'), 'description' => gettext('Create, edit, and remove places used by the church.')],
            'administrator' => ['group' => $administration, 'name' => gettext('Administrator'), 'description' => gettext('Users, roles, settings, and system administration.')],
            'legacy-administrator' => ['group' => $administration, 'name' => gettext('Legacy Administrator'), 'description' => gettext('Everything an administrator could do before roles, including finance.')],
        ];
    }

    /**
     * Catalog role keys from a submitted list, in catalog order.
     *
     * @return list<string>
     */
    public function selection(mixed $submitted): array
    {
        $submitted = is_array($submitted) ? array_map('strval', $submitted) : [];

        return array_values(array_intersect(array_keys($this->catalog()), $submitted));
    }

    /**
     * The target's permission switches, as mirror role keys, that a submitted list keeps.
     *
     * @return list<string>
     */
    public function keptLegacy(?User $target, mixed $submitted): array
    {
        if ($target === null) {
            return [];
        }
        $submitted = is_array($submitted) ? array_map('strval', $submitted) : [];

        return array_values(array_intersect($this->authorization->legacySwitchRoleKeys($target), $submitted));
    }

    public function isSensitive(string $role): bool
    {
        foreach (AuthorizationService::roleGrants($role) as $grant) {
            if (PermissionRegistry::get($grant['permission'])?->sensitivity === PermissionDefinition::SENSITIVE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the actor may not give ($grant) or take away this role from the target,
     * or null when allowed. A null target is an account not created yet.
     */
    public function refusal(User $actor, ?User $target, string $role, bool $grant): ?string
    {
        ['owner' => $owner, 'keys' => $keys] = $this->authorityOf($actor);
        if (!$this->authorization->decideAll($owner, $keys)['roles.assign']->allowed) {
            return gettext('You cannot give roles.');
        }
        if (!$owner && $target !== null && (int) $target->getId() === (int) $actor->getId()) {
            return gettext('You cannot change your own roles.');
        }
        if ($grant && $this->isSensitive($role)) {
            return gettext('Someone else must approve this role, and approvals are not available yet.');
        }
        if (!$owner && !$this->withinCeiling($actor, $role)) {
            return sprintf(gettext('You do not hold %s yourself.'), $this->catalog()[$role]['name']);
        }

        return null;
    }

    /**
     * @param list<string> $grant
     * @param list<string> $revoke
     *
     * @throws RuntimeException naming the first role the actor may not give or remove
     */
    public function assertAllowed(User $actor, ?User $target, array $grant, array $revoke): void
    {
        foreach ([[$grant, true], [$revoke, false]] as [$keys, $giving]) {
            foreach ($keys as $key) {
                $reason = $this->refusal($actor, $target, $key, $giving);
                if ($reason !== null) {
                    throw new RuntimeException($this->catalog()[$key]['name'] . ': ' . $reason);
                }
            }
        }
    }

    /**
     * Role cards grouped for the editor. A card the actor may not change carries the reason.
     *
     * @param list<string> $selected
     *
     * @return list<array{group: string, roles: list<array{key: string, name: string, description: string, sensitive: bool, checked: bool, reason: ?string}>}>
     */
    public function cards(User $actor, ?User $target, array $selected): array
    {
        $held = $target === null ? [] : $this->storedRoleKeys($target);
        $groups = [];
        foreach ($this->catalog() as $key => $role) {
            $isHeld = in_array($key, $held, true);
            if ($key === 'legacy-administrator' && !$isHeld) {
                continue;
            }
            $groups[$role['group']][] = [
                'key' => $key,
                'name' => $role['name'],
                'description' => $role['description'],
                'sensitive' => $this->isSensitive($key),
                'checked' => in_array($key, $selected, true),
                'reason' => $this->refusal($actor, $target, $key, !$isHeld),
            ];
        }

        return array_map(
            static fn (string $group, array $roles): array => ['group' => $group, 'roles' => $roles],
            array_keys($groups),
            array_values($groups),
        );
    }

    /**
     * What the person could do holding these roles and keeping these legacy
     * switches, decided by the authorization service. Rows they would not get are left out.
     *
     * @param list<string> $roleKeys
     * @param list<string> $legacyKeys mirror role keys of the switches they keep
     *
     * @return list<array{group: string, rows: list<array{key: string, label: string, allowed: bool, note: ?string}>}>
     */
    public function preview(?User $target, array $roleKeys, array $legacyKeys): array
    {
        $keys = $this->effectiveRoleKeys($roleKeys, $legacyKeys);
        $owner = $target !== null && $this->authorization->isOwner($target);
        $decisions = $this->authorization->decideAll($owner, $keys);
        $given = [];
        foreach ($keys as $key) {
            foreach (AuthorizationService::roleGrants($key) as $grant) {
                $given[$grant['permission']] = true;
            }
        }

        // These routes check for an administrator, not for these permissions. The note routes also require Notes.
        if ($decisions['system.admin']->allowed) {
            $decisions['export.people'] = $decisions['communication.log.read'] = $decisions['system.admin'];
            if ($decisions['notes.read']->allowed) {
                $decisions['notes.private.read'] = $decisions['system.admin'];
            }
        }

        $groups = [];
        foreach ($this->permissionLabels() as $permission => [$group, $label]) {
            $decision = $decisions[$permission];
            $note = match (true) {
                $decision->allowed => null,
                $decision->reason === Decision::SCOPE_REQUIRED => gettext('Only in the ministries they coordinate'),
                $decision->reason === Decision::FEATURE_OFF && ($owner || isset($given[$permission])) => gettext('Turned off for this church'),
                default => false,
            };
            if ($note === false) {
                continue;
            }
            $groups[$group][] = ['key' => $permission, 'label' => $label, 'allowed' => $decision->allowed, 'note' => $note];
        }

        return array_map(
            static fn (string $group, array $rows): array => ['group' => $group, 'rows' => $rows],
            array_keys($groups),
            array_values($groups),
        );
    }

    /**
     * Takes the locks a role save needs and reads what it decides on. MariaDB 11.6.2+
     * refuses a locking read of a row changed since the transaction's snapshot, so call
     * this before the transaction's first plain read when anything precedes saveRoles().
     * Lock order: the administrator role row, the target login, then what is read.
     */
    public function lockRoleSave(User $actor, ?User $target, ConnectionInterface $con): void
    {
        // One row every role save locks first, so two saves cannot each count on the other's administrator.
        RoleQuery::create()->filterByKind('builtin')->filterByKey('administrator')->lockForUpdate()->findOne($con);
        if ($target !== null && UserQuery::create()->filterByPersonId($target->getId())->lockForUpdate()->findOne($con) === null) {
            throw new RuntimeException(gettext('User not found'));
        }
        // Another request may have changed what a custom role grants.
        CustomRoles::reloadCommitted($con);
        // The answer from before the lock may be revoked by now.
        $this->authority[(int) $actor->getId()] = $this->committedAuthority($actor, $con);
        // The caller's target object was loaded before the lock.
        $this->lockedTarget = $target === null ? null : $this->committedAccount($target, $con);
        $this->lockedAdminIds = $this->signInCapableAdminIds($con);
    }

    /**
     * Gives and removes roles so the target holds exactly $roleKeys among the
     * catalog roles, and audits each change, including legacy switches the target
     * loses. Run it inside the caller's transaction, before the switches are written.
     *
     * @param list<string>      $roleKeys
     * @param list<string>|null $legacyKeys mirror role keys of the switches the target keeps; null keeps them all
     *
     * @return array{added: list<string>, removed: list<string>, legacyRemoved: list<string>, legacyKept: list<string>}
     *         legacyKept: the switches on as committed now that stay on; write the switches from it
     *
     * @throws RuntimeException when the actor may not make a change
     */
    public function saveRoles(User $actor, User $target, array $roleKeys, ?array $legacyKeys, ConnectionInterface $con): array
    {
        if ($this->lockedAdminIds === null) {
            $this->lockRoleSave($actor, $target, $con);
        }
        $adminIds = $this->lockedAdminIds;
        $owner = $this->lockedTarget['owner'] ?? $this->authorization->isOwner($target);
        $legacyCurrent = $this->lockedTarget['switches'] ?? $this->authorization->legacySwitchRoleKeys($target);
        $this->lockedAdminIds = $this->lockedTarget = null;

        $catalog = $this->catalog();
        $roleKeys = $this->selection($roleKeys);
        $current = array_values(array_intersect($this->storedRoleKeys($target, $con), array_keys($catalog)));
        $added = array_values(array_diff($roleKeys, $current));
        $removed = array_values(array_diff($current, $roleKeys));
        $legacyKeys ??= $legacyCurrent;
        $legacyKept = array_values(array_intersect($legacyCurrent, $legacyKeys));
        $legacyRemoved = array_values(array_diff($legacyCurrent, $legacyKeys));

        // A switch carries the same access as the role it mirrors, so removing one is checked like removing the role.
        $this->assertAllowed($actor, $target, $added, [...$removed, ...$legacyRemoved]);

        if ($added === [] && $removed === [] && $legacyRemoved === []) {
            return ['added' => [], 'removed' => [], 'legacyRemoved' => [], 'legacyKept' => $legacyKept];
        }

        $stillAdmin = $this->authorization->decideAll(
            $owner,
            $this->effectiveRoleKeys($roleKeys, $legacyKept),
        )['system.admin']->allowed;
        if (!$stillAdmin && $adminIds === [(int) $target->getId()]) {
            throw new RuntimeException(gettext("Can't remove administrator access from the only administrator who can sign in"));
        }

        $roleIds = RoleQuery::create()
            ->filterByKind(self::ASSIGNABLE_KINDS)
            ->filterByKey(array_merge($added, $removed))
            ->find($con)
            ->toKeyValue('Key', 'Id');
        $now = new DateTimeImmutable();
        foreach ($added as $key) {
            if (!isset($roleIds[$key])) {
                throw new RuntimeException('The role ' . $key . ' is missing');
            }
            (new UserRole())
                ->setUserId($target->getId())
                ->setRoleId($roleIds[$key])
                ->setAssignedByUserId($actor->getId())
                ->setAssignedAt($now)
                ->save($con);
        }
        if ($removed !== []) {
            UserRoleQuery::create()
                ->filterByUserId($target->getId())
                ->filterByRoleId(array_values(array_intersect_key($roleIds, array_flip($removed))))
                ->delete($con);
        }

        foreach ([['role.assigned', $added], ['role.revoked', $removed], ['legacy.revoked', $legacyRemoved]] as [$action, $keys]) {
            foreach ($keys as $key) {
                (new RoleAudit())
                    ->setActorUserId($actor->getId())
                    ->setSubjectUserId($target->getId())
                    ->setAction($action)
                    ->setDetail(json_encode(['role' => $key], JSON_THROW_ON_ERROR))
                    ->setTime($now)
                    ->save($con);
            }
        }

        return ['added' => $added, 'removed' => $removed, 'legacyRemoved' => $legacyRemoved, 'legacyKept' => $legacyKept];
    }

    /**
     * For writes that go with a role save: the actor may have lost administrator access since the request began.
     * Call after saveRoles(), inside the same transaction.
     *
     * @throws RuntimeException
     */
    public function assertAdministrator(User $actor): void
    {
        ['owner' => $owner, 'keys' => $keys] = $this->authorityOf($actor);
        if (!$this->authorization->decideAll($owner, $keys)['system.admin']->allowed) {
            throw new RuntimeException(gettext('User must be an Admin'));
        }
    }

    /**
     * Emails the person what changed. Call after the change is committed.
     *
     * @param array{added: list<string>, removed: list<string>, legacyRemoved: list<string>} $changes
     */
    public function notify(User $actor, User $target, array $changes): void
    {
        if (($changes['added'] === [] && $changes['removed'] === [] && $changes['legacyRemoved'] === [])
            || !SystemConfig::isEmailEnabled() || empty($target->getEmail())
        ) {
            return;
        }

        $catalog = $this->catalog();
        $names = static fn (array $keys): array => array_map(static fn (string $key): string => $catalog[$key]['name'], $keys);
        try {
            (new RolesChangedEmail(
                $target,
                $names($changes['added']),
                $names(array_values(array_unique([...$changes['removed'], ...$changes['legacyRemoved']]))),
            ))
                ->setLogContext((int) $target->getId(), sentByUserId: (int) $actor->getId())
                ->send();
        } catch (Throwable $e) {
            LoggerUtils::getAppLogger()->warning('Role change notification failed', ['exception' => $e]);
        }
    }

    /** @return array{owner: bool, keys: list<string>} */
    private function authorityOf(User $actor): array
    {
        return $this->authority[(int) $actor->getId()] ??= [
            'owner' => $this->authorization->isOwner($actor),
            'keys'  => $this->effectiveRoleKeys($this->storedRoleKeys($actor), $this->authorization->legacySwitchRoleKeys($actor)),
        ];
    }

    /**
     * What the actor holds as committed now: locking reads into objects no cache has seen.
     *
     * @return array{owner: bool, keys: list<string>}
     */
    private function committedAuthority(User $actor, ConnectionInterface $con): array
    {
        $account = $this->committedAccount($actor, $con);
        $roles = RoleQuery::create()
            ->filterByKind(self::ASSIGNABLE_KINDS)
            ->useUserRoleQuery()
                ->filterByUserId($actor->getId())
            ->endUse()
            ->select(['Key'])
            ->lockForShare()
            ->find($con)
            ->toArray();

        return ['owner' => $account['owner'], 'keys' => $this->effectiveRoleKeys($roles, $account['switches'])];
    }

    /**
     * The login's owner flag and permission switches, locked, from objects no cache has seen.
     *
     * @return array{owner: bool, switches: list<string>}
     */
    private function committedAccount(User $user, ConnectionInterface $con): array
    {
        $pooling = Propel::isInstancePoolingEnabled();
        Propel::disableInstancePooling();
        try {
            $fresh = UserQuery::create()->filterByPersonId($user->getId())->lockForShare()->findOne($con);
            if ($fresh === null) {
                return ['owner' => false, 'switches' => []];
            }
            $fresh->setUserConfigs(UserConfigQuery::create()->filterByPeronId($user->getId())->lockForShare()->find($con));

            return [
                'owner'    => $this->authorization->isOwner($fresh),
                'switches' => $this->authorization->legacySwitchRoleKeys($fresh),
            ];
        } finally {
            if ($pooling) {
                Propel::enableInstancePooling();
            }
        }
    }

    /**
     * Logins that are administrators and can sign in, as committed now. Locking reads and
     * selected columns: a snapshot or a pooled object could still show a removed administrator.
     *
     * @return list<int>
     */
    private function signInCapableAdminIds(ConnectionInterface $con): array
    {
        $roleKeys = [];
        $assigned = UserRoleQuery::create()
            ->useRoleQuery()
                ->filterByKind('builtin')
            ->endUse()
            ->withColumn('Role.Key', 'RoleKey')
            ->select(['UserId', 'RoleKey'])
            ->lockForShare()
            ->find($con);
        foreach ($assigned as $row) {
            $roleKeys[(int) $row['UserId']][] = $row['RoleKey'];
        }

        $admins = [];
        $logins = UserQuery::create()->orderByPersonId()->select(['PersonId', 'Admin', 'IsOwner'])->lockForShare()->find($con);
        foreach ($logins as $login) {
            $id = (int) $login['PersonId'];
            $keys = $this->effectiveRoleKeys($roleKeys[$id] ?? [], $login['Admin'] ? ['legacy-administrator'] : []);
            if ($this->authorization->decideAll((bool) $login['IsOwner'], $keys)['system.admin']->allowed) {
                $admins[] = $id;
            }
        }
        if ($admins === []) {
            return [];
        }

        $able = PersonQuery::create()
            ->filterById($admins)
            ->filterByDateDeceased(null, Criteria::ISNULL)
            ->filterByDateDeactivated(null, Criteria::ISNULL)
            ->select(['Id'])
            ->lockForShare()
            ->find($con)
            ->toArray();
        $disabled = PersonSigninQuery::create()
            ->filterByPersonId($admins)
            ->filterBySignInDisabled(true)
            ->select(['PersonId'])
            ->lockForShare()
            ->find($con)
            ->toArray();

        return array_values(array_diff(array_intersect($admins, array_map('intval', $able)), array_map('intval', $disabled)));
    }

    /** @return list<string> */
    private function storedRoleKeys(User $user, ?ConnectionInterface $con = null): array
    {
        return RoleQuery::create()
            ->filterByKind(self::ASSIGNABLE_KINDS)
            ->useUserRoleQuery()
                ->filterByUserId($user->getId())
            ->endUse()
            ->select(['Key'])
            ->find($con)
            ->toArray();
    }

    /**
     * @param list<string> $roleKeys
     * @param list<string> $legacyKeys
     *
     * @return list<string>
     */
    private function effectiveRoleKeys(array $roleKeys, array $legacyKeys): array
    {
        return array_values(array_unique([
            ...$roleKeys,
            ...($this->authorization->legacyFallbackEnabled() ? $legacyKeys : []),
        ]));
    }

    /** True when the actor holds every grant of the role at the same or a wider scope. */
    private function withinCeiling(User $actor, string $role): bool
    {
        $held = $this->authorityOf($actor)['keys'];
        $grants = [];
        foreach ($held as $key) {
            foreach (AuthorizationService::roleGrants($key) as $grant) {
                $grants[$grant['permission']][$grant['scope']] = true;
            }
        }

        foreach (AuthorizationService::roleGrants($role) as $grant) {
            $scopes = $grants[$grant['permission']] ?? [];
            if (!isset($scopes[BuiltinRoles::SCOPE_ALL]) && !isset($scopes[$grant['scope']])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Group and plain label of each permission in the preview, in display order.
     *
     * @return array<string, array{string, string}>
     */
    private function permissionLabels(): array
    {
        $people = gettext('People & Families');
        $groups = gettext('Groups');
        $finance = gettext('Finance');
        $events = gettext('Events');
        $email = gettext('Email');
        $volunteers = gettext('Volunteers');
        $administration = gettext('Administration');

        return [
            'directory.read' => [$people, gettext('View people and families')],
            'people.create' => [$people, gettext('Add people')],
            'families.create' => [$people, gettext('Add families')],
            'cart.to-family' => [$people, gettext('Make a family from the cart')],
            'people.update' => [$people, gettext('Edit people')],
            'families.update' => [$people, gettext('Edit families')],
            'people.properties.assign' => [$people, gettext('Assign properties to people')],
            'whycame.update' => [$people, gettext('Record why people came')],
            'people.verify' => [$people, gettext('Verify people and families')],
            'people.delete' => [$people, gettext('Delete people')],
            'families.delete' => [$people, gettext('Delete families')],
            'notes.read' => [$people, gettext('Read notes')],
            'notes.create' => [$people, gettext('Write notes')],
            'notes.private.read' => [$people, gettext("Read other users' private notes")],
            'export.people' => [$people, gettext('Export people to CSV')],
            'groups.manage' => [$groups, gettext('Manage groups')],
            'groups.properties.manage' => [$groups, gettext('Manage group properties')],
            'groups.member-properties.update' => [$groups, gettext('Edit group member properties')],
            'sundayschool.manage' => [$groups, gettext('Manage Sunday School')],
            'finance.deposits.manage' => [$finance, gettext('Manage deposits and payments')],
            'finance.pledges.manage' => [$finance, gettext('Manage pledges')],
            'finance.reports.read' => [$finance, gettext('Read finance reports')],
            'fundraisers.manage' => [$finance, gettext('Manage Fundraisers')],
            'events.read' => [$events, gettext('View events')],
            'events.create' => [$events, gettext('Add and edit events')],
            'calendars.manage' => [$events, gettext('Manage calendars')],
            'email.mailto' => [$email, gettext('Email people and groups')],
            'communication.log.read' => [$email, gettext("Read other users' email and text logs")],
            'ministries.access' => [$volunteers, gettext('Open the Ministries area')],
            'ministries.manage' => [$volunteers, gettext('Manage Ministries')],
            'places.manage' => [gettext('Places'), gettext('Manage places')],
            'system.admin' => [$administration, gettext('Administer users, settings, and the system')],
            'roles.assign' => [$administration, gettext('Give roles to other users')],
        ];
    }
}
