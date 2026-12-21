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
     * The origin the browser reports must be this site's own host, exactly,
     * over HTTPS (HTTP only for localhost). Any port is accepted: the port
     * is not part of a relying-party id, and a proxy may hide the real one.
     */
    public static function acceptsOrigin(string $origin): bool
    {
        return self::originMatches($origin, self::rpId());
    }

    public static function originMatches(string $origin, string $rpId): bool
    {
        $parts = parse_url($origin);
        if (!is_array($parts) || isset($parts['path']) || isset($parts['user']) || isset($parts['query'])) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = (string) ($parts['scheme'] ?? '');

        return $rpId !== '' && $host === $rpId && ($scheme === 'https' || ($scheme === 'http' && $rpId === 'localhost'));
    }

    private static function requestIsHttps(ServerRequestInterface $request): bool
    {
        return $request->getUri()->getScheme() === 'https' || RequestUtils::isHttps($request->getServerParams());
    }
}
