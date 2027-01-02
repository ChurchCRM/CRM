<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseCategoryQuery;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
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

    /** A person's own request. Anyone else's, a spouse's included, does not exist for them. */
    public function findOwn(int $id, int $personId): Expense
    {
        return ExpenseQuery::create()->filterById($id)->filterByPersonId($personId)->findOne()
            ?? throw new \OutOfBoundsException(gettext('Expense not found.'));
    }

    /** @return Expense[] a person's own requests, newest first */
    public function own(int $personId): array
    {
        return iterator_to_array(
            ExpenseQuery::create()->joinWith('ExpenseCategory')->filterByPersonId($personId)->orderById(Criteria::DESC)->find(),
            false
        );
    }

    /** @return Expense[] the requests waiting for this person as the approver of their category, oldest first */
    public function awaiting(int $approverId): array
    {
        return iterator_to_array(
            ExpenseQuery::create()->joinWith('ExpenseCategory')
                ->where('ExpenseCategory.ApproverId = ?', $approverId)
                ->where('ExpenseCategory.Active = ?', true)
                ->filterByStatus(ExpenseStatus::AreaReview->value)
                ->filterByPersonId($approverId, Criteria::NOT_EQUAL)
                ->orderById()->find(),
            false
        );
    }

    /** A request waiting for this approver. Any other, one that moved on included, does not exist for them. */
    public function findAwaiting(int $id, int $approverId): Expense
    {
        foreach ($this->awaiting($approverId) as $expense) {
            if ($expense->getId() === $id) {
                return $expense;
            }
        }

        throw new \OutOfBoundsException(gettext('Expense not found.'));
    }

    /** Whether the request is in area review with this person as its category's approver. */
    private static function isAwaiting(Expense $expense, int $approverId): bool
    {
        return $expense->getStatus() === ExpenseStatus::AreaReview->value
            && $expense->getPersonId() !== $approverId
            && $expense->getExpenseCategory()->getApproverId() === $approverId;
    }

    /** The approver a request sent now waits for, or null when it goes straight to Finance. */
    private static function approverFor(int $categoryId, int $requesterId, ConnectionInterface $con): ?int
    {
        $approverId = ExpenseCategoryQuery::create()->filterById($categoryId)->select(['ApproverId'])->findOne($con);
        $approverId = $approverId === null ? null : ExpenseCategoryService::activeApproverId((int) $approverId ?: null, $con);

        return $approverId !== null && $approverId !== $requesterId ? $approverId : null;
    }

    /** How the person last asked to be paid. */
    public function lastPayTo(int $personId): string
    {
        return (string) ExpenseQuery::create()->filterByPersonId($personId)->filterByPayTo(null, Criteria::ISNOTNULL)
            ->orderById(Criteria::DESC)->findOne()?->getPayTo();
    }

    /**
     * Why each expense is in the status it is in, when the person who put it there gave a reason.
     *
     * @param int[] $ids
     *
     * @return array<int, string> by expense id
     */
    public function reasons(array $ids): array
    {
        $entries = $ids === [] ? [] : FinanceAuditQuery::create()
            ->filterByEntityType(FinanceAuditService::ENTITY_EXPENSE)
            ->filterByEntityId(array_map(strval(...), $ids), Criteria::IN)
            ->orderById()
            ->find();
        $reasons = [];
        foreach ($entries as $entry) {
            $after = json_decode((string) $entry->getAfter(), true) ?: [];
            $before = json_decode((string) $entry->getBefore(), true) ?: [];
            if (isset($after['status']) && $after['status'] !== ($before['status'] ?? null)) {
                $reasons[(int) $entry->getEntityId()] = $after['reason'] ?? '';
            }
        }

        return array_filter($reasons, static fn (string $reason): bool => $reason !== '');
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

    /** @return array{review: int, pay: int} requests waiting for Finance to decide, and to pay */
    public static function waitingCounts(): array
    {
        return [
            'review' => ExpenseQuery::create()->filterByStatus(ExpenseStatus::FinanceReview->value)->count(),
            'pay' => ExpenseQuery::create()->filterByStatus(ExpenseStatus::Approved->value)->count(),
        ];
    }

    /** @return iterable<Expense> other live expenses with the same amount and date */
    public function possibleDuplicates(Expense $expense): iterable
    {
        return ExpenseQuery::create()
            ->filterByAmount($expense->getAmount())
            ->filterByDate($expense->getDate('Y-m-d'))
            ->filterById($expense->getId(), Criteria::NOT_EQUAL)
            ->filterByStatus([ExpenseStatus::Declined->value, ExpenseStatus::Cancelled->value], Criteria::NOT_IN)
            ->orderById()
            ->limit(5)
            ->find();
    }

    public static function isRequest(Expense $expense): bool
    {
        return $expense->getPersonId() !== null;
    }

    /** Nobody decides their own request unless the church allows it. */
    public static function mayDecide(Expense $expense, int $actorId): bool
    {
        return $expense->getPersonId() !== $actorId || SystemConfig::getBooleanValue('bExpenseAllowSelfApproval');
    }

    /** The expense as its history stores it. How to pay the requester stays out. */
    public static function snapshot(Expense $expense): array
    {
        return [
            'personId' => $expense->getPersonId(),
            'payee' => $expense->getPayee(),
            'date' => $expense->getDate('Y-m-d'),
            'amount' => $expense->getAmount(),
            'categoryId' => $expense->getCategoryId(),
            'fundId' => $expense->getFundId(),
            'description' => $expense->getDescription(),
            'method' => $expense->getMethod(),
            'reference' => $expense->getReference(),
            'donate' => $expense->getDonate(),
            'status' => $expense->getStatus(),
            'paidDate' => $expense->getPaidDate('Y-m-d'),
        ];
    }

    /**
     * Records a bill, or a request when the data names a person. With an id, corrects a bill, the
     * category and fund of a request in review, or a returned request, which is then sent again.
     */
    public function save(?int $id, array $data, int $actorId, mixed $receipts = null): Expense
    {
        return $this->write($id, $data, $actorId, null, $receipts);
    }

    /**
     * Sends a person's own request, or with an id changes a returned one and sends it again.
     * Finance chooses the fund, so theirs is not read, and a receipt is required.
     *
     * @param mixed $receipts uploads to add
     * @param int[] $removeReceiptIds
     */
    public function submitOwn(?int $id, array $data, int $personId, mixed $receipts, array $removeReceiptIds = []): Expense
    {
        $data = array_intersect_key($data, array_flip(['version', 'date', 'amount', 'categoryId', 'description', 'payTo', 'donate']));

        return $this->write($id, $data + ['personId' => $personId], $personId, null, $receipts ?? [], true, $removeReceiptIds);
    }

    /** The requester cancels their own request, which needs no reason. */
    public function withdraw(int $id, array $data, int $personId): Expense
    {
        return $this->write($id, $data, $personId, 'withdraw', null, true);
    }

    /**
     * The category's approver decides a request waiting for them.
     *
     * @param string $decision approve, return or decline
     */
    public function decideInArea(int $id, string $decision, array $data, int $approverId): Expense
    {
        if (!in_array('area_' . $decision, ExpenseStatus::AREA_ACTIONS, true)) {
            throw new ExpenseValidationException(['action' => gettext('Invalid request.')]);
        }

        return $this->write($id, $data, $approverId, 'area_' . $decision, null, false, [], true);
    }

    /** @param string $action one of ExpenseStatus::ACTIONS */
    public function act(int $id, string $action, array $data, int $actorId): Expense
    {
        if (!in_array($action, ExpenseStatus::ACTIONS, true)) {
            throw new ExpenseValidationException(['action' => gettext('Invalid request.')]);
        }

        return $this->write($id, $data, $actorId, $action);
    }

    /**
     * @param bool $own the acting person works on their own request, and any other expense is not found
     * @param int[] $removeReceiptIds
     */
    private function write(?int $id, array $data, int $actorId, ?string $action, mixed $receipts = null, bool $own = false, array $removeReceiptIds = [], bool $area = false): Expense
    {
        $con = Propel::getWriteConnection(ExpenseTableMap::DATABASE_NAME);
        $saved = null;
        $expense = $con->transaction(function () use ($id, $data, $actorId, $action, $receipts, $own, $removeReceiptIds, $area, $con, &$saved): Expense {
            $newRequest = $id === null && isset($data['personId']);
            $requesterId = $newRequest ? self::id($data['personId'], 16777215) : null;
            // The requester is locked with the acting person, in id order, so a deletion of either waits.
            PersonDeletionService::lockPeople([$actorId, (int) $requesterId], $con);
            FinanceAuditService::lockActor($actorId, $con);

            if ($id === null) {
                $expense = (new Expense())->setCreatedDate(DateTimeUtils::getNowDateTime())->setEnteredBy($actorId);
                $before = null;
                $status = null;
            } else {
                // A copy the caller already read would hide the version another request just committed.
                ExpenseTableMap::clearInstancePool();
                $expense = ExpenseQuery::create()->filterById($id)->lockForUpdate()->findOne($con)
                    ?? throw new \OutOfBoundsException(gettext('Expense not found.'));
                if ($own && $expense->getPersonId() !== $actorId) {
                    throw new \OutOfBoundsException(gettext('Expense not found.'));
                }
                if ($area && !self::isAwaiting($expense, $actorId)) {
                    throw new \OutOfBoundsException(gettext('Expense not found.'));
                }
                if (self::id($data['version'] ?? null) !== $expense->getVersion()) {
                    throw new \DomainException(gettext('This expense changed. Reload it and try again.'));
                }
                $status = ExpenseStatus::from($expense->getStatus());
                if ($receipts !== null && !$status->acceptsReceipts(self::isRequest($expense))) {
                    throw self::notAllowed($status);
                }
                $before = self::snapshot($expense);
                $expense->setVersion($expense->getVersion() + 1);
            }

            $detail = [];
            if ($action !== null) {
                $detail = $this->applyAction($expense, $status, $action, $data, $actorId, $con);
            } elseif ($newRequest || ($status !== null && self::isRequest($expense))) {
                $action = $status?->next('update', true) === null ? 'submit' : 'update';
                $this->applyRequestFields($expense, $status, $data, $con);
                if ($newRequest) {
                    $this->setRequester($expense, $requesterId, $con);
                }
                if ($action === 'submit' && self::approverFor($expense->getCategoryId(), (int) $expense->getPersonId(), $con) !== null) {
                    $expense->setStatus(ExpenseStatus::AreaReview->value);
                }
            } else {
                $action = $status === null ? 'create' : 'update';
                $this->applyBillFields($expense, $status, $data, $con);
            }

            if ($action === 'approve' && $expense->getStatus() === ExpenseStatus::Donated->value) {
                $action = 'donate';
            }
            $expense->save($con);
            $saved = [$action, $detail['reason'] ?? ''];
            (new FinanceAuditService())->record(
                'expense.' . match (true) {
                    $action === 'withdraw' => 'cancel',
                    in_array($action, ExpenseStatus::AREA_ACTIONS, true) => substr($action, 5),
                    default => $action,
                }, FinanceAuditService::ENTITY_EXPENSE, (string) $expense->getId(), $before, self::snapshot($expense) + $detail, $actorId, $con
            );
            if ($receipts !== null) {
                $receiptService = new ExpenseReceiptService();
                foreach ($removeReceiptIds as $receiptId) {
                    $receiptService->discard($expense, $receiptId, $actorId, $con);
                }
                $receiptService->store($expense, $receipts, $actorId, $con);
                if ($own) {
                    $receiptService->requireOne($expense, $con);
                }
            }

            return $expense;
        });
        if ($saved !== null) {
            (new ExpenseNotificationService())->notify($expense, $saved[0], $actorId, $saved[1]);
        }

        return $expense;
    }

    /** @return array<string, mixed> what the history adds to the new state */
    private function applyAction(Expense $expense, ExpenseStatus $status, string $action, array $data, int $actorId, ConnectionInterface $con): array
    {
        $request = self::isRequest($expense);
        $next = $status->next($action, $request, true, $expense->getDonate()) ?? throw self::notAllowed($status);
        if ($status->next($action, $request, self::mayDecide($expense, $actorId), $expense->getDonate()) === null) {
            throw new \DomainException(gettext('This is your own request. Someone else in Finance must decide it.'));
        }

        $area = in_array($action, ExpenseStatus::AREA_ACTIONS, true);
        if ($area && $expense->getPersonId() === $actorId) {
            throw new \DomainException(gettext('This is your own request. Someone else in Finance must decide it.'));
        }

        $expense->setStatus($next->value);
        $detail = match (true) {
            $area => ['area' => true],
            // Finance decided in the approver's place; the history names who did.
            $status === ExpenseStatus::AreaReview && in_array($action, ['approve', 'return', 'decline'], true) => ['inPlaceOfApprover' => true],
            default => [],
        };
        if ($action === 'area_approve') {
            return $detail;
        }
        if ($action === 'approve') {
            $fundId = ($data['fundId'] ?? '') === '' ? $expense->getFundId() : self::id($data['fundId'], 127);
            if ($fundId === null || !self::fundExists($fundId, $con)) {
                throw new ExpenseValidationException(['fundId' => gettext('Choose a fund.')]);
            }
            $expense->setFundId($fundId);

            return $detail + ($expense->getPersonId() === $actorId ? ['selfApproved' => true] : []);
        }
        if ($action === 'pay') {
            $payment = self::validatePayment($data['payment'] ?? null);
            $expense->setPaidDate($payment['date'])
                ->setMethod($payment['method'])
                ->setReference($payment['reference'] === '' ? null : $payment['reference']);

            return [];
        }

        if ($action === 'withdraw') {
            return [];
        }

        $reason = self::text($data['reason'] ?? null);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new ExpenseValidationException(['reason' => gettext('Enter a reason of 1 to 255 characters.')]);
        }
        if ($action === 'unpay') {
            $expense->setPaidDate(null)->setMethod(null)->setReference(null);
        }

        return $detail + ['reason' => $reason];
    }

    private function setRequester(Expense $expense, ?int $requesterId, ConnectionInterface $con): void
    {
        // A copy loaded earlier (for example during API-key sign-in) would hide a family change that committed while waiting for the lock.
        PersonTableMap::clearInstancePool();
        $person = $requesterId === null ? null : PersonQuery::create()->findPk($requesterId, $con);
        if ($person === null) {
            throw new ExpenseValidationException(['personId' => gettext('Choose a person.')]);
        }
        $expense->setPersonId($requesterId)
            ->setFamId((int) $person->getFamId() ?: null)
            ->setPayee(mb_substr($person->getFullName(), 0, 100));
    }

    private function applyRequestFields(Expense $expense, ?ExpenseStatus $status, array $data, ConnectionInterface $con): void
    {
        if ($status?->next('update', true) !== null) {
            // Only what Finance decides: the amount and the rest were sent by the requester.
            $data = ['categoryId' => $data['categoryId'] ?? null, 'fundId' => $data['fundId'] ?? null, 'payTo' => $expense->getPayTo()]
                + self::snapshot($expense);
        } elseif ($status !== null && $status->next('submit', true) === null) {
            throw self::notAllowed($status);
        }
        $values = self::validateFields($data, true);
        $defaultFund = self::requireCategoryAndFund($values, $con);
        $expense->setStatus(ExpenseStatus::FinanceReview->value)
            ->setDate($values['date'])
            ->setAmount($values['amount'])
            ->setCategoryId($values['categoryId'])
            ->setFundId($values['fundId'] ?? $defaultFund)
            ->setDescription($values['description'])
            ->setDonate($values['donate'])
            ->setPayTo($values['donate'] || $values['payTo'] === '' ? null : $values['payTo']);
    }

    private function applyBillFields(Expense $expense, ?ExpenseStatus $status, array $data, ConnectionInterface $con): void
    {
        if ($status !== null && $status->next('update', false) === null) {
            throw self::notAllowed($status);
        }
        $values = self::validateFields($data);
        self::requireCategoryAndFund($values, $con);
        $expense->setPayee($values['payee'])
            ->setDate($values['date'])
            ->setPaidDate($values['date'])
            ->setAmount($values['amount'])
            ->setCategoryId($values['categoryId'])
            ->setFundId($values['fundId'])
            ->setDescription($values['description'])
            ->setMethod($values['method'] === '' ? null : $values['method'])
            ->setReference($values['reference'] === '' ? null : $values['reference']);
    }

    /** @return ?int the category's default fund */
    private static function requireCategoryAndFund(array $values, ConnectionInterface $con): ?int
    {
        $errors = [];
        $category = ExpenseCategoryQuery::create()->filterById($values['categoryId'])->lockForShare()->findOne($con);
        if ($category === null || !$category->getActive()) {
            $errors['categoryId'] = gettext('Choose an active expense category.');
        }
        if ($values['fundId'] !== null && !self::fundExists($values['fundId'], $con)) {
            $errors['fundId'] = gettext('Choose a fund.');
        }
        if ($errors !== []) {
            throw new ExpenseValidationException($errors);
        }

        return $category->getFundId();
    }

    private static function fundExists(int $fundId, ConnectionInterface $con): bool
    {
        return DonationFundQuery::create()->filterById($fundId)->lockForShare()->findOne($con) !== null;
    }

    public static function notAllowed(ExpenseStatus $status): \DomainException
    {
        return new \DomainException(sprintf(gettext('This is not possible while the expense status is %s.'), $status->label()));
    }

    /** @return array{date: string, method: string, reference: string} */
    public static function validatePayment(mixed $payment): array
    {
        $payment = is_array($payment) ? $payment : [];
        $date = DateTimeUtils::parseIsoDate($payment['date'] ?? null);
        $method = self::text($payment['method'] ?? null);
        $reference = self::text($payment['reference'] ?? null);
        $errors = [];
        if ($date === '') {
            $errors['date'] = gettext('Enter a valid date.');
        }
        if (!array_key_exists($method, self::methods())) {
            $errors['method'] = gettext('Choose a payment method.');
        }
        if (mb_strlen($reference) > 100) {
            $errors['reference'] = gettext('Enter a reference of up to 100 characters.');
        }
        if ($errors !== []) {
            throw new ExpenseValidationException($errors);
        }

        return compact('date', 'method', 'reference');
    }

    /** @param bool $request a request has no payee, method or reference of its own, and may wait for its fund */
    public static function validateFields(array $data, bool $request = false): array
    {
        $payee = self::text($data['payee'] ?? null);
        $date = DateTimeUtils::parseIsoDate($data['date'] ?? null);
        $amount = self::normalizeAmount($data['amount'] ?? null);
        $categoryId = self::id($data['categoryId'] ?? null);
        $fundId = self::id($data['fundId'] ?? null, 127);
        $description = self::text($data['description'] ?? null);
        $method = $request ? '' : self::text($data['method'] ?? null);
        $reference = $request ? '' : self::text($data['reference'] ?? null);
        $payTo = $request ? self::text($data['payTo'] ?? null) : '';
        $donate = $request && in_array($data['donate'] ?? false, [true, 1, '1', 'true', 'on'], true);
        $errors = [];
        if ($request && isset($data['personId']) && self::id($data['personId']) === null) {
            $errors['personId'] = gettext('Choose a person.');
        }
        if (!$request && ($payee === '' || mb_strlen($payee) > 100)) {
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
        if ($fundId === null && (!$request || ($data['fundId'] ?? '') !== '')) {
            $errors['fundId'] = gettext('Choose a fund.');
        }
        if ($request && $description === '') {
            $errors['description'] = gettext('Enter what the expense was for.');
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
        if (mb_strlen($payTo) > 255) {
            $errors['payTo'] = gettext('Enter how to pay them in up to 255 characters.');
        }
        if ($errors !== []) {
            throw new ExpenseValidationException($errors);
        }

        return compact('payee', 'date', 'amount', 'categoryId', 'fundId', 'description', 'method', 'reference', 'payTo', 'donate');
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
