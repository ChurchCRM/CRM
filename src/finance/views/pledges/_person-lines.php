<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\InputUtils;

/**
 * What each member of a family pledged and gave, under the family's line (GIV-84).
 * Gifts to the family as a whole are on no person line.
 *
 * @var array<int, array<string, mixed>> $personLines person_id, name, deceased and the two amounts
 * @var string $pledgedKey key of the pledged amount in each line
 * @var string $givenKey   key of the given amount in each line
 */
if (empty($personLines)) {
    return;
}
?>
<ul class="list-unstyled small text-body-secondary fw-normal mb-0 mt-1" data-cy="person-lines">
    <?php foreach ($personLines as $line): ?>
        <li>
            <a class="text-reset" href="<?= SystemURLs::getRootPath() ?>/people/view/<?= (int) $line['person_id'] ?>"><?= InputUtils::escapeHTML($line['name']) ?></a><?php if (!empty($line['deceased'])): ?> <span class="badge bg-secondary-lt text-secondary" data-cy="person-line-deceased"><?= gettext('Deceased') ?></span><?php endif; ?>:
            <?= InputUtils::escapeHTML(sprintf(gettext('%1$s pledged, %2$s given'), CurrencyFormatter::format($line[$pledgedKey]), CurrencyFormatter::format($line[$givenKey]))) ?>
        </li>
    <?php endforeach; ?>
</ul>
