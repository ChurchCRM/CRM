<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\ExpenseCategory;
use ChurchCRM\model\ChurchCRM\ExpenseCategoryQuery;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\Map\ExpenseCategoryTableMap;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;

final class ExpenseCategoryService
{
    private const array ORDER_OPTIONS = ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]];

    /** @return ExpenseCategory[] */
    public function all(): array
    {
        return iterator_to_array(ExpenseCategoryQuery::create()->joinWith('DonationFund', Criteria::LEFT_JOIN)->orderByOrder()->orderByName()->find(), false);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(?int $id, array $data): void
    {
        $name = InputUtils::sanitizeText(is_string($data['name'] ?? null) ? $data['name'] : '');
        $order = filter_var($data['order'] ?? '0', FILTER_VALIDATE_INT, self::ORDER_OPTIONS);
        $fundValue = $data['fundId'] ?? '';
        $fundId = $fundValue === '' ? null : filter_var($fundValue, FILTER_VALIDATE_INT);
        $approverValue = $data['approverId'] ?? '';
        $approverId = $approverValue === '' ? null : filter_var($approverValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 16777215]]);
        $errors = [];
        if ($approverId === false) {
            $errors['approverId'] = gettext('Choose a person.');
        }
        if ($name === '' || mb_strlen($name) > 50) {
            $errors['name'] = gettext('Enter a category name of 1 to 50 characters.');
        }
        if ($order === false) {
            $errors['order'] = gettext('Enter a whole number for the display order.');
        }
        if ($fundId !== null && ($fundId === false || $fundId < 1 || $fundId > 127)) {
            $errors['fundId'] = gettext('Choose a fund.');
        }
        if ($errors !== []) {
            throw new ExpenseValidationException($errors);
        }

        $con = Propel::getWriteConnection(ExpenseCategoryTableMap::DATABASE_NAME);
        try {
            $con->transaction(function () use ($id, $data, $name, $order, $fundId, $approverId, $con): void {
                $category = $id === null ? new ExpenseCategory() : self::lockCategory($id, $con);
                if ($fundId !== null && DonationFundQuery::create()->filterById($fundId)->lockForShare()->findOne($con) === null) {
                    throw new ExpenseValidationException(['fundId' => gettext('Choose a fund.')]);
                }

                $changed = $approverId !== $category->getApproverId();
                if ($changed && $approverId !== null) {
                    PersonDeletionService::lockPeople([$approverId], $con);
                    if (self::activeApproverId($approverId, $con) === null) {
                        throw new ExpenseValidationException(['approverId' => gettext('Choose a person who is active.')]);
                    }
                }

                $category->setName($name)
                    ->setOrder($order)
                    ->setFundId($fundId)
                    ->setApproverId($approverId)
                    ->setActive(($data['active'] ?? '') === '1')
                    ->save($con);
                if ($changed && $approverId !== null) {
                    self::sendOwnRequestsToFinance($category->getId(), $approverId, $con);
                }
            });
        } catch (PropelException $e) {
            $cause = $e->getPrevious();
            if (!$cause instanceof \PDOException || (int) ($cause->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            throw new ExpenseValidationException(['name' => gettext('An expense category with this name already exists.')]);
        }
    }

    /** The category's approver while they can still decide: a person who is neither deactivated nor deceased. */
    public static function activeApproverId(?int $personId, ?ConnectionInterface $con = null): ?int
    {
        $person = $personId === null ? null : PersonQuery::create()->findPk($personId, $con);

        return $person !== null && $person->isActive() && !$person->isDeceased() ? (int) $person->getId() : null;
    }

    /** A new approver does not approve what they asked for themselves. */
    private static function sendOwnRequestsToFinance(int $categoryId, int $approverId, ConnectionInterface $con): void
    {
        ExpenseTableMap::clearInstancePool();
        $own = ExpenseQuery::create()->filterByCategoryId($categoryId)->filterByPersonId($approverId)
            ->filterByStatus(ExpenseStatus::AreaReview->value)->lockForUpdate()->find($con);
        foreach ($own as $expense) {
            $before = ExpenseService::snapshot($expense);
            $expense->setStatus(ExpenseStatus::FinanceReview->value)->setVersion($expense->getVersion() + 1)->save($con);
            (new FinanceAuditService())->record('expense.submit', FinanceAuditService::ENTITY_EXPENSE, (string) $expense->getId(), $before, ExpenseService::snapshot($expense), null, $con);
        }
    }

    public function delete(int $id): void
    {
        $con = Propel::getWriteConnection(ExpenseCategoryTableMap::DATABASE_NAME);
        $con->transaction(function () use ($id, $con): void {
            $category = self::lockCategory($id, $con);
            if (ExpenseQuery::create()->filterByCategoryId($id)->exists($con)) {
                throw new \DomainException(gettext('This category has expenses. Set it inactive to keep its history.'));
            }
            $category->delete($con);
        });
    }

    private static function lockCategory(int $id, ConnectionInterface $con): ExpenseCategory
    {
        return ExpenseCategoryQuery::create()->filterById($id)->lockForUpdate()->findOne($con)
            ?? throw new \OutOfBoundsException(gettext('Expense category not found.'));
    }
}
