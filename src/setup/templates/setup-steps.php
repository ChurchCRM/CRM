<?php

use ChurchCRM\Service\DatabaseVersionService;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

// Setup wizard - standalone, no Config.php dependency
$rootPath = $GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] ?? '';
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '80') === '443');
$scheme = $isHttps ? 'https' : 'http';
$normalizedRootPath = rtrim($rootPath, '/');
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$detectedURL = $scheme . '://' . $host . ($normalizedRootPath === '' ? '' : $normalizedRootPath) . '/';
$formValue = static fn (string $field, string $default = ''): string => is_string($formValues[$field] ?? null)
    ? $formValues[$field]
    : $default;
$URL = $formValue('URL', $detectedURL);
$folder = $formValue('ROOT_PATH', $rootPath);
$advancedOpen = $URL !== $detectedURL || $folder !== $rootPath;
// Preserve literal backslashes in form entries, especially database passwords.
$escapeValue = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$sPageTitle = InputUtils::escapeHTML(gettext('Setup'));

// Get version from composer.json
$composerFile = file_get_contents(__DIR__ . '/../../composer.json');
$composerJson = json_decode($composerFile, true);
$softwareVersion = $composerJson['version'] ?? 'Unknown';

require_once __DIR__ . '/header.php';
?>

<div class="setup-container">
    <div class="setup-hero">
        <img src="<?= $rootPath ?>/Images/churchcrm-logo-ink-blue.svg" alt="ChurchCRM" class="setup-logo">
        <h1 class="setup-title"><?= gettext('Install ChurchCRM') ?></h1>
        <p class="setup-lead"><?= gettext('You need the database details from your web host, or from whoever set up your server.') ?></p>
    </div>

    <form id="setup-form" method="post" action="<?= InputUtils::escapeAttribute($rootPath . '/setup/Language') ?>" novalidate
          data-field-messages="<?= $escapeValue(json_encode(setup_field_messages())) ?>">
        <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute($setupToken) ?>">
        <div class="card setup-card">
            <div class="card-body">
                <div class="mb-0">
                    <label for="LOCALE" class="form-label"><?= gettext('Language') ?></label>
                    <select id="LOCALE" name="LOCALE" class="form-select">
                        <?php foreach ($locales as $name => $locale): ?>
                            <option value="<?= InputUtils::escapeAttribute($locale['locale']) ?>"<?= $locale['locale'] === $selectedLocale ? ' selected' : '' ?>>
                                <?= InputUtils::escapeHTML($locale['nativeName'] ?? $name) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="invalid-feedback"></div>
                </div>
            </div>
        </div>
        <div class="card setup-summary">
            <section id="step-prerequisites" class="setup-row">
                <div id="status-banner" class="setup-row-main status-checking" role="status" aria-live="polite">
                    <span class="status-icon"><i class="fa-solid fa-spinner fa-spin"></i></span>
                    <span class="setup-row-label"><?= gettext('Server') ?></span>
                    <span class="status-text">
                        <strong><?= gettext('Checking…') ?></strong>
                        <span class="status-detail"></span>
                    </span>
                    <button type="button" class="btn btn-link setup-row-action" data-bs-toggle="collapse" data-bs-target="#server-details" aria-expanded="false" aria-controls="server-details"><?= gettext('Details') ?></button>
                </div>

                <div id="server-details" class="collapse">
                    <div class="check-list">
                        <div class="check-row">
                            <button type="button" class="check-header" data-bs-toggle="collapse" data-bs-target="#php-extensions-collapse" aria-expanded="false">
                                <span class="check-title"><?= gettext('Server software ChurchCRM needs') ?></span>
                                <span class="check-status" id="php-extensions-status"><i class="fa-solid fa-spinner fa-spin text-secondary"></i></span>
                            </button>
                            <div id="php-extensions-collapse" class="collapse check-details">
                                <table class="table table-sm table-vcenter mb-0" id="php-extensions"></table>
                            </div>
                        </div>
                        <div class="check-row">
                            <button type="button" class="check-header" data-bs-toggle="collapse" data-bs-target="#filesystem-collapse" aria-expanded="false">
                                <span class="check-title"><?= gettext('Permission to save settings and photos') ?></span>
                                <span class="check-status" id="filesystem-status"><i class="fa-solid fa-spinner fa-spin text-secondary"></i></span>
                            </button>
                            <div id="filesystem-collapse" class="collapse check-details">
                                <table class="table table-sm table-vcenter mb-0" id="filesystem-checks"></table>
                            </div>
                        </div>
                        <div class="check-row">
                            <button type="button" class="check-header" data-bs-toggle="collapse" data-bs-target="#locale-collapse" aria-expanded="false" aria-controls="locale-collapse">
                                <span class="check-title"><?= gettext('Server Language Support') ?></span>
                                <span class="check-status" id="locale-status"><i class="fa-solid fa-spinner fa-spin text-secondary"></i></span>
                            </button>
                            <div id="locale-collapse" class="collapse check-details">
                                <table class="table table-sm table-vcenter mb-0" id="locale-checks"></table>
                            </div>
                        </div>
                        <div class="check-row">
                            <button type="button" class="check-header" data-bs-toggle="collapse" data-bs-target="#integrity-collapse" aria-expanded="false">
                                <span class="check-title"><?= gettext('ChurchCRM files match the release') ?></span>
                                <span class="check-status" id="integrity-status"><i class="fa-solid fa-spinner fa-spin text-secondary"></i></span>
                            </button>
                            <div id="integrity-collapse" class="collapse check-details">
                                <table class="table table-sm table-vcenter mb-0" id="integrity-checks"></table>
                            </div>
                        </div>
                        <div class="check-row d-none" id="orphaned-files-section">
                            <button type="button" class="check-header" data-bs-toggle="collapse" data-bs-target="#orphaned-collapse" aria-expanded="false">
                                <span class="check-title"><?= gettext('Files left over from an older version') ?></span>
                                <span class="check-status" id="orphaned-status"><i class="fa-solid fa-spinner fa-spin text-secondary"></i></span>
                            </button>
                            <div id="orphaned-collapse" class="collapse check-details">
                                <p class="small text-secondary mb-2 px-3 pt-2"><?= gettext('These files are not part of the ChurchCRM release. Your web host can remove them.') ?></p>
                                <table class="table table-sm table-vcenter mb-0" id="orphaned-checks"></table>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section id="step-website" class="setup-row">
                <div class="setup-row-main">
                    <span class="status-icon text-success"><i class="fa-solid fa-circle-check"></i></span>
                    <span class="setup-row-label"><?= gettext('Web address') ?></span>
                    <span class="status-text"><strong id="setup-url-display" dir="ltr"><?= $escapeValue($URL) ?></strong></span>
                    <button type="button" class="btn btn-link setup-row-action" data-bs-toggle="collapse" data-bs-target="#advanced-settings-collapse" aria-expanded="<?= $advancedOpen ? 'true' : 'false' ?>" aria-controls="advanced-settings-collapse"><?= gettext('Change') ?></button>
                </div>
                <div id="advanced-settings-collapse" class="collapse<?= $advancedOpen ? ' show' : '' ?>">
                    <div class="setup-row-body">
                        <p class="small text-secondary"><?= gettext('This is where people will open ChurchCRM. Change it only if they will use a different address than this page.') ?></p>
                        <div class="mb-3">
                            <label class="form-label required" for="URL"><?= gettext('Web address') ?></label>
                            <input type="url" name="URL" id="URL" dir="ltr" value="<?= $escapeValue($URL) ?>" class="form-control" aria-describedby="URL_HELP" pattern="[Hh][Tt][Tt][Pp][Ss]?://.*/" required>
                            <div class="invalid-feedback"></div>
                            <small id="URL_HELP" class="form-text"><?= sprintf(gettext('Starts with %1$s or %2$s and ends with %3$s.'), '<code dir="ltr">http://</code>', '<code dir="ltr">https://</code>', '<code dir="ltr">/</code>') ?></small>
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="ROOT_PATH"><?= gettext('Folder') ?></label>
                            <input type="text" name="ROOT_PATH" id="ROOT_PATH" dir="ltr" value="<?= $escapeValue($folder) ?>" class="form-control"
                                   aria-describedby="ROOT_PATH_HELP" pattern="^(|\/[a-zA-Z0-9_\-\.\/]*)$" maxlength="64">
                            <div class="invalid-feedback"></div>
                            <small id="ROOT_PATH_HELP" class="form-text"><?= sprintf(gettext('Empty when ChurchCRM is at the top of the site. Otherwise the folder, like %s.'), '<code dir="ltr">/churchcrm</code>') ?></small>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <section id="step-account" class="card setup-card">
            <div class="card-body">
                <h2 class="setup-card-title"><?= gettext('Create your account') ?></h2>
                <p class="text-secondary"><?= gettext('You will sign in with this account when setup finishes. It is the Owner of this ChurchCRM, with full administrator access.') ?></p>

                <div class="row">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label required" for="OWNER_FIRST_NAME"><?= gettext('First Name') ?></label>
                        <input type="text" name="OWNER_FIRST_NAME" id="OWNER_FIRST_NAME" value="<?= $escapeValue($formValue('OWNER_FIRST_NAME')) ?>"
                               class="form-control" maxlength="50" pattern=".*\S.*" required autocomplete="given-name">
                        <div class="invalid-feedback"></div>
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label required" for="OWNER_LAST_NAME"><?= gettext('Last Name') ?></label>
                        <input type="text" name="OWNER_LAST_NAME" id="OWNER_LAST_NAME" value="<?= $escapeValue($formValue('OWNER_LAST_NAME')) ?>"
                               class="form-control" maxlength="50" pattern=".*\S.*" required autocomplete="family-name">
                        <div class="invalid-feedback"></div>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label required" for="OWNER_EMAIL"><?= gettext('Email Address') ?></label>
                    <input type="email" name="OWNER_EMAIL" id="OWNER_EMAIL" dir="ltr" value="<?= $escapeValue($formValue('OWNER_EMAIL')) ?>"
                           class="form-control" maxlength="100" required autocomplete="email">
                    <div class="invalid-feedback"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label required" for="OWNER_USERNAME"><?= gettext('Username') ?></label>
                    <input type="text" name="OWNER_USERNAME" id="OWNER_USERNAME" dir="ltr" value="<?= $escapeValue($formValue('OWNER_USERNAME')) ?>"
                           class="form-control" minlength="3" maxlength="50" pattern="\S+" required autocomplete="username" autocapitalize="none" spellcheck="false">
                    <div class="invalid-feedback"></div>
                </div>
                <div class="row">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label required" for="OWNER_PASSWORD"><?= gettext('Password') ?></label>
                        <input type="password" name="OWNER_PASSWORD" id="OWNER_PASSWORD" dir="ltr"
                               class="form-control" minlength="8" required autocomplete="new-password" aria-describedby="OWNER_PASSWORD_HELP">
                        <div class="invalid-feedback"></div>
                        <small id="OWNER_PASSWORD_HELP" class="form-text"><?= gettext('Use at least 8 characters. Do not use your name, your username or a common password.') ?></small>
                    </div>
                    <div class="col-sm-6 mb-0">
                        <label class="form-label required" for="OWNER_PASSWORD_CONFIRM"><?= gettext('Confirm Password') ?></label>
                        <input type="password" name="OWNER_PASSWORD_CONFIRM" id="OWNER_PASSWORD_CONFIRM" dir="ltr"
                               class="form-control" minlength="8" required autocomplete="new-password">
                        <div class="invalid-feedback"></div>
                    </div>
                </div>
            </div>
        </section>

        <section id="step-database" class="card setup-card">
            <div class="card-body">
                <h2 class="setup-card-title"><?= gettext('Connect your database') ?></h2>
                <p class="text-secondary mb-1"><?= gettext('ChurchCRM stores your church\'s information in a database. Create an empty database first, then enter its details below.') ?>
                    <a href="<?= SystemURLs::attributed('https://docs.churchcrm.io/installation/database-setup-troubleshooting#creating-the-database-and-user', 'setup_database_create') ?>" target="_blank" rel="noopener noreferrer"><?= gettext('How do I create a database?') ?></a></p>
                <p class="small text-secondary"><?= sprintf(gettext('Requires MySQL %1$s or newer, or MariaDB %2$s or newer. MySQL %3$s+ or MariaDB %4$s+ is recommended.'), DatabaseVersionService::REQUIRED_MYSQL, DatabaseVersionService::REQUIRED_MARIADB, DatabaseVersionService::MIN_MYSQL, DatabaseVersionService::MIN_MARIADB) ?></p>

                <div class="row">
                    <div class="col-sm-8 mb-3">
                        <label class="form-label required" for="DB_SERVER_NAME"><?= gettext('Database server address') ?></label>
                        <input type="text" name="DB_SERVER_NAME" id="DB_SERVER_NAME" dir="ltr" value="<?= $escapeValue($formValue('DB_SERVER_NAME')) ?>"
                               class="form-control" maxlength="64" pattern="(?=.{1,253}$)([a-zA-Z0-9\-]{1,63}\.)*[a-zA-Z0-9\-]{1,63}" required autocomplete="off" aria-describedby="DB_SERVER_NAME_HELP">
                        <div class="invalid-feedback"></div>
                        <small id="DB_SERVER_NAME_HELP" class="form-text"><?= gettext('The server address from your web host.') ?></small>
                    </div>
                    <div class="col-sm-4 mb-3">
                        <label class="form-label required" for="DB_SERVER_PORT"><?= gettext('Port') ?></label>
                        <input type="text" name="DB_SERVER_PORT" id="DB_SERVER_PORT" dir="ltr" value="<?= $escapeValue($formValue('DB_SERVER_PORT', '3306')) ?>"
                               class="form-control" pattern="[0-9]+" maxlength="16" inputmode="numeric" required aria-describedby="DB_SERVER_PORT_HELP">
                        <div class="invalid-feedback"></div>
                        <small id="DB_SERVER_PORT_HELP" class="form-text"><?= gettext('Leave 3306 unless you were given a different number.') ?></small>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label required" for="DB_NAME"><?= gettext('Database name') ?></label>
                    <input type="text" name="DB_NAME" id="DB_NAME" dir="ltr" value="<?= $escapeValue($formValue('DB_NAME')) ?>"
                           class="form-control" maxlength="64" pattern="[a-zA-Z0-9_\-\.]+" required autocomplete="off" aria-describedby="DB_NAME_HELP">
                    <div class="invalid-feedback"></div>
                    <small id="DB_NAME_HELP" class="form-text"><?= gettext('The name of the empty database you created. Copy it exactly as shown; some hosts add your account name to the front.') ?></small>
                </div>
                <div class="mb-3">
                    <label class="form-label required" for="DB_USER"><?= gettext('Database user') ?></label>
                    <input type="text" name="DB_USER" id="DB_USER" dir="ltr" value="<?= $escapeValue($formValue('DB_USER')) ?>"
                           class="form-control" maxlength="64" pattern="[a-zA-Z0-9_\-\.@]+" required autocomplete="off" aria-describedby="DB_USER_HELP">
                    <div class="invalid-feedback"></div>
                    <small id="DB_USER_HELP" class="form-text"><?= gettext('The user name for the database. This is not the name you use to sign in to your web host.') ?></small>
                </div>
                <div class="mb-3">
                    <label class="form-label required" for="DB_PASSWORD"><?= gettext('Database password') ?></label>
                    <div class="input-group">
                        <input type="password" name="DB_PASSWORD" id="DB_PASSWORD" dir="ltr" value="<?= $escapeValue($formValue('DB_PASSWORD')) ?>"
                               class="form-control" maxlength="255" required autocomplete="new-password" aria-describedby="DB_PASSWORD_HELP">
                        <button type="button" class="btn btn-outline-secondary" id="toggle-db-password" aria-controls="DB_PASSWORD" aria-pressed="false" data-hide-label="<?= InputUtils::escapeAttribute(gettext('Hide')) ?>"><?= gettext('Show') ?></button>
                    </div>
                    <div class="invalid-feedback"></div>
                    <small id="DB_PASSWORD_HELP" class="form-text"><?= gettext('The password for that database user. ChurchCRM tests the connection before saving anything.') ?></small>
                </div>

                <div id="db-connection-result" class="alert alert-danger d-none" role="status" aria-live="polite"></div>
                <p id="db-connection-help" class="small d-none mt-2 mb-0">
                    <a href="<?= SystemURLs::attributed('https://docs.churchcrm.io/installation/database-setup-troubleshooting', 'setup_database_help') ?>" target="_blank" rel="noopener noreferrer"><?= gettext('How to fix database connection problems') ?></a>
                </p>
            </div>
            <div class="card-footer">
                <button type="submit" class="btn btn-primary btn-lg w-100" id="submit-setup" aria-describedby="status-banner db-connection-result" data-connecting-label="<?= InputUtils::escapeAttribute(gettext('Connecting to your database…')) ?>" disabled>
                    <?= gettext('Install ChurchCRM') ?>
                </button>
            </div>
        </section>
    </form>

    <footer class="setup-help">
        <p class="mb-2"><strong><?= gettext('Need help?') ?></strong></p>
        <p class="setup-help-links mb-3">
            <a href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/installation', 'setup_installation_guide')) ?>" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-book me-1"></i><?= gettext('Installation guide') ?></a>
            <a href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/administration/troubleshooting', 'setup_troubleshooting')) ?>" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-life-ring me-1"></i><?= gettext('Troubleshooting') ?></a>
            <a href="https://discord.gg/tuWyFzj3Nj" target="_blank" rel="noopener noreferrer"><i class="fa-brands fa-discord me-1"></i><?= gettext('Ask on Discord') ?></a>
            <a href="https://github.com/ChurchCRM/CRM/issues" target="_blank" rel="noopener noreferrer"><i class="fa-brands fa-github me-1"></i><?= gettext('Report a problem') ?></a>
        </p>
        <p class="setup-help-social mb-0">
            <?php $socialLinkSeparator = ''; require __DIR__ . '/../../Include/partials/social-links.php'; ?>
        </p>
    </footer>
</div>

<!-- Setup Progress Modal -->
<div class="modal fade" id="setupModal" tabindex="-1" role="dialog" aria-labelledby="setupModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-body text-center py-5">
                <div id="setup-success">
                    <div class="success-checkmark mb-4">
                        <i class="fa-solid fa-circle-check text-success" id="setup-status-icon" style="font-size: 4rem;"></i>
                    </div>
                    <h3 class="mb-4" id="setup-complete-title"><?= gettext('Settings saved') ?></h3>
                    <h3 class="mb-4 d-none" id="setup-incomplete-title"><?= gettext('Installation Not Finished') ?></h3>
                    <div class="alert alert-danger text-start d-none" id="htaccess-warning" role="alert">
                        <h4 class="alert-title"><?= gettext('Rewrite rules not saved') ?></h4>
                        <p id="htaccess-message"></p>
                        <ul class="mb-0" id="htaccess-files"></ul>
                    </div>
                    <div class="alert alert-danger text-start d-none" id="db-version-warning" role="alert">
                        <h4 class="alert-title"><?= gettext('Database security risk') ?></h4>
                        <p id="db-version-message"></p>
                        <p class="mb-0"><?= gettext('Administrators will see this warning on every page until the database is moved to a version that still gets security fixes. Moving now, while there is little data, is easiest.') ?></p>
                    </div>
                    <p class="text-body-secondary small"><?= gettext('Send error reports, install/upgrade events and system info so problems can be fixed. No page views, no church data.') ?></p>
                    <p class="text-body-secondary small"><?= gettext('A daily check-in while in use, software and database versions, locale, country, installation type and a random installation ID help count active installs.') ?></p>
                    <p class="text-body-secondary small"><?= gettext('In Admin → Telemetry, turn on Share which pages are used to select Full. Full also sends page views.') ?></p>
                    <p class="text-body-secondary small"><?= gettext('No tier sends people, donors, giving, content, church contact details, your web address or server name.') ?></p>
                    <div class="card bg-surface-secondary mb-4">
                        <div class="card-body">
                            <div id="setup-account-created">
                                <p class="text-body-secondary mb-2"><?= gettext('Sign in with the account you created:') ?></p>
                                <div class="d-flex justify-content-center align-items-center flex-wrap">
                                    <span class="text-body-secondary me-2"><?= gettext('Username') ?>:</span>
                                    <code class="h5 mb-0 text-break" id="setup-account-username" dir="ltr"></code>
                                </div>
                            </div>
                            <p class="text-body-secondary mb-0 d-none" id="setup-account-existing"><?= gettext('This database already has ChurchCRM accounts. Sign in with one of them.') ?></p>
                        </div>
                    </div>
                    <p class="text-body-secondary small mt-3 mb-0" id="setup-init-guidance"><?= gettext('Finish setup creates the database tables. It may take a moment.') ?></p>
                </div>
            </div>
            <div class="modal-footer justify-content-center border-0" id="setup-footer">
                <button type="button" class="btn btn-lg btn-primary px-5" id="continue-to-login">
                    <?= gettext('Finish setup') ?> <i class="fa-solid fa-arrow-right ms-2"></i>
                </button>
            </div>
        </div>
    </div>
</div>

</body>
</html>
