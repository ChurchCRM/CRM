<?php

namespace ChurchCRM\Authentication\WebAuthn;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\RequestUtils;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The site a passkey is bound to. The relying-party id is the host of the
 * site address in Config.php, which must be a host name served over HTTPS
 * (or localhost, which browsers treat as secure). Member and staff passkeys
 * share this check so the two ceremonies cannot drift apart.
 */
final class PasskeyRelyingParty
{
    public const ISSUE_NO_HOST = 'no-host';
    public const ISSUE_IP = 'ip';
    public const ISSUE_NOT_HTTPS = 'not-https';
    public const ISSUE_WRONG_HOST = 'wrong-host';
    public const ISSUE_INSECURE = 'insecure';

    public static function rpId(): string
    {
        return strtolower((string) (parse_url((string) SystemURLs::getURL(), PHP_URL_HOST) ?? ''));
    }

    public static function addressIssue(): ?string
    {
        $parts = parse_url((string) SystemURLs::getURL());
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return self::ISSUE_NO_HOST;
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return self::ISSUE_IP;
        }
        if (($parts['scheme'] ?? '') !== 'https' && $host !== 'localhost') {
            return self::ISSUE_NOT_HTTPS;
        }

        return null;
    }

    public static function requestIssue(ServerRequestInterface $request): ?string
    {
        $address = self::addressIssue();
        if ($address !== null) {
            return $address;
        }
        $rpId = self::rpId();
        if (strtolower($request->getUri()->getHost()) !== $rpId) {
            return self::ISSUE_WRONG_HOST;
        }
        if ($rpId !== 'localhost' && !self::requestIsHttps($request)) {
            return self::ISSUE_INSECURE;
        }

        return null;
    }

    /**
     * Staff availability uses the public host and port the browser sent.
     * A reverse proxy's backend port is not that port. Member Portal
     * availability keeps requestIssue(), which does not compare ports.
     */
    public static function requestOriginMatchesSite(ServerRequestInterface $request): bool
    {
        $origin = self::publicRequestOrigin($request);

        return $origin !== null && self::acceptsOrigin($origin);
    }

    /**
     * Staff passkeys match the site address in Config.php: scheme, host, and
     * port. The port comes from that address, not from the request. https
     * defaults to 443 and http to 80.
     *
     * Member Portal passkeys pass $strictPort false. A reverse proxy may
     * publish a different public port than Config.php, and the portal
     * availability check does not compare ports.
     */
    public static function acceptsOrigin(string $origin, bool $strictPort = true): bool
    {
        if (!$strictPort) {
            return self::originMatchesHost($origin, self::rpId());
        }
        $configured = self::normalizeOrigin((string) SystemURLs::getURL(), false);

        return $configured !== null && self::originsMatch($origin, $configured);
    }

    /** Same HTTPS host, any port. HTTP is accepted only for localhost. */
    public static function originMatchesHost(string $origin, string $rpId): bool
    {
        $parts = parse_url($origin);
        if (!is_array($parts) || isset($parts['path']) || isset($parts['user']) || isset($parts['query'])) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = (string) ($parts['scheme'] ?? '');

        return $rpId !== '' && $host === $rpId && ($scheme === 'https' || ($scheme === 'http' && $rpId === 'localhost'));
    }

    /**
     * Compare a browser origin with the configured site origin. A browser
     * origin has no path. The configured address may include the install path.
     */
    public static function originMatches(string $origin, string $configuredOrigin): bool
    {
        $expected = self::normalizeOrigin($configuredOrigin, false);

        return $expected !== null && self::originsMatch($origin, $expected);
    }

    private static function originsMatch(string $origin, string $expected): bool
    {
        $actual = self::normalizeOrigin($origin, true);

        return $actual !== null && hash_equals($expected, $actual);
    }

    /**
     * scheme://host:port, with the default port filled in. Null when the
     * value is not an http(s) origin this check can use.
     */
    private static function normalizeOrigin(string $url, bool $browserOrigin): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        if ($browserOrigin && isset($parts['path']) && $parts['path'] !== '') {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ($scheme !== 'https' && $scheme !== 'http')) {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return $scheme . '://' . $host . ':' . $port;
    }

    private static function requestIsHttps(ServerRequestInterface $request): bool
    {
        return $request->getUri()->getScheme() === 'https' || RequestUtils::isHttps($request->getServerParams());
    }

    /**
     * scheme://host[:port] from the Host header the browser sent. A Host
     * without a port means the scheme's default port. Null when the request
     * names no host.
     */
    private static function publicRequestOrigin(ServerRequestInterface $request): ?string
    {
        $scheme = self::requestIsHttps($request) ? 'https' : 'http';
        $hostHeader = trim((string) ($request->getServerParams()['HTTP_HOST'] ?? ''));
        if ($hostHeader === '') {
            $host = $request->getUri()->getHost();
            if ($host === '') {
                return null;
            }
            $port = $request->getUri()->getPort();
            $hostHeader = $port === null ? $host : $host . ':' . $port;
        }

        return $scheme . '://' . $hostHeader;
    }
}
