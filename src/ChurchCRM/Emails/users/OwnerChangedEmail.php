<?php

declare(strict_types=1);

namespace ChurchCRM\Emails\users;

use ChurchCRM\model\ChurchCRM\User;

final class OwnerChangedEmail extends BaseUserEmail
{
    public const TRANSFERRED = 'transferred';
    public const PASSWORD = 'password';
    public const TWO_FACTOR = 'two-factor';

    public function __construct(User $recipient, private readonly string $change, private readonly User $madeBy, private readonly User $newOwner)
    {
        parent::__construct($recipient);
    }

    protected function getSubSubject(): string
    {
        return match ($this->change) {
            self::TRANSFERRED => gettext('Ownership of ChurchCRM was transferred'),
            self::PASSWORD => gettext('The Owner password was changed'),
            default => gettext('The Owner two-factor sign-in was changed'),
        };
    }

    protected function buildMessageBody(): string
    {
        $by = $this->madeBy->getFullName();

        return match ($this->change) {
            self::TRANSFERRED => sprintf(gettext('%1$s transferred ownership of this ChurchCRM install to %2$s.'), $by, $this->newOwner->getFullName()),
            self::PASSWORD => sprintf(gettext('%s changed the Owner password.'), $by),
            default => sprintf(gettext('%s changed the Owner two-factor sign-in.'), $by),
        };
    }
}
