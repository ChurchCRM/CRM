<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseCategoryQuery;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

final class ExpenseService
{
    public static function methods(): array
    {
        return [
            'CHECK' => gettext('Check'),
            'CASH' => gettext('Cash'),
            'TRANSFER' => gettext('Bank Transfer'),
            'CREDITCARD' => gettext('Credit Card'),
            'OTHER' => gettext('Other'),
        ];
    }

    public static function normalizeAmount(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $value = trim((string) $value);
        if (!preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
            return null;
        }
        $amount = (int) $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');

        return $amount === '0.00' ? null : $amount;
    }

    public function find(int $id): Expense
    {
        return ExpenseQuery::create()->findPk($id)
            ?? throw new \OutOfBoundsException(gettext('Expense not found.'));
    }

    public function history(int $id): array
    {
        return (new FinanceAuditService())->history(FinanceAuditService::ENTITY_EXPENSE, (string) $id);
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return iterable<Expense>
     */
    public function matching(array $filters): iterable
    {
        $query = ExpenseQuery::create()->joinWith('ExpenseCategory')->joinWith('DonationFund', Criteria::LEFT_JOIN);

        $from = DateTimeUtils::parseIsoDate($filters['from'] ?? null);
        $to = DateTimeUtils::parseIsoDate($filters['to'] ?? null);
        if ($from !== '') {
            $query->filterByDate($from, Criteria::GREATER_EQUAL);
        }
        if ($to !== '') {
            $query->filterByDate($to, Criteria::LESS_EQUAL);
        }
        if (($category = self::id($filters['categoryId'] ?? null)) !== null) {
            $query->filterByCategoryId($category);
        }
        if (($fund = self::id($filters['fundId'] ?? null, 127)) !== null) {
            $query->filterByFundId($fund);
        }
        $status = $filters['status'] ?? null;
        if (is_string($status) && ExpenseStatus::tryFrom($status) !== null) {
            $query->filterByStatus($status);
        }
        if (($filters['noReceipt'] ?? null) === '1') {
            $query->useNotExistsQuery('ExpenseReceipt')->endUse();
        }
        $text = $filters['q'] ?? '';
        if (is_string($text) && trim($text) !== '') {
            $pattern = '%' . addcslashes(trim($text), '\\%_') . '%';
            $query->condition('payee', 'Expense.Payee LIKE ?', $pattern)
                ->condition('description', 'Expense.Description LIKE ?', $pattern)
                ->condition('reference', 'Expense.Reference LIKE ?', $pattern)
                ->where(['payee', 'description', 'reference'], Criteria::LOGICAL_OR);
        }

        return $query->orderByDate(Criteria::DESC)->orderById(Criteria::DESC)->find();
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{expenses: Expense[], total: string}
     */
    public function listing(array $filters): array
    {
        $expenses = [];
        $total = '0.00';
        foreach ($this->matching($filters) as $expense) {
            $expenses[] = $expense;
            if ($expense->getStatus() === ExpenseStatus::Paid->value) {
                $total = bcadd($total, $expense->getAmount(), 2);
            }
        }

        return ['expenses' => $expenses, 'total' => $total];
    }

    public static function snapshot(Expense $expense): array
    {
        return [
            'payee' => $expense->getPayee(),
            'date' => $expense->getDate('Y-m-d'),
            'amount' => $expense->getAmount(),
            'categoryId' => $expense->getCategoryId(),
            'fundId' => $expense->getFundId(),
            'description' => $expense->getDescription(),
            'method' => $expense->getMethod(),
            'reference' => $expense->getReference(),
            'status' => $expense->getStatus(),
            'paidDate' => $expense->getPaidDate('Y-m-d'),
        ];
    }

    public function save(?int $id, array $data, int $actorId, mixed $receipts = null): Expense
    {
        return $this->write($id, $data, $actorId, false, $receipts);
    }

    public function cancel(int $id, array $data, int $actorId): Expense
    {
        return $this->write($id, $data, $actorId, true);
    }

    private function write(?int $id, array $data, int $actorId, bool $cancel, mixed $receipts = null): Expense
    {
        $con = Propel::getWriteConnection(ExpenseTableMap::DATABASE_NAME);
        return $con->transaction(function () use ($id, $data, $actorId, $cancel, $receipts, $con): Expense {
            FinanceAuditService::lockActor($actorId, $con);
            if ($id === null) {
                $expense = (new Expense())->setCreatedDate(DateTimeUtils::getNowDateTime())->setEnteredBy($actorId);
                $before = null;
            } else {
                $expense = ExpenseQuery::create()->filterById($id)->lockForUpdate()->findOne($con)
                    ?? throw new \OutOfBoundsException(gettext('Expense not found.'));
                if (self::id($data['version'] ?? null) !== $expense->getVersion()) {
                    throw new \DomainException(gettext('This expense changed. Reload it and try again.'));
                }
                if (!ExpenseStatus::from($expense->getStatus())->canCancel()) {
                    throw new \DomainException(gettext('This expense has already been canceled.'));
                }
                $before = self::snapshot($expense);
                $expense->setVersion($expense->getVersion() + 1);
            }

            if ($cancel) {
                $reason = self::text($data['reason'] ?? null);
                if ($reason === '' || mb_strlen($reason) > 255) {
                    throw new ExpenseValidationException(['reason' => gettext('Enter a cancellation reason of 1 to 255 characters.')]);
                }
                $expense->setStatus(ExpenseStatus::Cancelled->value);
                $action = 'expense.cancel';
            } else {
                $values = self::validateFields($data);
                $errors = [];
                $category = ExpenseCategoryQuery::create()->filterById($values['categoryId'])->lockForShare()->findOne($con);
                if ($category === null || !$category->getActive()) {
                    $errors['categoryId'] = gettext('Choose an active expense category.');
                }
                if (DonationFundQuery::create()->filterById($values['fundId'])->lockForShare()->findOne($con) === null) {
                    $errors['fundId'] = gettext('Choose a fund.');
                }
                if ($errors !== []) {
                    throw new ExpenseValidationException($errors);
                }
                $expense->setPayee($values['payee'])
                    ->setDate($values['date'])
                    ->setPaidDate($values['date'])
                    ->setAmount($values['amount'])
                    ->setCategoryId($values['categoryId'])
                    ->setFundId($values['fundId'])
                    ->setDescription($values['description'])
                    ->setMethod($values['method'] === '' ? null : $values['method'])
                    ->setReference($values['reference'] === '' ? null : $values['reference']);
                $action = $id === null ? 'expense.create' : 'expense.update';
            }

            $expense->save($con);
            $after = self::snapshot($expense);
            if ($cancel) {
                $after['reason'] = $reason;
            }
            (new FinanceAuditService())->record(
                $action, FinanceAuditService::ENTITY_EXPENSE, (string) $expense->getId(), $before, $after, $actorId, $con
            );
            if ($receipts !== null) {
                (new ExpenseReceiptService())->store($expense, $receipts, $actorId, $con);
            }

            return $expense;
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function validateFields(array $data): array
    {
        $payee = self::text($data['payee'] ?? null);
        $date = DateTimeUtils::parseIsoDate($data['date'] ?? null);
        $amount = self::normalizeAmount($data['amount'] ?? null);
        $categoryId = self::id($data['categoryId'] ?? null);
        $fundId = self::id($data['fundId'] ?? null, 127);
        $description = self::text($data['description'] ?? null);
        $method = self::text($data['method'] ?? null);
        $reference = self::text($data['reference'] ?? null);
        $errors = [];
        if ($payee === '' || mb_strlen($payee) > 100) {
            $errors['payee'] = gettext('Enter a payee of 1 to 100 characters.');
        }
        if ($date === '') {
            $errors['date'] = gettext('Enter a valid date.');
        }
        if ($amount === null) {
            $errors['amount'] = gettext('Enter an amount from 0.01 to 99,999,999.99 with up to two decimal places.');
        }
        if ($categoryId === null) {
            $errors['categoryId'] = gettext('Choose an active expense category.');
        }
        if ($fundId === null) {
            $errors['fundId'] = gettext('Choose a fund.');
        }
        if (mb_strlen($description) > 255) {
            $errors['description'] = gettext('Enter a description of up to 255 characters.');
        }
        if ($method !== '' && !array_key_exists($method, self::methods())) {
            $errors['method'] = gettext('Choose a payment method.');
        }
        if (mb_strlen($reference) > 100) {
            $errors['reference'] = gettext('Enter a reference of up to 100 characters.');
        }
        if ($errors !== []) {
            throw new ExpenseValidationException($errors);
        }

        return compact('payee', 'date', 'amount', 'categoryId', 'fundId', 'description', 'method', 'reference');
    }

    private static function text(mixed $input): string
    {
        return is_string($input) ? InputUtils::sanitizeText($input) : '';
    }

    private static function id(mixed $input, int $max = 4294967295): ?int
    {
        if (!is_string($input) && !is_int($input)) {
            return null;
        }
        $id = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);

        return $id === false ? null : $id;
    }
}
