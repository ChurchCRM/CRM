<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$fields = [
    'payee' => $isRequest ? gettext('Requested By') : gettext('Payee'),
    'date' => gettext('Date'),
    'amount' => gettext('Amount'),
    'categoryId' => gettext('Category'),
    'fundId' => gettext('Fund'),
    'method' => gettext('Payment Method'),
    'reference' => gettext('Reference'),
    'paidDate' => gettext('Payment Date'),
    'description' => gettext('Description'),
    'status' => gettext('Status'),
];
$names = ['categoryId' => [], 'fundId' => []];
foreach ($categories as $category) {
    $names['categoryId'][$category->getId()] = $category->getName();
}
foreach ($funds as $fund) {
    $names['fundId'][$fund->getId()] = $fund->getName();
}

$methods = ExpenseService::methods();
$display = static function (string $field, mixed $value) use ($names, $methods): string {
    if ($value === null || $value === '') {
        return '—';
    }
    return match ($field) {
        'amount' => CurrencyFormatter::format($value),
        'date', 'paidDate' => DateTimeUtils::formatDate($value),
        'categoryId', 'fundId' => $names[$field][$value] ?? (string) $value,
        'status' => ExpenseStatus::from($value)->label(),
        'method' => $methods[$value] ?? $value,
        default => (string) $value,
    };
};
$snapshot = ExpenseService::snapshot($expense);
$status = ExpenseStatus::from($expense->getStatus());
$posted = $data['action'] ?? '';
$locked = $conflict !== '' ? 'disabled' : '';
$payment = static fn (string $key): string => is_string($data['payment'][$key] ?? null) ? $data['payment'][$key] : '';
$error = static fn (string $action, string $field): string => $posted === $action ? $errors[$field] ?? '' : '';
$feedback = static fn (string $action, string $field): string => $error($action, $field) === '' ? ''
    : '<div class="invalid-feedback" id="expense-' . $action . '-' . $field . '-error">' . InputUtils::escapeHTML($error($action, $field)) . '</div>';
$csrf = CSRFUtils::generateToken();
$hiddenInputs = static fn (string $action): string => '<input type="hidden" name="csrf_token" value="' . InputUtils::escapeAttribute($csrf) . '">'
    . '<input type="hidden" name="version" value="' . (int) $expense->getVersion() . '">'
    . '<input type="hidden" name="action" value="' . $action . '">';
$reasonActions = [
    'return' => gettext('Send Back'),
    'decline' => gettext('Decline'),
    'unpay' => gettext('Undo Payment'),
    'cancel' => gettext('Cancel Expense'),
];
$actions = [
    'expense.create' => gettext('Expense recorded'),
    'expense.update' => gettext('Expense edited'),
    'expense.submit' => gettext('Request sent to Finance'),
    'expense.approve' => gettext('Request approved'),
    'expense.return' => gettext('Request sent back'),
    'expense.decline' => gettext('Request declined'),
    'expense.pay' => gettext('Payment recorded'),
    'expense.unpay' => gettext('Payment undone'),
    'expense.donate' => gettext('Request approved as a donation'),
    'expense.cancel' => gettext('Expense canceled'),
    'expense.receipt.add' => gettext('Receipt added'),
    'expense.receipt.remove' => gettext('Receipt removed'),
];
$receiptUrl = SystemURLs::getRootPath() . '/api/expenses/' . $expense->getId() . '/receipts/';
$receiptsOpen = $status->acceptsReceipts($isRequest);
$receiptSlots = ExpenseReceiptService::MAX_FILES - count($receipts);
?>
<div class="container-xl">
    <?php if ($conflict !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= InputUtils::escapeHTML($conflict) ?></div>
    <?php endif; ?>
    <?php if ($uploadTooLarge): ?>
        <?php require __DIR__ . '/upload-too-large.php'; ?>
    <?php endif; ?>
    <?php foreach ($duplicates as $duplicate): ?>
        <div class="alert alert-warning" role="status" data-expense-duplicate="<?= (int) $duplicate->getId() ?>">
            <?= gettext('Another expense has the same amount and date. Check that this is not a duplicate.') ?>
            <a href="<?= InputUtils::escapeAttribute($expenseUrl . '/' . $duplicate->getId()) ?>"><?= InputUtils::escapeHTML(sprintf(gettext('Expense #%s'), $duplicate->getId()) . ' · ' . $duplicate->getPayee()) ?></a>
        </div>
    <?php endforeach; ?>
    <div class="row g-3">
        <div class="col-12 col-lg-7">
            <div class="card mb-3">
                <div class="card-header"><h2 class="card-title"><?= gettext('Expense Details') ?></h2></div>
                <dl class="row g-2 card-body mb-0" id="expense-details">
                    <?php foreach ($fields as $field => $label): ?>
                        <dt class="col-5 col-sm-4"><?= $label ?></dt>
                        <dd class="col-7 col-sm-8 text-break">
                            <?php if ($field === 'payee' && $isRequest): ?>
                                <a href="<?= InputUtils::escapeAttribute(Person::getViewURIForId($expense->getPersonId())) ?>"><?= InputUtils::escapeHTML($expense->getPayee()) ?></a>
                            <?php else: ?>
                                <?= InputUtils::escapeHTML($display($field, $snapshot[$field])) ?>
                            <?php endif; ?>
                        </dd>
                    <?php endforeach; ?>
                    <?php if ($isRequest && $expense->getDonate()): ?>
                        <dt class="col-5 col-sm-4"><?= gettext('Payment') ?></dt>
                        <dd class="col-7 col-sm-8 text-break"><?= gettext('Kept as their donation') ?></dd>
                    <?php elseif ($isRequest): ?>
                        <dt class="col-5 col-sm-4"><?= gettext('How to Pay Them') ?></dt>
                        <dd class="col-7 col-sm-8 text-break"><?= InputUtils::escapeHTML($display('payTo', $expense->getPayTo())) ?></dd>
                    <?php endif; ?>
                </dl>
            </div>

            <?php if ($status === ExpenseStatus::AreaReview): ?>
                <div class="alert alert-info" role="status" id="expense-area-review">
                    <?= InputUtils::escapeHTML(sprintf(gettext('Waiting for %s approval. Finance may decide it when the approver is away.'), $expense->getExpenseCategory()->getName())) ?>
                </div>
            <?php endif; ?>

            <?php if (!$mayDecide && in_array($status, [ExpenseStatus::AreaReview, ExpenseStatus::FinanceReview], true)): ?>
                <div class="alert alert-info" role="status" id="expense-own-request"><?= gettext('This is your own request. Someone else in Finance must decide it.') ?></div>
            <?php endif; ?>

            <?php if (in_array('approve', $allowed, true)): ?>
                <form method="post" class="card mb-3" id="expense-approve">
                    <div class="card-body">
                        <?= $hiddenInputs('approve') ?>
                        <label for="expense-approve-fund" class="form-label required"><?= gettext('Fund') ?></label>
                        <select id="expense-approve-fund" name="fundId" required class="form-select <?= $error('approve', 'fundId') !== '' ? 'is-invalid' : '' ?>">
                            <option value=""><?= gettext('Select a fund') ?></option>
                            <?php foreach ($funds as $fund): ?>
                                <option value="<?= (int) $fund->getId() ?>" <?= $expense->getFundId() === $fund->getId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($fund->getName()) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= $feedback('approve', 'fundId') ?>
                        <button type="submit" class="btn btn-primary mt-3" <?= $locked ?>><?= gettext('Approve') ?></button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if (in_array('pay', $allowed, true)): ?>
                <form method="post" class="card mb-3" id="expense-pay">
                    <div class="card-header"><h2 class="card-title"><?= gettext('Record Payment') ?></h2></div>
                    <div class="card-body">
                        <?= $hiddenInputs('pay') ?>
                        <div class="row g-3">
                            <div class="col-12 col-md-4">
                                <label for="expense-pay-date" class="form-label required"><?= gettext('Payment Date') ?></label>
                                <input type="date" id="expense-pay-date" name="payment[date]" required class="form-control <?= $error('pay', 'date') !== '' ? 'is-invalid' : '' ?>"
                                       value="<?= InputUtils::escapeAttribute($payment('date') ?: DateTimeUtils::getTodayDate()) ?>">
                                <?= $feedback('pay', 'date') ?>
                            </div>
                            <div class="col-12 col-md-4">
                                <label for="expense-pay-method" class="form-label required"><?= gettext('Payment Method') ?></label>
                                <select id="expense-pay-method" name="payment[method]" required class="form-select <?= $error('pay', 'method') !== '' ? 'is-invalid' : '' ?>">
                                    <option value=""></option>
                                    <?php foreach ($methods as $method => $name): ?>
                                        <option value="<?= $method ?>" <?= $payment('method') === $method ? 'selected' : '' ?>><?= $name ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?= $feedback('pay', 'method') ?>
                            </div>
                            <div class="col-12 col-md-4">
                                <label for="expense-pay-reference" class="form-label"><?= gettext('Reference') ?></label>
                                <input type="text" id="expense-pay-reference" name="payment[reference]" maxlength="100" class="form-control <?= $error('pay', 'reference') !== '' ? 'is-invalid' : '' ?>"
                                       value="<?= InputUtils::escapeAttribute($payment('reference')) ?>">
                                <?= $feedback('pay', 'reference') ?>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary mt-3" <?= $locked ?>><?= gettext('Record Payment') ?></button>
                    </div>
                </form>
            <?php endif; ?>

            <?php foreach (array_intersect_key($reasonActions, array_flip($allowed)) as $action => $label): ?>
                <?php $reasonError = $error($action, 'reason'); ?>
                <details class="card mb-3" id="expense-<?= $action ?>" <?= $reasonError !== '' ? 'open' : '' ?>>
                    <summary class="card-body"><?= $label ?></summary>
                    <form method="post" class="card-body border-top">
                        <?= $hiddenInputs($action) ?>
                        <label for="expense-<?= $action ?>-reason" class="form-label required"><?= gettext('Reason') ?></label>
                        <textarea id="expense-<?= $action ?>-reason" name="reason" rows="2" required maxlength="255"
                                  class="form-control <?= $reasonError !== '' ? 'is-invalid' : '' ?>"
                                  <?= $reasonError !== '' ? 'aria-invalid="true" aria-describedby="expense-' . $action . '-reason-error"' : '' ?>><?= InputUtils::escapeHTML($posted === $action && is_string($data['reason'] ?? null) ? $data['reason'] : '') ?></textarea>
                        <?= $feedback($action, 'reason') ?>
                        <button type="submit" class="btn btn-outline-danger mt-3" <?= $locked ?>><?= $label ?></button>
                    </form>
                </details>
            <?php endforeach; ?>
        </div>

        <div class="col-12 col-lg-5">
            <div class="card mb-3" id="expense-receipts">
                <div class="card-header"><h2 class="card-title"><?= gettext('Receipts') ?></h2></div>
                <ul class="list-group list-group-flush">
                <?php if ($receipts === []): ?>
                    <li class="list-group-item text-secondary"><?= gettext('No receipt') ?></li>
                <?php endif; ?>
                <?php foreach ($receipts as $receipt): ?>
                    <?php $href = InputUtils::escapeAttribute($receiptUrl . $receipt->getId()); ?>
                    <li class="list-group-item">
                        <?php if ($receipt->getType() !== 'application/pdf'): ?>
                            <a href="<?= $href ?>" target="_blank" rel="noopener">
                                <img src="<?= $href ?>" alt="<?= InputUtils::escapeAttribute($receipt->getName()) ?>" class="img-fluid rounded mb-2" loading="lazy">
                            </a>
                        <?php endif; ?>
                        <div class="d-flex align-items-center gap-2">
                            <i class="fa-solid <?= $receipt->getType() === 'application/pdf' ? 'fa-file-pdf' : 'fa-image' ?>" aria-hidden="true"></i>
                            <a href="<?= $href ?>" class="text-break me-auto" target="_blank" rel="noopener"><?= InputUtils::escapeHTML($receipt->getName()) ?></a>
                            <?php if ($receiptsOpen): ?>
                                <form method="post">
                                    <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute($csrf) ?>">
                                    <input type="hidden" name="action" value="removeReceipt">
                                    <input type="hidden" name="receiptId" value="<?= (int) $receipt->getId() ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" data-remove-receipt><?= gettext('Remove') ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ul>
                <?php if (isset($errors['receipts']) && !($receiptsOpen && $receiptSlots > 0)): ?>
                    <div class="card-body text-danger" role="alert"><?= InputUtils::escapeHTML($errors['receipts']) ?></div>
                <?php endif; ?>
                <?php if ($receiptsOpen && $receiptSlots > 0): ?>
                    <form method="post" enctype="multipart/form-data" class="card-body border-top">
                        <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute($csrf) ?>">
                        <input type="hidden" name="action" value="addReceipts">
                        <?php require __DIR__ . '/receipt-input.php'; ?>
                        <button type="submit" class="btn btn-primary mt-3"><?= gettext('Add Receipt') ?></button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="card-header"><h2 class="card-title"><?= gettext('History') ?></h2></div>
                <ul class="list-group list-group-flush" id="expense-history">
                <?php foreach (array_reverse($history) as $entry): ?>
                    <li class="list-group-item text-break">
                        <div class="fw-semibold"><?= InputUtils::escapeHTML($actions[$entry['action']] ?? $entry['action']) ?></div>
                        <div class="text-secondary"><?= InputUtils::escapeHTML($entry['actor']['name']) ?> · <?= InputUtils::escapeHTML(DateTimeUtils::formatDate($entry['date'], true)) ?></div>
                        <?php if ($entry['after']['area'] ?? false): ?>
                            <p class="mb-0 mt-2"><?= gettext('Decided by the area approver') ?></p>
                        <?php endif; ?>
                        <?php if ($entry['after']['inPlaceOfApprover'] ?? false): ?>
                            <p class="mb-0 mt-2"><?= gettext('Decided by Finance in place of the area approver') ?></p>
                        <?php endif; ?>
                        <?php if ($entry['after']['selfApproved'] ?? false): ?>
                            <p class="mb-0 mt-2"><?= gettext('Approved their own request') ?></p>
                        <?php endif; ?>
                        <?php if (isset($entry['after']['reason'])): ?>
                            <p class="mb-0 mt-2"><?= InputUtils::escapeHTML($entry['after']['reason']) ?></p>
                        <?php endif; ?>
                        <?php if (isset($entry['after']['receipt']) || isset($entry['before']['receipt'])): ?>
                            <p class="mb-0 mt-2"><?= InputUtils::escapeHTML($entry['after']['receipt'] ?? $entry['before']['receipt']) ?></p>
                        <?php elseif ($entry['before'] !== null): ?>
                            <dl class="mb-0 mt-2">
                            <?php foreach ($fields as $field => $label): ?>
                                <?php
                                $before = $entry['before'][$field] ?? null;
                                $after = $entry['after'][$field] ?? null;
                                ?>
                                <?php if ($before !== $after): ?>
                                    <dt><?= $label ?></dt>
                                    <dd><?= InputUtils::escapeHTML(sprintf(gettext('%1$s → %2$s'), $display($field, $before), $display($field, $after))) ?></dd>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            </dl>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-expenses.min.js') ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
