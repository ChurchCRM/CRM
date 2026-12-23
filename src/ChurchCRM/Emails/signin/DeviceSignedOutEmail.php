<?php

namespace ChurchCRM\Emails\signin;

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\BaseEmail;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Utils\DateTimeUtils;
use DateTimeInterface;

/**
 * Tells a member that a remembered device was signed out because a token it
 * had already replaced was used again (member sign-in design §6.2), so a copy
 * of their device cookie doesn't go unnoticed.
 */
final class DeviceSignedOutEmail extends BaseEmail
{
    public function __construct(
        private readonly Person $person,
        private readonly ?string $label,
        private readonly DateTimeInterface $signedOutAt,
        private readonly ?string $ipAddress,
    ) {
        parent::__construct([trim((string) $person->getEmail())]);
        $this->setLogContext((int) $person->getId());
        $this->mail->Subject = ChurchMetaData::getChurchName() . ': ' . $this->getSubSubject();
        $this->mail->isHTML(true);
        $this->mail->msgHTML($this->buildMessage());
    }

    private function getSubSubject(): string
    {
        return gettext('A device was signed out of your Member Portal');
    }

    public function getTokens(): array
    {
        $when = DateTimeUtils::formatDate($this->signedOutAt, true);
        $church = ChurchMetaData::getChurchName();
        $lines = [
            $this->label === null
                ? sprintf(gettext('On %1$s we signed out a device that you had asked the %2$s Member Portal to remember, because its saved sign-in was used twice.'), $when, $church)
                : sprintf(gettext('On %1$s we signed out a device that you had asked the %2$s Member Portal to remember (%3$s), because its saved sign-in was used twice.'), $when, $church, $this->label),
            $this->ipAddress === null
                ? gettext('The IP address of the repeated sign-in is unknown.')
                : sprintf(gettext('The repeated sign-in came from IP address %s.'), $this->ipAddress),
            gettext('This can happen if someone else got a copy of it. Rarely, it happens when the device lost its connection at the wrong moment.'),
            gettext('To use the Member Portal on that device again, sign in with your email.'),
            gettext("If you don't recognize this, open Sign-in and devices, sign out any device you don't know (or use Sign out every device), and contact the church office."),
        ];

        return array_merge($this->getCommonTokens(), [
            'toName' => (string) $this->person->getFirstName(),
            'body' => implode("\n\n", $lines),
        ]);
    }

    protected function getFullURL(): string
    {
        return SystemURLs::getURL() . '/portal/devices';
    }

    protected function getButtonText(): string
    {
        return gettext('Sign-in and devices');
    }

    protected function getPreheader(): string
    {
        return $this->getSubSubject();
    }

    protected function getLogKind(): string
    {
        return 'signin.device-token-reused';
    }
}
