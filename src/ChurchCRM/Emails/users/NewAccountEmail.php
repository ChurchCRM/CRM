<?php

namespace ChurchCRM\Emails\users;

use ChurchCRM\model\ChurchCRM\User;

class NewAccountEmail extends BaseUserEmail
{
    public function __construct(User $user, protected string $password)
    {
        parent::__construct($user);
    }

    protected function getSubSubject(): string
    {
        return gettext('Your New Account');
    }

    protected function buildMessageBody(): string
    {
        return gettext('A ChurchCRM account was created for you') . ':';
    }

    protected function getLogKind(): string
    {
        return 'account.new';
    }

    public function getTokens(): array
    {
        $parentTokens = parent::getTokens();
        $myTokens = [
            'password' => $this->password,
            'passwordText'      => gettext('New Password')
        ];

        return array_merge($parentTokens, $myTokens);
    }
}
