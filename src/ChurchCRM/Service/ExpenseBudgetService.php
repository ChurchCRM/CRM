<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\ExpenseBudget;
use ChurchCRM\model\ChurchCRM\ExpenseBudgetQuery;
use ChurchCRM\model\ChurchCRM\ExpenseCategoryQuery;
use ChurchCRM\model\ChurchCRM\Map\ExpenseBudgetTableMap;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

final class ExpenseBudgetService
{
    /**
     * A yearly amount per category. A category with no entry has no budget, which is not a budget of zero.
     *
     * @return array<int, string> category id => decimal string
     */
    public function forYear(int $fyid): array
    {
        $budgets = [];
        foreach (ExpenseBudgetQuery::create()->filterByFiscalYearId($fyid)->find() as $row) {
            $budgets[$row->getCategoryId()] = number_format((float) $row->getAmount(), 2, '.', '');
        }

        ksort($budgets);

        return $budgets;
    }

    /**
     * Sets the amounts of a fiscal year. An empty value removes the budget. Every change is in the finance history.
     *
     * @param array<int|string, mixed> $amounts category id => text as typed
     */
    public function save(int $fyid, array $amounts, int $actorId): void
    {
        $parsed = [];
        $errors = [];
        foreach ($amounts as $categoryId => $text) {
            $categoryId = filter_var($categoryId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($categoryId === false || !is_string($text)) {
                continue;
            }
            $text = trim($text);
            if ($text === '') {
                $parsed[$categoryId] = null;
            } elseif (($amount = self::normalizeAmount($text)) !== null) {
                $parsed[$categoryId] = $amount;
            } else {
                $errors['budget-' . $categoryId] = gettext('Enter an amount from 0 to 99,999,999.99 with up to two decimal places, or leave it empty for no budget.');
            }
        }
        if ($errors !== []) {
            throw new ExpenseValidationException($errors);
        }

        $con = Propel::getWriteConnection(ExpenseBudgetTableMap::DATABASE_NAME);
        $con->transaction(function () use ($fyid, $parsed, $actorId, $con): void {
            FinanceAuditService::lockActor($actorId, $con);
            $known = [];
            foreach (ExpenseCategoryQuery::create()->filterById(array_keys($parsed))->find($con) as $category) {
                $known[$category->getId()] = true;
            }
            $before = [];
            $after = [];
            foreach ($parsed as $categoryId => $amount) {
                if (!isset($known[$categoryId])) {
                    continue;
                }
                $row = ExpenseBudgetQuery::create()->filterByCategoryId($categoryId)->filterByFiscalYearId($fyid)->lockForUpdate()->findOne($con);
                $old = $row === null ? null : number_format((float) $row->getAmount(), 2, '.', '');
                if ($old === $amount) {
                    continue;
                }
                if ($amount === null) {
                    $row->delete($con);
                } else {
                    ($row ?? (new ExpenseBudget())->setCategoryId($categoryId)->setFiscalYearId($fyid))->setAmount($amount)->save($con);
                }
                $before[$categoryId] = $old;
                $after[$categoryId] = $amount;
            }
            if ($after !== []) {
                $this->audit('budget.update', $fyid, $before, $after, $actorId, $con);
            }
        });
    }

    /**
     * Copies the previous fiscal year into categories that have no amount for this one.
     *
     * @return int how many categories were filled
     */
    public function copyLastYear(int $fyid, int $actorId): int
    {
        $con = Propel::getWriteConnection(ExpenseBudgetTableMap::DATABASE_NAME);

        return $con->transaction(function () use ($fyid, $actorId, $con): int {
            FinanceAuditService::lockActor($actorId, $con);
            $have = [];
            foreach (ExpenseBudgetQuery::create()->filterByFiscalYearId($fyid)->lockForUpdate()->find($con) as $row) {
                $have[$row->getCategoryId()] = true;
            }
            $after = [];
            foreach (ExpenseBudgetQuery::create()->filterByFiscalYearId($fyid - 1)->find($con) as $row) {
                if (isset($have[$row->getCategoryId()])) {
                    continue;
                }
                (new ExpenseBudget())->setCategoryId($row->getCategoryId())->setFiscalYearId($fyid)->setAmount($row->getAmount())->save($con);
                $after[$row->getCategoryId()] = number_format((float) $row->getAmount(), 2, '.', '');
            }
            if ($after !== []) {
                $this->audit('budget.copy', $fyid, array_map(static fn (): null => null, $after), $after, $actorId, $con);
            }

            return count($after);
        });
    }

    /**
     * Removes every budget for a category inside the caller's transaction and records each affected year in finance history.
     */
    public function clearCategory(int $categoryId, int $actorId, ConnectionInterface $con): void
    {
        $rows = ExpenseBudgetQuery::create()
            ->filterByCategoryId($categoryId)
            ->orderByFiscalYearId()
            ->lockForUpdate()
            ->find($con);
        foreach ($rows as $row) {
            $fyid = $row->getFiscalYearId();
            $old = number_format((float) $row->getAmount(), 2, '.', '');
            $row->delete($con);
            $this->audit('budget.update', $fyid, [$categoryId => $old], [$categoryId => null], $actorId, $con);
        }
    }

    private function audit(string $action, int $fyid, array $before, array $after, int $actorId, ConnectionInterface $con): void
    {
        (new FinanceAuditService())->record(
            $action, FinanceAuditService::ENTITY_EXPENSE_BUDGET, (string) $fyid, ['amounts' => $before], ['amounts' => $after], $actorId, $con
        );
    }

    private static function normalizeAmount(string $value): ?string
    {
        if (!preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
            return null;
        }

        return (int) $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');
    }
}
