<?php

namespace ChurchCRM\Emails\users;

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\BaseEmail;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\DateTimeUtils;
use DateTimeInterface;

/**
 * Tells a staff user that a passkey was added to or removed from their sign-in,
 * so a change they didn't make doesn't go unnoticed.
 */
final class StaffPasskeyChangedEmail extends BaseEmail
{
    public function __construct(
        private readonly User $user,
        private readonly string $kind,
        private readonly ?string $label,
        private readonly DateTimeInterface $at,
    ) {
        parent::__construct([trim((string) $user->getEmail())]);
        $this->setLogContext((int) $user->getPersonId());
        $this->mail->Subject = ChurchMetaData::getChurchName() . ': ' . $this->subjectLine();
        $this->mail->isHTML(true);
        $this->mail->msgHTML($this->buildMessage());
    }

    public function getTokens(): array
    {
        $when = DateTimeUtils::formatDate($this->at, true);
        $church = ChurchMetaData::getChurchName();
        $body = match ($this->kind) {
            'removed-by-admin' => sprintf(gettext('An administrator removed a passkey from your staff sign-in at %1$s on %2$s.'), $church, $when),
            'removed' => $this->label === null
                ? sprintf(gettext('A passkey was removed from your staff sign-in at %1$s on %2$s.'), $church, $when)
                : sprintf(gettext('A passkey was removed from your staff sign-in at %1$s on %2$s, from %3$s.'), $church, $when, $this->label),
            default => $this->label === null
                ? sprintf(gettext('A passkey was added to your staff sign-in at %1$s on %2$s.'), $church, $when)
                : sprintf(gettext('A passkey was added to your staff sign-in at %1$s on %2$s, from %3$s.'), $church, $when, $this->label),
        };
        $next = $this->kind === 'added'
            ? gettext("If you didn't add it, remove it on the Two-Factor Authentication page and contact the church office.")
            : gettext("If you didn't remove it, contact the church office and change your password.");

        return array_merge($this->getCommonTokens(), [
            'toName' => (string) ($this->user->getPerson()?->getFirstName() ?: $this->user->getFullName()),
            'body' => $body . "\n\n" . $next,
        ]);
    }

    protected function getFullURL(): string
    {
        return SystemURLs::getURL() . '/account/2fa';
    }

    protected function getButtonText(): string
    {
        return gettext('Two-Factor Authentication');
    }

    protected function getPreheader(): string
    {
        return $this->subjectLine();
    }

    protected function getLogKind(): string
    {
        return 'user.passkey-' . $this->kind;
    }

    private function subjectLine(): string
    {
        return $this->kind === 'added'
            ? gettext('A passkey was added to your staff sign-in')
            : gettext('A passkey was removed from your staff sign-in');
    }
}
