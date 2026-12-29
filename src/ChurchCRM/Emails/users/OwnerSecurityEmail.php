<?php

namespace ChurchCRM\Emails\users;

use ChurchCRM\model\ChurchCRM\User;

final class OwnerSecurityEmail extends BaseUserEmail
{
    public function __construct(User $user, private readonly string $message)
    {
        parent::__construct($user);
    }

    protected function getSubSubject(): string
    {
        return gettext('ChurchCRM Owner Account Security Alert');
    }

    protected function getTemplateName(): string
    {
        return 'BaseEmail.html.twig';
    }

    protected function buildMessageBody(): string
    {
        return $this->message . ' ' . gettext('If you did not make this change, contact your ChurchCRM support team immediately.');
    }

    protected function getLogKind(): string
    {
        return 'account.owner-security';
    }
}
