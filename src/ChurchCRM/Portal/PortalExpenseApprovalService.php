<?php

namespace ChurchCRM\Portal;

use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseReceipt;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Utils\CurrencyFormatter;

/**
 * The requests waiting for a category's approver, with what they need to decide: who asked, how
 * much, when, for what area and why, and the receipts. How the requester asked to be paid stays out.
 */
final readonly class PortalExpenseApprovalService
{
    private int $personId;

    public function __construct(Person $actor, private ExpenseService $expenses = new ExpenseService())
    {
        $this->personId = (int) $actor->getId();
    }

    /** @return list<array<string, mixed>> oldest first */
    public function cards(): array
    {
        return array_map(self::withReceipts(...), $this->expenses->awaiting($this->personId));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \OutOfBoundsException when it is not waiting for this approver
     */
    public function detail(int $id): array
    {
        return self::withReceipts($this->expenses->findAwaiting($id, $this->personId));
    }

    public function decide(int $id, string $decision, array $data): void
    {
        $this->expenses->decideInArea($id, $decision, $data, $this->personId);
    }

    /** @return array<string, mixed> */
    private static function withReceipts(Expense $expense): array
    {
        return self::card($expense) + [
            'receipts' => array_map(static fn (ExpenseReceipt $receipt): array => [
                'id' => $receipt->getId(),
                'name' => $receipt->getName(),
                'type' => $receipt->getType(),
                'size' => $receipt->getSize(),
            ], (new ExpenseReceiptService())->all($expense->getId())),
        ];
    }

    /** @return array<string, mixed> */
    private static function card(Expense $expense): array
    {
        return [
            'id' => $expense->getId(),
            'version' => $expense->getVersion(),
            'requester' => $expense->getPayee(),
            'date' => $expense->getDate('Y-m-d'),
            'amount' => $expense->getAmount(),
            'amount_formatted' => CurrencyFormatter::format($expense->getAmount()),
            'category' => $expense->getExpenseCategory()->getName(),
            'description' => $expense->getDescription(),
        ];
    }
}
