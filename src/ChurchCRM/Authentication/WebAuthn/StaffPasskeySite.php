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
