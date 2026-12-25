<?php

require_once __DIR__ . '/Include/Config.php';
require_once __DIR__ . '/Include/PageInit.php';

use ChurchCRM\Utils\RedirectUtils;

// Bookmark compatibility (#12613): Directory Reports moved to
// People Reports -> People Directory in #12592, and this page was
// removed. Keep old GET links working by sending them to the new
// page. PageInit above keeps the sign-in requirement, and the new
// page's own staff middleware keeps its permission check.
// The query string is forwarded unchanged: the new page handles
// cartdir (the cart directory) and resetDirectoryOptions itself.
$query = $_SERVER['QUERY_STRING'] ?? '';
RedirectUtils::redirect('people/reports/directory' . ($query !== '' ? '?' . $query : ''));
