<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use RuntimeException;

/**
 * Private storage for the original PDFs of issued Canadian receipts. The folder
 * must be outside the ChurchCRM folder and the web server's document root, so no
 * web server rule can serve it; files
 * are only read back through the authorized Finance download, which checks each
 * file against the SHA-256 the register stored. Nothing here deletes or rewrites
 * a registered original.
 */
class CanadianReceiptArchiveService
{
    private const string REF_PATTERN = '/^[0-9]{4}\/[A-Za-z0-9-]{1,60}-[a-f0-9]{16}\.pdf$/D';

    public static function isConfigured(): bool
    {
        try {
            self::directory();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** The reason the archive cannot store receipts, or '' when it can. */
    public static function problem(): string
    {
        try {
            self::directory();

            return '';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    /**
     * Writes a new original and returns its reference and SHA-256. The file is
     * written beside its final name and renamed, so a crash never leaves a
     * partial file under a registered reference.
     *
     * @return array{ref: string, sha256: string}
     */
    public static function store(int $year, string $serial, string $bytes): array
    {
        $safe = substr(preg_replace('/[^A-Za-z0-9-]+/', '-', $serial), 0, 60);
        $ref = sprintf('%04d/%s-%s.pdf', $year, $safe === '' ? 'receipt' : $safe, bin2hex(random_bytes(8)));
        $path = self::path($ref, true);
        $temporary = $path . '.part';
        if (@file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes) || !@chmod($temporary, 0400) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException(gettext('The receipt PDF could not be saved in the receipt archive folder.'));
        }

        return ['ref' => $ref, 'sha256' => hash('sha256', $bytes)];
    }

    /** Writes an original back from a backup when its file is missing or damaged. */
    public static function restore(string $ref, string $sha256, string $bytes): bool
    {
        if (!hash_equals($sha256, hash('sha256', $bytes))) {
            return false;
        }
        $path = self::path($ref, true);
        if (is_file($path) && hash_equals($sha256, (string) hash_file('sha256', $path))) {
            return false;
        }
        if (is_file($path)) {
            @chmod($path, 0600);
        }
        $temporary = $path . '.part';
        if (@file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes) || !@chmod($temporary, 0400) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException(gettext('The receipt PDF could not be saved in the receipt archive folder.'));
        }

        return true;
    }

    /** The stored bytes, only when they still match the register's SHA-256. */
    public static function read(string $ref, string $sha256): ?string
    {
        $path = self::path($ref, false);
        $bytes = is_file($path) && !is_link($path) ? @file_get_contents($path) : false;

        return $bytes !== false && hash_equals($sha256, hash('sha256', $bytes)) ? $bytes : null;
    }

    /**
     * Copies a stored original to $destination when it still matches the register's
     * SHA-256, and returns false when it is missing or damaged. A failure to write
     * $destination throws, because the original itself is fine.
     */
    public static function copyVerified(string $ref, string $sha256, string $destination): bool
    {
        $bytes = self::read($ref, $sha256);
        if ($bytes === null) {
            return false;
        }
        if (@file_put_contents($destination, $bytes) !== strlen($bytes)) {
            @unlink($destination);
            throw new RuntimeException('A retained original could not be staged at ' . $destination);
        }

        return true;
    }

    /** Removes a file written for a receipt that was never issued, so no unregistered PDF stays in the archive. */
    public static function discard(string $ref): void
    {
        $path = self::path($ref, false);
        if (is_file($path) && !is_link($path)) {
            @chmod($path, 0600);
            @unlink($path);
        }
    }

    public static function isIntact(string $ref, string $sha256): bool
    {
        return self::read($ref, $sha256) !== null;
    }

    private static function path(string $ref, bool $create): string
    {
        if (!preg_match(self::REF_PATTERN, $ref)) {
            throw new RuntimeException(gettext('Invalid receipt archive reference.'));
        }
        $folder = self::directory() . '/' . substr($ref, 0, 4);
        if (is_link($folder)) {
            throw new RuntimeException(gettext('The receipt archive folder cannot be a symbolic link.'));
        }
        if ($create && !is_dir($folder) && !@mkdir($folder, 0700) && !is_dir($folder)) {
            throw new RuntimeException(gettext('The receipt archive folder is not writable by the web server.'));
        }

        return self::directory() . '/' . $ref;
    }

    private static function isInside(string $path, string $folder): bool
    {
        return str_starts_with($path . DIRECTORY_SEPARATOR, rtrim($folder, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    private static function directory(): string
    {
        $configured = rtrim(trim((string) SystemConfig::getValue('sCanadianReceiptArchivePath')), '/\\');
        if ($configured === '') {
            throw new RuntimeException(gettext('Set the receipt archive folder in Report Settings before issuing receipts.'));
        }
        $isAbsolute = str_starts_with($configured, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $configured) === 1;
        if (!$isAbsolute || str_contains($configured, "\0") || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $configured) === 1) {
            throw new RuntimeException(gettext('The receipt archive folder must be an absolute folder path.'));
        }
        if (is_link($configured)) {
            throw new RuntimeException(gettext('The receipt archive folder cannot be a symbolic link.'));
        }
        if (!is_dir($configured) && !@mkdir($configured, 0700, true) && !is_dir($configured)) {
            throw new RuntimeException(gettext('The receipt archive folder does not exist and cannot be created.'));
        }
        $resolved = realpath($configured);
        $root = realpath(SystemURLs::getDocumentRoot());
        if ($resolved === false || $root === false || self::isInside($resolved, $root)) {
            throw new RuntimeException(gettext('The receipt archive folder must be outside the ChurchCRM folder.'));
        }
        $webRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($webRoot !== false && ($_SERVER['DOCUMENT_ROOT'] ?? '') !== '' && self::isInside($resolved, $webRoot)) {
            throw new RuntimeException(gettext('The receipt archive folder must be outside the folder the web server publishes.'));
        }
        clearstatcache(true, $resolved);
        if (!is_writable($resolved)) {
            throw new RuntimeException(gettext('The receipt archive folder is not writable by the web server.'));
        }

        return $resolved;
    }
}
