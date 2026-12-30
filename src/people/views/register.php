<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

/**
 * @var list<int>                                  $years
 * @var int                                        $year
 * @var list<\ChurchCRM\model\ChurchCRM\LifecycleType> $types
 * @var int                                        $typeId
 * @var list<array{id: int, name: string, count: int}> $tiles
 * @var list<array<string, mixed>>                 $rows
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$registerUrl = $sRootPath . '/people/register';
$personUrl = static fn (int $id): string => $sRootPath . '/people/view/' . $id;
$showPartner = $rows !== [] && array_filter($rows, static fn (array $row): bool => $row['partnerName'] !== '') !== [];
?>

<div class="card mb-3 d-print-none">
    <div class="card-body">
        <form method="get" action="<?= $registerUrl ?>" class="row g-2 align-items-end" id="register-filter">
            <div class="col-6 col-md-4 col-lg-3">
                <label class="form-label" for="register-type"><?= gettext('Register') ?></label>
                <select class="form-select" id="register-type" name="type">
                    <option value="0"><?= gettext('All registers') ?></option>
                    <?php foreach ($types as $type) : ?>
                        <option value="<?= (int) $type->getId() ?>"<?= (int) $type->getId() === $typeId ? ' selected' : '' ?>><?= InputUtils::escapeHTML($type->getDisplayName()) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label class="form-label" for="register-year"><?= gettext('Year') ?></label>
                <select class="form-select" id="register-year" name="year">
                    <?php foreach ($years as $optionYear) : ?>
                        <option value="<?= (int) $optionYear ?>"<?= $optionYear === $year ? ' selected' : '' ?>><?= (int) $optionYear ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-auto">
                <button type="submit" class="btn btn-primary w-100"><i class="fa-solid fa-filter me-1"></i><?= gettext('Show') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="row row-cards mb-3 d-print-none" id="register-counts">
    <?php foreach ($tiles as $tile) : ?>
        <div class="col-4 col-xl-2">
            <a class="card card-sm card-link<?= $tile['id'] === $typeId ? ' border-primary' : '' ?>" href="<?= $registerUrl ?>?type=<?= (int) $tile['id'] ?>&amp;year=<?= (int) $year ?>" data-type-id="<?= (int) $tile['id'] ?>">
                <div class="card-body">
                    <div class="h2 mb-0" data-cy="register-count"><?= (int) $tile['count'] ?></div>
                    <div class="text-body-secondary text-truncate"><?= InputUtils::escapeHTML($tile['name']) ?></div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-vcenter card-table" id="register-table">
            <thead>
                <tr>
                    <th><?= gettext('Date') ?></th>
                    <th><?= gettext('Register') ?></th>
                    <th><?= gettext('Name') ?></th>
                    <?php if ($showPartner) : ?>
                        <th class="d-none d-md-table-cell d-print-table-cell"><?= gettext('Partner') ?></th>
                    <?php endif; ?>
                    <th class="d-none d-lg-table-cell d-print-table-cell"><?= gettext('Officiant') ?></th>
                    <th class="d-none d-xl-table-cell d-print-table-cell"><?= gettext('Witnesses or sponsors') ?></th>
                    <th class="d-none d-lg-table-cell d-print-table-cell"><?= gettext('Place') ?></th>
                    <th class="d-none d-md-table-cell d-print-table-cell"><?= gettext('Reference') ?></th>
                    <th class="d-none d-xl-table-cell d-print-table-cell"><?= gettext('Remarks') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($rows === []) : ?>
                    <tr><td colspan="9" class="text-body-secondary" id="register-empty"><?= gettext('No register entries for this year. Record them on each person\'s profile.') ?></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $row) : ?>
                    <tr data-entry-id="<?= (int) $row['id'] ?>">
                        <td class="text-nowrap"><?= InputUtils::escapeHTML($row['dateLabel']) ?></td>
                        <td><?= InputUtils::escapeHTML($row['typeName']) ?></td>
                        <td class="text-nowrap"><a href="<?= $personUrl((int) $row['personId']) ?>"><?= InputUtils::escapeHTML($row['personName']) ?></a></td>
                        <?php if ($showPartner) : ?>
                            <td class="d-none d-md-table-cell d-print-table-cell text-nowrap">
                                <?php if ($row['partnerId'] !== null) : ?>
                                    <a href="<?= $personUrl((int) $row['partnerId']) ?>"><?= InputUtils::escapeHTML($row['partnerName']) ?></a>
                                <?php else : ?>
                                    <?= InputUtils::escapeHTML($row['partnerName']) ?>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td class="d-none d-lg-table-cell d-print-table-cell"><?= InputUtils::escapeHTML($row['officiantName']) ?></td>
                        <td class="d-none d-xl-table-cell d-print-table-cell"><?= InputUtils::escapeHTML($row['witnesses']) ?></td>
                        <td class="d-none d-lg-table-cell d-print-table-cell"><?= InputUtils::escapeHTML($row['place']) ?></td>
                        <td class="d-none d-md-table-cell d-print-table-cell text-nowrap"><?= InputUtils::escapeHTML($row['reference']) ?></td>
                        <td class="d-none d-xl-table-cell d-print-table-cell"><?= InputUtils::escapeHTML($row['remarks']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
