<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\Authorization\CustomRoles;
use ChurchCRM\Authorization\DisabledRoles;
use ChurchCRM\model\ChurchCRM\Role;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\RoleGrant;
use ChurchCRM\model\ChurchCRM\RoleGrantQuery;
use ChurchCRM\model\ChurchCRM\RoleQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserRoleQuery;
use ChurchCRM\Utils\InputUtils;
use DateTimeImmutable;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use RuntimeException;

/**
 * Creates, edits and deletes the church's own roles, and turns any role off or on. A role is a set of access areas, each
 * a built-in role's grants, so every choice is one the app enforces. Administrator access
 * cannot be added: a custom role never decides who the last administrator is.
 */
final class RoleEditorService
{
    public const int MAX_NAME_LENGTH = 64;

    /**
     * @param string|null  $key   null creates a role
     * @param list<string> $areas built-in role keys
     *
     * @return string the role key
     *
     * @throws RuntimeException when the actor may not make the change, or the input is invalid
     */
    public function save(User $actor, ?string $key, string $name, array $areas): string
    {
        return $this->locked($actor, $key, function (UserRoleService $roles, ConnectionInterface $con) use ($actor, $key, $name, $areas): string {
            $name = InputUtils::sanitizeText($name);
            $areas = array_values(array_intersect($roles->areas(), $areas));
            $this->assertName($roles, $key, $name);
            if ($areas === []) {
                throw new RuntimeException(gettext('Choose at least one thing this role can do.'));
            }

            if ($key === null) {
                $role = (new Role())
                    ->setKey(CustomRoles::KEY_PREFIX . bin2hex(random_bytes(8)))
                    ->setKind(CustomRoles::KIND);
            } else {
                $role = RoleQuery::create()->findPk(CustomRoles::all()[$key]['id'], $con);
                $role->setVersion($role->getVersion() + 1);
                RoleGrantQuery::create()->filterByRoleId($role->getId())->delete($con);
            }
            $role->setName($name)->save($con);

            $grants = [];
            foreach ($areas as $area) {
                foreach (BuiltinRoles::areaGrants($area) as $grant) {
                    $grants[$grant['permission'] . '@' . $grant['scope']] = $grant;
                }
            }
            foreach ($grants as $grant) {
                (new RoleGrant())
                    ->setRoleId($role->getId())
                    ->setPermission($grant['permission'])
                    ->setScope($grant['scope'])
                    ->save($con);
            }

            $this->audit($actor, $key === null ? 'role.created' : 'role.updated', ['role' => $role->getKey(), 'name' => $name, 'areas' => $areas], $con);

            return $role->getKey();
        });
    }

    /** @throws RuntimeException when the actor may not delete it, or someone holds it */
    public function delete(User $actor, string $key): void
    {
        $this->locked($actor, $key, function (UserRoleService $roles, ConnectionInterface $con) use ($actor, $key): void {
            ['id' => $id, 'name' => $name] = CustomRoles::all()[$key];
            $holders = count(UserRoleQuery::create()->filterByRoleId($id)->select(['UserId'])->lockForShare()->find($con));
            if ($holders > 0) {
                throw new RuntimeException(sprintf(
                    ngettext(
                        '%d login holds this role. Take the role away before you delete it.',
                        '%d logins hold this role. Take the role away before you delete it.',
                        $holders,
                    ),
                    $holders,
                ));
            }
            RoleGrantQuery::create()->filterByRoleId($id)->delete($con);
            RoleQuery::create()->filterById($id)->delete($con);
            $this->audit($actor, 'role.deleted', ['role' => $key, 'name' => $name], $con);
        });
    }

    /**
     * A disabled role cannot be given, and gives nothing to the people who hold it. They keep it, so enabling restores it.
     *
     * @throws RuntimeException when the actor may not change it, or nobody would be left as administrator
     */
    public function setDisabled(User $actor, string $key, bool $disabled): void
    {
        $this->locked($actor, null, function (UserRoleService $roles, ConnectionInterface $con) use ($actor, $key, $disabled): void {
            $role = isset($roles->catalog()[$key]) ? RoleQuery::create()->filterByKey($key)->findOne($con) : null;
            if ($role === null) {
                throw new RuntimeException(gettext('Role not found'));
            }
            $refusal = $roles->editRefusal($actor, $key);
            if ($refusal !== null) {
                throw new RuntimeException($refusal);
            }
            if ((bool) $role->getDisabled() === $disabled) {
                return;
            }
            $role->setDisabled($disabled)->save($con);
            DisabledRoles::reloadCommitted($con);
            if ($disabled) {
                $roles->assertSomeoneAdministers($con);
            }
            $this->audit($actor, $disabled ? 'role.disabled' : 'role.enabled', ['role' => $key], $con);
        });
    }

    /**
     * Runs a change under the lock every role save takes, once the actor's committed authority allows it.
     *
     * @template T
     *
     * @param callable(UserRoleService, ConnectionInterface): T $change
     *
     * @return T
     */
    private function locked(User $actor, ?string $key, callable $change): mixed
    {
        $con = Propel::getWriteConnection('default');
        try {
            return $con->transaction(static function () use ($con, $actor, $key, $change): mixed {
                $roles = new UserRoleService();
                $roles->lockRoleSave($actor, null, $con);
                $roles->assertAdministrator($actor);
                if ($key !== null && !isset(CustomRoles::all()[$key])) {
                    throw new RuntimeException(gettext('Role not found'));
                }
                $refusal = $roles->editRefusal($actor, $key);
                if ($refusal !== null) {
                    throw new RuntimeException($refusal);
                }

                return $change($roles, $con);
            });
        } finally {
            CustomRoles::forget();
            DisabledRoles::forget();
        }
    }

    private function assertName(UserRoleService $roles, ?string $key, string $name): void
    {
        if ($name === '') {
            throw new RuntimeException(gettext('Enter a name for the role.'));
        }
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new RuntimeException(sprintf(gettext('Use %d characters or fewer for the name.'), self::MAX_NAME_LENGTH));
        }
        foreach (['owner' => UserRoleService::ownerRole()] + $roles->offered() as $otherKey => $other) {
            if ($otherKey !== $key && mb_strtolower($other['name']) === mb_strtolower($name)) {
                throw new RuntimeException(gettext('Another role already has this name.'));
            }
        }
    }

    /** @param array<string, mixed> $detail */
    private function audit(User $actor, string $action, array $detail, ConnectionInterface $con): void
    {
        (new RoleAudit())
            ->setActorUserId($actor->getId())
            ->setAction($action)
            ->setDetail(json_encode($detail, JSON_THROW_ON_ERROR))
            ->setTime(new DateTimeImmutable())
            ->save($con);
    }
}
