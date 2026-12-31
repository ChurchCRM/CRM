<?php

use ChurchCRM\Utils\InputUtils;

/**
 * Households marked as next of kin for the family on this record.
 *
 * @var list<array{familyName: string, typeLabel: string, uri: string}> $nextOfKin
 */
if ($nextOfKin === []) {
    return;
}
?>
<div class="alert alert-info" id="next-of-kin" role="status">
    <div class="fw-bold mb-1"><i class="fa-solid fa-phone me-1" aria-hidden="true"></i><?= gettext('Next of Kin') ?></div>
    <ul class="list-unstyled mb-0">
        <?php foreach ($nextOfKin as $kin) { ?>
        <li><?= sprintf(
            gettext('Next of kin: %1$s, relationship: %2$s'),
            '<a href="' . InputUtils::escapeAttribute($kin['uri']) . '">' . InputUtils::escapeHTML($kin['familyName']) . '</a>',
            InputUtils::escapeHTML($kin['typeLabel'])
        ) ?></li>
        <?php } ?>
    </ul>
</div>
