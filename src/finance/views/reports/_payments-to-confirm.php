<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\InputUtils;

/**
 * The payments to look at before statements go out, one section per list
 * (GivingStatementService::paymentsToConfirm()). Flagged payments are shown open;
 * the lists of payments that stay on the statements open with Review, unless $confirmOpen
 * shows every list.
 *
 * @var array<string, array{count: int, allocations: int, anonymous: int, total: string, text: string, statements: array<int, array{name: string, url: string, total: string, payments: array<int, array<string, string>>}>}> $toConfirm
 * @var string $confirmPrefix id prefix, unique on the page
 * @var bool|null $confirmOpen
 */

$confirmIcons = [
    GivingStatementService::CONFIRM_PROBLEM => 'fa-ban text-danger',
    GivingStatementService::CONFIRM_OPEN_DEPOSIT => 'fa-credit-card text-warning',
    GivingStatementService::CONFIRM_NO_DEPOSIT => 'fa-circle-question text-warning',
    GivingStatementService::CONFIRM_IMPORTED => 'fa-file-import text-secondary',
];
?>
<div class="list-group list-group-flush" id="<?= InputUtils::escapeAttribute($confirmPrefix) ?>List">
    <?php foreach ($toConfirm as $category => $list) : ?>
        <?php if ($list['count'] === 0) {
            continue;
        } ?>
        <?php $listId = $confirmPrefix . ucfirst($category); $open = ($confirmOpen ?? false) || $category === GivingStatementService::CONFIRM_PROBLEM; ?>
        <div class="list-group-item" data-confirm="<?= InputUtils::escapeAttribute($category) ?>">
            <div class="d-flex align-items-start gap-2">
                <i class="fa-solid <?= $confirmIcons[$category] ?> mt-1"></i>
                <div class="flex-grow-1">
                    <p class="mb-0" data-confirm-text><?= InputUtils::escapeHTML($list['text']) ?></p>
                    <?php if ($category === GivingStatementService::CONFIRM_NO_DEPOSIT) : ?>
                        <a class="small" href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/payment/undeposited') ?>" data-confirm-undeposited><?= gettext('See every payment not on a deposit') ?></a>
                    <?php endif; ?>
                </div>
                <?php if ($list['statements'] !== [] && !$open) : ?>
                    <button class="btn btn-sm btn-outline-secondary flex-shrink-0" type="button" data-bs-toggle="collapse" data-bs-target="#<?= InputUtils::escapeAttribute($listId) ?>" aria-expanded="false" aria-controls="<?= InputUtils::escapeAttribute($listId) ?>"><?= gettext('Review') ?></button>
                <?php endif; ?>
            </div>
            <?php if ($list['statements'] !== []) : ?>
                <div class="collapse<?= $open ? ' show' : '' ?> mt-2" id="<?= InputUtils::escapeAttribute($listId) ?>">
                    <div class="table-responsive">
                        <table class="table table-sm table-vcenter mb-0">
                            <thead>
                                <tr><th><?= gettext('Date') ?></th><th><?= gettext('Method') ?></th><th><?= gettext('Fund') ?></th><th class="text-end"><?= gettext('Amount') ?></th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($list['statements'] as $statement) : ?>
                                    <tr><th colspan="3" data-confirm-statement><?php if ($statement['url'] !== '') : ?><a href="<?= InputUtils::escapeAttribute($statement['url']) ?>"><?= InputUtils::escapeHTML($statement['name']) ?></a><?php else : ?><?= InputUtils::escapeHTML($statement['name']) ?><?php endif; ?></th><th class="text-end" data-confirm-statement-total><?= InputUtils::escapeHTML($statement['total']) ?></th></tr>
                                    <?php foreach ($statement['payments'] as $payment) : ?>
                                        <tr data-confirm-payment>
                                            <td><a href="<?= InputUtils::escapeAttribute($payment['url']) ?>"><?= InputUtils::escapeHTML($payment['date']) ?></a></td>
                                            <td><?= InputUtils::escapeHTML($payment['method']) ?></td>
                                            <td><?= InputUtils::escapeHTML($payment['fund']) ?></td>
                                            <td class="text-end"><?= InputUtils::escapeHTML($payment['amount']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
