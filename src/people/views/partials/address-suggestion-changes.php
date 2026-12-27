<?php

use ChurchCRM\Utils\InputUtils;

/** @var array{changes: list<array{field: string, label: string, from: string, to: string}>} $addressSuggestion */
?>
<ul class="list-unstyled mb-0">
    <?php foreach ($addressSuggestion['changes'] as $change) : ?>
    <li class="text-break" data-suggestion-field="<?= InputUtils::escapeAttribute($change['field']) ?>">
        <span class="text-secondary"><?= InputUtils::escapeHTML($change['label']) ?>:</span>
        <?php if ($change['from'] !== '') : ?>
        <del><?= InputUtils::escapeHTML($change['from']) ?></del>
        <i class="fa-solid fa-arrow-right mx-1" aria-hidden="true"></i>
        <?php endif; ?>
        <strong><?= InputUtils::escapeHTML($change['to']) ?></strong>
    </li>
    <?php endforeach; ?>
</ul>
