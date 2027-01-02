<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\DisabledRoles;
use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\OwnerChangedEmail;
use ChurchCRM\Emails\users\OwnerSecurityEmail;
use ChurchCRM\Emails\users\OwnerStatusEmail;
use ChurchCRM\Emails\users\PasswordChangedEmail;
use ChurchCRM\model\ChurchCRM\Map\ConfigTableMap;
use ChurchCRM\model\ChurchCRM\Map\UserConfigTableMap;
use ChurchCRM\model\ChurchCRM\Map\UserTableMap;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\RoleQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\UserRole;
use ChurchCRM\model\ChurchCRM\UserRoleQuery;
use ChurchCRM\Utils\LoggerUtils;
use DateTimeImmutable;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use RuntimeException;
use Throwable;

/**
 * The Owner: the one login that can do everything. Who it is, who may choose it,
 * and what other administrators may not do to it.
 */
final class OwnerService
{
    public function current(?ConnectionInterface $con = null): ?User
    {
        return UserQuery::create()->filterByIsOwner(true)->findOne($con);
    }

    /** True when any administrator may choose the Owner: there is none, or it can no longer sign in. */
    public function isVacant(): bool
    {
        return !($this->current()?->canSignIn() ?? false);
    }

    public function mayChoose(User $actor): bool
    {
        return (bool) $actor->getIsOwner() || ($actor->isAdmin() && $this->isVacant());
    }

    /**
     * Administrators who can sign in, without the current Owner.
     *
     * @return list<User>
     */
    public function candidates(): array
    {
        return array_values(array_filter(
            UserQuery::create()->filterByIsOwner(false)->orderByUserName()->find()->getData(),
            static fn (User $user): bool => $user->isAdmin() && $user->canSignIn(),
        ));
    }

    /** Why the actor may not delete, disable, reset or change the roles of this login, or null when it is not the Owner's. */
    public static function protectedReason(?User $target, ?User $actor): ?string
    {
        if ($target === null || !$target->getIsOwner() || (int) $target->getId() === (int) $actor?->getId()) {
            return null;
        }

        return gettext("Only the Owner can change the Owner's login.");
    }

    public static function notifyPasswordChanged(User $user): void
    {
        if ($user->getIsOwner()) {
            self::notifySecurityChange($user, gettext('Your ChurchCRM password has been changed') . '.');

            return;
        }

        try {
            if (!SystemConfig::isEmailEnabled() || empty($user->getEmail()) || !empty($user->getPerson()?->getDateDeceased())) {
                return;
            }

            if (!(new PasswordChangedEmail($user))->send()) {
                LoggerUtils::getAuthLogger()->warning('Password changed notification could not be sent', ['userId' => $user->getId()]);
            }
        } catch (Throwable $e) {
            LoggerUtils::getAuthLogger()->warning('Password changed notification failed', ['userId' => $user->getId(), 'exception' => $e]);
        }
    }

    public static function notifySecurityChange(User $user, string $message): void
    {
        try {
            if (!$user->getIsOwner() || !SystemConfig::isEmailEnabled() || empty($user->getEmail())) {
                return;
            }

            if (!(new OwnerSecurityEmail($user, $message))->send()) {
                LoggerUtils::getAuthLogger()->warning('Owner security notification could not be sent', ['userId' => $user->getId()]);
            }
        } catch (Throwable $e) {
            LoggerUtils::getAuthLogger()->warning('Owner security notification failed', ['userId' => $user->getId(), 'exception' => $e]);
        }
    }

    /**
     * Why the actor may not mark this person inactive or deceased. Either leaves the Owner's place open, so
     * it takes an administrator, who may then fill it.
     */
    public static function statusRefusal(int $personId, User $actor): ?string
    {
        if ($actor->isAdmin() || !UserQuery::create()->findPk($personId)?->getIsOwner()) {
            return null;
        }

        return gettext('Only an administrator can mark the Owner inactive or deceased.');
    }

    /**
     * Tells the administrators, the Owner and the church's own address that the actor marked the Owner
     * inactive or deceased, which lets any administrator choose a new Owner without a password.
     */
    public function notifyStatusChange(int $personId, User $actor, bool $deceased): void
    {
        $owner = $this->current();
        if ($owner === null || (int) $owner->getId() !== $personId || !SystemConfig::isEmailEnabled()) {
            return;
        }
        foreach ($this->recipients([$owner, ...$this->candidates()]) as [$address, $name, $recipientId]) {
            try {
                (new OwnerStatusEmail($address, $name, $owner->getFullName(), $actor->getFullName(), $deceased))
                    ->setLogContext($recipientId, sentByUserId: (int) $actor->getId())
                    ->send();
            } catch (Throwable $e) {
                LoggerUtils::getAppLogger()->warning('Owner status notification failed', ['exception' => $e]);
            }
        }
    }

    /**
     * Handing over a login that is in use needs its Owner's password; filling a vacancy does not.
     *
     * @throws RuntimeException when the password is wrong, the actor may not choose this person, or the actor would not stay an administrator
     */
    public function choose(User $actor, int $userId, string $password): User
    {
        if (!$this->isVacant()) {
            $this->assertPassword($actor, $password);
        }

        $con = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
        $previous = null;
        $owner = $con->transaction(function () use ($con, $actor, $userId, &$previous): User {
            // The row every role save locks first, so two choices cannot both win.
            $administrator = RoleQuery::create()->filterByKind('builtin')->filterByKey('administrator')->lockForUpdate()->findOne($con);
            DisabledRoles::reloadCommitted($con);
            UserTableMap::clearInstancePool();
            $actor = UserQuery::create()->findPk($actor->getId(), $con);
            if ($actor === null || !$this->mayChoose($actor)) {
                throw new RuntimeException(gettext('Only the Owner can choose a new Owner.'));
            }
            $target = array_find($this->candidates(), static fn (User $user): bool => (int) $user->getId() === $userId);
            if ($target === null) {
                throw new RuntimeException(gettext('Choose an administrator who can sign in.'));
            }

            $previous = $this->current($con);
            // A bulk update: usr_IsOwner loads lazily, so a setter given false sees no change to save.
            UserQuery::create()->filterByIsOwner(true)->update(['IsOwner' => false], $con);
            $this->mark($target, $actor, $previous, $con);
            if ($previous !== null) {
                $this->stepDown($previous, $actor, (int) $administrator->getId(), $con);
            }

            return $target;
        });
        $this->notify($actor, $owner, $previous);

        return $owner;
    }

    /**
     * Makes a church's only login the Owner, on roles only, when it is an administrator. An installer that
     * writes its own login may set only the old Admin switch, which roles only ignores.
     * A failure is logged, not thrown: it must not stop a sign-in.
     */
    public function claimForOnlyLogin(User $user): void
    {
        try {
            if (!AuthorizationService::hasRoleSchema() || !$this->isOnlyLoginWithoutOwner() || !$this->administersOrHadSwitch($user)) {
                return;
            }
            $con = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
            $claimed = $con->transaction(function () use ($con, $user): bool {
                RoleQuery::create()->filterByKind('builtin')->filterByKey('administrator')->lockForUpdate()->findOne($con);
                if (!$this->isOnlyLoginWithoutOwner($con)) {
                    return false;
                }
                $this->mark($user, $user, null, $con);
                SystemConfig::setValue('sAuthorizationMode', 'roles-only');

                return true;
            });
            if ($claimed) {
                $user->setIsOwner(true);
            }
        } catch (Throwable $e) {
            try {
                ConfigTableMap::clearInstancePool();
                SystemConfig::reloadCommitted('sAuthorizationMode');
            } catch (Throwable $reloadFailure) {
                LoggerUtils::getAppLogger()->error('The authorization mode could not be reloaded after a failed claim', ['exception' => $reloadFailure]);
            }
            LoggerUtils::getAppLogger()->error('The only login was not made the Owner; sign-in continues', ['userId' => $user->getId(), 'exception' => $e]);
        }
    }

    private function administersOrHadSwitch(User $user): bool
    {
        return $user->isAdmin()
            || in_array('legacy-administrator', (new AuthorizationService())->legacySwitchRoleKeys($user), true);
    }

    private function isOnlyLoginWithoutOwner(?ConnectionInterface $con = null): bool
    {
        return $this->current($con) === null && UserQuery::create()->count($con) === 1;
    }

    private function mark(User $owner, User $actor, ?User $previous, ConnectionInterface $con): void
    {
        UserQuery::create()->filterByPersonId($owner->getId())->update(['IsOwner' => true], $con);
        (new RoleAudit())
            ->setActorUserId($actor->getId())
            ->setSubjectUserId($owner->getId())
            ->setAction('owner.changed')
            ->setDetail(json_encode(['from' => $previous?->getId()], JSON_THROW_ON_ERROR))
            ->setTime(new DateTimeImmutable())
            ->save($con);
    }

    /**
     * Permission switches from before roles would count again once the previous Owner is not the Owner, so they are turned off.
     * Owning needs no role, so the previous Owner may hold none. They stay an administrator, whoever chose their successor.
     */
    private function stepDown(User $previous, User $actor, int $administratorRoleId, ConnectionInterface $con): void
    {
        UserTableMap::clearInstancePool();
        UserConfigTableMap::clearInstancePool();
        $previous = UserQuery::create()->findPk($previous->getId(), $con);
        $switches = (new AuthorizationService())->legacySwitchRoleKeys($previous);
        if ($switches !== []) {
            $users = new UserService();
            $users->updateUserWithConfig((int) $previous->getId(), $users->legacyPermsKeeping([]), $previous->getUserName(), [], [], []);
            foreach ($switches as $key) {
                (new RoleAudit())
                    ->setActorUserId($actor->getId())
                    ->setSubjectUserId($previous->getId())
                    ->setAction('legacy.revoked')
                    ->setDetail(json_encode(['role' => $key], JSON_THROW_ON_ERROR))
                    ->setTime(new DateTimeImmutable())
                    ->save($con);
            }
            UserTableMap::clearInstancePool();
            UserConfigTableMap::clearInstancePool();
        }
        if (UserQuery::create()->findPk($previous->getId(), $con)->isAdmin()) {
            return;
        }
        // A previous Owner who is not choosing cannot sign in, so a disabled role takes nothing from them now.
        if ((int) $previous->getId() === (int) $actor->getId() && in_array('administrator', DisabledRoles::keys(), true)) {
            throw new RuntimeException(gettext('The Church Administrator role is disabled, and you need it to stay an administrator. Enable the role, then choose the new Owner.'));
        }
        if (UserRoleQuery::create()->filterByUserId($previous->getId())->filterByRoleId($administratorRoleId)->exists($con)) {
            return;
        }
        $now = new DateTimeImmutable();
        (new UserRole())
            ->setUserId($previous->getId())
            ->setRoleId($administratorRoleId)
            ->setAssignedByUserId($actor->getId())
            ->setAssignedAt($now)
            ->save($con);
        (new RoleAudit())
            ->setActorUserId($actor->getId())
            ->setSubjectUserId($previous->getId())
            ->setAction('role.assigned')
            ->setDetail(json_encode(['role' => 'administrator'], JSON_THROW_ON_ERROR))
            ->setTime($now)
            ->save($con);
    }

    private function assertPassword(User $actor, string $password): void
    {
        if (SignInThrottle::isIpThrottled() || SignInThrottle::isAccountLocked($actor)) {
            throw new RuntimeException(gettext('Too many wrong passwords. Try again later.'));
        }
        if (!$actor->isPasswordValid($password)) {
            SignInThrottle::recordFailure($actor);

            throw new RuntimeException(gettext('That is not your password.'));
        }
    }

    /**
     * Tells every administrator, the previous Owner even when they can no longer sign in, and the church's
     * own address, which someone other than the administrators may read.
     */
    private function notify(User $actor, User $owner, ?User $previous): void
    {
        if (!SystemConfig::isEmailEnabled()) {
            return;
        }
        foreach ($this->recipients([$owner, $previous, ...$this->candidates()]) as [$address, $name, $personId]) {
            try {
                (new OwnerChangedEmail($address, $name, $owner->getFullName(), $actor->getFullName()))
                    ->setLogContext($personId, sentByUserId: (int) $actor->getId())
                    ->send();
            } catch (Throwable $e) {
                LoggerUtils::getAppLogger()->warning('Owner change notification failed', ['exception' => $e]);
            }
        }
    }

    /**
     * One entry per address, the church's own address last, which someone other than the administrators may read.
     *
     * @param list<?User> $users
     *
     * @return list<array{0: string, 1: string, 2: ?int}>
     */
    private function recipients(array $users): array
    {
        $recipients = [];
        foreach ($users as $user) {
            $address = trim((string) $user?->getEmail());
            if ($address !== '') {
                $recipients[mb_strtolower($address)] ??= [$address, $user->getPerson()->getFirstName(), (int) $user->getId()];
            }
        }
        $churchEmail = trim(ChurchMetaData::getChurchEmail());
        if ($churchEmail !== '') {
            $recipients[mb_strtolower($churchEmail)] ??= [$churchEmail, ChurchMetaData::getChurchName(), null];
        }

        return array_values($recipients);
    }
}
