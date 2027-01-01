<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$csrf = CSRFUtils::generateToken();
$categoryUrl = $expenseUrl . '/categories';
?>
<div class="container-xl">
    <?php if ($problem !== ''): ?>
        <div class="alert alert-warning" id="expense-category-problem" role="alert"><?= InputUtils::escapeHTML($problem) ?></div>
    <?php endif; ?>
    <div class="card mb-3">
        <div class="card-header"><h2 class="card-title"><?= gettext('Add Expense Category') ?></h2></div>
        <?php
        $category = null;
        require __DIR__ . '/category-form.php';
        ?>
    </div>
    <div class="card">
        <div class="list-group list-group-flush">
            <?php foreach ($categories as $category): ?>
                <details class="list-group-item px-0 py-0" <?= $errorId === $category->getId() ? 'open' : '' ?>>
                    <summary class="p-3">
                        <span class="fw-semibold"><?= InputUtils::escapeHTML($category->getName()) ?></span>
                        <?php if (!$category->getActive()): ?>
                            <span class="badge bg-secondary-lt text-secondary ms-2"><?= gettext('Inactive') ?></span>
                        <?php endif; ?>
                        <?php if ($category->getDonationFund() !== null): ?>
                            <span class="text-secondary ms-2"><?= InputUtils::escapeHTML($category->getDonationFund()->getName()) ?></span>
                        <?php endif; ?>
                        <?php if ($category->getApproverId() !== null && ($approver = PersonQuery::create()->findPk($category->getApproverId())) !== null): ?>
                            <span class="text-secondary ms-2" data-category-approver><?= InputUtils::escapeHTML(sprintf(gettext('Approver: %s'), $approver->getFullName())) ?></span>
                        <?php endif; ?>
                    </summary>
                    <?php require __DIR__ . '/category-form.php'; ?>
                </details>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-expenses.min.js') ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
