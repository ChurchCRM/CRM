<?php
use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

// Prepare variables for shared error partial
$code = 403;
$title = gettext('Permission Required');
$message = gettext('The page you tried to visit requires special permissions that your account does not currently have.');
$returnUrl = DashboardLandingService::urlFor(AuthenticationManager::getCurrentUser());
$returnText = gettext('Go to Dashboard');

// Add role callout as extra HTML when a role is present
$extraHtml = '';
if ($permissionDescription !== null) {
    $escaped = InputUtils::escapeHTML($permissionDescription);
    $extraHtml = "<div class=\"callout callout-warning text-start mt-3\">" .
                 "<h5><i class=\"fa-solid fa-key me-2\"></i> " . gettext('Required Permission') . "</h5>" .
                 "<p class=\"mb-0\"><strong>$escaped</strong></p>" .
                 "</div>";
}

require __DIR__ . '/error-page.php';

require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
