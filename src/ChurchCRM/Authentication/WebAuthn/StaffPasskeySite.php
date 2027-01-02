<?php

namespace ChurchCRM\Authentication\WebAuthn;

use ChurchCRM\dto\SystemConfig;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Where a staff passkey can be offered. Separate from the Member Portal
 * switch: bStaffPasskeys never follows bPortalPasskeys.
 */
final class StaffPasskeySite
{
    public static function isTurnedOn(): bool
    {
        return SystemConfig::getBooleanValue('bStaffPasskeys');
    }

    /** Why the site address in Config.php cannot carry staff passkeys, or null. */
    public static function configProblem(): ?string
    {
        return match (PasskeyRelyingParty::addressIssue()) {
            PasskeyRelyingParty::ISSUE_NO_HOST => gettext('Passkeys need the site address to be set in Config.php.'),
            PasskeyRelyingParty::ISSUE_IP => gettext('Passkeys need a host name, not an IP address, in the site address.'),
            PasskeyRelyingParty::ISSUE_NOT_HTTPS => gettext('Passkeys need the site to be served over HTTPS. Staff are not offered passkeys until it is.'),
            default => null,
        };
    }

    public static function requestProblem(ServerRequestInterface $request): ?string
    {
        $issue = PasskeyRelyingParty::requestIssue($request);
        if ($issue === null && !PasskeyRelyingParty::requestOriginMatchesSite($request)) {
            $issue = PasskeyRelyingParty::ISSUE_WRONG_HOST;
        }

        return match ($issue) {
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
}
