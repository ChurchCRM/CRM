<?php

namespace ChurchCRM\dto;

use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\ImageSupportUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;
use Ramsey\Uuid\Uuid;

/**
 * Photo class handles uploaded photos for Person and Family entities.
 * 
 * This class ONLY handles uploaded photos. Avatar generation (initials, gravatar)
 * is handled client-side using the avatar-initials npm package.
 * 
 * @see webpack/avatar-loader.ts for client-side avatar rendering
 */
class Photo
{
    // Maximum stored photo dimensions — images are scaled down to fit within this box (aspect-ratio
    // preserved; smaller originals are never upscaled). 600 px retains enough detail for the
    // full-width responsive profile display (≈ 360–420 px on desktop, full-width on mobile) and
    // matches the avatar-loader.ts ceiling already in place for high-DPI initials rendering.
    // Raises the previous 200 px cap (issue #8560).
    public const PHOTO_WIDTH = 600;
    public const PHOTO_HEIGHT = 600;
    
    // HTTP cache duration for photo responses (in seconds)
    public const CACHE_DURATION_SECONDS = 7200; // 2 hours

    // Outcomes of adoptGuidName()
    public const RENAME_MIGRATED = 'migrated';
    public const RENAME_ALREADY_MIGRATED = 'alreadyMigrated';
    public const RENAME_NO_PHOTO = 'noPhoto';
    public const RENAME_NO_GUID = 'noGuid';
    public const RENAME_FAILED = 'failed';

    // Heals that copy a file are capped per request, so the first render of a big list after
    // an upgrade cannot run past max_execution_time; the rest keep serving from their legacy
    // names and heal on a later request.
    private const MAX_HEALS_PER_REQUEST = 50;

    private static int $healsThisRequest = 0;

    /** @var array<string, array<int, string>> legacy {id}.Ext files with a non-lowercase extension, per photo type */
    private static array $mixedCaseLegacy = [];

    private const GUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private string $photoType;
    private int $id;
    private ?string $guid;
    private ?string $photoURI = null;
    private ?string $photoContentType = null;
    private bool $hasUploadedPhoto = false;

    /**
     * Photos are stored as Images/{Person|Family}/{guid}.ext (#10195). There is no bulk
     * migration to that name: the first touch of a photo (a page that shows it, an edit, an
     * upload) heals the record, creating its GUID when it has none and copying the file from
     * the legacy {id}.ext name (the legacy file stays, see healLegacyPhoto()). A record nobody touches keeps its legacy name, and its
     * photo still serves from it.
     *
     * @param string|null $guid the record's GUID when the caller already has it; looked up otherwise
     * @param bool $guidKnown true when the caller already read the stored GUID, so an empty one
     *                        is trusted instead of being looked up again (one query per list row)
     */
    public function __construct(string $photoType, int $id, ?string $guid = null, bool $guidKnown = false)
    {
        $this->photoType = $photoType;
        $this->id = $id;
        $this->guid = self::isGuid($guid) ? $guid : ($guidKnown ? null : self::lookUpGuid($photoType, $id));
        $this->findUploadedPhoto();
        $this->healLegacyPhoto();
    }

    /**
     * The GUID that names this record's photo files, once one exists. A record created
     * before the GUID columns has none until its photo is first touched.
     */
    public function getGuid(): ?string
    {
        return $this->guid;
    }

    /**
     * The one-time heal: a photo still stored under the legacy {id}.ext name is copied to the
     * record's GUID name, creating the GUID first when the record has none. The legacy file is
     * left in place on purpose: a backup or database from before the heal has no GUID for the
     * record, and it still finds its photo under the legacy name. The GUID name is preferred
     * once it exists, and delete() and upload remove both names. Records with no photo are
     * never written, and a schema from before the GUID columns cannot store a GUID yet, so the
     * legacy name simply keeps serving there.
     */
    private function healLegacyPhoto(): void
    {
        if (!$this->hasUploadedPhoto || $this->photoURI === null) {
            return;
        }
        $legacyPrefix = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $this->id . '.';
        if (!str_starts_with($this->photoURI, $legacyPrefix)) {
            // Already served from its GUID name.
            return;
        }
        if (self::$healsThisRequest >= self::MAX_HEALS_PER_REQUEST) {
            return;
        }
        self::$healsThisRequest++;
        if ($this->guid === null && $this->ensureGuid() === null) {
            return;
        }
        $this->adoptLegacyName();
    }

    /**
     * Create this record's GUID on the fly and store it. The write only lands while the
     * stored GUID is still empty, so two requests touching the same record at once cannot
     * mint two GUIDs: the request that loses the race reads back the winner's GUID.
     *
     * @return string|null the record's GUID, or null when none could be stored (a schema
     *                     from before the GUID columns, or a record that does not exist)
     */
    private function ensureGuid(): ?string
    {
        if ($this->guid !== null) {
            return $this->guid;
        }
        $columns = match ($this->photoType) {
            'Person' => ['person_per', 'per_ID', 'per_Guid'],
            'Family' => ['family_fam', 'fam_ID', 'fam_Guid'],
            default => null,
        };
        if ($columns === null) {
            return null;
        }
        [$table, $idColumn, $guidColumn] = $columns;

        $guid = Uuid::uuid4()->toString();
        try {
            $statement = Propel::getConnection()->prepare(
                "UPDATE `$table` SET `$guidColumn` = ? WHERE `$idColumn` = ? AND (`$guidColumn` IS NULL OR `$guidColumn` = '')"
            );
            $statement->execute([$guid, $this->id]);
            $stored = $statement->rowCount() === 1;
            $statement->closeCursor();
        } catch (\Throwable $e) {
            return null;
        }

        $this->guid = $stored ? $guid : self::lookUpGuid($this->photoType, $this->id);

        return $this->guid;
    }

    public static function isGuid(?string $guid): bool
    {
        return $guid !== null && preg_match(self::GUID_PATTERN, $guid) === 1;
    }

    private static function lookUpGuid(string $photoType, int $id): ?string
    {
        try {
            $guid = match ($photoType) {
                'Person' => PersonQuery::create()->filterById($id)->select('Guid')->findOne(),
                'Family' => FamilyQuery::create()->filterById($id)->select('Guid')->findOne(),
                default => null,
            };
        } catch (\Throwable $e) {
            // A schema from before the GUID columns (mid-upgrade) still finds legacy-named photos.
            return null;
        }

        return is_string($guid) && self::isGuid($guid) ? $guid : null;
    }

    /**
     * The file name stems to look for, GUID first, then the legacy record id.
     *
     * @return string[]
     */
    private function getBaseNames(): array
    {
        $dir = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/';
        $baseNames = $this->guid !== null ? [$dir . $this->guid] : [];
        $baseNames[] = $dir . $this->id;

        return $baseNames;
    }

    /**
     * Where a photo with this extension is stored for this record. An existing record
     * with no GUID yet gets one here, so storing a photo never falls back to the
     * legacy {id}.ext name.
     *
     * @throws \RuntimeException when the record has no GUID and none could be created
     *                           (for example, it does not exist)
     */
    public function getStoragePath(string $extension): string
    {
        if ($this->guid === null) {
            $this->ensureGuid();
        }
        if ($this->guid === null) {
            throw new \RuntimeException("No GUID for {$this->photoType} {$this->id}; cannot store a photo");
        }

        return SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $this->guid . '.' . strtolower($extension);
    }

    public static function getValidExtensions(): array
    {
        return ImageSupportUtils::ALLOWED_EXTENSIONS;
    }

    /**
     * Check if this entity has an uploaded photo
     */
    public function hasUploadedPhoto(): bool
    {
        return $this->hasUploadedPhoto;
    }

    /**
     * Look for an uploaded photo file (no remote or initials)
     */
    private function findUploadedPhoto(): void
    {
        $this->ensurePhotoDirsExist();

        foreach ($this->getBaseNames() as $baseName) {
            foreach (ImageSupportUtils::ALLOWED_EXTENSIONS as $ext) {
                $photoFile = $baseName . '.' . $ext;
                if (is_file($photoFile)) {
                    $this->photoURI = $photoFile;
                    $this->hasUploadedPhoto = true;
                    return;
                }
            }
        }

        // A legacy file whose extension is not lowercase (1.JPG, 1.PnG) is still this
        // record's photo; the heal stores it under a lowercase GUID name.
        $mixedCase = self::mixedCaseLegacyFile($this->photoType, $this->id);
        if ($mixedCase !== null) {
            $this->photoURI = $mixedCase;
            $this->hasUploadedPhoto = true;
            return;
        }

        // No uploaded photo found
        $this->hasUploadedPhoto = false;
        $this->photoURI = null;
    }

    /**
     * The legacy {id}.Ext file with a non-lowercase extension, or null. One directory read per
     * photo type per request, so lists do not scan the folder once per row.
     */
    private static function mixedCaseLegacyFile(string $photoType, int $id): ?string
    {
        if (!isset(self::$mixedCaseLegacy[$photoType])) {
            $dir = SystemURLs::getImagesRoot() . '/' . $photoType;
            $found = [];
            foreach (@scandir($dir) ?: [] as $entry) {
                if (preg_match('/^(\d+)\.([A-Za-z]+)$/', $entry, $match) === 1
                    && $match[2] !== strtolower($match[2])
                    && in_array(strtolower($match[2]), ImageSupportUtils::ALLOWED_EXTENSIONS, true)) {
                    $found[(int) $match[1]] ??= $dir . '/' . $entry;
                }
            }
            self::$mixedCaseLegacy[$photoType] = $found;
        }
        $file = self::$mixedCaseLegacy[$photoType][$id] ?? null;

        return $file !== null && is_file($file) ? $file : null;
    }

    /**
     * Ensure required photo directories exist
     */
    private function ensurePhotoDirsExist(): void
    {
        $imagesRoot = SystemURLs::getImagesRoot();
        $photoTypeDir = $imagesRoot . '/' . $this->photoType;
        
        if (!is_dir($imagesRoot)) {
            @mkdir($imagesRoot, 0755, true);
        }
        
        if (!is_dir($photoTypeDir)) {
            @mkdir($photoTypeDir, 0755, true);
        }
    }

    /**
     * Get photo bytes - only for uploaded photos
     * 
     * @throws \Exception if no uploaded photo exists
     */
    public function getPhotoBytes(): string
    {
        $this->healLegacyPhoto();
        if (!$this->hasUploadedPhoto || $this->photoURI === null || !is_file($this->photoURI)) {
            $this->findUploadedPhoto();
        }
        if (!$this->hasUploadedPhoto || $this->photoURI === null || !is_file($this->photoURI)) {
            throw new \Exception('No uploaded photo exists for this entity');
        }

        $content = file_get_contents($this->photoURI);
        if ($content === false) {
            throw new \Exception("Failed to read photo file: " . $this->photoURI);
        }

        return $content;
    }

    /**
     * A request found {id}.ext. Copy it to {guid}.ext, verified; the legacy file stays.
     */
    private function adoptLegacyName(): void
    {
        if ($this->adoptGuidName() === self::RENAME_MIGRATED) {
            LoggerUtils::getAppLogger()->info('Copied a legacy photo to its record GUID name', [
                'type' => $this->photoType,
                'id' => $this->id,
            ]);
        }
    }

    /**
     * Copies this record's photo from the legacy {id}.ext name to {guid}.ext and verifies the
     * copy's size and SHA-256 hash. The legacy file is never touched, so a failure, a rolled
     * back save, or a restore of a database from before the GUID existed all still find the
     * photo under its legacy name. Safe to call again on a photo that was already copied.
     *
     * @return string one of the RENAME_* constants (RENAME_MIGRATED means the copy was made)
     */
    public function adoptGuidName(): string
    {
        if ($this->guid === null) {
            return self::RENAME_NO_GUID;
        }
        if ($this->photoURI === null || !is_file($this->photoURI)) {
            return self::RENAME_NO_PHOTO;
        }

        $legacyPrefix = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $this->id . '.';
        if (!str_starts_with($this->photoURI, $legacyPrefix)) {
            return self::RENAME_ALREADY_MIGRATED;
        }

        $extension = pathinfo($this->photoURI, PATHINFO_EXTENSION);
        $outcome = $this->adoptLegacyFile($extension);
        if ($outcome === self::RENAME_MIGRATED || $outcome === self::RENAME_ALREADY_MIGRATED) {
            $this->photoURI = $this->getStoragePath($extension);
        }

        return $outcome;
    }

    public function adoptLegacyFile(string $extension): string
    {
        if (!in_array(strtolower($extension), ImageSupportUtils::ALLOWED_EXTENSIONS, true)) {
            return self::RENAME_FAILED;
        }
        $legacy = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $this->id . '.' . $extension;
        if (!is_file($legacy)) {
            return self::RENAME_NO_PHOTO;
        }

        $target = $this->getStoragePath($extension);
        $alreadyMigrated = is_file($target);
        if (!$alreadyMigrated && !$this->copyVerified($legacy, $target)) {
            return self::RENAME_FAILED;
        }
        if (!self::samePhotoBytes($legacy, $target)) {
            return self::RENAME_FAILED;
        }

        return $alreadyMigrated ? self::RENAME_ALREADY_MIGRATED : self::RENAME_MIGRATED;
    }

    private function copyVerified(string $source, string $target): bool
    {
        $temporary = $target . '.' . getmypid() . '.tmp';
        if (!copy($source, $temporary)) {
            @unlink($temporary);

            return false;
        }

        // Keep the photo's modified time: it is the cache-busting version in photo URLs (#8662),
        // so healing does not make every browser fetch the photo again.
        $modified = @filemtime($source);
        if ($modified !== false) {
            @touch($temporary, $modified);
        }

        // Publish the verified copy without replacing a GUID photo that appeared during the copy.
        $published = self::samePhotoBytes($source, $temporary) && self::publishCopy($temporary, $target);
        if (is_file($temporary)) {
            unlink($temporary);
        }

        return $published;
    }

    private static function publishCopy(string $temporary, string $target): bool
    {
        // Shared hosts can disable link(), and some filesystems have no hard links.
        if (function_exists('link') && @link($temporary, $target)) {
            return true;
        }

        return !file_exists($target) && rename($temporary, $target);
    }

    private static function samePhotoBytes(string $source, string $target): bool
    {
        if (!is_file($source) || !is_file($target) || filesize($source) !== filesize($target)) {
            return false;
        }

        $sourceHash = hash_file('sha256', $source);

        return $sourceHash !== false && $sourceHash === hash_file('sha256', $target);
    }

    public function getPhotoContentType(): ?string
    {
        if (!$this->hasUploadedPhoto || !$this->photoURI) {
            return null;
        }

        if (function_exists('finfo_open')) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $this->photoContentType = $finfo->file($this->photoURI);
        } else {
            // Fallback: derive from file extension (all new uploads are saved as .png)
            $ext = strtolower(pathinfo($this->photoURI, PATHINFO_EXTENSION));
            $this->photoContentType = ImageSupportUtils::getMimeTypeForExtension($ext);
        }

        return $this->photoContentType;
    }

    public function getPhotoURI(): ?string
    {
        return $this->photoURI;
    }

    /**
     * Return the last-modified timestamp of the uploaded photo file, or 0 if
     * no photo exists. Useful as a cache-busting version token for <img src>
     * so that re-uploading the same file URL produces a fresh browser fetch.
     * See #8662.
     */
    public function getPhotoModifiedTime(): int
    {
        if (!$this->hasUploadedPhoto || !$this->photoURI || !is_file($this->photoURI)) {
            return 0;
        }

        $mtime = @filemtime($this->photoURI);
        return $mtime === false ? 0 : $mtime;
    }

    /**
     * Save an uploaded image from base64 data
     */
    public function setImageFromBase64(string $base64): void
    {
        $this->ensurePhotoDirsExist();

        // Shared decode + MIME allow-list + upload-size validation (see ImageSupportUtils)
        $fileData = ImageSupportUtils::decodeBase64Image($base64);

        // Scale down to fit within PHOTO_WIDTH x PHOTO_HEIGHT, preserving aspect
        // ratio and alpha. Never upscales. Rejects sources over the decode
        // size limit before GD allocates anything.
        $resizedImage = ImageSupportUtils::createResizedImage($fileData, self::PHOTO_WIDTH, self::PHOTO_HEIGHT);

        $fileName = $this->getStoragePath('png');

        // Delete any existing photo first, under its GUID or legacy name
        $this->delete();

        // Save as PNG at standard dimensions; written to a temp file and
        // renamed into place so a reader never sees a partial file.
        ImageSupportUtils::savePngAtomically($resizedImage, $fileName);

        // Update state
        $this->photoURI = $fileName;
        $this->hasUploadedPhoto = true;
    }
    
    /**
     * Parse size string (e.g., "8M", "2G") to bytes
     */
    private function parseSize(string $size): int
    {
        $unit = strtolower(substr($size, -1));
        $value = (int)$size;
        
        switch ($unit) {
            case 'g':
                $value *= 1024;
                // fallthrough
            case 'm':
                $value *= 1024;
                // fallthrough
            case 'k':
                $value *= 1024;
        }
        
        return $value;
    }

    /**
     * Delete the uploaded photo under both its GUID and legacy id names (any case), and any legacy
     * remote/initials files
     */
    public function delete(): bool
    {
        // Delete main photo
        if ($this->photoURI && is_file($this->photoURI)) {
            unlink($this->photoURI);
        }

        // A half-migrated or lazily healed install can hold the photo under both names,
        // including more than one mixed-case extension (1.JPG and 1.Png) and a mixed-case
        // GUID name. Scan the directory so every matching stem is removed; leaving one
        // behind would let a later backup restore bring the deleted photo back (#12712).
        $dir = SystemURLs::getImagesRoot() . '/' . $this->photoType;
        $stems = $this->guid !== null ? [$this->guid, (string) $this->id] : [(string) $this->id];
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $stem = pathinfo($entry, PATHINFO_FILENAME);
                $ext = strtolower((string) pathinfo($entry, PATHINFO_EXTENSION));
                if (in_array($stem, $stems, true) && in_array($ext, ImageSupportUtils::ALLOWED_EXTENSIONS, true)) {
                    $candidate = $dir . '/' . $entry;
                    if (is_file($candidate)) {
                        unlink($candidate);
                    }
                }
            }
        }
        unset(self::$mixedCaseLegacy[$this->photoType][$this->id]);

        // Also clean up any legacy remote/initials files
        $baseName = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $this->id;
        $legacyPatterns = ['-remote.png', '-initials.png', '-remote.jpg', '-initials.jpg'];
        foreach ($legacyPatterns as $pattern) {
            $legacyFile = $baseName . $pattern;
            if (is_file($legacyFile)) {
                unlink($legacyFile);
            }
        }
        
        $this->photoURI = null;
        $this->hasUploadedPhoto = false;
        
        return true;
    }

    /**
     * Gives the uploaded photo to another record of the same type when that record has none,
     * then removes this record's photo files. Returns false, and removes nothing, when the
     * photo could not be moved.
     */
    public function moveTo(int $id): bool
    {
        $target = new self($this->photoType, $id);
        if ($this->photoURI !== null && !$target->hasUploadedPhoto()) {
            $extension = pathinfo($this->photoURI, PATHINFO_EXTENSION);
            try {
                $targetPath = $target->getStoragePath($extension);
            } catch (\RuntimeException $e) {
                return false;
            }
            if (!rename($this->photoURI, $targetPath)) {
                return false;
            }
        }

        return $this->delete();
    }

    /**
     * Refresh photo state (re-check for uploaded photo)
     */
    public function refresh(): void
    {
        $this->findUploadedPhoto();
    }

    // ========== Static Helper Methods for Avatar Info ==========

    /**
     * Get complete avatar info for a Person (single DB query)
     */
    private static function getPersonAvatarInfo(int $personId): array
    {
        $person = PersonQuery::create()->findOneById($personId);
        
        if ($person === null) {
            return [
                'initials' => '?',
                'email' => null,
            ];
        }
        
        $style = SystemConfig::getIntValue('iPersonInitialStyle');
        $email = $person->getEmail();
        
        return [
            'initials' => $person->getInitial($style),
            'email' => !empty($email) ? $email : null,
        ];
    }

    /**
     * Get complete avatar info for a Family (single DB query for family, possible additional for heads)
     */
    private static function getFamilyAvatarInfo(int $familyId): array
    {
        $family = FamilyQuery::create()->findOneById($familyId);
        
        if ($family === null) {
            return [
                'initials' => '?',
                'email' => null,
            ];
        }
        
        // Get initials from family name (first two characters)
        $name = trim($family->getName());
        // Handle edge cases: empty name, single character, special characters
        if ($name === '') {
            $initials = '?';
        } else {
            // Take up to 2 characters for better readability
            $initials = mb_strtoupper(mb_substr($name, 0, min(2, mb_strlen($name))));
        }
        
        $email = $family->getEmailRecipient()?->getEmail();

        return [
            'initials' => $initials,
            'email' => !empty($email) ? $email : null,
        ];
    }

    /**
     * Get complete avatar info for an entity (used by API)
     * Optimized to make minimal DB queries
     */
    public static function getAvatarInfo(string $entityType, int $entityId): array
    {
        $photo = new self($entityType, $entityId);
        
        // Get entity-specific info with single query per entity type
        $entityInfo = match ($entityType) {
            'Person' => self::getPersonAvatarInfo($entityId),
            'Family' => self::getFamilyAvatarInfo($entityId),
            default => ['initials' => '?', 'email' => null],
        };
        
        return [
            'hasPhoto' => $photo->hasUploadedPhoto(),
            'photoUrl' => null,
            'initials' => $entityInfo['initials'],
            'email' => $entityInfo['email'],
            'photoVersion' => $photo->getPhotoModifiedTime(),
        ];
    }
}
