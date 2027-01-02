<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\FinanceImportCsv;
use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$url = SystemURLs::getRootPath() . '/admin/import/finance';
$escape = InputUtils::escapeHTML(...);
$attr = InputUtils::escapeAttribute(...);
$draft ??= [];
$families ??= [];
$step = isset($summary) ? 7 : $step;
$familyLabel = static function (int $id) use ($families, $escape): string {
    $label = $escape($families[$id]['Name'] ?? '');
    if (isset($families[$id]['DateDeactivated'])) {
        $label .= ' <span class="badge bg-secondary-lt text-secondary ms-1">' . $escape(gettext('Inactive')) . '</span>';
    }

    return $label;
};
$importSource = ImportSourceProfiles::resolve($draft['source'] ?? null);
$types = FinanceImportCsv::types();
$headings = [
    1 => gettext('What are you bringing over?'),
    2 => gettext('Upload CSV'),
    3 => gettext('Check the Column Matches'),
    4 => gettext('Match families'),
    5 => gettext('Map funds'),
    6 => gettext('Preview import'),
    7 => gettext('Import summary'),
];
// The last heading is the summary screen, which is not a step.
$importStepTotal = count($headings) - 1;
$revision = $draft['revision'] ?? '';
?>

<?php if ($step === 1): ?>
<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title"><i class="fa-solid fa-circle-info me-2"></i><?= gettext('How the Finance Import Works') ?></h3>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-4">
                <div class="card card-sm h-100">
                    <div class="card-body">
                        <h4 class="card-title text-primary"><i class="fa-solid fa-upload me-2"></i><?= gettext('1. Upload your export') ?></h4>
                        <p class="text-secondary mb-0"><?= gettext('Upload an export with column headings. You will choose which columns to use in the next step.') ?></p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card card-sm h-100">
                    <div class="card-body">
                        <h4 class="card-title text-info"><i class="fa-solid fa-table-columns me-2"></i><?= gettext('2. Map and match') ?></h4>
                        <p class="text-secondary mb-0"><?= gettext('Match each column, family and fund to what you have in ChurchCRM.') ?></p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card card-sm h-100">
                    <div class="card-body">
                        <h4 class="card-title text-success"><i class="fa-solid fa-circle-check me-2"></i><?= gettext('3. Preview and import') ?></h4>
                        <p class="text-secondary mb-0"><?= gettext('Check the totals first. Nothing is saved until you commit the import.') ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

        <div class="card mb-3 border-top border-warning border-3">
            <div class="card-header">
                <?php if ($step <= $importStepTotal): ?>
                    <?php
                    $importStep = $step;
                    $importStepTitle = $headings[$step];
                    $importStepIcon = 'fa-file-invoice-dollar';
                    require __DIR__ . '/import-step-heading.php';
                    ?>
                <?php else: ?>
                    <h3 class="card-title"><i class="fa-solid fa-file-invoice-dollar me-2"></i><?= $headings[$step] ?></h3>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger" role="alert">
                        <?php if ($step === 6): ?>
                            <strong><?= gettext('No records or funds were imported.') ?></strong>
                        <?php endif; ?>
                        <?= $escape($error) ?>
                    </div>
                <?php endif; ?>

                <?php if ($step < 7): ?>
                    <form id="finance-import-form" method="post" action="<?= $attr($url) ?>" <?= $step === 2 ? 'enctype="multipart/form-data"' : '' ?>>
                        <?= CSRFUtils::getTokenInputField() ?>
                        <input type="hidden" name="revision" value="<?= $attr($revision) ?>">
                <?php endif; ?>

                <?php switch ($step):
                    case 1: ?>
                        <fieldset>
                            <legend class="form-label"><?= gettext('Choose which records to import') ?></legend>
                            <p class="text-secondary"><?= gettext('Import people and families first so their gifts can be matched to existing records.') ?></p>
                            <?php foreach ($types as $value => $label): ?>
                                <label class="form-check mb-3">
                                    <input type="radio" class="form-check-input" name="mode" value="<?= $attr($value) ?>" <?= ($draft['mode'] ?? 'Payment') === $value ? 'checked' : '' ?>>
                                    <span class="form-check-label"><?= $label ?></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                        <?php break;
                    case 2: ?>
                        <?php require __DIR__ . '/import-source-select.php'; ?>
                        <?php if ($draft['mode'] === 'both'): ?>
                            <p class="text-secondary"><?= gettext('If your system exports separate files, import each file on its own or combine the records into one CSV and add a column with Payment or Pledge on each row.') ?></p>
                        <?php endif; ?>
                        <div id="dropzone" class="dropzone-area text-center p-5 rounded position-relative">
                            <input type="file" id="finance-import-file" name="csv" class="position-absolute top-0 start-0 w-100 h-100 opacity-0" aria-label="<?= gettext('CSV File') ?>" accept=".csv,.tsv,text/csv,text/tab-separated-values" data-max-bytes="<?= FinanceImportCsv::maxBytes() ?>" <?= isset($draft['csv']) ? '' : 'required' ?>>
                            <i class="fa-solid fa-file-arrow-up fa-4x text-body-secondary mb-3 d-block"></i>
                            <p class="mb-1 fw-bold" id="finance-file-name"><?= gettext('Drag and drop your CSV file here') ?></p>
                            <p class="text-body-secondary mb-0"><?= gettext('or click to browse') ?></p>
                        </div>
                        <div class="form-text" id="finance-upload-limit"><?= $escape(sprintf(gettext('Use a CSV file saved as UTF-8 (in Excel, pick "CSV UTF-8"), with up to 5,000 rows and a size of %s or less. Commas, semicolons, and tabs are all supported.'), SystemService::humanFilesize(FinanceImportCsv::maxBytes()))) ?></div>
                        <div class="alert alert-danger mt-2 d-none" id="finance-file-too-large" role="alert"><?= $escape(FinanceImportCsv::tooLargeMessage()) ?></div>
                        <?php if (isset($draft['csv'])): ?>
                            <p class="mt-2"><?= gettext('Choose a file to replace the current upload or continue with it.') ?></p>
                        <?php endif; ?>
                        <?php break;
                    case 3: ?>
                        <?php if (!empty($draft['rowErrors'])): ?>
                            <input type="hidden" name="rowErrorToken" value="<?= $attr(FinanceImportCsv::rowErrorSignature($draft['mode'], $draft['mapping'] ?? [], $draft['dateOrder'] ?? '', $draft['decimal'] ?? '', $draft['rowErrors'])) ?>">
                            <div class="alert alert-warning" id="finance-row-errors">
                                <p class="mb-2"><?= gettext('These records cannot be read:') ?></p>
                                <ul class="mb-0">
                                    <?php foreach ($draft['rowErrors'] as $rowError): ?>
                                        <li><?= $escape($rowError) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                        <p><strong id="finance-import-source-name"><?= $escape(ImportSourceProfiles::options()[$importSource]) ?></strong></p>
                        <p><?= gettext('Check where each column will go in ChurchCRM. You can change any match for this import.') ?></p>
                        <div class="row mb-3">
                            <label for="finance-date-order" class="col-md-4 col-form-label"><?= gettext('Source Date Order') ?></label>
                            <div class="col-md-8">
                                <select id="finance-date-order" name="dateOrder" class="form-select" aria-describedby="finance-date-order-help">
                                    <?php foreach (FinanceImportCsv::dateOrders() as $value => $label): ?>
                                        <option value="<?= $attr($value) ?>" <?= ($draft['dateOrder'] ?? 'iso') === $value ? 'selected' : '' ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text" id="finance-date-order-help"><?= gettext('Select the date order used in the export. Dates beginning with a four-digit year are always read as year, month, day.') ?></div>
                            </div>
                        </div>
                        <div class="row mb-3">
                            <label for="finance-decimal" class="col-md-4 col-form-label"><?= gettext('Decimal Separator') ?></label>
                            <div class="col-md-8">
                                <?php $decimal = $draft['decimal'] ?? (SystemConfig::getValue('sDecimalSeparator') === ',' ? ',' : '.'); ?>
                                <select id="finance-decimal" name="decimal" class="form-select" aria-describedby="finance-decimal-help">
                                    <?php foreach (FinanceImportCsv::decimalSeparators() as $value => $label): ?>
                                        <option value="<?= $attr($value) ?>" <?= $decimal === $value ? 'selected' : '' ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text" id="finance-decimal-help"><?= gettext('Select how the export writes cents. Refunds, negative amounts and zero amounts are listed as skipped in the preview.') ?></div>
                            </div>
                        </div>
                        <?php $suggested = FinanceImportCsv::suggestMapping($draft['csv']['headers'], $draft['mode'], $importSource); ?>
                        <?php foreach (FinanceImportCsv::fields($draft['mode']) as $key => [$label, $hint, $required]): ?>
                            <?php $selected = $draft['mapping'][$key] ?? $suggested[$key] ?? null; ?>
                            <div class="row mb-3">
                                <label for="finance-map-<?= $key ?>" class="col-md-4 col-form-label <?= $required ? 'required' : '' ?>"><?= $label ?></label>
                                <div class="col-md-8">
                                    <select id="finance-map-<?= $key ?>" name="mapping[<?= $key ?>]" class="form-select"
                                            aria-describedby="finance-help-<?= $key ?>" <?= $required ? 'required' : '' ?>>
                                        <option value=""><?= $required ? gettext('Choose a column') : gettext('Needs a Match') ?></option>
                                        <?php foreach ($draft['csv']['headers'] as $index => $header): ?>
                                            <option value="<?= $index ?>" <?= $selected === $index || $selected === (string) $index ? 'selected' : '' ?>><?= $escape($header) ?> (<?= $index + 1 ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text" id="finance-help-<?= $key ?>">
                                        <?= $hint ?>
                                        <?php if ($key === 'family'): ?>
                                            <?= gettext('A family ID from another system matches only when it is stored as the External Family ID.') ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <?php break;
                    case 4: ?>
                        <?php
                        $unmatched = count(array_keys($draft['matches'], null, true));
                        $overlapping = array_filter($draft['matchDetails'] ?? [], static fn (array $match): bool => $match['overlaps'] !== []);
                        $viaLabels = [
                            'externalId' => gettext('External Family ID'),
                            'envelope' => gettext('Envelope Number'),
                            'name' => gettext('Family Name'),
                        ];
                        ?>
                        <p><?= gettext('ChurchCRM tries an exact External Family ID first, then an envelope number, then an exact family name.') ?></p>
                        <p id="finance-family-counts"><?= $overlapping === []
                            ? sprintf(gettext('%1$d matched, %2$d to review'), count($draft['matches']) - $unmatched, $unmatched)
                            : sprintf(gettext('%1$d matched, %2$d to review, %3$d overlapping'), count($draft['matches']) - $unmatched - count($overlapping), $unmatched, count($overlapping)) ?></p>
                        <?php if ($unmatched > 0 || $overlapping !== []): ?>
                            <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true"></button>
                            <datalist id="finance-family-options">
                                <?php foreach ($families as $family): ?>
                                    <option value="<?= (int) $family['Id'] ?>"><?= $escape($family['Name']) ?><?php if ($family['DateDeactivated'] !== null): ?> (<?= $escape(gettext('Inactive')) ?>)<?php endif; ?></option>
                                <?php endforeach; ?>
                            </datalist>
                            <p class="text-secondary"><?= gettext('Type a family name to find its ID, enter the ID directly, or click Skip to leave a row out.') ?></p>
                        <?php endif; ?>
                        <?php if ($unmatched > 0): ?>
                            <div class="table-responsive mb-3">
                                <table class="table table-vcenter" id="finance-unmatched">
                                    <thead><tr><th><?= gettext('CSV Row') ?></th><th><?= gettext('Family in File') ?></th><th><?= gettext('Existing Family') ?></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($draft['matches'] as $number => $id): ?>
                                            <?php if ($id !== null) { continue; } ?>
                                            <tr>
                                                <th scope="row" id="finance-family-row-<?= $number ?>"><?= $number ?></th>
                                                <td><?= $escape($draft['records'][$number]['family']) ?></td>
                                                <td>
                                                    <div class="d-flex gap-2 align-items-center">
                                                        <input type="text" class="form-control" name="family[<?= $number ?>]" list="finance-family-options"
                                                               aria-labelledby="finance-family-row-<?= $number ?>" value="<?= $attr($draft['familyChoices'][$number] ?? '') ?>">
                                                        <button type="submit" name="skipRow" value="<?= $number ?>" class="btn btn-outline-secondary btn-sm flex-shrink-0"
                                                                aria-label="<?= $attr(sprintf(gettext('Skip row %d'), $number)) ?>"><?= gettext('Skip') ?></button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <button type="submit" name="action" value="skip-unmatched" class="btn btn-outline-secondary mb-3"><?= gettext('Skip unresolved records') ?></button>
                        <?php endif; ?>
                        <?php if ($overlapping !== []): ?>
                            <div class="alert alert-warning" role="alert">
                                <?= gettext('These values are the External Family ID of one family and the envelope number or name of another. Check that each gift goes to the intended family.') ?>
                            </div>
                            <div class="table-responsive mb-3">
                                <table class="table table-vcenter" id="finance-overlaps">
                                    <thead><tr><th><?= gettext('CSV Row') ?></th><th><?= gettext('Family in File') ?></th><th><?= gettext('Matched Family') ?></th><th><?= gettext('Matched By') ?></th><th><?= gettext('Also Matches') ?></th><th><?= gettext('Existing Family') ?></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($overlapping as $number => $match): ?>
                                            <tr>
                                                <th scope="row" id="finance-family-row-<?= $number ?>"><?= $number ?></th>
                                                <td><?= $escape($draft['records'][$number]['family']) ?></td>
                                                <td><?= $familyLabel($match['id']) ?> (<?= $match['id'] ?>)</td>
                                                <td><?= $viaLabels[$match['via']] ?></td>
                                                <td>
                                                    <?php foreach ($match['overlaps'] as $via => $ids): ?>
                                                        <?php foreach ($ids as $other): ?>
                                                            <div><?= $familyLabel((int) $other) ?> (<?= (int) $other ?>): <?= $viaLabels[$via] ?></div>
                                                        <?php endforeach; ?>
                                                    <?php endforeach; ?>
                                                </td>
                                                <td>
                                                    <div class="d-flex gap-2 align-items-center">
                                                        <input type="text" class="form-control" name="family[<?= $number ?>]" list="finance-family-options"
                                                               aria-labelledby="finance-family-row-<?= $number ?>" value="<?= $attr($draft['familyChoices'][$number] ?? $match['id']) ?>">
                                                        <button type="submit" name="skipRow" value="<?= $number ?>" class="btn btn-outline-secondary btn-sm flex-shrink-0"
                                                                aria-label="<?= $attr(sprintf(gettext('Skip row %d'), $number)) ?>"><?= gettext('Skip') ?></button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                        <?php if ($unmatched + count($overlapping) < count($draft['matches'])): ?>
                            <details>
                                <summary><?= gettext('Review automatic matches') ?></summary>
                                <div class="table-responsive">
                                    <table class="table table-vcenter" id="finance-matched">
                                        <thead><tr><th><?= gettext('CSV Row') ?></th><th><?= gettext('Family in File') ?></th><th><?= gettext('Matched Family') ?></th><th><?= gettext('Matched By') ?></th></tr></thead>
                                        <tbody>
                                            <?php foreach ($draft['matches'] as $number => $id): ?>
                                                <?php if ($id === null || isset($overlapping[$number])) { continue; } ?>
                                                <tr>
                                                    <th scope="row"><?= $number ?></th>
                                                    <td><?= $escape($draft['records'][$number]['family']) ?></td>
                                                    <td><?= $familyLabel($id) ?></td>
                                                    <td><?= $viaLabels[$draft['matchDetails'][$number]['via'] ?? ''] ?? '' ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                        <?php endif; ?>
                        <?php break;
                    case 5: ?>
                        <p><?= gettext('Choose an existing ChurchCRM fund for each source value, or choose Create Fund and enter a name. New funds are created when you commit the import.') ?></p>
                        <?php if ($draft['sources'] === []): ?>
                            <p><?= gettext('There are no matched records to assign to a fund.') ?></p>
                        <?php endif; ?>
                        <?php $skippedSources = array_diff(array_unique(array_column($draft['records'], 'fund')), $draft['sources']); ?>
                        <?php if ($skippedSources !== []): ?>
                            <details class="mb-3">
                                <summary><?= gettext('Funds on skipped records only') ?></summary>
                                <ul class="mt-2">
                                    <?php foreach ($skippedSources as $source): ?>
                                        <li><?= $source === '' ? gettext('Records with no source fund') : $escape($source) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        <?php endif; ?>
                        <?php foreach ($draft['sources'] as $index => $source): ?>
                            <?php
                            $selected = $draft['fundChoices'][$index] ?? '';
                            if ($selected === '' && $source !== '') {
                                foreach ($fundOptions as $option) {
                                    if (strcasecmp($source, $option['Name']) === 0) {
                                        $selected = (string) $option['Id'];
                                        break;
                                    }
                                }
                            }
                            ?>
                            <fieldset class="border rounded p-3 mb-3">
                                <legend class="form-label"><?= $source === '' ? gettext('Records with no source fund') : $escape($source) ?></legend>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="finance-fund-<?= $index ?>" class="form-label required"><?= gettext('Destination Fund') ?></label>
                                        <select id="finance-fund-<?= $index ?>" name="fund[<?= $index ?>]" class="form-select" required>
                                            <option value=""><?= gettext('Select a fund') ?></option>
                                            <?php foreach ($fundOptions as $option): ?>
                                                <option value="<?= (int) $option['Id'] ?>" <?= (string) $option['Id'] === $selected ? 'selected' : '' ?>><?= $escape($option['Name']) ?></option>
                                            <?php endforeach; ?>
                                            <option value="create" <?= $selected === 'create' ? 'selected' : '' ?>><?= gettext('Create Fund') ?></option>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="finance-fund-name-<?= $index ?>" class="form-label"><?= gettext('New Fund Name') ?></label>
                                        <input id="finance-fund-name-<?= $index ?>" name="fundName[<?= $index ?>]" class="form-control"
                                               maxlength="30" value="<?= $attr($draft['fundNames'][$index] ?? $source) ?>">
                                    </div>
                                </div>
                            </fieldset>
                        <?php endforeach; ?>
                        <?php break;
                    case 6:
                    case 7: ?>
                        <?php $result = $summary ?? $draft['preview']; ?>
                        <?php if (isset($result['refusal'])): ?>
                            <div class="alert alert-danger" role="alert">
                                <strong><?= gettext('No records or funds were imported.') ?></strong>
                                <?= $escape($result['refusal']) ?>
                            </div>
                        <?php endif; ?>
                        <div id="finance-import-counts" class="row g-3 mb-4">
                            <?php foreach ([
                                'matched' => [gettext('Matched Records'), $result['matched']],
                                'unmatched' => [gettext('Unmatched Records'), $result['unmatched']],
                                'imported' => [$step === 7 ? gettext('Imported Records') : gettext('Records to Import'), $result['imported']],
                                'skipped' => [gettext('Skipped Records'), count($result['skipped'])],
                                ...($step === 7 ? ['fundsCreated' => [gettext('Funds Created'), $result['fundsCreated']]] : []),
                            ] as $name => [$label, $count]): ?>
                                <div class="col-6 col-md">
                                    <div class="border rounded p-3 h-100">
                                        <div class="text-secondary small"><?= $label ?></div>
                                        <div class="h2 mb-0" data-count="<?= $name ?>"><?= $count ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="row g-3">
                            <?php foreach ([
                                'byFund' => [gettext('Totals by Fund'), gettext('Fund')],
                                'byFiscalYear' => [gettext('Totals by Fiscal Year'), gettext('Fiscal Year')],
                                'byYear' => [gettext('Totals by Calendar Year'), gettext('Year')],
                            ] as $group => [$label, $column]): ?>
                                <?php if (array_key_exists($group, $result)): ?>
                                <section class="col-md-6">
                                    <h3><?= $label ?></h3>
                                    <?php if ($result[$group] === []): ?>
                                        <p class="text-secondary"><?= gettext('No records to total.') ?></p>
                                    <?php else: ?>
                                        <div class="table-responsive">
                                            <table class="table table-vcenter" data-totals="<?= $group ?>">
                                                <thead><tr><th><?= $column ?></th><th><?= gettext('Type') ?></th><th class="text-end"><?= gettext('Count') ?></th><th class="text-end"><?= gettext('Total') ?></th></tr></thead>
                                                <tbody>
                                                    <?php foreach ($result[$group] as $type => $totals): ?>
                                                        <?php foreach ($totals as $total): ?>
                                                            <tr>
                                                                <th scope="row"><?= $escape($total['label']) ?></th><td><?= $types[$type] ?></td>
                                                                <td class="text-end"><?= $total['count'] ?></td>
                                                                <td class="text-end"><?= $escape(CurrencyFormatter::format($total['cents'] / 100)) ?></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php endif; ?>
                                </section>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($step === 6 && $result['duplicates'] !== []): ?>
                            <h3><?= gettext('Likely Duplicates') ?></h3>
                            <p><?= gettext('These records match an existing or earlier record by type, family, date, amount, and fund, or repeat a check number the family already used.') ?> <?= gettext('They are skipped unless you select them and update the preview.') ?></p>
                            <div class="table-responsive">
                                <table class="table table-vcenter" id="finance-duplicates">
                                    <thead><tr><th><?= gettext('CSV Row') ?></th><th class="d-none d-md-table-cell"><?= gettext('Matched Family') ?></th><th><?= gettext('Date') ?></th><th class="text-end"><?= gettext('Amount') ?></th><th><?= gettext('Reason') ?></th><th><?= gettext('Include') ?></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($result['duplicates'] as $number): ?>
                                            <?php
                                            $record = $draft['records'][$number];
                                            $familyId = (int) ($draft['resolved'][$number] ?? 0);
                                            $familyName = (string) ($families[$familyId]['Name'] ?? '');
                                            $match = $result['matches'][$number] ?? ['reason' => 'duplicate', 'record' => 0];
                                            $checkText = static fn (array $check): string => $check['record'] > 0
                                                ? sprintf(gettext('Check %1$d is also on CSV record %2$d.'), $record['check'], $check['record'])
                                                : sprintf(gettext('Check %d is already recorded for this family.'), $record['check']);
                                            $reasonText = match (true) {
                                                ($match['gone'] ?? false) === true => gettext('The record this row was reviewed against is no longer in ChurchCRM. Choose whether to include it.'),
                                                $match['reason'] === 'duplicateCheck' => $checkText($match),
                                                $match['record'] > 0 => sprintf(gettext('Same date, amount, and fund as CSV record %d.'), $match['record']),
                                                default => gettext('Same date, amount, and fund as a record already in ChurchCRM.'),
                                            };
                                            if (($match['check'] ?? null) !== null) {
                                                $reasonText .= ' ' . $checkText($match['check']);
                                            }
                                            ?>
                                            <tr data-reason="<?= $attr($match['reason']) ?>">
                                                <th scope="row"><?= $number ?></th>
                                                <td class="d-none d-md-table-cell"><?= $familyLabel($familyId) ?>
                                                    <?php if (mb_strtolower(trim((string) $record['family'])) !== mb_strtolower($familyName)): ?>
                                                        <div class="text-secondary small"><?= $escape(gettext('Family in File') . ': ' . $record['family']) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= $escape(DateTimeUtils::formatDate($record['date'])) ?></td>
                                                <td class="text-end"><?= $escape(CurrencyFormatter::format($record['cents'] / 100)) ?></td>
                                                <td><?= $escape($reasonText) ?></td>
                                                <td><input class="form-check-input" type="checkbox" name="include[<?= $number ?>]" value="1"
                                                        aria-label="<?= $attr(sprintf(gettext('Include CSV record %d'), $number)) ?>" <?= ($draft['overrides'][$number] ?? null) === $match ? 'checked' : '' ?>></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <button type="submit" class="btn btn-outline-primary mb-3" name="action" value="preview"><?= gettext('Update Preview') ?></button>
                        <?php endif; ?>
                        <?php if ($step === 7 && !empty($result['overridden'])): ?>
                            <details class="mb-3" open>
                                <summary><?= gettext('Imported Despite a Likely Duplicate') ?></summary>
                                <ul class="mt-2" id="finance-import-overridden">
                                    <?php foreach ($result['overridden'] as $number => $reasons): ?>
                                        <?php foreach ((array) $reasons as $reason): ?>
                                            <li><?= sprintf(gettext('CSV record %1$d: %2$s'), $number, $reason === 'duplicateCheck' ? gettext('Check number already used by the family') : gettext('Likely Duplicate')) ?></li>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        <?php endif; ?>
                        <?php if ($result['skipped'] !== []): ?>
                            <details class="mb-3" <?= $step === 7 ? 'open' : '' ?>>
                                <summary><?= gettext('Skipped Records') ?></summary>
                                <ul class="mt-2" id="finance-import-skipped">
                                    <?php foreach ($result['skipped'] as $number => $reason): ?>
                                        <li><?= sprintf(gettext('CSV record %1$d: %2$s'), $number, match ($reason) {
                                            'duplicate' => gettext('Likely Duplicate'),
                                            'duplicateCheck' => gettext('Check number already used by the family'),
                                            'refund' => gettext('Refund or negative amount'),
                                            'zero' => gettext('Zero amount'),
                                            'invalid' => sprintf(gettext('Could not be read: %s'), $escape($result['invalidReasons'][$number] ?? '')),
                                            'refused' => gettext('The file was refused'),
                                            default => gettext('No family selected'),
                                        }) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        <?php endif; ?>
                        <?php if ($step === 6): ?>
                            <p><?= gettext('Imported payments will appear on their families as undeposited giving.') ?></p>
                        <?php endif; ?>
                        <?php break;
                endswitch; ?>

                <?php if ($step < 7): ?>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <?php if ($step > 1): ?>
                            <button type="submit" name="action" value="back" class="btn btn-outline-secondary" formnovalidate><?= gettext('Back') ?></button>
                            <button type="submit" name="action" value="cancel" class="btn btn-ghost-secondary" formnovalidate><?= gettext('Cancel') ?></button>
                        <?php endif; ?>
                        <?php if ($step === 3 && !empty($draft['rowErrors'])): ?>
                            <button type="submit" name="action" value="skip-invalid" class="btn btn-outline-warning ms-auto"><?= gettext('Skip Unreadable Records') ?></button>
                        <?php endif; ?>
                        <?php if ($step < 6): ?>
                            <button type="submit" name="action" value="next" class="btn btn-primary <?= $step === 3 && !empty($draft['rowErrors']) ? '' : 'ms-auto' ?>"><?= gettext('Continue') ?></button>
                        <?php endif; ?>
                    </div>
                    </form>
                <?php endif; ?>
                <?php if ($step === 6): ?>
                    <form method="post" action="<?= $attr($url) ?>" class="d-flex justify-content-end">
                        <?= CSRFUtils::getTokenInputField() ?>
                        <input type="hidden" name="revision" value="<?= $attr($revision) ?>">
                        <button type="submit" name="action" value="commit" class="btn btn-primary">
                            <?= $result['imported'] > 0 ? gettext('Commit Import') : gettext('Save Summary') ?>
                        </button>
                    </form>
                <?php elseif ($step === 7): ?>
                    <div class="btn-list">
                        <?php if (isset($result['batchId']) && AuthenticationManager::getCurrentUser()->isAdmin()): ?>
                            <a class="btn btn-primary" id="finance-import-check" href="<?= $attr(SystemURLs::getRootPath() . '/admin/import/batches/' . (int) $result['batchId']) ?>"><?= gettext('Check Import') ?></a>
                        <?php endif; ?>
                        <?php if (!empty($repairRevision) && in_array($result['repairStep'] ?? null, [4, 5], true)): ?>
                            <form method="post" action="<?= $attr($url) ?>">
                                <?= CSRFUtils::getTokenInputField() ?>
                                <input type="hidden" name="revision" value="<?= $attr($repairRevision) ?>">
                                <input type="hidden" name="repairStep" value="<?= (int) $result['repairStep'] ?>">
                                <button type="submit" name="action" value="repair" class="btn btn-primary" id="finance-import-repair"><?= $headings[$result['repairStep']] ?></button>
                            </form>
                        <?php endif; ?>
                        <a class="btn" href="<?= $attr($url) ?>"><?= gettext('Close Summary') ?></a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!empty($receipts) && count($receipts) > 0): ?>
            <section class="card mb-3">
                <div class="card-header"><h2 class="card-title"><?= gettext('Recent Import Summaries') ?></h2></div>
                <div class="list-group list-group-flush">
                    <?php foreach ($receipts as $receipt): ?>
                        <a class="list-group-item list-group-item-action" href="<?= $attr($url . '/summary/' . $receipt->getId()) ?>">
                            <?= $escape(DateTimeUtils::formatDate($receipt->getCreatedAt(), true)) ?>
                            <span class="visually-hidden"><?= $escape($receipt->getId()) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
<?php if (in_array($step, [2, 4, 5, 6], true)): ?>
    <script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-import.min.js') ?>"></script>
<?php endif; ?>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
