<?php

namespace ChurchCRM\Utils;

class PhpRequirement
{
    // The standalone error page loads this before Composer on unsupported PHP versions.
    public static function fromManifest($composerFile = null)
    {
        if ($composerFile === null) {
            $composerFile = __DIR__ . '/../../composer.json';
        }

        if (!file_exists($composerFile)) {
            throw new \RuntimeException(
                "Cannot determine PHP system state: composer.json not found at {$composerFile}. "
                . "Unable to read required PHP version configuration."
            );
        }

        $json = @file_get_contents($composerFile);
        if ($json === false) {
            throw new \RuntimeException(
                "Cannot determine PHP system state: Unable to read composer.json at {$composerFile}. "
                . "Check file permissions or disk integrity."
            );
        }

        $composer = json_decode($json, true);
        if (!is_array($composer)) {
            throw new \RuntimeException(
                "Cannot determine PHP system state: composer.json at {$composerFile} is not valid JSON. "
                . "System configuration is corrupted."
            );
        }

        if (empty($composer['config']['platform']['php'])) {
            throw new \RuntimeException(
                "Cannot determine PHP system state: composer.json at {$composerFile} does not contain "
                . "'config.platform.php' configuration. System setup is incomplete or corrupted."
            );
        }

        return (string) $composer['config']['platform']['php'];
    }
}
