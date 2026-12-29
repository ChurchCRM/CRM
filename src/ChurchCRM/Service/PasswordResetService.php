<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Token;
use ChurchCRM\model\ChurchCRM\User;
use Propel\Runtime\Propel;

class PasswordResetService
{
    public function reset(Token $token, User $user, string $password): bool
    {
        $user->validateNewPassword($password);
        $connection = Propel::getWriteConnection('default');
        $connection->beginTransaction();

        try {
            if (!$token->isPasswordResetToken() || !$token->isValid()
                || $user->getSignInBlockedReason() !== null || !$token->consume($connection)) {
                $connection->rollBack();

                return false;
            }

            $user->updatePassword($password);
            $user->setNeedPasswordChange(false);
            $user->setFailedLogins(0);
            $user->save($connection);
            $connection->commit();
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }

        OwnerService::notifySecurityChange($user, gettext('Your ChurchCRM password has been changed') . '.');
        $user->createTimeLineNote('password-reset-self');

        return true;
    }
}
