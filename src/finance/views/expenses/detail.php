<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$fields = [
    'payee' => gettext('Payee'),
    'date' => gettext('Date'),
    'amount' => gettext('Amount'),
    'categoryId' => gettext('Category'),
    'fundId' => gettext('Fund'),
    'method' => gettext('Payment Method'),
    'reference' => gettext('Reference'),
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
        'date' => DateTimeUtils::formatDate($value),
        'categoryId', 'fundId' => $names[$field][$value] ?? (string) $value,
        'status' => ExpenseStatus::from($value)->label(),
        'method' => $methods[$value] ?? $value,
        default => (string) $value,
    };
};
$snapshot = ExpenseService::snapshot($expense);
$status = ExpenseStatus::from($expense->getStatus());
$reasonError = $errors['reason'] ?? '';
$reason = is_string($data['reason'] ?? null) ? $data['reason'] : '';
$actions = [
    'expense.create' => gettext('Expense recorded'),
    'expense.update' => gettext('Expense edited'),
    'expense.cancel' => gettext('Expense canceled'),
];
?>
<div class="container-xl">
    <?php if ($conflict !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= InputUtils::escapeHTML($conflict) ?></div>
    <?php endif; ?>
    <div class="row g-3">
        <div class="col-12 col-lg-7">
            <div class="card mb-3">
                <div class="card-header"><h2 class="card-title"><?= gettext('Expense Details') ?></h2></div>
                <dl class="row g-2 card-body mb-0">
                    <?php foreach ($fields as $field => $label): ?>
                        <dt class="col-5 col-sm-4"><?= $label ?></dt>
                        <dd class="col-7 col-sm-8 text-break"><?= InputUtils::escapeHTML($display($field, $snapshot[$field])) ?></dd>
                    <?php endforeach; ?>
                </dl>
            </div>

            <?php if ($status->canCancel()): ?>
                <details class="card" <?= $reasonError !== '' ? 'open' : '' ?>>
                    <summary class="card-body"><?= gettext('Cancel Expense') ?></summary>
                    <form method="post" class="card-body border-top">
                        <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>">
                        <input type="hidden" name="version" value="<?= (int) $expense->getVersion() ?>">
                        <label for="expense-reason" class="form-label required"><?= gettext('Reason') ?></label>
                        <textarea id="expense-reason" name="reason" rows="2" required maxlength="255"
                                  class="form-control <?= $reasonError !== '' ? 'is-invalid' : '' ?>"
                                  <?= $reasonError !== '' ? 'aria-invalid="true" aria-describedby="expense-reason-error"' : '' ?>><?= InputUtils::escapeHTML($reason) ?></textarea>
                        <?php if ($reasonError !== ''): ?>
                            <div class="invalid-feedback" id="expense-reason-error"><?= InputUtils::escapeHTML($reasonError) ?></div>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-outline-danger mt-3" <?= $conflict !== '' ? 'disabled' : '' ?>><?= gettext('Cancel Expense') ?></button>
                    </form>
                </details>
            <?php endif; ?>
        </div>

        <div class="col-12 col-lg-5">
            <div class="card">
                <div class="card-header"><h2 class="card-title"><?= gettext('History') ?></h2></div>
                <ul class="list-group list-group-flush" id="expense-history">
                <?php foreach (array_reverse($history) as $entry): ?>
                    <li class="list-group-item text-break">
                        <div class="fw-semibold"><?= InputUtils::escapeHTML($actions[$entry['action']] ?? $entry['action']) ?></div>
                        <div class="text-secondary"><?= InputUtils::escapeHTML($entry['actor']['name']) ?> · <?= InputUtils::escapeHTML(DateTimeUtils::formatDate($entry['date'], true)) ?></div>
                        <?php if (isset($entry['after']['reason'])): ?>
                            <p class="mb-0 mt-2"><?= InputUtils::escapeHTML($entry['after']['reason']) ?></p>
                        <?php endif; ?>
                        <?php if ($entry['before'] !== null): ?>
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
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
