<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\ExpenseReceipt;
use ChurchCRM\model\ChurchCRM\ExpenseReceiptQuery;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Psr\Http\Message\UploadedFileInterface;

/**
 * The only reader and writer of receipt bytes (expense_receipt_ercp).
 */
final class ExpenseReceiptService
{
    public const MAX_FILES = 5;
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public static function maxBytes(): int
    {
        return (int) min(self::MAX_BYTES, SystemService::getMaxUploadFileSize(false));
    }

    public static function maxSizeLabel(): string
    {
        return SystemService::humanFilesize(self::maxBytes());
    }

    /** The type the bytes are, or null when a receipt cannot be that type. */
    public static function detectType(string $bytes): ?string
    {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return isset(self::EXTENSIONS[$type]) ? $type : null;
    }

    /**
     * Validates uploaded files; nothing is stored unless every one of them passes.
     *
     * @param mixed $uploads one upload, a list of them, or null
     * @param int $existing receipts the expense already has
     *
     * @return list<array{name: string, type: string, content: string}>
     */
    public static function read(mixed $uploads, int $existing = 0): array
    {
        $files = array_values(array_filter(
            is_array($uploads) ? $uploads : [$uploads],
            static fn (mixed $file): bool => $file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE
        ));
        if ($existing + count($files) > self::MAX_FILES) {
            self::refuse(sprintf(gettext('An expense can have up to %d receipts.'), self::MAX_FILES));
        }

        $receipts = [];
        foreach ($files as $file) {
            $name = self::cleanName((string) $file->getClientFilename());
            $tooLarge = sprintf(gettext('%1$s is larger than the limit of %2$s.'), $name, self::maxSizeLabel());
            if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                self::refuse($tooLarge);
            }
            if ($file->getError() !== UPLOAD_ERR_OK) {
                self::refuse(sprintf(gettext('%s could not be uploaded. Try again.'), $name));
            }
            if ($file->getSize() > self::maxBytes()) {
                self::refuse($tooLarge);
            }
            $content = (string) $file->getStream();
            $type = self::detectType($content);
            if ($type === null) {
                self::refuse(sprintf(gettext('%s is not a JPEG, PNG, WebP or PDF file.'), $name));
            }
            $receipts[] = ['name' => $name, 'type' => $type, 'content' => $content];
        }

        return $receipts;
    }

    /** @return ExpenseReceipt[] without their content, which is loaded only when asked for */
    public function all(int $expenseId): array
    {
        return iterator_to_array(ExpenseReceiptQuery::create()->filterByExpenseId($expenseId)->orderById()->find());
    }

    public function find(int $expenseId, int $receiptId): ExpenseReceipt
    {
        return ExpenseReceiptQuery::create()->filterByExpenseId($expenseId)->filterById($receiptId)->findOne()
            ?? throw new \OutOfBoundsException(gettext('Receipt not found.'));
    }

    public function content(ExpenseReceipt $receipt): string
    {
        $content = $receipt->getContent();

        return is_resource($content) ? (string) stream_get_contents($content, null, 0) : (string) $content;
    }

    public static function snapshot(ExpenseReceipt $receipt): array
    {
        return [
            'receipt' => $receipt->getName(),
            'type' => $receipt->getType(),
            'size' => $receipt->getSize(),
        ];
    }

    /** @return ExpenseReceipt[] the receipts added */
    public function add(int $expenseId, mixed $uploads, int $actorId): array
    {
        $con = Propel::getWriteConnection(ExpenseTableMap::DATABASE_NAME);

        return $con->transaction(function () use ($expenseId, $uploads, $actorId, $con): array {
            $expense = $this->lockForChange($expenseId, $actorId, $con);
            $added = $this->store($expense, $uploads, $actorId, $con);
            if ($added === []) {
                self::refuse(gettext('Choose a receipt file.'));
            }

            return $added;
        });
    }

    public function remove(int $expenseId, int $receiptId, int $actorId): void
    {
        $con = Propel::getWriteConnection(ExpenseTableMap::DATABASE_NAME);
        $con->transaction(function () use ($expenseId, $receiptId, $actorId, $con): void {
            $this->discard($this->lockForChange($expenseId, $actorId, $con), $receiptId, $actorId, $con);
        });
    }

    /** Removes a receipt of an expense. The caller holds the transaction and the expense row. */
    public function discard(Expense $expense, int $receiptId, int $actorId, ConnectionInterface $con): void
    {
        $receipt = ExpenseReceiptQuery::create()->filterByExpenseId($expense->getId())->filterById($receiptId)->findOne($con)
            ?? throw new \OutOfBoundsException(gettext('Receipt not found.'));
        $before = self::snapshot($receipt);
        $receipt->delete($con);
        (new FinanceAuditService())->record(
            'expense.receipt.remove', FinanceAuditService::ENTITY_EXPENSE, (string) $expense->getId(), $before, null, $actorId, $con
        );
    }

    /** Refuses an expense left without a receipt. The caller holds the transaction and the expense row. */
    public function requireOne(Expense $expense, ConnectionInterface $con): void
    {
        if (ExpenseReceiptQuery::create()->filterByExpenseId($expense->getId())->count($con) === 0) {
            self::refuse(gettext('Add a photo or PDF of the receipt.'));
        }
    }

    /**
     * Stores uploads on an expense. The caller holds the transaction and the expense row.
     *
     * @return ExpenseReceipt[]
     */
    public function store(Expense $expense, mixed $uploads, int $actorId, ConnectionInterface $con): array
    {
        $existing = ExpenseReceiptQuery::create()->filterByExpenseId($expense->getId())->count($con);
        $added = [];
        foreach (self::read($uploads, $existing) as $file) {
            $receipt = (new ExpenseReceipt())
                ->setExpenseId($expense->getId())
                ->setName($file['name'])
                ->setType($file['type'])
                ->setSize(strlen($file['content']))
                ->setContent($file['content']);
            $receipt->save($con);
            (new FinanceAuditService())->record(
                'expense.receipt.add', FinanceAuditService::ENTITY_EXPENSE, (string) $expense->getId(), null, self::snapshot($receipt), $actorId, $con
            );
            $added[] = $receipt;
        }

        return $added;
    }

    private function lockForChange(int $expenseId, int $actorId, ConnectionInterface $con): Expense
    {
        FinanceAuditService::lockActor($actorId, $con);
        // A copy the caller already read would hide the status another request just committed.
        ExpenseTableMap::clearInstancePool();
        $expense = ExpenseQuery::create()->filterById($expenseId)->lockForUpdate()->findOne($con)
            ?? throw new \OutOfBoundsException(gettext('Expense not found.'));
        $expense->reload(false, $con);
        $status = ExpenseStatus::from($expense->getStatus());
        if (!$status->acceptsReceipts(ExpenseService::isRequest($expense))) {
            throw ExpenseService::notAllowed($status);
        }

        return $expense;
    }

    private static function cleanName(string $name): string
    {
        $name = mb_scrub(basename(str_replace('\\', '/', $name)), 'UTF-8');
        $name = trim((string) preg_replace('/[\p{C}"]+/u', '', $name));

        return $name === '' ? gettext('Receipt') : mb_substr($name, -180);
    }

    private static function refuse(string $message): never
    {
        throw new ExpenseValidationException(['receipts' => $message]);
    }
}
