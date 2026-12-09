<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

/**
 * @var string $sRootPath
 * @var array  $fiscalYears [{id, label}]
 * @var array  $funds       [{id, name}]
 * @var array  $criteria    {fyId, fundId}
 * @var array  $rows        GivingByPersonService::rows()
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$pageUrl = SystemURLs::getRootPath() . '/finance/reports/giving-by-person';
?>

<form method="get" action="<?= InputUtils::escapeAttribute($pageUrl) ?>" id="givingByPersonForm" class="card mb-3">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-sm-6 col-md-4">
                <label class="form-label" for="fyid"><?= gettext('Fiscal Year') ?></label>
                <select class="form-select" name="fyid" id="fyid">
                    <?php foreach ($fiscalYears as $fiscalYear) : ?>
                        <option value="<?= (int) $fiscalYear['id'] ?>" <?= $criteria['fyId'] === $fiscalYear['id'] ? 'selected' : '' ?>><?= InputUtils::escapeHTML($fiscalYear['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-sm-6 col-md-4">
                <label class="form-label" for="fund"><?= gettext('Fund') ?></label>
                <select class="form-select" name="fund" id="fund">
                    <option value=""><?= gettext('All Funds') ?></option>
                    <?php foreach ($funds as $fund) : ?>
                        <option value="<?= (int) $fund['id'] ?>" <?= $criteria['fundId'] === $fund['id'] ? 'selected' : '' ?>><?= InputUtils::escapeHTML($fund['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary" id="showGivingByPerson"><i class="fa-solid fa-play me-1"></i><?= gettext('Run Report') ?></button>
                <?php if ($rows !== []) : ?>
                    <button type="submit" class="btn btn-outline-primary" id="downloadGivingByPersonCsv" formaction="<?= InputUtils::escapeAttribute($pageUrl . '/download') ?>"><i class="fa-solid fa-file-csv me-1"></i><?= gettext('Download CSV') ?></button>
                <?php endif; ?>
            </div>
        </div>
        <p class="form-text mb-0 mt-3"><?= gettext('Gifts and pledges credited to a person. Gifts to a family as a whole are in the family pledge reports.') ?></p>
    </div>
</form>

<div class="card">
    <?php if ($rows === []) : ?>
        <div class="card-body">
            <div class="empty">
                <p class="empty-title"><?= gettext('Nothing is credited to a person in this fiscal year.') ?></p>
            </div>
        </div>
    <?php else : ?>
        <div class="table-responsive">
            <table id="givingByPerson" class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th><?= gettext('Person') ?></th>
                        <th class="d-none d-md-table-cell"><?= gettext('Family') ?></th>
                        <th><?= gettext('Fund') ?></th>
                        <th class="text-end"><?= gettext('Pledged') ?></th>
                        <th class="text-end"><?= gettext('Given') ?></th>
                        <th class="text-end"><?= gettext('Remaining') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row) : ?>
                        <tr data-person-id="<?= (int) $row['personId'] ?>" data-fund-id="<?= (int) $row['fundId'] ?>">
                            <td class="fw-bold"><a href="<?= $sRootPath ?>/people/view/<?= (int) $row['personId'] ?>"><?= InputUtils::escapeHTML($row['name']) ?></a><?php if ($row['deceased']) : ?> <span class="badge bg-secondary-lt text-secondary" data-cy="giving-by-person-deceased"><?= gettext('Deceased') ?></span><?php endif; ?></td>
                            <td class="d-none d-md-table-cell">
                                <?php if ($row['familyId'] !== null) : ?>
                                    <a href="<?= $sRootPath ?>/people/family/<?= (int) $row['familyId'] ?>"><?= InputUtils::escapeHTML($row['familyName']) ?></a>
                                <?php else : ?>
                                    <span class="text-body-secondary"><?= InputUtils::escapeHTML($row['familyName']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= InputUtils::escapeHTML($row['fundName']) ?></td>
                            <td class="text-end text-nowrap" data-field="pledged"><?= $row['pledged'] !== null ? InputUtils::escapeHTML($row['pledged']) : '<span class="text-body-secondary">—</span>' ?></td>
                            <td class="text-end text-nowrap fw-bold" data-field="given"><?= InputUtils::escapeHTML($row['given']) ?></td>
                            <td class="text-end text-nowrap" data-field="remaining">
                                <?php if ($row['remaining'] === null) : ?>
                                    <span class="text-body-secondary"><?= gettext('No pledge') ?></span>
                                <?php else : ?>
                                    <?= InputUtils::escapeHTML($row['remaining']) ?>
                                    <small class="d-block text-body-secondary"><?= InputUtils::escapeHTML((string) $row['percent']) ?></small>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
