<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\AccessPrincipal;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\Authorization\CustomRoles;
use ChurchCRM\Authorization\Decision;
use ChurchCRM\Authorization\DisabledRoles;
use ChurchCRM\Authorization\PermissionRegistry;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\RolesChangedEmail;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\RoleAuditQuery;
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
    private const array ASSIGNABLE_KINDS = ['builtin', CustomRoles::KIND];

    /** The built-in roles a login can be given. Any other access comes from a role the church makes. */
    public const array CHURCH_ROLES = ['administrator', 'office-staff', 'pastor', 'finance-manager', 'ministries.manage-mine', 'sunday-school-teacher'];

    /** Administrator access is never part of a custom role, and the other jobs are made of areas already listed. */
    private const array NOT_AREAS = ['administrator', 'legacy-administrator', 'office-staff', 'pastor', 'finance-manager'];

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
     * Every role a login can hold, in display order. offered() has the ones that can be given.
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
                    fn (string $area): string => $this->areaLabel($area)[1],
                    $this->areasOf($key),
                ))),
            ];
        }

        foreach ($catalog as $key => $role) {
            $catalog[$key]['disabled'] = in_array($key, DisabledRoles::keys(), true);
        }

        return $catalog;
    }

    /**
     * @param list<string> $roleKeys
     *
     * @return array<string, array{actor: string, time: ?string}>
     */
    public function assignmentDetails(int $userId, array $roleKeys): array
    {
        if ($roleKeys === []) {
            return [];
        }

        $pending = array_fill_keys($roleKeys, true);
        $grants = [];
        $actorIds = [];
        $events = RoleAuditQuery::create()
            ->filterBySubjectUserId($userId)
            ->filterByAction(['role.assigned', 'role.revoked'])
            ->orderById(Criteria::DESC)
            ->find();
        foreach ($events as $event) {
            $detail = (string) $event->getDetail();
            $decoded = json_decode($detail, true);
            $key = $decoded['role'] ?? $detail;
            if (!is_string($key) || !isset($pending[$key])) {
                continue;
            }

            unset($pending[$key]);
            if ($event->getAction() === 'role.assigned') {
                $grants[$key] = $event;
                if ($event->getActorUserId() !== null) {
                    $actorIds[(int) $event->getActorUserId()] = true;
                }
            }
            if ($pending === []) {
                break;
            }
        }

        $names = [];
        if ($actorIds !== []) {
            foreach (PersonQuery::create()->filterById(array_keys($actorIds))->find() as $person) {
                $names[(int) $person->getId()] = $person->getFullName();
            }
        }

        $format = SystemConfig::getValue('sDateTimeFormat');

        return array_map(static function (RoleAudit $grant) use ($names, $format): array {
            $id = $grant->getActorUserId();

            return [
                'actor' => $id === null ? gettext('Unknown') : ($names[(int) $id] ?? sprintf(gettext('User %d'), $id)),
                'time' => $grant->getTime($format),
            ];
        }, $grants);
    }

    /**
     * How the Owner is listed next to the roles. It is a mark on one login, so it is never in catalog():
     * nobody can tick it, copy it, or build it into a role.
     *
     * @return array{group: string, name: string, description: string}
     */
    public static function ownerRole(): array
    {
        return [
            'group' => gettext('Church roles'),
            'name' => gettext('Owner'),
            'description' => gettext('The one person who can do everything, including money and every note. Other administrators cannot change or remove them.'),
            'disabled' => false,
        ];
    }

    /**
     * The church's roles, plus any other built-in role in $held, so access someone has is never hidden.
     * Disabled ones come last.
     *
     * @param list<string> $held
     *
     * @return array<string, array{group: string, name: string, description: string}>
     */
    public function offered(array $held = []): array
    {
        $roles = [];
        foreach ($this->catalog() as $key => $role) {
            if (in_array($key, self::CHURCH_ROLES, true) || isset(CustomRoles::all()[$key])) {
                $roles[$key] = $role;
            } elseif (in_array($key, $held, true)) {
                $roles[$key] = ['group' => gettext('Old roles')] + $role;
            }
        }
        $disabled = array_filter($roles, static fn (array $role): bool => $role['disabled']);

        return array_diff_key($roles, $disabled)
            + array_map(static fn (array $role): array => ['group' => gettext('Disabled roles')] + $role, $disabled);
    }

    /**
     * The access areas a custom role is built from: the built-in roles that open one area.
     *
     * @return list<string>
     */
    public function areas(): array
    {
        return array_values(array_diff(array_keys($this->builtinCatalog()), self::NOT_AREAS));
    }

    /** @return array{string, string} the group and name of an access area in the role form */
    private function areaLabel(string $area): array
    {
        $role = $this->builtinCatalog()[$area];

        return $role['area'] ?? [$role['group'], $role['name']];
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
            static fn (string $area): bool => array_diff(array_map(self::grantId(...), BuiltinRoles::areaGrants($area)), $held) === [],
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
        $ownerId = (int) (new OwnerService())->current()?->getId();
        // The Owner can do everything, so any role they were given before says nothing about them.
        $rows = UserRoleQuery::create()
            ->filterByUserId($ownerId, Criteria::NOT_EQUAL)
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
     * Why the actor may not define, change, disable or enable this role, or null when allowed.
     * A null key is a role not created yet.
     */
    public function editRefusal(User $actor, ?string $role): ?string
    {
        ['owner' => $owner, 'keys' => $keys, 'held' => $held] = $this->authorityOf($actor);
        if (!$this->authorization->decideAll($owner, $keys)['roles.assign']->allowed) {
            return gettext('You cannot give roles.');
        }
        if (!$owner && $role !== null && in_array($role, $held, true)) {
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
        foreach (array_keys($this->permissionGroups()) as $permission) {
            if (isset($scopes[$permission])) {
                $label = PermissionRegistry::get($permission)->description();
                $names[] = in_array(BuiltinRoles::SCOPE_ALL, $scopes[$permission], true)
                    ? $label
                    : $label . ' (' . gettext('Only in the ministries they coordinate') . ')';
            }
        }

        return $names;
    }

    /**
     * Access areas grouped for the role form. Each carries the reason when the actor may not edit the role.
     *
     * @param list<string> $selected
     *
     * @return list<array{group: string, roles: list<array{key: string, name: string, description: string, checked: bool, reason: ?string}>}>
     */
    public function areaCards(User $actor, ?string $role, array $selected): array
    {
        $current = $role === null ? [] : $this->areasOf($role);
        $reason = $this->editRefusal($actor, $role);
        $catalog = $this->builtinCatalog();
        $groups = [];
        foreach ($this->areas() as $area) {
            [$group, $name] = $this->areaLabel($area);
            $groups[$group][] = [
                'key' => $area,
                'name' => $name,
                'description' => $area === 'ministries.manage-mine'
                    ? gettext('For someone who leads a ministry. Manages the teams and schedules of the ministries they coordinate, and no others.')
                    : $catalog[$area]['description'],
                'checked' => in_array($area, $reason === null ? $selected : $current, true),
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
     * @return array<string, array{group: string, name: string, description: string, area?: array{string, string}}>
     */
    private function builtinCatalog(): array
    {
        $church = gettext('Church roles');
        $people = gettext('People & Families');
        $finance = gettext('Finance');
        $volunteers = gettext('Volunteers');

        return [
            'administrator' => ['group' => $church, 'name' => gettext('Church Administrator'), 'description' => gettext('For the person who runs ChurchCRM. Manages users, roles, settings, people, groups, events, and ministries. Does not include giving, fundraisers, or notes.')],
            'office-staff' => ['group' => $church, 'name' => gettext('Office Staff'), 'description' => gettext('For the church office. Runs people, families, groups, Sunday School, events, and places, and sends email. Cannot delete people or see giving or notes.')],
            'pastor' => ['group' => $church, 'name' => gettext('Pastor'), 'description' => gettext('For pastors and care leaders. Everything Office Staff can do, plus reading and writing notes. Cannot delete people, or see giving or private notes written by others.')],
            'finance-manager' => ['group' => $church, 'name' => gettext('Finance Manager'), 'description' => gettext('For the treasurer or bookkeeper. Records deposits and pledges, reads finance reports, runs fundraisers, and changes finance settings. Cannot see notes.')],
            'ministries.manage-mine' => ['group' => $church, 'name' => gettext('Ministry Coordinator'), 'description' => gettext('For someone who leads a ministry. Manages the teams and schedules of their own ministries and changes Ministry Settings.'), 'area' => [$volunteers, gettext('Ministries: Manage Mine')]],
            'ministries.settings' => ['group' => $volunteers, 'name' => gettext('Ministry Settings'), 'description' => PermissionRegistry::get('ministries.settings.manage')->description()],
            'sunday-school-teacher' => ['group' => $church, 'name' => gettext('Sunday School Coordinator'), 'description' => gettext('For someone who coordinates the whole Sunday School program.') . ' ' . gettext('Creates and edits every class, manages the students and teachers of all classes, and takes attendance in any class.') . ' ' . gettext('Cannot manage other groups or events.'), 'area' => [gettext('Groups'), gettext('Sunday School: Manage All Classes')]],
            'people.add' => ['group' => $people, 'name' => gettext('People: Add'), 'description' => gettext('Adds people and families, and makes a family from the cart.')],
            'people.edit' => ['group' => $people, 'name' => gettext('People: Edit'), 'description' => gettext('Edits people and families, their properties, why they came, and the church register.')],
            'people.delete' => ['group' => $people, 'name' => gettext('People: Delete'), 'description' => gettext('Deletes people and families.')],
            'people.export' => ['group' => $people, 'name' => gettext('People: Export'), 'description' => gettext('Exports people and families to CSV.')],
            'notes.view' => ['group' => $people, 'name' => gettext('Notes: Read'), 'description' => gettext('Reads notes that are not private.')],
            'notes' => ['group' => $people, 'name' => gettext('Notes: Read and Write'), 'description' => gettext('Reads and writes notes. Private notes stay with the person who wrote them.')],
            'groups.manage' => ['group' => gettext('Groups'), 'name' => gettext('Groups: Manage'), 'description' => gettext('Creates and manages every group, group properties, and Sunday School.')],
            'groups.settings' => ['group' => gettext('Groups'), 'name' => gettext('Groups: Settings'), 'description' => gettext('Changes Groups settings, such as group types.')],
            'groups.roles' => ['group' => gettext('Groups'), 'name' => gettext('Groups: Member Roles'), 'description' => gettext('Edits the member roles of every group in the Group Member Roles Editor.')],
            'finance' => ['group' => $finance, 'name' => $finance, 'description' => gettext('Records deposits and pledges, and reads finance reports.')],
            'finance.settings' => ['group' => $finance, 'name' => gettext('Finance: Settings'), 'description' => gettext('Everything in Finance, plus finance settings, statement wording, and importing finance records.')],
            'fundraisers.manage' => ['group' => $finance, 'name' => gettext('Fundraisers: Manage'), 'description' => gettext('Manages fundraisers, donated items, and paddle numbers.')],
            'events.add' => ['group' => gettext('Events'), 'name' => gettext('Events: Add'), 'description' => gettext('Adds and edits events and calendars.')],
            'email' => ['group' => gettext('Email'), 'name' => gettext('Email'), 'description' => gettext('Emails people and groups from ChurchCRM.')],
            'email.log' => ['group' => gettext('Email'), 'name' => gettext('Email: Log'), 'description' => gettext('Reads every email ChurchCRM sent, whoever sent it.')],
            'ministries.manage-all' => ['group' => $volunteers, 'name' => gettext('Ministries: Manage All'), 'description' => gettext('Manages every ministry and team.')],
            BuiltinRoles::PLACES_MANAGER => ['group' => gettext('Places'), 'name' => gettext('Manage places'), 'description' => gettext('Creates, edits, and removes places used by the church.')],
            'legacy-administrator' => ['group' => gettext('Administration'), 'name' => gettext('Legacy Administrator'), 'description' => gettext('For administrators from before roles. Everything they could do then, including giving and private notes.')],
        ];
    }

    /**
     * Catalog role keys from a submitted list, in catalog order.
     *
     * @return list<string>
     */
    public function selection(mixed $submitted): array
    {
        $submitted = is_array($submitted) ? array_map(strval(...), $submitted) : [];

        return array_values(array_intersect(array_keys($this->catalog()), $submitted));
    }

    /**
     * Why the actor may not change the target's roles, or null when allowed: any administrator
     * may give or take away any role. A null target is an account not created yet.
     */
    public function refusal(User $actor, ?User $target): ?string
    {
        ['owner' => $owner, 'keys' => $keys] = $this->authorityOf($actor);
        if (!$this->authorization->decideAll($owner, $keys)['roles.assign']->allowed) {
            return gettext('You cannot give roles.');
        }
        if ($target !== null && $this->authorization->isOwner($target)) {
            return gettext('The Owner can already do everything.');
        }
        if (!$owner && $target !== null && (int) $target->getId() === (int) $actor->getId()) {
            return gettext('You cannot change your own roles.');
        }

        return null;
    }

    /**
     * @param list<string> $changed roles given or removed
     *
     * @throws RuntimeException naming the first role the actor may not give or remove
     */
    public function assertAllowed(User $actor, ?User $target, array $changed): void
    {
        $reason = $changed === [] ? null : $this->refusal($actor, $target);
        if ($reason !== null) {
            throw new RuntimeException($this->catalog()[$changed[0]]['name'] . ': ' . $reason);
        }
    }

    /**
     * Role cards grouped for the editor. A card the actor may not change carries the reason.
     *
     * @param list<string> $selected
     *
     * @return list<array{group: string, roles: list<array{key: string, name: string, description: string, checked: bool, reason: ?string}>}>
     */
    public function cards(User $actor, ?User $target, array $selected): array
    {
        $owner = $target !== null && $this->authorization->isOwner($target);
        // The Owner has all of it: every role is shown on and locked, and the page says why once.
        $reason = $owner ? '' : $this->refusal($actor, $target);
        $groups = [];
        foreach ($this->offered($owner ? [] : $selected) as $key => $role) {
            if ($role['disabled'] && ($owner || !in_array($key, $selected, true))) {
                continue;
            }
            $groups[$role['group']][] = [
                'key' => $key,
                'name' => $role['name'],
                'description' => $role['description'],
                'checked' => $owner || in_array($key, $selected, true),
                'reason' => $reason,
                'disabled' => $role['disabled'],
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
    public function preview(?User $target, array $roleKeys, array $legacyKeys, bool $accessAreas = false): array
    {
        // An access area can be used in a custom role even if the corresponding built-in role is disabled.
        $keys = $target === null ? $roleKeys : $this->effectiveRoleKeys($roleKeys, $legacyKeys);
        $owner = $target !== null && $this->authorization->isOwner($target);
        $decisions = $this->authorization->decideAll($owner, $keys);
        // The coordinator role includes settings. Its scoped checkbox and legacy switch do not.
        $settingsKeys = $accessAreas
            ? array_values(array_diff($roleKeys, ['ministries.manage-mine']))
            : $this->effectiveRoleKeys($roleKeys, array_diff($legacyKeys, ['ministries.manage-mine']));
        $decisions['ministries.settings.manage'] = $this->authorization->decide(
            new AccessPrincipal(false, $owner, $settingsKeys, [], []),
            'ministries.settings.manage',
        );
        $given = [];
        foreach ($keys as $key) {
            foreach (AuthorizationService::roleGrants($key) as $grant) {
                $given[$grant['permission']] = true;
            }
        }

        $groups = [];
        foreach ($this->permissionGroups() as $permission => $group) {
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
            $groups[$group][] = ['key' => $permission, 'label' => PermissionRegistry::get($permission)->description(), 'allowed' => $decision->allowed, 'note' => $note];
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
        DisabledRoles::reloadCommitted($con);
        // The answer from before the lock may be revoked by now.
        $this->authority[(int) $actor->getId()] = $this->committedAuthority($actor, $con);
        // The caller's target object was loaded before the lock.
        $this->lockedTarget = $target === null ? null : $this->committedAccount($target, $con);
        $this->lockedAdminIds = $this->signInCapableAdminIds($con);
        }

        /**
     * Locks the administrator role row (the same lock saveRoles() takes)
     * and reads the sign-in-capable administrators under it, so a caller
     * changing sign-in state serializes with role saves and with other
     * such callers. Must be the first read of the caller's transaction:
     * a plain read before it would fix the transaction snapshot before
     * the lock is held. Refreshes the actor's cached authority, so
     * assertAdministrator() on this instance re-checks committed state.
     *
     * @return array{adminIds: list<int>, targetOwner: bool}
         */
        public function lockSignInCapableAdministrators(User $actor, ?User $target, ConnectionInterface $con): array
        {
        $this->lockRoleSave($actor, $target, $con);
        $locked = [
            'adminIds' => $this->lockedAdminIds ?? [],
            'targetOwner' => $this->lockedTarget['owner'] ?? false,
        ];
        $this->lockedAdminIds = null;
        $this->lockedTarget = null;

        return $locked;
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
        $this->lockedAdminIds = null;
        $this->lockedTarget = null;

        $catalog = $this->catalog();
        $roleKeys = $this->selection($roleKeys);
        $current = array_values(array_intersect($this->storedRoleKeys($target, $con), array_keys($catalog)));
        $added = array_values(array_diff($roleKeys, $current));
        $removed = array_values(array_diff($current, $roleKeys));
        $legacyKeys ??= $legacyCurrent;
        $legacyKept = array_values(array_intersect($legacyCurrent, $legacyKeys));
        $legacyRemoved = array_values(array_diff($legacyCurrent, $legacyKeys));

        // Swapping your own switches for roles that give you nothing new is not a change of your own access.
        $before = $this->grantsForRoles(DisabledRoles::without($current), $legacyCurrent);
        $after = $this->grantsForRoles(DisabledRoles::without($roleKeys));
        $isSwap = $this->authorization->legacyFallbackEnabled() && $removed === [] && $legacyRemoved !== []
            && $this->missingFrom($before, $after) === []
            && ($added !== [] || $this->missingFrom($after, $before) === []);
        $this->assertAllowed($actor, $isSwap ? null : $target, [...$added, ...$removed, ...$legacyRemoved]);
        foreach ($added as $key) {
            if ($catalog[$key]['disabled']) {
                throw new RuntimeException($catalog[$key]['name'] . ': ' . gettext('This role is disabled.'));
            }
        }
        $retired = array_values(array_diff($added, array_keys($this->offered())));
        if ($retired !== []) {
            throw new RuntimeException($catalog[$retired[0]]['name'] . ': ' . gettext('This cannot be given on its own. Make a role that includes it.'));
        }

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
     * The roles that come closest to a login's permission switches, on top of the roles it holds, and what
     * the person would gain and lose. Covering what they have comes first, then giving as little extra as possible.
     * Administrator access is only suggested to someone who has it.
     *
     * @param list<string> $roleKeys
     * @param list<string> $legacyKeys mirror role keys of the switches
     *
     * @return array{roles: list<string>, gains: list<string>, losses: list<string>}
     */
    public function suggestion(array $roleKeys, array $legacyKeys): array
    {
        $roleKeys = DisabledRoles::without($roleKeys);
        $before = $this->grantsForRoles($roleKeys, $legacyKeys);
        $offered = DisabledRoles::without(array_keys($this->offered()));
        if (!in_array('legacy-administrator', $legacyKeys, true)) {
            $offered = array_values(array_diff($offered, ['administrator']));
        }
        $chosen = [];
        while (($missing = $this->missingFrom($this->grantsForRoles([...$roleKeys, ...$chosen]), $before)) !== []) {
            $best = null;
            $bestScore = [0, 0];
            foreach (array_diff($offered, $roleKeys, $chosen) as $role) {
                $candidate = $this->grantsForRoles([...$roleKeys, ...$chosen, $role]);
                $score = [
                    count($missing) - count($this->missingFrom($candidate, $before)),
                    -count($this->missingFrom($before, AuthorizationService::roleGrants($role))),
                ];
                if ($score[0] > 0 && ($best === null || $score > $bestScore)) {
                    [$best, $bestScore] = [$role, $score];
                }
            }
            if ($best === null) {
                break;
            }
            $chosen[] = $best;
        }
        $after = $this->grantsForRoles([...$roleKeys, ...$chosen]);
        $names = static fn (array $permissions): array => array_values(array_unique(array_map(
            static fn (string $permission): string => PermissionRegistry::get($permission)->description(),
            $permissions,
        )));

        return [
            'roles' => array_values(array_intersect($offered, $chosen)),
            'gains' => $names($this->missingFrom($before, $after)),
            'losses' => $names($this->missingFrom($after, $before)),
        ];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $legacyKeys
     *
     * @return list<array{permission: string, scope: string}>
     */
    private function grantsForRoles(array $roles, array $legacyKeys = []): array
    {
        return array_merge(
            [],
            ...array_map(AuthorizationService::roleGrants(...), $roles),
            ...array_map(BuiltinRoles::areaGrants(...), $legacyKeys),
        );
    }

    /**
     * Permissions $wanted grants that $held does not. What every login has is left out.
     *
     * @param list<array{permission: string, scope: string}> $held
     * @param list<array{permission: string, scope: string}> $wanted
     *
     * @return list<string>
     */
    private function missingFrom(array $held, array $wanted): array
    {
        $has = array_flip(array_map(self::grantId(...), $held));
        $missing = [];
        foreach ($wanted as $grant) {
            if (!isset($has[self::grantId($grant)]) && !isset($has[$grant['permission'] . '@' . BuiltinRoles::SCOPE_ALL])
                && !in_array($grant['permission'], ['directory.read', 'events.read'], true)
            ) {
                $missing[$grant['permission']] = $grant['permission'];
            }
        }

        return array_values($missing);
    }

    /**
     * Gives the target the suggested roles on top of the roles it holds, and drops its permission
     * switches. $roleKeys is the suggestion the administrator confirmed. Same transaction rules as saveRoles().
     *
     * @param list<string> $roleKeys
     *
     * @return array{added: list<string>, removed: list<string>, legacyRemoved: list<string>, legacyKept: list<string>}
     *
     * @throws RuntimeException when the actor may not make the change, or the suggestion is out of date
     */
    public function replaceSwitches(User $actor, User $target, array $roleKeys, ConnectionInterface $con): array
    {
        $this->lockRoleSave($actor, $target, $con);
        $stored = $this->storedRoleKeys($target, $con);
        if ($this->suggestion($stored, $this->lockedTarget['switches'])['roles'] !== $roleKeys) {
            throw new RuntimeException(gettext('Their access has changed since you opened this page. Check it again.'));
        }

        return $this->saveRoles($actor, $target, [...$stored, ...$roleKeys], [], $con);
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

    /** @return array{owner: bool, keys: list<string>, held: list<string>} */
    private function authorityOf(User $actor): array
    {
        return $this->authority[(int) $actor->getId()] ??= [
            'owner' => $this->authorization->isOwner($actor),
            'keys'  => $this->effectiveRoleKeys($this->storedRoleKeys($actor), $this->authorization->legacySwitchRoleKeys($actor)),
            'held'  => $this->storedRoleKeys($actor),
        ];
    }

    /**
     * What the actor holds as committed now: locking reads into objects no cache has seen.
     *
     * @return array{owner: bool, keys: list<string>, held: list<string>}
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

        return ['owner' => $account['owner'], 'keys' => $this->effectiveRoleKeys($roles, $account['switches']), 'held' => $roles];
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

    /** @throws RuntimeException when nobody who can sign in would be an administrator */
    public function assertSomeoneAdministers(ConnectionInterface $con): void
    {
        if ($this->signInCapableAdminIds($con) === []) {
            throw new RuntimeException(gettext('Nobody would be left to manage ChurchCRM. Choose an Owner first.'));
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

        return array_values(array_diff(array_intersect($admins, array_map(intval(...), $able)), array_map(intval(...), $disabled)));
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
            ...DisabledRoles::without($roleKeys),
            ...($this->authorization->legacyFallbackEnabled() ? $legacyKeys : []),
        ]));
    }

    /**
     * Group of each permission in the preview, in display order.
     *
     * @return array<string, string>
     */
    private function permissionGroups(): array
    {
        $people = gettext('People & Families');
        $groups = gettext('Groups');
        $finance = gettext('Finance');
        $events = gettext('Events');
        $email = gettext('Email');
        $volunteers = gettext('Volunteers');
        $administration = gettext('Administration');

        return [
            'directory.read' => $people,
            'people.create' => $people,
            'families.create' => $people,
            'cart.to-family' => $people,
            'people.update' => $people,
            'families.update' => $people,
            'people.properties.assign' => $people,
            'whycame.update' => $people,
            'people.verify' => $people,
            'people.delete' => $people,
            'families.delete' => $people,
            'notes.read' => $people,
            'notes.create' => $people,
            'notes.private.read' => $people,
            'export.people' => $people,
            'people.register.update' => $people,
            'people.register.read' => $people,
            'groups.manage' => $groups,
            'groups.properties.manage' => $groups,
            'groups.member-properties.update' => $groups,
            'sundayschool.manage' => $groups,
            'sundayschool.events.manage' => $groups,
            'groups.roles.manage' => $groups,
            'groups.settings.manage' => $groups,
            'finance.deposits.manage' => $finance,
            'finance.pledges.manage' => $finance,
            'finance.reports.read' => $finance,
            'finance.settings.manage' => $finance,
            'fundraisers.manage' => $finance,
            'events.read' => $events,
            'events.create' => $events,
            'calendars.manage' => $events,
            'email.mailto' => $email,
            'communication.log.read' => $email,
            'ministries.access' => $volunteers,
            'ministries.manage' => $volunteers,
            'ministries.settings.manage' => $volunteers,
            'places.manage' => gettext('Places'),
            'system.admin' => $administration,
            'system.backup' => $administration,
            'roles.assign' => $administration,
        ];
    }
}
