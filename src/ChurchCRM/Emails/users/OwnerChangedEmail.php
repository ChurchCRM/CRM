<?php

declare(strict_types=1);

namespace ChurchCRM\Emails\users;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\BaseEmail;

/** Goes to administrators and to the church's own address, so it needs no login to greet. */
final class OwnerChangedEmail extends BaseEmail
{
    public function __construct(string $address, private readonly string $toName, private readonly string $ownerName, private readonly string $actorName)
    {
        parent::__construct([$address]);
        $this->mail->Subject = gettext('ChurchCRM has a new Owner');
        $this->mail->isHTML(true);
        $this->mail->msgHTML($this->buildMessage());
    }

    public function getTokens(): array
    {
        return array_merge($this->getCommonTokens(), [
            'toName' => $this->toName,
            'body' => sprintf(
                gettext('%1$s is now the Owner and can do everything in ChurchCRM. %2$s made this change. If you did not expect it, talk to them now.'),
                $this->ownerName,
                $this->actorName,
            ),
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
