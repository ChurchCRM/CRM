<?php

namespace ChurchCRM\Service;

enum ExpenseStatus: string
{
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function canCancel(): bool
    {
        return $this === self::Paid;
    }

    public function acceptsReceipts(): bool
    {
        return $this !== self::Cancelled;
    }

    public function label(): string
    {
        return match ($this) {
            self::Paid => gettext('Paid'),
            self::Cancelled => gettext('Canceled'),
        };
    }
}
