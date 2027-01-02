<?php

// Incomplete upload — vendor/autoload.php is missing.
// Standalone page with no autoloader or Config.php dependency.
http_response_code(503);
header('Cache-Control: no-store');

$hasGettext = function_exists('gettext');
$title = $hasGettext ? gettext('Incomplete Upload') : 'Incomplete Upload';
$summary = $hasGettext
    ? gettext('ChurchCRM cannot start because its required program files (the vendor folder) are missing.')
    : 'ChurchCRM cannot start because its required program files (the vendor folder) are missing.';
$nextStep = $hasGettext
    ? gettext('Upload the complete ChurchCRM release package again (or ask your web host to finish extracting it), then reload this page.')
    : 'Upload the complete ChurchCRM release package again (or ask your web host to finish extracting it), then reload this page.';

$requestPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
if (str_contains($requestPath, '/api/') || str_contains($accept, 'application/json')) {
    header('Content-Type: application/json');
    echo json_encode([
        'error' => $summary,
        'code' => 503,
        'hint' => $nextStep,
    ]);
    exit;
}

require_once __DIR__ . '/template.php';

$errorRootPath = isset($errorRootPath) ? $errorRootPath : standaloneRootPath();

$content = '<p role="alert" class="text-danger">' . standaloneEscape($summary) . '</p>'
    . '<div class="alert alert-warning border-2 mt-3">'
    . standaloneEscape($nextStep)
    . '</div>';

if (function_exists('standaloneReportInstallFailure')) {
    standaloneReportInstallFailure('missing_vendor');
}

$issueBody = buildGitHubIssueBody(
    'Incomplete Upload (Missing vendor folder)',
    "### Cause\n\n`vendor/autoload.php` was not found."
);

renderErrorPage($errorRootPath, $title, '📦', 'danger', $content, $issueBody);
