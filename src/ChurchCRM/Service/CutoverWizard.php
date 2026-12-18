<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\BackupType;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

/**
 * Backup, owner, and cutover for the release that does not upgrade itself.
 * The signed-in administrator is the Owner. RoleCutover does not choose one.
 */
final class CutoverWizard
{
    public const ERROR_KEY = 'dbUpgradeHeldError';
    public const FILE_KEY = 'dbUpgradeHeldFile';

    public function actorMayRun(bool $touch = false): bool
    {
        if (!AuthenticationManager::validateUserSessionIsActive($touch)) {
            return false;
        }
        try {
            $validation = AuthenticationManager::getAuthenticationProvider()->validateUserSessionIsActive(false);
            if (!$validation->isAuthenticated || !empty($validation->nextStepURL)) {
                return false;
            }
            $user = AuthenticationManager::getCurrentUser();
        } catch (\Throwable) {
            return false;
        }
        try {
            if ($user->isAdmin()) {
                return true;
            }
        } catch (\Throwable) {
            // Role grants are the check after the cutover. Before it, usr_Admin still decides.
        }

        return $this->legacyAdmin($user);
    }

    public static function clearSessionTokens(): void
    {
        unset($_SESSION[RoleCutover::SESSION_ID], $_SESSION[RoleCutover::SESSION_BACKUP], $_SESSION[RoleCutover::SESSION_OWNER]);
    }

    public function sameSessionBackup(): bool
    {
        $session = $_SESSION[RoleCutover::SESSION_ID] ?? null;
        $backup = $_SESSION[RoleCutover::SESSION_BACKUP] ?? null;

        return is_string($session) && $session !== '' && $session === $backup;
    }

    public function rememberBackup(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        if (!isset($_SESSION[RoleCutover::SESSION_ID]) || !is_string($_SESSION[RoleCutover::SESSION_ID]) || $_SESSION[RoleCutover::SESSION_ID] === '') {
            $_SESSION[RoleCutover::SESSION_ID] = bin2hex(random_bytes(16));
        }
        $_SESSION[RoleCutover::SESSION_BACKUP] = $_SESSION[RoleCutover::SESSION_ID];
    }

    public function takeBackup(): string
    {
        $this->requireActor();
        try {
            $job = new BackupJob($this->backupBaseName(), (string) BackupType::GZSQL);
            $job->execute();
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('Cutover backup failed: ' . $e->getMessage(), ['exception' => $e]);
            throw new RoleCutoverException(gettext('Backup failed'), 0, $e);
        }
        $this->rememberBackup();
        $_SESSION[self::FILE_KEY] = $job->BackupDownloadFileName;

        return $job->BackupDownloadFileName;
    }

    public function run(): void
    {
        $this->requireActor();
        if (!$this->sameSessionBackup()) {
            throw new RoleCutoverException(gettext('This upgrade needs a backup taken in the same session.'));
        }
        $_SESSION[RoleCutover::SESSION_OWNER] = (int) AuthenticationManager::getCurrentUser()->getId();
        if (!UpgradeService::upgradeDatabaseVersion(false, true)) {
            throw new RoleCutoverException(gettext('An automatic database upgrade was attempted but failed. Please check the server logs or contact your system administrator.'));
        }
        unset(
            $_SESSION['dbUpgradeHeld'],
            $_SESSION['dbUpgradePending'],
            $_SESSION[RoleCutover::SESSION_ID],
            $_SESSION[RoleCutover::SESSION_BACKUP],
            $_SESSION[RoleCutover::SESSION_OWNER],
            $_SESSION[self::ERROR_KEY],
        );
    }

    private function requireActor(): void
    {
        if (!$this->actorMayRun(true)) {
            throw new RoleCutoverException(gettext('An administrator has to finish this upgrade before anyone can continue.'));
        }
    }

    /**
     * usr_Admin is gone from the model once this release's code is running, and
     * the role rows that replace it do not exist until the cutover assigns them.
     */
    private function legacyAdmin(User $user): bool
    {
        try {
            $connection = Propel::getConnection();
            $count = $connection->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND COLUMN_NAME = 'usr_Admin'"
            )->fetchColumn();
            if ((int) $count !== 1) {
                return false;
            }
            $statement = $connection->prepare('SELECT usr_Admin FROM user_usr WHERE usr_per_ID = ?');
            $statement->execute([(int) $user->getId()]);

            return (int) $statement->fetchColumn() === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private function backupBaseName(): string
    {
        try {
            $church = (string) SystemConfig::getValue('sChurchName');
        } catch (\Throwable) {
            $church = 'ChurchCRM';
        }
        try {
            $format = (string) SystemConfig::getValue('sDateFilenameFormat');
        } catch (\Throwable) {
            $format = 'Ymd-His';
        }
        $safe = preg_replace('/[^a-zA-Z0-9\-_]/', '', $church);
        if ($safe === null || $safe === '') {
            $safe = 'ChurchCRM';
        }

        return $safe . '-' . date($format);
    }
}
