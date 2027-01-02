<?php

use ChurchCRM\Utils\InputUtils;

/**
 * A family's receipt gifts: the count and total, opening to one row per gift.
 *
 * @var array $review the family's review, as GivingStatementService::canadianReview() gives it
 * @var bool $giftListOpen whether the list starts open
 */
$giftSummary = sprintf(ngettext('%1$d gift totaling %2$s', '%1$d gifts totaling %2$s', (int) $review['gifts']), (int) $review['gifts'], $review['total']);
$inKind = $review['giftsInKind'] ?? ['gifts' => 0, 'estimate' => ''];
$allocations = count($review['giftRows']) - $inKind['gifts'];
if ($review['gifts'] !== $allocations) {
    $giftSummary = sprintf(gettext('%s (%d gifts, %d allocations)'), $review['total'], $review['gifts'], $allocations);
}
if ($inKind['gifts'] > 0) {
    $giftSummary .= ', ' . sprintf(ngettext('plus %1$d gift in kind (estimate %2$s)', 'plus %1$d gifts in kind (estimate %2$s)', (int) $inKind['gifts']), (int) $inKind['gifts'], $inKind['estimate']);
}
?>
<?php if ($review['giftRows'] === []) : ?>
<p class="text-secondary"><?= InputUtils::escapeHTML($giftSummary) ?></p>
<?php else : ?>
<details class="mb-3" data-gift-list <?= $giftListOpen ? 'open' : '' ?>>
    <summary class="text-secondary"><?= InputUtils::escapeHTML($giftSummary) ?></summary>
    <table class="table table-sm table-vcenter table-stack-md-down mt-2 mb-0">
        <thead><tr><th scope="col"><?= gettext('Date') ?></th><th scope="col"><?= gettext('Method') ?></th><th scope="col"><?= gettext('Fund') ?></th><th scope="col"><?= gettext('Memo') ?></th><th scope="col" class="text-lg-end"><?= gettext('Amount') ?></th></tr></thead>
        <tbody>
        <?php foreach ($review['giftRows'] as $gift) : ?>
        <tr data-gift-row>
            <td data-label="<?= InputUtils::escapeAttribute(gettext('Date')) ?>"><a href="<?= InputUtils::escapeAttribute($gift['url']) ?>" target="_blank" rel="noopener"><?= InputUtils::escapeHTML($gift['date']) ?></a></td>
            <td data-label="<?= InputUtils::escapeAttribute(gettext('Method')) ?>"><?= InputUtils::escapeHTML($gift['method']) ?></td>
            <td data-label="<?= InputUtils::escapeAttribute(gettext('Fund')) ?>"><?= InputUtils::escapeHTML($gift['fund']) ?></td>
            <td data-label="<?= InputUtils::escapeAttribute(gettext('Memo')) ?>" class="text-break"><?= InputUtils::escapeHTML($gift['memo']) ?></td>
            <td data-label="<?= InputUtils::escapeAttribute(gettext('Amount')) ?>" class="text-lg-end text-nowrap"><?= InputUtils::escapeHTML($gift['amount']) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</details>
<?php endif; ?>
