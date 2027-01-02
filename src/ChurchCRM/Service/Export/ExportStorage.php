<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\dto\SystemURLs;
use RuntimeException;

/**
 * Export files stay outside the web root, mode 0700/0600, under an unguessable name.
 * Prefers the shared data directory (/var/lib/churchcrm) when available so web and
 * scheduler containers share exports, in a folder per install so cleanup for one site
 * leaves another's files alone. Otherwise uses a folder beside the published web
 * root, which for a subdirectory install is above the install folder, or a private temp
 * directory.
 */
final class ExportStorage
{
    private const ORPHAN_SECONDS = 3600;

    public function __construct(
        private readonly string $sharedRoot = '/var/lib/churchcrm',
    ) {
    }

    public function write(string $bytes): string
    {
        $directory = $this->directory();
        $name = bin2hex(random_bytes(16));
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        if (file_put_contents($path, $bytes) === false) {
            throw new RuntimeException('Cannot store the export.');
        }
        @chmod($path, 0600);

        return $name;
    }

    public function read(string $name): string
    {
        $bytes = file_get_contents($this->resolve($name));
        if ($bytes === false) {
            throw new RuntimeException('Cannot read the export.');
        }

        return $bytes;
    }

    public function delete(?string $name): void
    {
        if ($name === null || $name === '') {
            return;
        }
        try {
            $path = $this->resolve($name);
        } catch (RuntimeException) {
            return;
        }
        if (is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }

    /**
     * @param list<string> $referenced storage names still on a row
     */
    public function deleteUnreferenced(array $referenced): void
    {
        $directory = $this->existingDirectory();
        if ($directory === null) {
            return;
        }
        $keep = array_fill_keys($referenced, true);
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || isset($keep[$entry]) || !preg_match('/^[a-f0-9]{32}$/', $entry)) {
                continue;
            }
            // A worker writes the file just before the row names it.
            $modified = @filemtime($directory . DIRECTORY_SEPARATOR . $entry);
            if ($modified !== false && $modified < time() - self::ORPHAN_SECONDS) {
                $this->delete($entry);
            }
        }
    }

    private function directory(): string
    {
        $root = realpath((string) SystemURLs::getDocumentRoot());
        foreach ($this->candidates($root !== false ? $root : null) as $candidate) {
            if ($this->prepare($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException('Cannot create private export storage.');
    }

    private function existingDirectory(): ?string
    {
        $root = realpath((string) SystemURLs::getDocumentRoot());
        foreach ($this->candidates($root !== false ? $root : null) as $candidate) {
            if (is_dir($candidate) && !is_link($candidate) && is_writable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function candidates(?string $documentRoot): array
    {
        $candidates = [];
        $webRoot = $documentRoot === null ? null : $this->webRoot($documentRoot);
        if ($this->sharedRoot !== '' && !is_link($this->sharedRoot)) {
            $shared = realpath($this->sharedRoot);
            if ($shared !== false && is_dir($shared) && ($documentRoot === null || !$this->isInside($shared, $webRoot ?? $documentRoot))) {
                $exports = $shared . DIRECTORY_SEPARATOR . 'exports-' . substr(hash('sha256', $documentRoot ?? 'unknown'), 0, 16);
                if (is_dir($exports) || is_writable($shared)) {
                    $candidates[] = $exports;
                }
            }
        }
        if ($webRoot !== null) {
            $candidate = dirname($webRoot) . DIRECTORY_SEPARATOR . 'churchcrm-exports-' . substr(hash('sha256', $documentRoot), 0, 16);
            if (!$this->isInside($candidate, $webRoot)) {
                $candidates[] = $candidate;
            }
        }
        $temp = realpath(sys_get_temp_dir());
        if ($temp !== false) {
            $account = function_exists('posix_geteuid') ? (string) posix_geteuid() : get_current_user();
            $candidates[] = $temp . DIRECTORY_SEPARATOR . 'churchcrm-exports-' . substr(hash('sha256', ($documentRoot ?? 'unknown') . "\0" . $account), 0, 16);
        }

        return $candidates;
    }

    /**
     * The folder the web server publishes: the install folder without its URL path. Null when the
     * two do not line up, such as an alias. $_SERVER['DOCUMENT_ROOT'] is empty for the command line
     * timer, which must choose the same folder as the web server.
     */
    private function webRoot(string $installFolder): ?string
    {
        $urlPath = trim((string) SystemURLs::getRootPath(), '/');
        if ($urlPath === '') {
            return $installFolder;
        }
        $suffix = DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $urlPath);
        if (!str_ends_with($installFolder, $suffix)) {
            return null;
        }

        return substr($installFolder, 0, -strlen($suffix)) ?: DIRECTORY_SEPARATOR;
    }

    private function prepare(string $directory): bool
    {
        if (is_link($directory)) {
            return false;
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            return false;
        }
        clearstatcache(true, $directory);
        if (!is_dir($directory) || is_link($directory) || !is_writable($directory)) {
            return false;
        }
        if (DIRECTORY_SEPARATOR === '/' && (fileperms($directory) & 0077) !== 0) {
            @chmod($directory, 0700);
            clearstatcache(true, $directory);
            if ((fileperms($directory) & 0077) !== 0) {
                return false;
            }
        }

        // In case another site publishes this folder.
        foreach (['.htaccess' => "Require all denied\n", 'index.html' => ''] as $name => $content) {
            if (!file_exists($directory . DIRECTORY_SEPARATOR . $name)) {
                @file_put_contents($directory . DIRECTORY_SEPARATOR . $name, $content);
            }
        }

        return true;
    }

    private function isInside(string $directory, string $documentRoot): bool
    {
        $root = rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $dir = rtrim($directory, DIRECTORY_SEPARATOR);

        return $dir === rtrim($documentRoot, DIRECTORY_SEPARATOR) || str_starts_with($dir . DIRECTORY_SEPARATOR, $root);
    }

    private function resolve(string $name): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $name)) {
            throw new RuntimeException('Export file is missing.');
        }
        $directory = $this->directory();
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Export file is missing.');
        }
        $real = realpath($path);
        $root = realpath($directory);
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Export file is missing.');
        }

        return $real;
    }
}
