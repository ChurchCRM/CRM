<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\Photo;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\ImageSupportUtils;
use ChurchCRM\Utils\LoggerUtils;
use FilesystemIterator;
use Propel\Runtime\Exception\ExceptionInterface;
use Propel\Runtime\Propel;
use UnexpectedValueException;

final class PhotoStorageService
{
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
