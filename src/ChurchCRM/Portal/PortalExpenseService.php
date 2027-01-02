<?php

namespace ChurchCRM\Portal;

use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseReceipt;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Utils\CurrencyFormatter;

/**
 * My Expenses as the requester may see it: their own requests only, without the
 * fund, the payment reference or who in Finance decided.
 */
final readonly class PortalExpenseService
{
    private int $personId;

    public function __construct(Person $actor, private ExpenseService $expenses = new ExpenseService())
    {
        $this->personId = (int) $actor->getId();
    }

    /** @return list<array<string, mixed>> newest first */
    public function cards(): array
    {
        $own = $this->expenses->own($this->personId);
        $reasons = $this->expenses->reasons(array_map(static fn (Expense $expense): int => $expense->getId(), $own));

        return array_map(static fn (Expense $expense): array => self::card($expense, $reasons), $own);
    }

    /**
     * One request with its receipts and history.
     *
     * @return array<string, mixed>
     *
     * @throws \OutOfBoundsException when it is not the member's own
     */
    public function detail(int $id): array
    {
        $expense = $this->expenses->findOwn($id, $this->personId);

        return self::card($expense, $this->expenses->reasons([$id])) + [
            'receipts' => array_map(static fn (ExpenseReceipt $receipt): array => [
                'id' => $receipt->getId(),
                'name' => $receipt->getName(),
                'type' => $receipt->getType(),
                'size' => $receipt->getSize(),
            ], (new ExpenseReceiptService())->all($id)),
            'history' => $this->history($id),
        ];
    }

    /**
     * @param array<int, string> $reasons
     *
     * @return array<string, mixed>
     */
    private static function card(Expense $expense, array $reasons): array
    {
        $status = ExpenseStatus::from($expense->getStatus());

        return [
            'id' => $expense->getId(),
            'version' => $expense->getVersion(),
            'status' => $status->value,
            'statusLabel' => $status === ExpenseStatus::AreaReview
                ? sprintf(gettext('Waiting for %s approval'), $expense->getExpenseCategory()->getName())
                : $status->memberLabel(),
            'reason' => $reasons[$expense->getId()] ?? null,
            'date' => $expense->getDate('Y-m-d'),
            'amount' => $expense->getAmount(),
            'amount_formatted' => CurrencyFormatter::format($expense->getAmount()),
            'categoryId' => $expense->getCategoryId(),
            'category' => $expense->getExpenseCategory()->getName(),
            'description' => $expense->getDescription(),
            'donate' => $expense->getDonate(),
            'payTo' => $expense->getPayTo(),
            'paidDate' => $expense->getPaidDate('Y-m-d'),
            'method' => ExpenseService::methods()[$expense->getMethod()] ?? null,
            'canChange' => $status->next('submit', true) !== null,
            'canCancel' => $status->next('withdraw', true) !== null,
        ];
    }

    /** @return list<array{date: string, label: string, reason: ?string}> newest first */
    private function history(int $id): array
    {
        $labels = [
            'expense.submit' => gettext('Request sent to Finance'),
            'expense.approve' => gettext('Request approved'),
            'expense.return' => gettext('Request sent back'),
            'expense.decline' => gettext('Request declined'),
            'expense.donate' => gettext('Kept as your donation'),
            'expense.pay' => gettext('Payment recorded'),
            'expense.unpay' => gettext('Payment undone'),
            'expense.cancel' => gettext('Request canceled'),
        ];
        $steps = array_filter($this->expenses->history($id), static fn (array $entry): bool => isset($labels[$entry['action']]));

        return array_values(array_map(static fn (array $entry): array => [
            'date' => $entry['date'],
            'label' => match (true) {
                $entry['action'] === 'expense.submit' && ($entry['after']['status'] ?? '') === ExpenseStatus::AreaReview->value => gettext('Request sent for approval'),
                $entry['action'] === 'expense.approve' && ($entry['after']['area'] ?? false) === true => gettext('Request approved, now with Finance'),
                default => $labels[$entry['action']],
            },
            'reason' => $entry['after']['reason'] ?? null,
        ], array_reverse($steps)));
    }
}
