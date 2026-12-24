<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\BackupType;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Utils\LoggerUtils;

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
        $previousDir = $_SESSION['backup_job_temp_dir'] ?? null;
        $previousFiles = $_SESSION['backup_job_files'] ?? null;
        try {
            $job = new BackupJob($this->backupBaseName(), (string) BackupType::GZSQL);
            $job->execute();
        } catch (\Throwable $e) {
            $this->restoreOrClearPreviousBackup($previousDir, $previousFiles);
            LoggerUtils::getAppLogger()->error('Cutover backup failed: ' . $e->getMessage(), ['exception' => $e]);
            throw new RoleCutoverException(gettext('Backup failed'), 0, $e);
        }
        $this->rememberBackup();
        $_SESSION[self::FILE_KEY] = $job->BackupDownloadFileName;

        return $job->BackupDownloadFileName;
    }

    /**
     * Keep an earlier completed backup downloadable after a failed retry, or clear
     * the ready state if the earlier archive is no longer on disk.
     */
    public function restoreOrClearPreviousBackup(mixed $previousDir, mixed $previousFiles): void
    {
        $previousFile = $_SESSION[self::FILE_KEY] ?? null;
        $retained = $this->sameSessionBackup()
            && is_string($previousDir) && $previousDir !== ''
            && is_string($previousFile) && $previousFile !== ''
            && is_file(rtrim($previousDir, '/') . '/' . basename($previousFile));

        if ($retained) {
            $_SESSION['backup_job_temp_dir'] = $previousDir;
            if (is_array($previousFiles)) {
                $_SESSION['backup_job_files'] = $previousFiles;
            }

            return;
        }

        unset($_SESSION[RoleCutover::SESSION_BACKUP], $_SESSION[self::FILE_KEY]);
        if (is_string($previousDir)) {
            $_SESSION['backup_job_temp_dir'] = $previousDir;
        } else {
            unset($_SESSION['backup_job_temp_dir']);
        }
        if (is_array($previousFiles)) {
            $_SESSION['backup_job_files'] = $previousFiles;
        } else {
            unset($_SESSION['backup_job_files']);
        }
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
            $_SESSION['cutover2faRecoveryUserId'],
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
            // usr_Admin is not mapped, so filter through the query helper the frozen script uses.
            return UserQuery::create()
                ->filterById((int) $user->getId())
                ->filterByAdmin(true)
                ->count() === 1;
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
        return self::sanitizeBackupBaseName($church, date($format));
    }

    public static function sanitizeBackupBaseName(string $church, string $formattedDate): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9\-_]/', '', $church);
        if ($safe === null || $safe === '') {
            $safe = 'ChurchCRM';
        }
        $datePart = preg_replace('/[^a-zA-Z0-9\-_]+/', '-', $formattedDate);
        $datePart = trim((string) $datePart, '-_');
        if ($datePart === '') {
            $datePart = date('Ymd-His');
        }

        return $safe . '-' . $datePart;
    }
}
