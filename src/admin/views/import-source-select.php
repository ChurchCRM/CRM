<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Utils\InputUtils;

$importSources = ImportSourceProfiles::options();
?>
<div class="mb-3">
    <label class="form-label" for="import-source"><?= gettext('Where Is Your Data Now?') ?></label>
    <select id="import-source" name="source" class="form-select" aria-controls="import-source-guide">
        <?php foreach ($importSources as $id => $name): ?>
            <option value="<?= InputUtils::escapeAttribute($id) ?>" <?= $importSource === $id ? 'selected' : '' ?>><?= InputUtils::escapeHTML($name) ?></option>
        <?php endforeach; ?>
    </select>
</div>
<?php require __DIR__ . '/import-source-guide.php'; ?>
<script nonce="<?= SystemURLs::getCSPNonce() ?>">
{
    const source = document.getElementById("import-source");
    const guides = document.querySelectorAll("#import-source-guide [data-source]");
    const showGuide = () => {
        for (const guide of guides) {
            guide.hidden = guide.dataset.source !== source.value;
        }
    };
    source.addEventListener("change", showGuide);
    window.addEventListener("pageshow", showGuide);
}
</script>
