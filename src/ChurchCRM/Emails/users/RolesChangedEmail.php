<?php

declare(strict_types=1);

namespace ChurchCRM\Emails\users;

use ChurchCRM\model\ChurchCRM\User;

final class RolesChangedEmail extends BaseUserEmail
{
    /**
     * @param list<string> $added   role names
     * @param list<string> $removed role and legacy permission names
     */
    public function __construct(User $user, private readonly array $added, private readonly array $removed)
    {
        parent::__construct($user);
    }

    protected function getSubSubject(): string
    {
        return gettext('Your ChurchCRM roles changed');
    }

    protected function buildMessageBody(): string
    {
        $lines = [];
        if ($this->added !== []) {
            $lines[] = sprintf(gettext('Added: %s'), implode(', ', $this->added));
        }
        if ($this->removed !== []) {
            $lines[] = sprintf(gettext('Removed: %s'), implode(', ', $this->removed));
        }

        return implode("\n", $lines);
    }
}
