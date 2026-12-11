<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

/**
 * @var array<int, array{familyId: int, name: string, ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string}> $results
 * @var int $year
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
$base = SystemURLs::getRootPath() . '/finance/receipts';
$issued = count(array_filter($results, static fn (array $result): bool => $result['ok']));
?>

<div class="alert <?= $issued === count($results) ? 'alert-success' : 'alert-warning' ?>" role="status" id="issueSummary">
    <?= InputUtils::escapeHTML(sprintf(gettext('%1$d of %2$d receipts issued for %3$d.'), $issued, count($results), $year)) ?>
    <?php if ($issued < count($results)) : ?><?= gettext('A receipt that could not be issued keeps its number as cancelled. Fix the problem, then review and issue that family again.') ?><?php endif; ?>
</div>

<div class="card mb-3">
    <div class="table-responsive">
        <table class="table table-vcenter card-table" id="issueResults">
            <thead><tr><th><?= gettext('Family') ?></th><th><?= gettext('Receipt No.') ?></th><th><?= gettext('Result') ?></th><th></th></tr></thead>
            <tbody>
                <?php foreach ($results as $result) : ?>
                <tr data-family-id="<?= (int) $result['familyId'] ?>" data-ok="<?= $result['ok'] ? '1' : '0' ?>">
                    <td><?= InputUtils::escapeHTML($result['name']) ?></td>
                    <td><?php if ($result['receiptId'] !== null) : ?><a href="<?= InputUtils::escapeAttribute($base . '/' . $result['receiptId']) ?>"><?= InputUtils::escapeHTML((string) $result['serial']) ?></a><?php endif; ?></td>
                    <td class="<?= $result['ok'] ? 'text-success' : 'text-danger' ?>"><?= InputUtils::escapeHTML($result['message']) ?></td>
                    <td class="text-end"><?php if ($result['ok']) : ?><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute($base . '/' . $result['receiptId'] . '/original') ?>"><i class="fa-solid fa-file-pdf me-1"></i><?= gettext('Download Original') ?></a><?php endif; ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="d-flex flex-wrap gap-2">
    <a class="btn btn-primary" href="<?= InputUtils::escapeAttribute($base . '?year=' . $year) ?>"><?= gettext('Open the Receipt Register') ?></a>
    <a class="btn btn-outline-secondary" href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/reports/giving-statements?template=canadian') ?>"><?= gettext('Issue More Receipts') ?></a>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
