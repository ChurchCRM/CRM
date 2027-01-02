<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\SystemURLs;

class RedirectUtils
{
    /**
     * Convert a relative URL into an absolute URL and redirect the browser there.
     *
     * @throws \Exception
     */
    public static function redirect(string $sRelativeURL): never
    {
        if (!str_starts_with($sRelativeURL, '/')) {
            $sRelativeURL = '/' . $sRelativeURL;
        }
        if (substr($sRelativeURL, 0, strlen(SystemURLs::getRootPath())) != SystemURLs::getRootPath()) {
            $finalLocation = SystemURLs::getRootPath() . $sRelativeURL;
        } else {
            $finalLocation = $sRelativeURL;
        }
        header('Location: ' . $finalLocation);
        exit;
    }

    /**
     * True when a person opened this page, false for a background request (fetch, XHR)
     * that would follow a redirect without showing it.
     */
    public static function isPageNavigation(): bool
    {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
            return false;
        }

        return ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate') === 'navigate';
    }

    public static function absoluteRedirect(string $sTargetURL): never
    {
        header('Location: ' . $sTargetURL);
        exit;
    }

    public static function securityRedirect(string $missingRole): never
    {
        LoggerUtils::getAppLogger()->warning('Security redirect: the user lacks a role', ['role' => $missingRole]);
        self::redirect('system/access-denied?role=' . urlencode($missingRole));
    }

    /**
     * Gets and validates the 'linkBack' parameter from the request.
     *
     * This is a convenience method that combines:
     * - Getting the linkBack parameter from $_GET
     * - Applying InputUtils filtering
     * - Validating for open redirect attacks
     * - Returning a fallback if empty/invalid
     *
     * @param string $fallback The fallback URL if validation fails (default: 'people/dashboard')
     *
     * @return string A safe URL for redirection
     */
    public static function getLinkBackFromRequest(string $fallback = 'people/dashboard'): string
    {
        // Get the raw value first to check for control characters before strip_tags removes them
        $rawLinkBack = $_GET['linkBack'] ?? '';
        
        // Check for control characters in the raw value (before filtering strips them)
        // This catches null bytes, CRLF injection, etc.
        if ($rawLinkBack !== '' && preg_match('/[\x00-\x1F\x7F]/', $rawLinkBack)) {
            LoggerUtils::getAppLogger()->warning('Rejected linkBack with control characters before filtering', ['rawValue' => bin2hex($rawLinkBack)]);
            return $fallback;
        }
        
        return self::validateRedirectUrl(InputUtils::sanitizeText($rawLinkBack), $fallback);
    }

    /**
     * Strips the application root path from a URI and validates it as a safe redirect target.
     *
     * Use this when capturing a raw server URI (e.g. $_SERVER['REQUEST_URI'] or a PSR-7 path)
     * to store as a post-login return URL.  The root path is removed so the result can be passed
     * directly to RedirectUtils::redirect().
     *
     * @param string $uri     The full request URI (absolute-path, may include query string)
     * @param string $fallback Returned unchanged when the stripped path fails validation (default: '')
     *
     * @return string A root-relative path safe for redirect, or $fallback
     */
    public static function stripAndValidatePath(string $uri, string $fallback = ''): string
    {
        // Split path and query before stripping to avoid matching the root path inside a query string.
        $path  = parse_url($uri, PHP_URL_PATH) ?? '';
        $query = parse_url($uri, PHP_URL_QUERY) ?? '';

        $rootPath = SystemURLs::getRootPath();
        if ($rootPath !== '' && ($path === $rootPath || str_starts_with($path, $rootPath . '/'))) {
            $path = substr($path, strlen($rootPath));
        }

        // Reconstruct and validate the stripped URI.
        $stripped = $query !== '' ? $path . '?' . $query : $path;

        return self::validateRedirectUrl($stripped, $fallback);
    }

    /**
     * Validates and sanitizes a redirect URL to prevent open redirect attacks.
     *
     * This method ensures the URL is safe for redirection by:
     * - Rejecting URLs with protocol schemes (http://, https://, javascript:, etc.)
     * - Rejecting protocol-relative URLs (//example.com)
     * - Rejecting URLs with encoded characters that could bypass validation
     * - Rejecting URLs containing line breaks or null bytes
     * - Returning a fallback URL if the input is invalid
     *
     * @param string $url The URL to validate
     * @param string $fallback The fallback URL if validation fails (default: 'people/dashboard')
     *
     * @return string A safe URL for redirection
     */
    public static function validateRedirectUrl(string $url, string $fallback = 'people/dashboard'): string
    {
        // Trim whitespace
        $url = trim($url);

        // Empty URL - return fallback
        if ($url === '') {
            return $fallback;
        }

        // Decode URL to catch encoded attacks
        $decodedUrl = urldecode($url);

        // Check for all ASCII control characters (0x00-0x1F) and DEL (0x7F) in both original and decoded
        // This catches null bytes, line breaks, tabs, and control chars in encoded form (%00, %0d, etc.)
        // Note: The raw check in getLinkBackFromRequest() catches them before strip_tags removes them
        if (preg_match('/[\x00-\x1F\x7F]/', $url) || preg_match('/[\x00-\x1F\x7F]/', $decodedUrl)) {
            LoggerUtils::getAppLogger()->warning('Rejected redirect URL containing control characters', ['url' => $url]);

            return $fallback;
        }

        // Check for protocol schemes (case-insensitive)
        // This catches http://, https://, javascript:, data:, vbscript:, etc.
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/i', $decodedUrl)) {
            LoggerUtils::getAppLogger()->warning('Rejected redirect URL with protocol scheme', ['url' => $url]);

            return $fallback;
        }

        // Check for protocol-relative URLs (//example.com); browsers also treat /\ and \/ the same way
        if (preg_match('#^[/\\\\]{2}#', $decodedUrl)) {
            LoggerUtils::getAppLogger()->warning('Rejected protocol-relative redirect URL', ['url' => $url]);

            return $fallback;
        }

        // Check for backslash-based URLs that could be interpreted as protocol-relative
        // Some browsers interpret \\ the same as //
        if (preg_match('#^\\\\#', $decodedUrl)) {
            LoggerUtils::getAppLogger()->warning('Rejected backslash redirect URL', ['url' => $url]);

            return $fallback;
        }

        // URL is safe - return the original (not decoded) URL
        return $url;
    }

    /**
     * Escapes a validated redirect URL for safe output in HTML/JavaScript.
     *
     * This method validates the URL and then escapes it for output.
     * Use this when outputting URLs in onclick handlers or similar contexts.
     *
     * @param string $url The URL to validate and escape
     * @param string $fallback The fallback URL if validation fails
     *
     * @return string An escaped, safe URL for HTML/JavaScript output
     */
    public static function escapeRedirectUrl(string $url, string $fallback = 'people/dashboard'): string
    {
        $safeUrl = self::validateRedirectUrl($url, $fallback);

        return InputUtils::escapeAttribute($safeUrl);
    }
}
