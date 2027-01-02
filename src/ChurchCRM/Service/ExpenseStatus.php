<?php

namespace ChurchCRM\Service;

enum ExpenseStatus: string
{
    case FinanceReview = 'finance_review';
    case Returned = 'returned';
    case Approved = 'approved';
    case Paid = 'paid';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    /** What Finance can do to an expense besides changing its fields. */
    public const array ACTIONS = ['approve', 'return', 'decline', 'pay', 'unpay', 'cancel'];

    private const array DECISIONS = ['approve', 'return', 'decline'];

    /**
     * The status an action leads to, or null when it is not allowed. 'update' changes fields and
     * keeps the status; 'submit' sends a returned request again.
     *
     * @param bool $request   a request from a person, not a bill the church paid
     * @param bool $mayDecide false when the acting person is the requester and may not decide their own
     */
    public function next(string $action, bool $request, bool $mayDecide = true): ?self
    {
        if (!$mayDecide && in_array($action, self::DECISIONS, true)) {
            return null;
        }

        return match ($action) {
            'update' => $this === ($request ? self::FinanceReview : self::Paid) ? $this : null,
            'submit' => $request && $this === self::Returned ? self::FinanceReview : null,
            'approve' => $request && $this === self::FinanceReview ? self::Approved : null,
            'return' => $request && in_array($this, [self::FinanceReview, self::Approved], true) ? self::Returned : null,
            'decline' => $request && $this === self::FinanceReview ? self::Declined : null,
            'pay' => $request && $this === self::Approved ? self::Paid : null,
            'unpay' => $request && $this === self::Paid ? self::Approved : null,
            'cancel' => $this->canCancel() ? self::Cancelled : null,
            default => null,
        };
    }

    public function canCancel(): bool
    {
        return !in_array($this, [self::Declined, self::Cancelled], true);
    }

    /** A request's receipts change only while it is sent back, so an approval covers what was seen. */
    public function acceptsReceipts(bool $request): bool
    {
        return $request ? $this === self::Returned : $this !== self::Cancelled;
    }

    public function label(): string
    {
        return match ($this) {
            self::FinanceReview => gettext('Waiting for Finance'),
            self::Returned => gettext('Sent Back'),
            self::Approved => gettext('Approved'),
            self::Paid => gettext('Paid'),
            self::Declined => gettext('Declined'),
            self::Cancelled => gettext('Canceled'),
        };
    }
}
