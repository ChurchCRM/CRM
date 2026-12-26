<?php

namespace ChurchCRM\Portal\Auth;

use ChurchCRM\Authentication\WebAuthn\PasskeyRelyingParty;
use ChurchCRM\dto\SystemConfig;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Where member passkeys can work (member sign-in design §6.3, §11.1, §14).
 * The host, HTTPS and origin checks are shared with staff passkeys.
 */
final class PasskeySite
{
    public static function isTurnedOn(): bool
    {
        return SystemConfig::getBooleanValue('bPortalPasskeys');
    }

    public static function rpId(): string
    {
        return PasskeyRelyingParty::rpId();
    }

    /** Why the site address can't carry passkeys, for the Sign-in tab, or null. */
    public static function addressProblem(): ?string
    {
        return match (PasskeyRelyingParty::addressIssue()) {
            PasskeyRelyingParty::ISSUE_NO_HOST => gettext('Passkeys need the site address to be set in Config.php.'),
            PasskeyRelyingParty::ISSUE_IP => gettext('Passkeys need a host name, not an IP address, in the site address.'),
            PasskeyRelyingParty::ISSUE_NOT_HTTPS => gettext('Passkeys need the site to be served over HTTPS. Members are not offered passkeys until it is.'),
            default => null,
        };
    }

    /** Why this request can't use a passkey, in words for the member, or null. */
    public static function requestProblem(ServerRequestInterface $request): ?string
    {
        return match (PasskeyRelyingParty::requestIssue($request)) {
            null => null,
            PasskeyRelyingParty::ISSUE_WRONG_HOST => sprintf(gettext('Passkeys work only at %s.'), PasskeyRelyingParty::rpId()),
            PasskeyRelyingParty::ISSUE_INSECURE => gettext('Passkeys need a secure (HTTPS) connection to this site.'),
            default => gettext('Passkeys cannot be used on this site yet. Please contact the church office.'),
        };
    }

    public static function isAvailable(ServerRequestInterface $request): bool
    {
        return self::isTurnedOn() && self::requestProblem($request) === null;
    }

    public static function acceptsOrigin(string $origin): bool
    {
        return PasskeyRelyingParty::acceptsOrigin($origin, false);
    }
}
