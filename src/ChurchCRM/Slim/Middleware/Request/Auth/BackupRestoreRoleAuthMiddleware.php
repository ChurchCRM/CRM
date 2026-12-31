<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

class BackupRestoreRoleAuthMiddleware extends AdminRoleAuthMiddleware
{
    protected function hasRole(): bool
    {
        return $this->user->isBackupRestoreEnabled();
    }
}
