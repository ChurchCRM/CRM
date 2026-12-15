<?php

declare(strict_types=1);

namespace ChurchCRM\Emails\users;

use ChurchCRM\model\ChurchCRM\User;

final class PlacesRoleChangedEmail extends BaseUserEmail
{
    public function __construct(User $user, private readonly bool $granted)
    {
        parent::__construct($user);
    }

    protected function getSubSubject(): string
    {
        return gettext('Your Manage places role changed');
    }

    protected function buildMessageBody(): string
    {
        return $this->granted
            ? gettext('The Manage places role was added to your ChurchCRM account.')
            : gettext('The Manage places role was removed from your ChurchCRM account.');
    }
}
