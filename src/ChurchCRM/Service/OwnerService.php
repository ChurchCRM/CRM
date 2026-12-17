<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\users\OwnerChangedEmail;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use DomainException;
use Propel\Runtime\Propel;

/**
 * The Owner is the one account per install that cannot be deleted, disabled
 * or demoted. Only the Owner hands ownership to another active account.
 */
class OwnerService
{
    public function getOwner(): ?User
    {
        return UserQuery::create()->filterByIsOwner(true)->findOne();
    }

    /**
     * @return array{id: int, name: string, lastLogin: ?string}|null
     */
    public function getOwnerSummary(): ?array
    {
        $owner = $this->getOwner();
        if ($owner === null) {
            return null;
        }

        return [
            'id' => (int) $owner->getId(),
            'name' => $owner->getFullName(),
            'lastLogin' => $owner->getLastLogin(SystemConfig::getValue('sDateTimeFormat')),
        ];
    }

    public function isOwnerPerson(int $personId): bool
    {
        return UserQuery::create()->filterByPersonId($personId)->filterByIsOwner(true)->count() > 0;
    }

    /**
     * @throws DomainException 403 when the password is wrong
     */
    public function requireReauthentication(User $actor, string $password): void
    {
        if ($password === '' || !$actor->isPasswordValid($password)) {
            throw new DomainException(gettext('Enter your current password to confirm this change.'), 403);
        }
    }

    /**
     * @throws DomainException 403 refused, 404 unknown account
     */
    public function transferOwnership(User $actor, int $targetPersonId, string $password): User
    {
        if (!$actor->getIsOwner()) {
            throw new DomainException(gettext('Only the Owner can transfer ownership.'), 403);
        }
        $this->requireReauthentication($actor, $password);

        $target = UserQuery::create()->findPk($targetPersonId);
        if ($target === null) {
            throw new DomainException(gettext('User not found'), 404);
        }
        if ((int) $target->getId() === (int) $actor->getId()) {
            throw new DomainException(gettext('You already own this install.'), 403);
        }
        if (!$target->canSignIn() || $target->isLocked()) {
            throw new DomainException(gettext('Ownership can be transferred only to an active account that can sign in.'), 403);
        }

        $connection = Propel::getWriteConnection('default');
        $connection->beginTransaction();
        try {
            // Clear first so at most one row is ever the Owner.
            $actor->setIsOwner(false)->save();
            $target->setIsOwner(true)->save();
            (new RoleAudit())
                ->setActorUserId((int) $actor->getId())
                ->setSubjectUserId((int) $target->getId())
                ->setAction('owner.transfer')
                ->setDetail(json_encode(['from' => (int) $actor->getId(), 'to' => (int) $target->getId()]))
                ->setTime(DateTimeUtils::getNowDateTime())
                ->save();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->notify($actor, new OwnerChangedEmail($actor, OwnerChangedEmail::TRANSFERRED, $actor, $target));

        return $target;
    }

    /**
     * Tell the Owner their password or two-factor setup changed.
     */
    public function notifyOwnerSecurityChange(User $owner, string $what, ?User $actor): void
    {
        $this->notify($owner, new OwnerChangedEmail($owner, $what, $actor ?? $owner, $owner));
    }

    private function notify(User $recipient, OwnerChangedEmail $email): void
    {
        if (trim((string) $recipient->getEmail()) === '') {
            return;
        }
        if (!$email->send()) {
            LoggerUtils::getAppLogger()->warning($email->getError());
        }
    }
}
