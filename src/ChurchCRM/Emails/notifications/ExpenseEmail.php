<?php

namespace ChurchCRM\Emails\notifications;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CurrencyFormatter;

/**
 * Tells Finance a request needs them, or tells the requester what was decided.
 * Carries the facts of the request and the reason; never a receipt or the payment details.
 */
class ExpenseEmail extends NotificationEmail
{
    /**
     * @param string[] $toAddresses
     * @param string   $event      one of 'arrived', 'return', 'decline', 'approve', 'pay'
     * @param bool     $toFinance  the reader is in Finance, so the link opens the staff page
     */
    public function __construct(
        array $toAddresses,
        private readonly string $event,
        private readonly int $expenseId,
        private readonly string $requesterName,
        private readonly string $amount,
        private readonly string $description,
        private readonly string $reason,
        private readonly bool $toFinance,
        private readonly string $readerName = '',
    ) {
        parent::__construct($toAddresses, 'Expense');
    }

    public static function subjectFor(string $event): string
    {
        return match ($event) {
            'arrived' => gettext('An expense request needs Finance'),
            'return' => gettext('Your expense request was sent back'),
            'decline' => gettext('Your expense request was declined'),
            'approve' => gettext('Your expense request was approved'),
            'pay' => gettext('Your expense request was paid'),
            default => gettext('Expense request'),
        };
    }

    protected function getSubSubject(): string
    {
        return self::subjectFor($this->event);
    }

    public function getTokens(): array
    {
        $lines = [];
        if ($this->event === 'arrived') {
            $lines[] = sprintf(gettext('%s asked to be paid back.'), $this->requesterName);
        } else {
            $lines[] = self::subjectFor($this->event) . '.';
        }
        $lines[] = '';
        $lines[] = gettext('Amount') . ': ' . $this->amount;
        if ($this->description !== '') {
            $lines[] = gettext('What for') . ': ' . $this->description;
        }
        if ($this->reason !== '') {
            $lines[] = gettext('Reason') . ': ' . $this->reason;
        }

        return array_merge($this->getCommonTokens(), [
            'toName' => $this->readerName !== '' ? $this->readerName : gettext('Finance'),
            'body' => implode("\n", $lines),
        ]);
    }

    protected function getFullURL(): string
    {
        return SystemURLs::getURL() . ($this->toFinance ? '/finance/expenses/' : '/portal/expenses/') . $this->expenseId;
    }

    protected function getButtonText(): string
    {
        return $this->toFinance ? gettext('Review Request') : gettext('View Request');
    }

    protected function getPreheader(): string
    {
        return $this->getSubSubject();
    }

    protected function getLogKind(): string
    {
        return 'notification.expense';
    }

    public static function money(string|float $amount): string
    {
        return CurrencyFormatter::format($amount);
    }
}
