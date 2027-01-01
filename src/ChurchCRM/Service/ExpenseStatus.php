<?php

namespace ChurchCRM\Service;

enum ExpenseStatus: string
{
    case FinanceReview = 'finance_review';
    case Returned = 'returned';
    case Approved = 'approved';
    case Paid = 'paid';
    case Donated = 'donated';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    /** What Finance can do to an expense besides changing its fields. */
    public const array ACTIONS = ['approve', 'return', 'decline', 'pay', 'unpay', 'cancel'];

    private const array DECISIONS = ['approve', 'return', 'decline'];

    /**
     * The status an action leads to, or null when it is not allowed. 'update' changes fields and
     * keeps the status; 'submit' sends a returned request again; 'withdraw' is the requester's own
     * cancel, which ends once the money is paid.
     *
     * @param bool $request   a request from a person, not a bill the church paid
     * @param bool $mayDecide false when the acting person is the requester and may not decide their own
     * @param bool $donate   the requester keeps the expense as their donation, so approving ends it as Donated
     */
    public function next(string $action, bool $request, bool $mayDecide = true, bool $donate = false): ?self
    {
        if (!$mayDecide && in_array($action, self::DECISIONS, true)) {
            return null;
        }

        return match ($action) {
            'update' => $this === ($request ? self::FinanceReview : self::Paid) ? $this : null,
            'submit' => $request && $this === self::Returned ? self::FinanceReview : null,
            'approve' => $request && $this === self::FinanceReview ? ($donate ? self::Donated : self::Approved) : null,
            'return' => $request && in_array($this, [self::FinanceReview, self::Approved], true) ? self::Returned : null,
            'decline' => $request && $this === self::FinanceReview ? self::Declined : null,
            'pay' => $request && $this === self::Approved ? self::Paid : null,
            'unpay' => $request && $this === self::Paid ? self::Approved : null,
            'withdraw' => $request && in_array($this, [self::FinanceReview, self::Returned, self::Approved], true) ? self::Cancelled : null,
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

    /** The status in the requester's words, for the Member Portal. */
    public function memberLabel(): string
    {
        return match ($this) {
            self::Returned => gettext('Needs your changes'),
            self::Approved => gettext('Approved, payment on its way'),
            default => $this->label(),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::FinanceReview => gettext('Waiting for Finance'),
            self::Returned => gettext('Sent Back'),
            self::Approved => gettext('Approved'),
            self::Paid => gettext('Paid'),
            self::Donated => gettext('Donated'),
            self::Declined => gettext('Declined'),
            self::Cancelled => gettext('Canceled'),
        };
    }
}
