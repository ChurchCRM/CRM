<?php
// This is a hard blocking error - application cannot continue
http_response_code(503);

require_once __DIR__ . '/template.php';
standaloneReportInstallFailure('php_unsupported');

$errorRootPath = isset($errorRootPath) ? $errorRootPath : standaloneRootPath();

// Get required PHP version from composer.json (at root)
$requiredPhpVersion = '8.4';
if (file_exists(__DIR__ . '/../../composer.json')) {
    $composer = json_decode(@file_get_contents(__DIR__ . '/../../composer.json'), true);
    if (is_array($composer) && !empty($composer['config']['platform']['php'])) {
        $requiredPhpVersion = $composer['config']['platform']['php'];
    }
}
$currentVersion = phpversion();

// Build custom sections for this error
$customSections = "### PHP Version Mismatch (HARD ERROR)\n\n";
$customSections .= "- **Current:** `" . htmlspecialchars($currentVersion) . "`\n";
$customSections .= "- **Required:** `PHP " . htmlspecialchars($requiredPhpVersion) . "`\n\n";
$customSections .= "**Severity:** Hard blocking error - Application cannot run.\n\n";
$customSections .= "Contact your hosting provider and request an immediate upgrade.";

$issueBody = buildGitHubIssueBody('PHP Version Not Supported (Hard Error)', $customSections);

$content = '<p class="text-secondary">' . gettext('Your web server runs a PHP version that ChurchCRM does not support, so ChurchCRM cannot start.') . '</p>'
    . '<div class="alert alert-danger border-2 mt-3">'
    . '<strong>' . gettext('Current PHP version:') . '</strong> <code>' . htmlspecialchars($currentVersion) . '</code><br>'
    . '<strong>' . gettext('Required PHP version:') . '</strong> <code>PHP ' . htmlspecialchars($requiredPhpVersion) . '+</code>'
    . '</div>'
    . '<p class="text-secondary small mt-3">' . sprintf(gettext('Ask your web host to switch this site to PHP %s or later. If you manage the server yourself, upgrade PHP.'), htmlspecialchars($requiredPhpVersion)) . '</p>';

renderErrorPage($errorRootPath, gettext('PHP Version Not Supported'), '❌', 'danger', $content, $issueBody);
