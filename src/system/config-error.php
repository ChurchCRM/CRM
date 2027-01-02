<?php
// This is a hard blocking error - application cannot continue without valid configuration
http_response_code(503);

require_once __DIR__ . '/template.php';
standaloneActivateLocale();

$errorRootPath = isset($errorRootPath) ? $errorRootPath : standaloneRootPath();

$guideLink = '<a href="https://docs.churchcrm.io/installation/database-setup-troubleshooting?utm_source=churchcrm_app&amp;utm_medium=product&amp;utm_campaign=in_app_links&amp;utm_content=config_error_help#configuration-error" target="_blank" rel="noopener noreferrer">'
    . standaloneEscape(gettext('database setup troubleshooting guide'))
    . '</a>';
$guideSentence = sprintf(gettext('The %s covers the configuration checks.'), $guideLink);

$issueBody = buildGitHubIssueBody('Configuration Error');

$content = '<p class="text-secondary">' . standaloneEscape(gettext('ChurchCRM could not read its configuration file.')) . '</p>'
    . '<div class="alert alert-warning border-2 mt-3">'
    . standaloneEscape(gettext('Check that Include/Config.php exists and was not changed by hand. If this is a new install, open the setup wizard instead.'))
    . '</div>'
    . '<p class="text-secondary small mt-3">' . $guideSentence . '</p>';

renderErrorPage($errorRootPath, gettext('Configuration Error'), '⚙️', 'danger', $content, $issueBody);
