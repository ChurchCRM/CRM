    <?php
    // Standalone header for setup - no Config.php dependencies
    use ChurchCRM\dto\SystemURLs;
    use ChurchCRM\Utils\InputUtils;
    use ChurchCRM\Service\LocaleService;

    $rootPath = $GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] ?? '';
    $nonce = base64_encode(random_bytes(16));
    // The page language: the rendered locale when set, otherwise the locale chosen for this request.
    $pageLocale = $renderedLocale ?? $selectedLocale ?? 'en_US';
    $isRTL = LocaleService::isRightToLeft($pageLocale, $locales ?? []);
    ?>
    <!DOCTYPE html>
    <html lang="<?= InputUtils::escapeAttribute(str_replace('_', '-', $pageLocale)) ?>"<?= $isRTL ? ' dir="rtl"' : '' ?>>
    <head>
        <meta charset="utf-8">
        <meta http-equiv="X-UA-Compatible" content="IE=edge">
        <meta http-equiv="Content-Type" content="text/html">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <script nonce="<?= $nonce ?>">
            (function () {
                var root = document.documentElement;
                var mql = window.matchMedia("(prefers-color-scheme: dark)");
                var apply = function () {
                    if (mql.matches) {
                        root.setAttribute("data-bs-theme", "dark");
                    } else {
                        root.removeAttribute("data-bs-theme");
                    }
                };
                apply();
                mql.addEventListener("change", apply);
            })();
        </script>

        <link rel="shortcut icon" href="<?= $rootPath ?>/favicon.ico">
        
        <!-- Setup CSS bundle (includes Bootstrap and Font Awesome) -->
        <link rel="stylesheet" href="<?= SystemURLs::assetVersioned($isRTL ? '/skin/v2/setup-rtl.min.css' : '/skin/v2/setup.min.css') ?>">
        
        <?php if ($loadSetupScript ?? true): ?>
        <!-- Setup JS bundle (includes jQuery, Bootstrap, bs-stepper, and setup.js logic) -->
        <script src="<?= SystemURLs::assetVersioned('/skin/v2/setup.min.js') ?>" defer></script>
        <?php endif; ?>

        <title>ChurchCRM: <?= $sPageTitle ?? 'Setup' ?></title>

    </head>
    <body class="hold-transition login-page">

    <script nonce="<?= $nonce ?>">
        // Initialize window.CRM for setup script
        window.CRM = {
            root:"<?= $rootPath ?>"
        };
    </script>
