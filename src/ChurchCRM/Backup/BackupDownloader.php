<?php

namespace ChurchCRM\Backup;

use ChurchCRM\Utils\LoggerUtils;

class BackupDownloader
{
    public static function downloadBackup(string $filename): void
    {
        if ($filename === '') {
            $message = 'filename must be non-empty: ' . $filename;
            LoggerUtils::getAppLogger()->error('Backup download without a file name');

            throw new \Exception($message, 500);
        }

        // Security: only serve files recorded for this session's backup job
        $basename = basename($filename);
        $allowed = $_SESSION['backup_job_files'] ?? [];
        if (!is_array($allowed) || !in_array($basename, $allowed, true)) {
            $message = 'Requested download is not from this session\'s backup job: ' . $basename;
            LoggerUtils::getAppLogger()->error('Backup download is not from this session', ['file' => $basename]);
            throw new \Exception($message, 403);
        }

        // Prefer private per-job temp dir if recorded, else system temp
        $tempBase = $_SESSION['backup_job_temp_dir'] ?? sys_get_temp_dir();
        $path = rtrim($tempBase, '/') . '/' . $basename;
        LoggerUtils::getAppLogger()->info('Download requested for :' . $path);
        if (!file_exists($path) || !is_file($path)) {
            $message = 'Requested download does not exist: ' . $path;
            LoggerUtils::getAppLogger()->error('Backup download does not exist', ['path' => $path]);

            throw new \Exception($message, 500);
        }

        if ($fd = fopen($path, 'r')) {
            $fsize = filesize($path);
            $path_parts = pathinfo($path);
            $ext = strtolower($path_parts['extension']);
            switch ($ext) {
                case 'gz':
                case 'tar.gz':
                    header('Content-type: application/x-gzip');
                    header('Content-Disposition: attachment; filename="' . $path_parts['basename'] . '"');
                    break;
                case 'sql':
                    header('Content-type: text/plain');
                    header('Content-Disposition: attachment; filename="' . $path_parts['basename'] . '"');
                    break;
                case 'gpg':
                    header('Content-type: application/pgp-encrypted');
                    header('Content-Disposition: attachment; filename="' . $path_parts['basename'] . '"');
                    break;
                case 'zip':
                    header('Content-type: application/zip');
                    header('Content-Disposition: attachment; filename="' . $path_parts['basename'] . '"');
                    break;
                    // add more headers for other content types here
                default:
                    header('Content-type: application/octet-stream');
                    header('Content-Disposition: filename="' . $path_parts['basename'] . '"');
                    break;
            }
            header("Content-length: $fsize");
            header('Cache-control: private'); //use this to open files directly
            LoggerUtils::getAppLogger()->debug('Headers sent. sending backup file contents');
            while (!feof($fd)) {
                $buffer = fread($fd, 2048);
                echo $buffer;
            }
            LoggerUtils::getAppLogger()->debug('Backup file contents sent');
        }
        fclose($fd);

        // Do not delete on GET — cleanup is the responsibility of the job or a later sweep
        LoggerUtils::getAppLogger()->debug('Backup file served (not deleted on GET)');
    }
}
