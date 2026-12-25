<?php

require_once __DIR__ . '/Include/Config.php';
require_once __DIR__ . '/Include/PageInit.php';

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\RedirectUtils;

// Security: the same Finance gate the old picker page used. The
// Finance routes the redirect lands on carry it too.
AuthenticationManager::redirectHomeIfFalse(AuthenticationManager::getCurrentUser()->isFinanceEnabled(), 'Finance');

// Bookmark compatibility (#12613): the Financial Reports picker was
// removed in #12592; its only report, Zero Givers, already had its
// own Finance route. Keep old GET links working: the picker link
// goes to the current Financial Reports page, and a Zero Givers
// link goes straight to that report, keeping its date and
// letterhead choices (the names the new page reads).
$sReportType = '';
if (array_key_exists('ReportType', $_GET)) {
    $sReportType = InputUtils::sanitizeText($_GET['ReportType']);
}

if ($sReportType === 'Zero Givers') {
    $forward = [];
    foreach (['DateStart', 'DateEnd', 'letterhead'] as $key) {
        if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
            $forward[$key] = $_GET[$key];
        }
    }
    $query = http_build_query($forward);
    RedirectUtils::redirect('finance/reports/zero-givers' . ($query !== '' ? '?' . $query : ''));
}

RedirectUtils::redirect('finance/reports');
