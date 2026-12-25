<?php

declare(strict_types=1);

namespace ChurchCRM\Emails\users;

use ChurchCRM\model\ChurchCRM\User;

final class OwnerChangedEmail extends BaseUserEmail
{
    public function __construct(User $user, private readonly string $ownerName, private readonly string $actorName)
    {
        parent::__construct($user);
    }

    protected function getSubSubject(): string
    {
        return gettext('ChurchCRM has a new Owner');
    }

    protected function buildMessageBody(): string
    {
        return sprintf(
            gettext('%1$s is now the Owner and can do everything in ChurchCRM. %2$s made this change. If you did not expect it, talk to them now.'),
            $this->ownerName,
            $this->actorName,
        );
    }
}
