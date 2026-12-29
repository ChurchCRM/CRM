<?php

use ChurchCRM\dto\ChurchCRMRelease;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Remote\CentralServices;
use ChurchCRM\Utils\InstallCache;

$root = dirname(__DIR__, 2) . '/src';
require "$root/ChurchCRM/dto/ChurchCRMRelease.php";
require "$root/ChurchCRM/dto/SystemURLs.php";
require "$root/ChurchCRM/Remote/CentralServices.php";
require "$root/ChurchCRM/Utils/InstallCache.php";

SystemURLs::init('', [], $root);
$cache = "$root/Include/cache";
$files = ["$cache/releases.ser", "$cache/release-summary.php"];
$backup = "$cache/cypress-release-summary-backup";
$mode = $argv[1] ?? '';

if ($mode === 'restore') {
    if (is_dir($backup)) {
        foreach ($files as $file) {
            $saved = "$backup/" . basename($file);
            if (!is_file($saved) && !is_file($saved . '.missing')) {
                continue;
            }
            if (is_file($file)) {
                unlink($file);
            }
            if (is_file($saved)) {
                rename($saved, $file);
            } else {
                unlink($saved . '.missing');
            }
        }
        rmdir($backup);
    }
    return;
}

if ($mode === 'plain') {
    if (!mkdir($backup, 0700, true)) {
        throw new RuntimeException('Could not back up the release caches');
    }
    foreach ($files as $file) {
        $saved = "$backup/" . basename($file);
        $backedUp = is_file($file) ? rename($file, $saved) : touch($saved . '.missing');
        if (!$backedUp) {
            throw new RuntimeException('Could not back up ' . basename($file));
        }
    }
    file_put_contents($files[0], serialize([new ChurchCRMRelease(['name' => '99.0.1'])]), LOCK_EX);
    // Seed an empty, unexpired summary cache too: signing in refreshes a
    // missing summary from the live feed, which would change the notice
    // text and link the specs assert on. Restore puts the real caches back.
    InstallCache::put('release-summary', [], 3600, CentralServices::RELEASE_SUMMARY_URL);
    chmod($files[1], 0644);
    return;
}

if ($mode === 'current') {
    if (!is_dir($backup)) {
        throw new RuntimeException('Set up the plain update notice fixture first');
    }
    // Seed the cache with the installed version: no update is available.
    $composer = json_decode((string) file_get_contents("$root/composer.json"), true, 512, JSON_THROW_ON_ERROR);
    file_put_contents($files[0], serialize([new ChurchCRMRelease(['name' => $composer['version']])]), LOCK_EX);
    return;
}

if ($mode !== 'summary' || !is_dir($backup)) {
    throw new RuntimeException('Set up the plain update notice fixture first');
}

InstallCache::put('release-summary', [
    [
        'version' => '99.0.1',
        'date' => '2026-12-13',
        'security' => false,
        'headlines' => ['Preview giving statements', 'Find families faster'],
    ],
    [
        'version' => '99.0.0',
        'date' => '2026-12-12',
        'security' => true,
        'headlines' => ['Safer staff sign-in', 'Clearer check-in'],
    ],
], 300, CentralServices::RELEASE_SUMMARY_URL);
chmod($files[1], 0644);
