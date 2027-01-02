<?php

/*
 * Sends the security headers for an HTML page: Content-Security-Policy, X-Frame-Options,
 * X-Content-Type-Options, Referrer-Policy and HSTS over HTTPS. The policy is built by
 * ChurchCRM\Utils\ContentSecurityPolicy; plugins add origins through `cspOrigins` in plugin.json.
 * Violations are reported to /api/public/csp-report.
 *
 * Opt-in for embeddable public pages (e.g. the external calendar route):
 * Set  $allowFraming = true;  in the template BEFORE requiring
 * HeaderNotLoggedIn.php (which in turn requires this file). When set,
 * X-Frame-Options is omitted and frame-ancestors is set to the value of
 * the sCalendarEmbedOrigins system setting (default "*", any origin) so
 * the page can be embedded in a third-party <iframe>. All other
 * clickjacking protections remain in force for every other route.
 */

use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\ContentSecurityPolicy;

PluginManager::init(SystemURLs::getDocumentRoot() . '/plugins');
ContentSecurityPolicy::send(!empty($allowFraming));
