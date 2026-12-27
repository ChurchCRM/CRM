<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\Photo;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\FileSystemUtils;
use ChurchCRM\Utils\ImageSupportUtils;
use ChurchCRM\Utils\LoggerUtils;
use FilesystemIterator;
use Propel\Runtime\Exception\ExceptionInterface;
use Propel\Runtime\Propel;
use UnexpectedValueException;

final class PhotoStorageService
{
    /**
     * Empties the person and family photo folders, including the lowercase ones older versions wrote.
     * The folders and their dotfiles stay: .htaccess blocks direct access, and a folder can be a mount or a symlink.
     */
    public static function deleteAll(): void
    {
        $logger = LoggerUtils::getAppLogger();

        foreach (['Person', 'person', 'Family', 'family'] as $name) {
            $directory = SystemURLs::getImagesRoot() . '/' . $name;
            if (is_link($directory) && !is_dir($directory)) {
                if (!@unlink($directory)) {
                    $logger->warning('Could not delete dangling photo folder symlink', ['folder' => $name]);
                    continue;
                }
                if (in_array($name, ['Person', 'Family'], true)) {
                    if (!is_dir($directory) && !@mkdir($directory, 0755, true)) {
                        $logger->warning('Could not recreate photo folder', ['folder' => $name]);
                    } elseif (is_dir($directory) && !file_exists($directory . '/.htaccess') && @file_put_contents($directory . '/.htaccess', "Require all denied\n") === false) {
                        $logger->warning('Could not restore photo folder .htaccess', ['folder' => $name]);
                    }
                }
                continue;
            }
            foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $entry) {
                if (str_starts_with($entry, '.')) {
                    continue;
                }
                $path = $directory . '/' . $entry;
                if (is_dir($path) && !is_link($path)) {
                    FileSystemUtils::recursiveRemoveDirectory($path);
                } elseif (!@unlink($path)) {
                    $logger->warning('Could not delete a photo', ['file' => $name . '/' . $entry]);
                }
            }
        }
        $logger->info('Cleared the person and family photo folders');
    }

    public static function removeUnreferencedGuidPhotos(): void
    {
        $logger = LoggerUtils::getAppLogger();

        foreach (['Person' => PersonQuery::create(), 'Family' => FamilyQuery::create()] as $type => $query) {
            $directory = SystemURLs::getImagesRoot() . '/' . $type;
            if (!is_dir($directory)) {
                continue;
            }

            try {
                // List files first so a photo created during the GUID query stays out of the sweep.
                $filesByGuid = [];
                foreach (new FilesystemIterator($directory) as $entry) {
                    $extension = $entry->getExtension();
                    $guid = $entry->getBasename('.' . $extension);
                    if (Photo::isGuid($guid) && ImageSupportUtils::isAllowedExtension($extension) && !$entry->isLink() && $entry->isFile()) {
                        $filesByGuid[strtolower($guid)][] = $entry->getPathname();
                    }
                }
                if ($filesByGuid === []) {
                    continue;
                }

                foreach ($query->select('Guid')->find(Propel::getConnection()) as $guid) {
                    if ($guid !== null) {
                        unset($filesByGuid[strtolower($guid)]);
                    }
                }
            } catch (ExceptionInterface | UnexpectedValueException $e) {
                // Older backups can restore a schema without the GUID column.
                $logger->warning('Could not reconcile photos after SQL-only restore', ['type' => $type, 'exception' => $e]);
                continue;
            }

            foreach ($filesByGuid as $files) {
                foreach ($files as $path) {
                    $context = ['type' => $type, 'file' => basename($path)];
                    if (@unlink($path)) {
                        $logger->info('Removed an unreferenced photo after SQL-only restore', $context);
                    } else {
                        $logger->warning('Could not remove an unreferenced photo after SQL-only restore', $context);
                    }
                }
            }
        }
    }
}
