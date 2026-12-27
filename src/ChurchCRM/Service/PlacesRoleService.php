<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\PlacesRoleChangedEmail;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\RoleQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\UserRole;
use ChurchCRM\model\ChurchCRM\UserRoleQuery;
use ChurchCRM\Utils\LoggerUtils;
use DateTimeImmutable;
use Propel\Runtime\Propel;
use RuntimeException;
use Throwable;

final class PlacesRoleService
{
    public function canAssign(User $actor): bool
    {
        $authorization = new AuthorizationService();

        return $authorization->can($actor, 'roles.assign')
            && $authorization->can($actor, 'places.manage');
    }

    public function canChangeAssignment(User $actor, User $target): bool
    {
        return $actor->getId() !== $target->getId() && $this->canAssign($actor);
    }

    public function isAssigned(User $user): bool
    {
        return RoleQuery::create()
            ->filterByKey(BuiltinRoles::PLACES_MANAGER)
            ->filterByKind('builtin')
            ->useUserRoleQuery()
                ->filterByUserId($user->getId())
            ->endUse()
            ->exists();
    }

    public function changeAssignment(User $actor, User $target, bool $grant, bool $notify = true): void
    {
        $con = Propel::getWriteConnection('default');
        $con->beginTransaction();
        try {
            $target = UserQuery::create()
                ->filterByPersonId($target->getId())
                ->lockForUpdate()
                ->findOne($con);
            if ($target === null) {
                throw new RuntimeException('User account disappeared during role assignment');
            }

            $role = RoleQuery::create()
                ->filterByKey(BuiltinRoles::PLACES_MANAGER)
                ->filterByKind('builtin')
                ->findOne($con);
            if ($role === null) {
                throw new RuntimeException('The built-in places-manager role is missing');
            }

            $assignment = UserRoleQuery::create()->findPk([$target->getId(), $role->getId()], $con);
            if ($grant === ($assignment !== null)) {
                $con->commit();

                return;
            }

            $now = new DateTimeImmutable();
            if ($grant) {
                (new UserRole())
                    ->setUserId($target->getId())
                    ->setRoleId($role->getId())
                    ->setAssignedByUserId($actor->getId())
                    ->setAssignedAt($now)
                    ->save($con);
            } else {
                $assignment->delete($con);
            }

            (new RoleAudit())
                ->setActorUserId($actor->getId())
                ->setSubjectUserId($target->getId())
                ->setAction($grant ? 'role.assigned' : 'role.revoked')
                ->setDetail(json_encode(["role" => BuiltinRoles::PLACES_MANAGER], JSON_THROW_ON_ERROR))
                ->setTime($now)
                ->save($con);
            $con->commit();
        } catch (Throwable $e) {
            $con->rollBack();
            throw $e;
        }

        if ($notify && SystemConfig::isEmailEnabled() && !empty($target->getEmail())) {
            try {
                (new PlacesRoleChangedEmail($target, $grant))
                    ->setLogContext($target->getId(), sentByUserId: $actor->getId())
                    ->send();
            } catch (Throwable $e) {
                LoggerUtils::getAppLogger()->warning('Places role notification failed', ['exception' => $e]);
            }
        }
    }
}
