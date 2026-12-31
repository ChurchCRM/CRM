<?php

declare(strict_types=1);

namespace ChurchCRM\Emails\users;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\BaseEmail;

/** Goes to administrators, the Owner and the church's own address, so it needs no login to greet. */
final class OwnerStatusEmail extends BaseEmail
{
    public function __construct(string $address, private readonly string $toName, private readonly string $ownerName, private readonly string $actorName, private readonly bool $deceased)
    {
        parent::__construct([$address]);
        $this->mail->Subject = $deceased
            ? gettext('The ChurchCRM Owner was marked deceased')
            : gettext('The ChurchCRM Owner was marked inactive');
        $this->mail->isHTML(true);
        $this->mail->msgHTML($this->buildMessage());
    }

    public function getTokens(): array
    {
        $body = $this->deceased
            ? gettext('%1$s marked %2$s, the Owner, as deceased. %2$s can no longer sign in, so any administrator can now choose a new Owner without a password. If you did not expect this, talk to %1$s now.')
            : gettext('%1$s marked %2$s, the Owner, inactive. %2$s can no longer sign in, so any administrator can now choose a new Owner without a password. If you did not expect this, talk to %1$s now.');

        return array_merge($this->getCommonTokens(), [
            'toName' => $this->toName,
            'body' => sprintf($body, $this->actorName, $this->ownerName),
        ]);
    }

    protected function getFullURL(): string
    {
        return SystemURLs::getURL() . '/admin/system/access';
    }

    protected function getButtonText(): string
    {
        return gettext('Users & Roles');
    }

    protected function getPreheader(): string
    {
        return $this->mail->Subject;
    }
}
