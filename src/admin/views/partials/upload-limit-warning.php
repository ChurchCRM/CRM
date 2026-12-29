<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Utils\InputUtils;

?>
<div class="alert alert-warning d-none text-start mt-3" id="uploadLimitWarning" role="alert">
    <div>
        <h4 class="alert-title"><i class="fa-solid fa-triangle-exclamation me-2"></i><?= sprintf(gettext("This backup is larger than this server's upload limit of %s"), InputUtils::escapeHTML(SystemService::getMaxUploadFileSize())) ?></h4>
        <p class="mb-1"><?= gettext('It cannot be restored through this server until the limit is raised.') ?></p>
        <p class="mb-1"><?= sprintf(gettext('Set %s and %s above the size of the file in php.ini or your hosting control panel, then restart the web server. In Docker, add an .ini file to %s.'), '<code>upload_max_filesize</code>', '<code>post_max_size</code>', '<code>/usr/local/etc/php/conf.d/</code>') ?></p>
        <p class="mb-0"><a href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/administration/backup-restore#backup-too-large', 'upload_limit_warning')) ?>" class="alert-link" target="_blank" rel="noopener noreferrer"><?= gettext('How to restore a larger backup') ?></a></p>
    </div>
</div>
