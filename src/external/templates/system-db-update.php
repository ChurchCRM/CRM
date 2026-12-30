<?php
/**
 * Version mismatch page on the shared standalone error layout.
 *
 * Shown when:
 *  1. The database server is older than ChurchCRM can install or upgrade
 *  2. The DB version is newer than the installed software (downgrade detected)
 *  3. An automatic database upgrade failed (error from Bootstrapper)
 *  4. A restored backup failed its upgrade and the previous data was put back
 */
use ChurchCRM\Utils\InputUtils;

require_once dirname(__DIR__, 2) . '/errors/template.php';

$showVersions = !empty($showVersions);
$versionRows = $showVersions
    ? '<table class="table table-sm table-borderless mb-0"><tbody>'
        . '<tr><th scope="row">' . InputUtils::escapeHTML(gettext('Current DB Version')) . '</th><td><code>' . InputUtils::escapeHTML($dbVersion) . '</code></td></tr>'
        . '<tr><th scope="row">' . InputUtils::escapeHTML(!empty($errorMessage) ? gettext('Current Software Version') : gettext('Installed Software Version')) . '</th><td><code>' . InputUtils::escapeHTML($softwareVersion) . '</code></td></tr>'
        . '</tbody></table>'
    : '';

if (!empty($blockedMessage)) {
    $title = gettext('Database below the minimum');
    $content = '';
    if ($showVersions && $dbVersion !== '') {
        $content .= $versionRows;
    }
    $content .= '<div class="alert alert-danger mt-3 mb-0" id="db-version-block" role="alert">'
        . InputUtils::escapeHTML($blockedMessage) . '</div>';
    $variant = 'danger';
    $icon = '🛑';
    $issueSections = $showVersions
        ? "### Database below the minimum\n\nChurchCRM stopped before changing the database.\n\n" . $blockedMessage
        : "### Database below the minimum\n\nChurchCRM stopped before changing the database.";
} elseif (!empty($restoreUndone)) {
    $title = gettext('Restore Undone');
    $failedUpgrade = $showVersions
        ? sprintf(gettext('The backup loaded, but upgrading it to ChurchCRM %s failed.'), $softwareVersion)
        : gettext('The backup loaded, but upgrading it to this version of ChurchCRM failed.');
    $content = '<div class="alert alert-warning mb-0" id="db-restore-undone" role="alert">'
        . InputUtils::escapeHTML($failedUpgrade)
        . ' ' . InputUtils::escapeHTML(gettext('Your previous data was put back, so ChurchCRM works as before.'))
        . '</div>';
    $variant = 'warning';
    $icon = '↩️';
    $issueSections = $showVersions
        ? "### Restore Undone\n\nThe restored backup failed its upgrade to ChurchCRM " . $softwareVersion . '; the previous data was put back.'
        : "### Restore Undone\n\nThe restored backup failed its upgrade; the previous data was put back.";
} elseif (!empty($errorMessage)) {
    $title = gettext('Database Upgrade Failed');
    $lead = gettext('An automatic database upgrade was attempted but failed. Please review the error below and contact your system administrator.');
    $content = '<p class="text-secondary">' . InputUtils::escapeHTML($lead) . '</p>'
        . $versionRows
        . '<div class="alert alert-danger mt-3 mb-0" role="alert">' . InputUtils::escapeHTML($errorMessage) . '</div>';
    if (!empty($databaseNotice)) {
        $content .= '<div class="alert alert-warning mt-3 mb-0" role="alert">' . InputUtils::escapeHTML($databaseNotice) . '</div>';
    }
    $variant = 'danger';
    $icon = '❌';
    $issueSections = "### Database Upgrade Failed\n\n```\n" . str_replace(["\r", "\n", '`'], [' ', ' ', "'"], (string) $errorMessage) . "\n```";
} else {
    $title = gettext('Software Update Required');
    $lead = gettext('Your database version is newer than the installed software. This usually means the software was rolled back to an older version. Please upgrade ChurchCRM to match your database.');
    $alertText = $showVersions
        ? InputUtils::escapeHTML(gettext('Please upgrade ChurchCRM to version')) . ' <strong>' . InputUtils::escapeHTML($dbVersion) . '</strong> ' . InputUtils::escapeHTML(gettext('or later to continue.'))
        : InputUtils::escapeHTML(gettext('Please upgrade ChurchCRM to match your database version to continue.'));
    $content = '<p class="text-secondary">' . InputUtils::escapeHTML($lead) . '</p>'
        . $versionRows
        . '<div class="alert alert-warning mt-3 mb-0" role="alert">' . $alertText . '</div>';
    $variant = 'warning';
    $icon = '⚠️';
    $issueSections = $showVersions
        ? "### Software Update Required\n\n- **Database version:** `" . $dbVersion . "`\n- **Software version:** `" . $softwareVersion . "`"
        : "### Software Update Required\n\nChurchCRM could not start because the database version is newer than the installed software.";
}

renderErrorPage($sRootPath, $title, $icon, $variant, $content, buildGitHubIssueBody($title, $issueSections, $showVersions));
