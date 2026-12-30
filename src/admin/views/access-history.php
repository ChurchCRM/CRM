<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$url = SystemURLs::getRootPath() . '/admin/system/access/history';
$filters = array_filter(['action' => $action, 'actor' => $actorId], static fn ($value): bool => $value !== '' && $value !== 0);
$pageUrl = static fn (int $number): string => InputUtils::escapeAttribute($url . '?' . http_build_query($filters + ['page' => $number]));
?>
<div class="card">
    <div class="card-body">
        <form method="get" action="<?= InputUtils::escapeAttribute($url) ?>" class="row g-2 align-items-end">
            <div class="col-12 col-sm-5 col-lg-4">
                <label class="form-label" for="history-action"><?= gettext('Action') ?></label>
                <select class="form-select" id="history-action" name="action">
                    <option value=""><?= gettext('All actions') ?></option>
                    <?php foreach ($actions as $key => $label): ?>
                        <option value="<?= InputUtils::escapeAttribute((string) $key) ?>" <?= (string) $key === $action ? 'selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-sm-5 col-lg-4">
                <label class="form-label" for="history-actor"><?= gettext('Done by') ?></label>
                <select class="form-select" id="history-actor" name="actor">
                    <option value=""><?= gettext('All Users') ?></option>
                    <?php foreach ($actors as $id => $name): ?>
                        <option value="<?= (int) $id ?>" <?= (int) $id === $actorId ? 'selected' : '' ?>><?= InputUtils::escapeHTML($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" type="submit"><?= gettext('Filter') ?></button>
            </div>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-vcenter card-table" data-cy="access-history">
            <thead>
                <tr>
                    <th scope="col"><?= gettext('When') ?></th>
                    <th scope="col"><?= gettext('Done by') ?></th>
                    <th scope="col"><?= gettext('Action') ?></th>
                    <th scope="col"><?= gettext('Person affected') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr data-action="<?= InputUtils::escapeAttribute($row['key']) ?>">
                        <td class="text-nowrap"><time datetime="<?= InputUtils::escapeAttribute($row['isoTime']) ?>"><?= InputUtils::escapeHTML($row['time']) ?></time></td>
                        <td class="text-break" data-cy="history-actor"><?= InputUtils::escapeHTML($row['actor']) ?></td>
                        <td class="text-break">
                            <?= InputUtils::escapeHTML($row['action']) ?>
                            <?php if ($row['detail'] !== ''): ?>
                                <div class="small text-secondary"><?= InputUtils::escapeHTML($row['detail']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-break" data-cy="history-subject"><?= $row['subject'] === '' ? '—' : InputUtils::escapeHTML($row['subject']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($rows === []): ?>
                    <tr><td colspan="4" class="py-3 text-center text-secondary"><?= gettext('No results found') ?></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($page > 1 || $hasNext): ?>
        <div class="card-footer d-flex flex-wrap align-items-center gap-2">
            <?php if ($page > 1): ?>
                <a class="btn btn-outline-secondary" rel="prev" href="<?= $pageUrl($page - 1) ?>"><?= gettext('Previous') ?></a>
            <?php endif; ?>
            <span class="text-secondary"><?= sprintf(gettext('Page %d'), $page) ?></span>
            <?php if ($hasNext): ?>
                <a class="btn btn-outline-secondary" rel="next" href="<?= $pageUrl($page + 1) ?>"><?= gettext('Next') ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
