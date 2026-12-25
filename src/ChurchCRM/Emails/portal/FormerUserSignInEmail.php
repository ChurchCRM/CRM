<?php

namespace ChurchCRM\Emails\portal;

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\BaseEmail;
use ChurchCRM\model\ChurchCRM\Person;

/**
 * Tells someone whose self-service account the upgrade removed how to sign in
 * now (member sign-in design §12). The wording is fixed.
 */
class FormerUserSignInEmail extends BaseEmail
{
    public function __construct(private readonly Person $person)
    {
        parent::__construct([trim((string) $person->getEmail())]);
        $this->setLogContext((int) $person->getId());
        $this->mail->Subject = self::subject();
        $this->mail->isHTML(true);
        $this->mail->msgHTML($this->buildMessage());
    }

    public static function subject(): string
    {
        return ChurchMetaData::getChurchName() . ': ' . gettext('How to sign in to the Member Portal now');
    }

    public static function bodyText(): string
    {
        return gettext('Your old Member Portal username and password no longer work.')
            . "\n\n"
            . gettext('To sign in now, go to the Member Portal sign-in page and type this email address. ChurchCRM emails you a code to sign in with. You do not need a password.');
    }

    protected function getSubSubject(): string
    {
        return gettext('How to sign in to the Member Portal now');
    }

    public function getTokens(): array
    {
        return array_merge($this->getCommonTokens(), [
            'toName' => (string) $this->person->getFirstName(),
            'body' => self::bodyText(),
        ]);
    }

    protected function getFullURL(): string
    {
        return SystemURLs::getURL() . '/portal/login';
    }

    protected function getButtonText(): string
    {
        return gettext('Sign in');
    }

    protected function getPreheader(): string
    {
        return $this->getSubSubject();
    }

    protected function getLogKind(): string
    {
        return 'portal.former-user';
    }
}
