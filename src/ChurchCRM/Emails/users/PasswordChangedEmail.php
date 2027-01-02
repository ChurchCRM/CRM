<?php

namespace ChurchCRM\Emails\users;

use ChurchCRM\model\ChurchCRM\User;

final class PasswordChangedEmail extends BaseUserEmail
{
    public function __construct(User $user)
    {
        parent::__construct($user);
    }

    protected function getSubSubject(): string
    {
        return gettext('Your ChurchCRM password has been changed');
    }

    protected function getTemplateName(): string
    {
        return 'BaseEmail.html.twig';
    }

    protected function buildMessageBody(): string
    {
        return gettext('Your ChurchCRM password has been changed.') . ' ' . gettext('If you did not make this change, contact your ChurchCRM administrator immediately.');
    }

    protected function getButtonText(): string
    {
        return gettext('Sign in');
    }

    protected function getLogKind(): string
    {
        return 'account.password-changed';
    }
}
