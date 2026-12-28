<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\Prerequisite;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\MiscUtils;
use ChurchCRM\Utils\VersionUtils;

class AppIntegrityService
{
    private static $IntegrityCheckDetails;

    private static function resolveDocumentRoot(): string
    {
        $documentRoot = SystemURLs::getDocumentRoot();
        if (is_string($documentRoot) && $documentRoot !== '') {
            return $documentRoot;
        }

        $setupDocRoot = $GLOBALS['CHURCHCRM_SETUP_DOC_ROOT'] ?? null;
        if (is_string($setupDocRoot) && $setupDocRoot !== '') {
            return $setupDocRoot;
        }

        return dirname(__DIR__, 2);
    }

    /**
     * A 6.x upgrader that is still running after the new files land calls this.
     * The integrity check no longer caches, so there is nothing to clear.
     */
    public static function clearIntegrityCache(): void
    {
        self::$IntegrityCheckDetails = null;
    }

    private static function getIntegrityCheckData()
    {
        // In-memory cache only — avoids re-scanning within the same request
        // when multiple callers (status + message + files) all need the data.
        // No session cache: the check only runs on a few admin pages and
        // must always reflect the current state of files on disk.
        if (AppIntegrityService::$IntegrityCheckDetails !== null) {
            return AppIntegrityService::$IntegrityCheckDetails;
        }

        $verificationResult = AppIntegrityService::verifyApplicationIntegrity();
        AppIntegrityService::$IntegrityCheckDetails = (object) $verificationResult;

        return AppIntegrityService::$IntegrityCheckDetails;
    }

    public static function getIntegrityCheckStatus(): string
    {
        if (AppIntegrityService::getIntegrityCheckData()->status === 'failure') {
            return gettext('Failed');
        }

        return gettext('Passed');
    }

    public static function getIntegrityCheckMessage(): string
    {
        $integrityData = AppIntegrityService::getIntegrityCheckData();

        if (AppIntegrityService::getIntegrityCheckStatus() === gettext('Passed')) {
            $integrityData->message = gettext('The previous integrity check passed. All system file hashes match the expected values.');
        }

        return $integrityData->message ?? '';
    }

    public static function getFilesFailingIntegrityCheck()
    {
        return AppIntegrityService::getIntegrityCheckData()->files ?? [];
    }

    public static function verifyApplicationIntegrity(): array
    {
        $logger = LoggerUtils::getAppLogger();
        $documentRoot = AppIntegrityService::resolveDocumentRoot();
        $signatureFile = $documentRoot . '/admin/data/signatures.json';
        $missingFiles = [];
        $changedFiles = [];
        if (is_file($signatureFile)) {
            if (!is_readable($signatureFile)) {
                $logger->warning("Signature definition file is not readable: {signatureFile}", [
                    'signatureFile' => $signatureFile,
                ]);

                return [
                    'status'  => 'failure',
                    'message' => gettext('ChurchCRM cannot read its release check. Ask your web host to make the ChurchCRM folder readable, or continue.'),
                    'files'   => [],
                    'missingFiles' => [],
                    'changedFiles' => [],
                ];
            }

            $logger->debug("Signature file found at: {signatureFile}", [
                'signatureFile' => $signatureFile,
            ]);

            try {
                $signatureFileContents = file_get_contents($signatureFile);
                MiscUtils::throwIfFailed($signatureFileContents);
                $signatureData = json_decode($signatureFileContents, null, 512, JSON_THROW_ON_ERROR);
            } catch (\Exception $e) {
                $logger->warning("Error decoding signature definition file: {signatureFile}", [
                    'signatureFile' => $signatureFile,
                    'exception' => $e,
                ]);

                return [
                    'status'  => 'failure',
                    'message' => gettext('The release check file on this server does not match ChurchCRM. Upload the release again, or continue and ask your web host for help.'),
                    'files'   => [],
                    'missingFiles' => [],
                    'changedFiles' => [],
                ];
            }
            if (is_array($signatureData->files ?? null)
                && sha1(json_encode($signatureData->files, JSON_UNESCAPED_SLASHES)) === ($signatureData->sha1 ?? null)) {
                foreach ($signatureData->files as $file) {
                    $currentFile = $documentRoot . '/' . $file->filename;
                    if (is_file($currentFile)) {
                        $actualHash = @sha1_file($currentFile);
                        if ($actualHash !== $file->sha1) {
                            $logger->info("File hash mismatch: {filename}. Expected: {expectedHash}; Got: {actualHash}", [
                                'filename' => $file->filename,
                                'expectedHash' => $file->sha1,
                                'actualHash' => $actualHash,
                            ]);
                            $changedFiles[] = (string) $file->filename;
                        }
                    } else {
                        $logger->info("File Missing: {filename}", [
                            'filename' => $file->filename,
                        ]);
                        $missingFiles[] = (string) $file->filename;
                    }
                }
            } else {
                $logger->warning('Signature definition file signature failed validation');

                return [
                    'status'  => 'failure',
                    'message' => gettext('The release check file on this server does not match ChurchCRM. Upload the release again, or continue and ask your web host for help.'),
                    'files'   => [],
                    'missingFiles' => [],
                    'changedFiles' => [],
                ];
            }
        } else {
            $logger->info("Signature definition file not found at: {signatureFile}", [
                'signatureFile' => $signatureFile,
            ]);

            return [
                'status'  => 'failure',
                'message' => gettext('This copy of ChurchCRM does not include the release file check. You can continue.'),
                'files'   => [],
                'missingFiles' => [],
                'changedFiles' => [],
            ];
        }

        self::reportInstallGaps($missingFiles, $changedFiles);

        if ($missingFiles !== [] || $changedFiles !== []) {
            return [
                'status'  => 'failure',
                'message' => $missingFiles !== []
                    ? gettext('Some ChurchCRM files were not uploaded.')
                    : gettext('Some files on the server do not match the ChurchCRM release.'),
                'files'   => array_merge($missingFiles, $changedFiles),
                'missingFiles' => $missingFiles,
                'changedFiles' => $changedFiles,
            ];
        }

        return [
            'status'  => 'success',
            'message' => gettext('All system file signatures match the expected values.'),
            'files'   => [],
            'missingFiles' => [],
            'changedFiles' => [],
        ];
    }

    private static function verifyDirectoryWriteable(string $path): bool
    {
        $logger = LoggerUtils::getAppLogger();

        if (is_dir($path) && is_writable($path)) {
            return true;
        }

        $logger->info("Directory is not writeable: {path}", [
            'path' => $path,
        ]);
        return false;
    }

    /**
     * @return Prerequisite[]
     */
    public static function getApplicationPrerequisites(): array
    {
        $checks = array_merge(self::getPhpPrerequisites(), [
            new Prerequisite(
                'url-rewriting',
                gettext('Clean web addresses (URL rewriting: mod_rewrite, nginx or LiteSpeed)'),
                fn (): bool => self::hasModRewrite(),
                telemetryName: 'Clean web addresses (URL rewriting: mod_rewrite, nginx or LiteSpeed)',
            ),
        ]);
        $database = self::databaseVersionPrerequisite();
        if ($database !== null) {
            $checks[] = $database;
        }

        return $checks;
    }

    /**
     * The same version decision install and upgrade use. Absent until a server version can be read,
     * so a check that runs before database credentials exist does not report a pass or a failure.
     */
    private static function databaseVersionPrerequisite(): ?Prerequisite
    {
        try {
            $result = DatabaseVersionService::check(SystemService::getDBServerVersion());
        } catch (\Throwable) {
            return null;
        }
        if ($result['version'] === '') {
            return null;
        }

        $name = gettext('Database version');
        $telemetryName = 'Database version';
        if (!$result['allowed']) {
            return new Prerequisite(
                'database-version',
                $name,
                static fn (): bool => false,
                warningMessage: DatabaseVersionService::getBlockMessage(),
                docsAnchor: 'database-server',
                telemetryName: $telemetryName,
            );
        }
        if (!$result['supported']) {
            return new Prerequisite(
                'database-version',
                $name,
                static fn (): bool => false,
                soft: true,
                warningMessage: DatabaseVersionService::getSecurityRiskMessage(),
                docsAnchor: 'database-server',
                telemetryName: $telemetryName,
            );
        }

        return new Prerequisite('database-version', $name, static fn (): bool => true, docsAnchor: 'database-server', telemetryName: $telemetryName);
    }

    /**
     * These checks run before configuration, logging, sessions or database access.
     *
     * @return Prerequisite[]
     */
    public static function getPhpPrerequisites(): array
    {
        $requiredPhp = VersionUtils::getRequiredPhpVersion();

        return [
            new Prerequisite('php-version', sprintf(gettext('PHP %s or later'), $requiredPhp), fn (): bool => version_compare(PHP_VERSION, $requiredPhp, '>='), telemetryName: sprintf('PHP %s or later', $requiredPhp)),
            new Prerequisite(
                'php-memory-limit',
                gettext('PHP memory limit (memory_limit)'),
                static function (): bool {
                    $limit = SystemService::getMemoryLimitMb();

                    return $limit === -1.0 || $limit >= 256;
                },
                soft: true,
                warningMessage: sprintf(gettext('PHP memory_limit is %s. Set it to at least 256 MB, or ask your web host to change it.'), ini_get('memory_limit')),
                docsAnchor: 'php-memory-limit',
                telemetryName: 'PHP memory limit (memory_limit)',
            ),
            new Prerequisite('pcre-utf8', gettext('Text matching with UTF-8 (PCRE)'), fn (): bool => function_exists('preg_match') && @preg_match('/^.$/u', 'ñ') && @preg_match('/^\pL$/u', 'ñ'), telemetryName: 'Text matching with UTF-8 (PCRE)'),
            new Prerequisite('mbstring', gettext('Multibyte text (mbstring)'), fn (): bool => function_exists('mb_strlen'), telemetryName: 'Multibyte text (mbstring)'),
            new Prerequisite('phar', gettext('PHP Phar (archive files)'), fn (): bool => class_exists('PharData'), telemetryName: 'PHP Phar (archive files)'),
            new Prerequisite('session', gettext('PHP Session (sign-in state)'), fn (): bool => function_exists('session_start'), telemetryName: 'PHP Session (sign-in state)'),
            new Prerequisite('xml', gettext('PHP XML'), fn (): bool => class_exists('SimpleXMLElement'), telemetryName: 'PHP XML'),
            new Prerequisite('iconv', gettext('PHP iconv (text conversion)'), fn (): bool => function_exists('iconv'), telemetryName: 'PHP iconv (text conversion)'),
            new Prerequisite('pdo-mysql', gettext('PHP PDO MySQL (database access)'), fn (): bool => extension_loaded('pdo_mysql'), telemetryName: 'PHP PDO MySQL (database access)'),
            new Prerequisite('filter', gettext('PHP Filter (input checking)'), fn (): bool => extension_loaded('filter'), telemetryName: 'PHP Filter (input checking)'),
            new Prerequisite('zlib', gettext('PHP Zlib (compression)'), fn (): bool => extension_loaded('zlib'), telemetryName: 'PHP Zlib (compression)'),
            new Prerequisite(
                'gd',
                gettext('GD library (image handling)'),
                fn (): bool =>
                    function_exists('imagecreatetruecolor') &&
                    function_exists('imagecreatefromstring') &&
                    function_exists('imagecopyresampled') &&
                    function_exists('imagepng'),
                telemetryName: 'GD library (image handling)',
            ),
            new Prerequisite('fileinfo', gettext('FileInfo extension (image file types)'), fn (): bool => function_exists('finfo_open') || function_exists('mime_content_type'), telemetryName: 'FileInfo extension (image file types)'),
            new Prerequisite(
                'curl',
                'cURL',
                fn (): bool => function_exists('curl_init'),
                soft: true,
                warningMessage: gettext('Cloud backups, plugin installs, Mailchimp and some upgrades will not work until your web host enables the cURL PHP extension.'),
            ),
            new Prerequisite(
                'gettext',
                gettext('gettext (translations)'),
                fn (): bool => function_exists('gettext') && (new \ReflectionFunction('gettext'))->isInternal(),
                soft: true,
                warningMessage: gettext('Some text will stay in English until the gettext PHP extension is enabled.'),
                telemetryName: 'gettext (translations)',
            ),
            new Prerequisite('zip', gettext('PHP ZipArchive (zip files)'), fn (): bool => class_exists('ZipArchive'), telemetryName: 'PHP ZipArchive (zip files)'),
        ];
    }

    /**
     * @return Prerequisite[]
     */
    public static function getFilesystemPrerequisites(): array
    {
        $documentRoot = AppIntegrityService::resolveDocumentRoot();

        return [
            new Prerequisite('include-writable', gettext('Include folder is writeable (for Config.php)'), fn (): bool => AppIntegrityService::verifyDirectoryWriteable($documentRoot . '/Include/'), telemetryName: 'Include folder is writeable (for Config.php)'),
            new Prerequisite('images-writable', gettext('Images folder is writeable'), fn (): bool => AppIntegrityService::verifyDirectoryWriteable($documentRoot . '/Images/'), telemetryName: 'Images folder is writeable'),
            new Prerequisite('images-family-writable', gettext('Images/Family folder is writeable'), fn (): bool => AppIntegrityService::verifyDirectoryWriteable($documentRoot . '/Images/Family'), telemetryName: 'Images/Family folder is writeable'),
            new Prerequisite('images-person-writable', gettext('Images/Person folder is writeable'), fn (): bool => AppIntegrityService::verifyDirectoryWriteable($documentRoot . '/Images/Person'), telemetryName: 'Images/Person folder is writeable'),
        ];
    }

    /**
     * @return Prerequisite[]
     */
    public static function getUnmetPrerequisites(bool $includeSoft = false): array
    {
        $allPrerequisites = array_merge(
            AppIntegrityService::getApplicationPrerequisites(),
            AppIntegrityService::getFilesystemPrerequisites()
        );

        $unmet = array_filter(
            $allPrerequisites,
            fn (Prerequisite $prereq): bool => !$prereq->isPrerequisiteMet()
        );
        if ($unmet !== []) {
            self::getIntegrityCheckData();
        }
        return $includeSoft ? $unmet : array_filter($unmet, fn (Prerequisite $prereq): bool => !$prereq->isSoft());
    }

    private static function reportInstallGaps(array $missingFiles, array $changedFiles): void
    {
        try {
            if (TelemetryService::installProfile() === 'test') {
                return;
            }

            $checks = array_merge(self::getApplicationPrerequisites(), self::getFilesystemPrerequisites());
            $unmet = [];
            foreach ($checks as $check) {
                if (!$check->isPrerequisiteMet()) {
                    $unmet[] = $check->getTelemetryName();
                }
            }
            try {
                $localeDetected = LocaleService::getAvailableSystemLocales() !== [];
            } catch (\RuntimeException) {
                $localeDetected = false;
            }
            if (!$localeDetected) {
                $unmet[] = 'Server locale';
            }

            TelemetryService::captureInstallGaps($missingFiles, $changedFiles, $unmet);
        } catch (\Throwable) {
            // Reporting must leave the integrity result available.
        }
    }

    public static function arePrerequisitesMet(): bool
    {
        return count(AppIntegrityService::getUnmetPrerequisites()) === 0;
    }

    public static function hasModRewrite(): bool
    {
        $logger = LoggerUtils::getAppLogger();

        // Strategy 1: ask Apache directly (works on mod_php / litespeed with apache compat).
        // This is the most reliable signal and requires no network call.
        if (function_exists('apache_get_modules')) {
            $enabled = in_array('mod_rewrite', apache_get_modules(), true);
            $logger->debug('mod_rewrite detection via apache_get_modules: ' . ($enabled ? 'true' : 'false'));
            return $enabled;
        }

        // Strategy 2: Apache sets REDIRECT_STATUS in $_SERVER when the *current* request
        // was rewritten by an .htaccess RewriteRule before landing on this script.
        // Its presence proves that URL rewriting is active and .htaccess overrides are
        // allowed — exactly what ChurchCRM needs — without any network call.
        // Works on Apache FPM/CGI, nginx + ngx_http_rewrite, LiteSpeed, etc.
        if (isset($_SERVER['REDIRECT_STATUS'])) {
            $logger->debug('mod_rewrite detection via REDIRECT_STATUS: true');
            return true;
        }

        // Strategy 3: curl loopback as a last resort.
        // NOTE: many shared hosts block loopback requests at the firewall level, so a
        // failure here does NOT mean rewriting is broken — treat any failure as "assume
        // available".  The check is advisory; users can ignore and continue setup.
        if (function_exists('curl_version')) {
            try {
                $request_scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                if (isset($_SERVER['REQUEST_SCHEME'])) {
                    $request_scheme = $_SERVER['REQUEST_SCHEME'];
                }
                $request_host = $_SERVER['SERVER_NAME'] ?? 'localhost';

                $serverPort = (int) ($_SERVER['SERVER_PORT'] ?? 80);
                $isDefaultPort = ($request_scheme === 'https' && $serverPort === 443)
                              || ($request_scheme === 'http'  && $serverPort === 80);
                if (!$isDefaultPort) {
                    $request_host .= ':' . $serverPort;
                }

                $rootPath = '';
                try {
                    $rootPath = SystemURLs::getRootPath();
                } catch (\Exception $e) {
                    $rootPath = $GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] ?? '';
                }

                $rewrite_chk_url = $request_scheme . '://' . $request_host . $rootPath . '/INVALID';
                $logger->debug("mod_rewrite detection via curl loopback: $rewrite_chk_url");

                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $rewrite_chk_url);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_HEADER, true);
                curl_setopt($ch, CURLOPT_NOBODY, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 3);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);

                $result = curl_exec($ch);

                if ($result === false) {
                    // Loopback blocked — assume available (advisory check only)
                    $logger->debug('mod_rewrite curl loopback failed (blocked/timeout) — assuming available');
                    return true;
                }

                $isEnabled = preg_match('/^CRM:\s*(.*)$/mi', $result, $matches) === 1;
                $logger->debug('mod_rewrite curl loopback CRM header observed: ' . ($isEnabled ? 'true' : 'false'));
                return $isEnabled;
            } catch (\Exception $e) {
                $logger->debug('mod_rewrite curl loopback exception: ' . $e->getMessage() . ' — assuming available');
                return true;
            }
        }

        // No detection method available — assume rewriting works rather than blocking setup.
        $logger->debug('mod_rewrite: no detection method available — assuming available');
        return true;
    }

    /**
     * Find files on the server that are not in the signatures.json manifest
     * These are potentially orphaned files that could be security risks
     *
     * signatures.json stores paths relative to src/ (e.g., "index.php", "vendor/...")
     * This method scans src/ and returns paths relative to document root (e.g., "src/index.php")
     *
     * @return array List of orphaned file paths relative to document root
     */
    public static function getOrphanedFiles(): array
    {
        $logger = LoggerUtils::getAppLogger();
        $documentRoot = AppIntegrityService::resolveDocumentRoot();
        $signatureFile = $documentRoot . '/admin/data/signatures.json';
        $orphanedFiles = [];

        // Get list of files in signatures.json (paths are relative to src/)
        $validFiles = [];
        if (is_file($signatureFile) && is_readable($signatureFile)) {
            try {
                $signatureFileContents = file_get_contents($signatureFile);
                MiscUtils::throwIfFailed($signatureFileContents);
                $signatureData = json_decode($signatureFileContents, null, 512);
                if (isset($signatureData->files) && is_array($signatureData->files)) {
                    foreach ($signatureData->files as $file) {
                        $validFiles[$file->filename] = true;
                    }
                }
                $logger->debug('Loaded signatures for orphan detection', ['count' => count($validFiles)]);
            } catch (\Exception $e) {
                $logger->warning('Error reading signatures for orphan detection', ['exception' => $e]);
                return [];
            }
        } else {
            $logger->warning('Signature file not found or not readable', ['file' => $signatureFile]);
            return [];
        }

        // Scan src/ directory - signatures.json paths are relative to src/
        $srcPath = $documentRoot;
        if (is_dir($srcPath)) {
            $orphanedFiles = AppIntegrityService::scanDirectoryForOrphans($srcPath, $srcPath, $validFiles);
        }

        // Also scan for legacy avatar files (initials and gravatar-cached images)
        // These are no longer generated server-side as of 6.6.0 (avatar-initials npm package)
        $legacyAvatarFiles = AppIntegrityService::getLegacyAvatarFiles();
        $orphanedFiles = array_merge($orphanedFiles, $legacyAvatarFiles);

        $logger->info('Orphan file scan complete', ['count' => count($orphanedFiles)]);
        return $orphanedFiles;
    }

    /**
     * Get legacy avatar files that should be cleaned up
     * 
     * As of 6.6.0, avatar generation (initials/gravatar) moved to client-side using
     * the avatar-initials npm package. Server-side generated files are no longer needed.
     * Also includes legacy thumbnail files from pre-6.0.0 versions.
     *
     * @return array List of legacy avatar file paths relative to document root
     */
    public static function getLegacyAvatarFiles(): array
    {
        $logger = LoggerUtils::getAppLogger();
        $documentRoot = AppIntegrityService::resolveDocumentRoot();
        $legacyFiles = [];

        foreach (['Person', 'Family'] as $type) {
            $typeDir = $documentRoot . '/Images/' . $type;
            
            if (!is_dir($typeDir)) {
                continue;
            }

            try {
                $files = @scandir($typeDir);
                if ($files === false) {
                    continue;
                }

                foreach ($files as $file) {
                    if ($file === '.' || $file === '..') {
                        continue;
                    }

                    $fullPath = $typeDir . '/' . $file;

                    // Match legacy initials and remote (gravatar-cached) files
                    // Pattern: {id}-initials.png or {id}-remote.png
                    if (preg_match('/^\d+-(initials|remote)\.(png|jpg|jpeg|gif)$/i', $file)) {
                        $legacyFiles[] = 'Images/' . $type . '/' . $file;
                    }
                    
                    // Also scan legacy thumbnails directory (removed in 6.0.0)
                    if ($file === 'thumbnails' && is_dir($fullPath)) {
                        $thumbFiles = @scandir($fullPath);
                        if ($thumbFiles !== false) {
                            foreach ($thumbFiles as $thumbFile) {
                                if ($thumbFile === '.' || $thumbFile === '..' || $thumbFile === '.gitkeep') {
                                    continue;
                                }
                                $thumbFullPath = $fullPath . '/' . $thumbFile;
                                if (is_file($thumbFullPath)) {
                                    $legacyFiles[] = 'Images/' . $type . '/thumbnails/' . $thumbFile;
                                }
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                $logger->warning('Error scanning for legacy avatar files', [
                    'directory' => $typeDir,
                    'exception' => $e,
                ]);
            }
        }

        if (count($legacyFiles) > 0) {
            $logger->info('Found legacy avatar files for cleanup', ['count' => count($legacyFiles)]);
        }

        return $legacyFiles;
    }

    /**
     * Check if a path should be excluded from orphan detection
     * Must match the same exclusions used in generate-signatures-node.js
     *
     * @param string $relativePath Path relative to src/
     * @return bool True if should be excluded
     */
    private static function isExcludedFromOrphanDetection(string $relativePath): bool
    {
        // These patterns match generate-signatures-node.js excludes array
        $excludePatterns = [
            '/^\.htaccess$/',
            '/^\.gitignore$/',
            '/^composer\.lock$/',
            '/^Include\/Config\.php$/',
            '/^Include\/SystemID\.php$/',
            '/^propel\/propel\.php$/',
            '/^integrityCheck\.json$/',
            '/^Images\/Person\/thumbnails\//',
            // Uploaded church logo — runtime data, never part of signatures.json.
            // Keep in sync with scripts/build/generate-signatures-node.js and package-release.js.
            '/^Images\/church-logo\.png$/',
            '/^vendor\/.*\/example\//',
            '/^vendor\/.*\/examples\//',
            '/^vendor\/.*\/tests\//',
            '/^vendor\/.*\/Tests\//',
            '/^vendor\/.*\/test\//',
            '/^vendor\/.*\/_test\//',
            '/^vendor\/.*\/docs\//',
            // Community plugins are third-party extensions installed at runtime.
            // They are never part of the shipped signatures.json and must not
            // be reported as orphans. See plugin-system.md / plugin-security-scan.md.
            '/^plugins\/community\//',
            // Church-supplied Member Portal themes and, later, other
            // church-supplied module types. They are uploaded by the church's
            // administrator, survive every upgrade, and are never part of the
            // shipped signatures.json. See member-portal-design.md §3.8.
            '/^Include\/themes\//',
            '/^Include\/modules\//',
            // Twig's compile cache for the portal — generated at runtime.
            '/^Include\/cache\//',
        ];

        return array_any($excludePatterns, static fn (string $pattern): bool => preg_match($pattern, $relativePath) === 1);
    }

    /**
     * Recursively scan a directory for orphaned files
     *
     * @param string $currentPath The path to scan
     * @param string $basePath The base path for relative path calculation (src/)
     * @param array $validFiles Array of valid file paths from signatures (relative to src/)
     * @return array List of orphaned file paths (relative to src/)
     */
    private static function scanDirectoryForOrphans(string $currentPath, string $basePath, array $validFiles): array
    {
        $orphanedFiles = [];

        // Directories to skip entirely (not scanned at all)
        // Note: Include/Config.php is handled by isExcludedFromOrphanDetection()
        $skipDirs = ['logs', 'temp' ];

        try {
            $items = @scandir($currentPath);
            if ($items === false) {
                return [];
            }

            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }

                $fullPath = $currentPath . '/' . $item;

                // Calculate path relative to basePath (src/)
                $relativePath = ltrim(str_replace($basePath, '', $fullPath), '/');
                $relativePath = str_replace('\\', '/', $relativePath);

                if (is_dir($fullPath)) {
                    // Skip certain directories
                    if (in_array($item, $skipDirs)) {
                        continue;
                    }
                    // Skip vendor subdirectories that are excluded from signatures
                    if (self::isExcludedFromOrphanDetection($relativePath . '/')) {
                        continue;
                    }
                    // Recursively scan subdirectories
                    $orphanedFiles = array_merge(
                        $orphanedFiles,
                        AppIntegrityService::scanDirectoryForOrphans($fullPath, $basePath, $validFiles)
                    );
                } elseif (is_file($fullPath) && preg_match('/\.(php|js)$/i', $item)) {
                    // Skip files that are excluded from signatures
                    if (self::isExcludedFromOrphanDetection($relativePath)) {
                        continue;
                    }
                    // Check if file is in valid list
                    if (!isset($validFiles[$relativePath])) {
                        $orphanedFiles[] = $relativePath;
                    }
                }
            }
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning('Error scanning directory for orphans', [
                'path' => $currentPath,
                'exception' => $e,
            ]);
        }

        return $orphanedFiles;
    }

    /**
     * Delete all orphaned files found on the system
     *
     * @return array Result array with 'deleted', 'failed', and 'errors' keys
     */
    public static function deleteOrphanedFiles(): array
    {
        $logger = LoggerUtils::getAppLogger();
        $documentRoot = AppIntegrityService::resolveDocumentRoot();
        $orphanedFiles = AppIntegrityService::getOrphanedFiles();
        $result = [
            'deleted' => [],
            'failed' => [],
            'errors' => [],
        ];

        foreach ($orphanedFiles as $filePath) {
            $fullPath = $documentRoot . '/' . $filePath;
            try {
                if (is_file($fullPath)) {
                    if (@unlink($fullPath)) {
                        $result['deleted'][] = $filePath;
                        $logger->info('Deleted orphaned file', ['file' => $filePath]);
                    } else {
                        $result['failed'][] = $filePath;
                        $result['errors'][] = sprintf('Failed to delete: %s', $filePath);
                        $logger->warning('Failed to delete orphaned file', ['file' => $filePath]);
                    }
                }
            } catch (\Exception $e) {
                $result['failed'][] = $filePath;
                $result['errors'][] = $e->getMessage();
                $logger->error('Error deleting orphaned file', [
                    'file' => $filePath,
                    'exception' => $e,
                ]);
            }
        }

        return $result;
    }

}
