<?php

namespace ChurchCRM\dto;

use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\ImageSupportUtils;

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

    private string $photoType;
    private int $id;
    private ?string $photoURI = null;
    private ?string $photoContentType = null;
    private bool $hasUploadedPhoto = false;

    /** @var list<array{0: string, 1: string}>|null backup path, original path */
    private ?array $stagedBackups = null;

    private ?string $stagedDest = null;

    public function __construct(string $photoType, int $id)
    {
        $this->photoType = $photoType;
        $this->id = $id;
        $this->findUploadedPhoto();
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
        
        $baseName = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $this->id;

        foreach (ImageSupportUtils::ALLOWED_EXTENSIONS as $ext) {
            $photoFile = $baseName . '.' . $ext;
            if (is_file($photoFile)) {
                $this->photoURI = $photoFile;
                $this->hasUploadedPhoto = true;
                return;
            }
        }
        
        // No uploaded photo found
        $this->hasUploadedPhoto = false;
        $this->photoURI = null;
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
        if (!$this->hasUploadedPhoto || !$this->photoURI) {
            throw new \Exception('No uploaded photo exists for this entity');
        }
        
        if (!file_exists($this->photoURI)) {
            throw new \Exception("Photo file not found: " . $this->photoURI);
        }
        
        $content = file_get_contents($this->photoURI);
        if ($content === false) {
            throw new \Exception("Failed to read photo file: " . $this->photoURI);
        }

        return $content;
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

        // Delete any existing photo first
        $this->delete();

        // Save as PNG at standard dimensions; written to a temp file and
        // renamed into place so a reader never sees a partial file.
        $fileName = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $this->id . '.png';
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
     * Delete the uploaded photo and any legacy remote/initials files
     */
    public function delete(): bool
    {
        // Delete main photo
        if ($this->photoURI && is_file($this->photoURI)) {
            unlink($this->photoURI);
        }
        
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
        if ($this->photoURI !== null && !(new self($this->photoType, $id))->hasUploadedPhoto()) {
            $extension = strtolower(pathinfo($this->photoURI, PATHINFO_EXTENSION));
            if (!rename($this->photoURI, SystemURLs::getImagesRoot() . '/' . $this->photoType . '/' . $id . '.' . $extension)) {
                return false;
            }
        }

        return $this->delete();
    }

    /**
     * Copies this photo onto another record, setting aside a photo that record already has.
     * The source file stays. restoreStagedCopy() undoes the copy; discardStagedBackup()
     * drops the photo that was set aside once the copy should be kept.
     */
    public function stageCopyOnto(int $id): bool
    {
        if ($this->photoURI === null || !is_file($this->photoURI)) {
            return false;
        }

        $this->ensurePhotoDirsExist();
        $extension = strtolower(pathinfo($this->photoURI, PATHINFO_EXTENSION));
        $directory = SystemURLs::getImagesRoot() . '/' . $this->photoType . '/';
        $dest = $directory . $id . '.' . $extension;
        $backups = [];
        foreach (self::getValidExtensions() as $ext) {
            $existing = $directory . $id . '.' . $ext;
            if (!is_file($existing)) {
                continue;
            }
            $backup = $existing . '.merge-bak';
            if (!@rename($existing, $backup)) {
                $this->restoreBackupList($backups);

                return false;
            }
            $backups[] = [$backup, $existing];
        }
        if (!@copy($this->photoURI, $dest)) {
            $this->restoreBackupList($backups);

            return false;
        }

        $this->stagedBackups = $backups;
        $this->stagedDest = $dest;

        return true;
    }

    public function restoreStagedCopy(): void
    {
        if ($this->stagedDest !== null && is_file($this->stagedDest)) {
            @unlink($this->stagedDest);
        }
        $this->restoreBackupList($this->stagedBackups ?? []);
        $this->stagedBackups = null;
        $this->stagedDest = null;
    }

    public function discardStagedBackup(): void
    {
        foreach ($this->stagedBackups ?? [] as [$backup]) {
            if (is_file($backup)) {
                @unlink($backup);
            }
        }
        $this->stagedBackups = null;
        $this->stagedDest = null;
    }

    /**
     * @param list<array{0: string, 1: string}> $backups
     */
    private function restoreBackupList(array $backups): void
    {
        foreach ($backups as [$backup, $original]) {
            if (is_file($backup)) {
                @rename($backup, $original);
            }
        }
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
