<?php

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminAppRoleAuthMiddleware;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\TestEmail;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Service\EmailLogService;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\InputSanitizationMiddleware;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

function adminEmailSettingsFromConfig(): array
{
    return [
        'bEnabledEmail'         => SystemConfig::getBooleanValue('bEnabledEmail'),
        'sSMTPHost'             => SystemConfig::getValue('sSMTPHost'),
        'iSMTPTimeout'          => SystemConfig::getValue('iSMTPTimeout'),
        'sPHPMailerSMTPSecure'  => trim((string) SystemConfig::getValue('sPHPMailerSMTPSecure')),
        'bPHPMailerAutoTLS'     => SystemConfig::getBooleanValue('bPHPMailerAutoTLS'),
        'bSMTPAuth'             => SystemConfig::getBooleanValue('bSMTPAuth'),
        'sSMTPUser'             => SystemConfig::getValue('sSMTPUser'),
        'sToEmailAddress'       => SystemConfig::getValue('sToEmailAddress'),
        'bEnableDepositPostedNotification' => SystemConfig::getBooleanValue('bEnableDepositPostedNotification'),
        'iDoNotEmailPropertyId' => (string) SystemConfig::getValue('iDoNotEmailPropertyId'),
        'sEmailPreheader'       => SystemConfig::getValue('sEmailPreheader'),
    ];
}

function adminEmailSettingsPageArgs(array $settings, string $message, string $messageClass, string $validationError): array
{
    $user = AuthenticationManager::getCurrentUser();

    return [
        'sRootPath'            => SystemURLs::getRootPath(),
        'sPageTitle'           => gettext('Email Settings'),
        'sPageSubtitle'        => gettext('SMTP and delivery settings'),
        'aBreadcrumbs'         => PageHeader::breadcrumbs([
            [gettext('Admin'), '/admin/'],
            [gettext('Email Settings')],
        ]),
        'sPageHeaderButtons'   => PageHeader::buttons([
            ['label' => gettext('Email Log'), 'url' => '/admin/email/log', 'icon' => 'fa-envelope-open-text', 'adminOnly' => !$user->canReadCommunicationLog()],
            ['label' => gettext('Email Debug'), 'url' => '/admin/email/debug', 'icon' => 'fa-stethoscope'],
        ]),
        'bEmailEnabled'        => SystemConfig::getBooleanValue('bEnabledEmail'),
        'isAdmin'              => $user->isAdmin(),
        'bSmtpConfigured'      => SystemConfig::hasValidMailServerSettings(),
        'bMailchimpConfigured' => PluginManager::getPlugin('mailchimp')?->isConfigured() ?? false,
        'queuedEmailCount'     => (int) ((new EmailLogService())->getLogFacets()['queued'] ?? 0),
        'settings'             => $settings,
        'hasSmtpPassword'      => SystemConfig::getValue('sSMTPPass') !== '',
        'encryptionChoices'    => ['' => gettext('None'), 'tls' => 'TLS', 'ssl' => 'SSL'],
        'personProperties'     => PropertyQuery::create()->filterByProClass('p')->filterByProActive(true)->orderByProName()->find(),
        'sGlobalMessage'       => $message,
        'sGlobalMessageClass'  => $messageClass,
        'validationError'      => $validationError,
    ];
}

$app->get('/email', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $flash = FlashService::take();
    $message      = $flash['message'] ?? '';
    $messageClass = $flash['class'] ?? 'success';

    return $renderer->render($response, 'email.php', adminEmailSettingsPageArgs(adminEmailSettingsFromConfig(), $message, $messageClass, ''));
});

$app->post('/email', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $body = $request->getParsedBody();
    $isAdmin = AuthenticationManager::getCurrentUser()->isAdmin();

    $settings = [
        'bEnabledEmail'         => isset($body['bEnabledEmail']),
        'sSMTPHost'             => trim((string) ($body['sSMTPHost'] ?? '')),
        'iSMTPTimeout'          => trim((string) ($body['iSMTPTimeout'] ?? '')),
        'sPHPMailerSMTPSecure'  => trim((string) ($body['sPHPMailerSMTPSecure'] ?? '')),
        'bPHPMailerAutoTLS'     => isset($body['bPHPMailerAutoTLS']),
        'bSMTPAuth'             => isset($body['bSMTPAuth']),
        'sSMTPUser'             => trim((string) ($body['sSMTPUser'] ?? '')),
        'sToEmailAddress'       => trim((string) ($body['sToEmailAddress'] ?? '')),
        'bEnableDepositPostedNotification' => isset($body['bEnableDepositPostedNotification']),
        'iDoNotEmailPropertyId' => trim((string) ($body['iDoNotEmailPropertyId'] ?? '')),
        'sEmailPreheader'       => trim((string) ($body['sEmailPreheader'] ?? '')),
    ];
    $password = (string) ($body['sSMTPPass'] ?? '');

    if (!$isAdmin) {
        // Only the settings the role grants change; the rest keep their stored values.
        $settings = array_replace(adminEmailSettingsFromConfig(), array_intersect_key($settings, array_flip(AdminAppRoleAuthMiddleware::EMAIL_SETTINGS)));
        $password = '';
    }

    // Without authentication the credentials have no purpose; drop them.
    if (!$settings['bSMTPAuth']) {
        $settings['sSMTPUser'] = '';
        $password = '';
    }

    $validationError = '';
    $timeout = $settings['iSMTPTimeout'];
    if (!$isAdmin) {
        // The SMTP values here are stored values, not input, so there is nothing to validate.
    } elseif (!ctype_digit($timeout) || (int) $timeout < 1 || (int) $timeout > 600) {
        $validationError = gettext('SMTP timeout must be a whole number of seconds between 1 and 600.');
    } elseif (!in_array($settings['sPHPMailerSMTPSecure'], ['', 'tls', 'ssl'], true)) {
        $validationError = gettext('Choose None, TLS or SSL for encryption.');
    } elseif ($settings['bSMTPAuth'] && $settings['sSMTPUser'] === '') {
        $validationError = gettext('SMTP username is required when authentication is on.');
    } elseif ($settings['sToEmailAddress'] !== '' && !filter_var($settings['sToEmailAddress'], FILTER_VALIDATE_EMAIL)) {
        $validationError = gettext('Copy Church Email must be a valid email address.');
    }

    if ($validationError === '') {
        try {
            SystemConfig::setValue('iDoNotEmailPropertyId', $settings['iDoNotEmailPropertyId']);
        } catch (DomainException) {
            $validationError = gettext('Choose an existing person property for Do Not Email.');
        }
    }

    if ($validationError !== '') {
        return $renderer->render(
            $response->withStatus(422),
            'email.php',
            adminEmailSettingsPageArgs($settings, $validationError, 'danger', $validationError)
        );
    }

    $emailWorkedBefore = SystemConfig::isEmailEnabled();
    SystemConfig::setValue('bEnabledEmail', $settings['bEnabledEmail'] ? '1' : '0');
    SystemConfig::setValue('sEmailPreheader', $settings['sEmailPreheader']);
    if ($isAdmin) {
        foreach (['bPHPMailerAutoTLS', 'bSMTPAuth', 'bEnableDepositPostedNotification'] as $name) {
            SystemConfig::setValue($name, $settings[$name] ? '1' : '0');
        }
        foreach (['sSMTPHost', 'iSMTPTimeout', 'sPHPMailerSMTPSecure', 'sSMTPUser', 'sToEmailAddress'] as $name) {
            SystemConfig::setValue($name, $settings[$name]);
        }
        if (!$settings['bSMTPAuth']) {
            SystemConfig::setValue('sSMTPPass', '');
        } elseif ($password !== '') {
            SystemConfig::setValue('sSMTPPass', $password);
        }
    }

    // Member sign-in is an administrator's decision, so only an administrator's save can turn it on.
    FlashService::set($isAdmin && InstallSetupService::turnOnMemberSignInWhenEmailStarts($emailWorkedBefore)
        ? gettext('Email settings saved. Member sign-in is now on, so members can sign in to the Member Portal with their email.')
        : gettext('Email settings saved successfully'));

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/admin/email')
        ->withStatus(303);
})->add(new InputSanitizationMiddleware([
    'sSMTPHost'             => 'text',
    'iSMTPTimeout'          => 'text',
    'sPHPMailerSMTPSecure'  => 'text',
    'sSMTPUser'             => 'text',
    'sToEmailAddress'       => 'text',
    'iDoNotEmailPropertyId' => 'text',
    'sEmailPreheader'       => 'text',
]));

$app->get('/email/log', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $user = AuthenticationManager::getCurrentUser();
    $isAdmin = $user->isAdmin();

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => gettext('Email Log'),
        'sPageSubtitle'      => gettext('Every email ChurchCRM sent, newest first'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            ...($isAdmin ? [[gettext('Admin'), '/admin/']] : []),
            [gettext('Email Log')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Email Settings'), 'url' => '/admin/email', 'icon' => 'fa-sliders', 'adminOnly' => !$user->isManageEmailSettingsEnabled()],
            ['label' => gettext('Email Debug'), 'url' => '/admin/email/debug', 'icon' => 'fa-stethoscope'],
        ]),
        'emailLog'           => [
            'facets'         => (new EmailLogService())->getLogFacets(),
            'pageUrl'        => '/admin/email/log',
            'showSender'     => true,
            'canDeleteQueue' => $isAdmin,
        ],
    ];

    return $renderer->render($response, 'email-log.php', $pageArgs);
});

// Email Debug page — GET shows the SMTP settings; POST sends a test message to
// the church's own email address so an admin can confirm SMTP works end-to-end.
function renderAdminEmailDebug(Response $response, bool $send): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $configError = null;
    $configErrorFixUrl = null; // page where the setting actually lives
    $churchEmail = ChurchMetaData::getChurchEmail();
    if (!SystemConfig::getBooleanValue('bEnabledEmail')) {
        $configError = gettext('Email is disabled. Enable it in Email Settings before testing.');
        $configErrorFixUrl = SystemURLs::getRootPath() . '/admin/email';
    } elseif (empty(SystemConfig::getValue('sSMTPHost'))) {
        $configError = gettext('SMTP Host is not configured.');
        $configErrorFixUrl = SystemURLs::getRootPath() . '/admin/email';
    } elseif (empty($churchEmail)) {
        // Church email is configured on the Church Information page, not
        // Church Information, where the church email is set.
        $configError = gettext('Church Email address is not set — the test email has nowhere to go.');
        $configErrorFixUrl = SystemURLs::getRootPath() . '/admin/system/church-info';
    }

    // Gather SMTP settings up-front so the page can render them even when
    // we abort before the send (config errors) — admins still get the
    // summary of what IS configured.
    $smtpSettings = [
        'host'     => SystemConfig::getValue('sSMTPHost') ?: '(not set)',
        'secure'   => SystemConfig::getValue('sPHPMailerSMTPSecure') ?: gettext('(none)'),
        'auth'     => SystemConfig::getBooleanValue('bSMTPAuth') ? gettext('Yes') : gettext('No'),
        'username' => SystemConfig::getBooleanValue('bSMTPAuth') ? SystemConfig::getValue('sSMTPUser') : null,
        'autoTLS'  => SystemConfig::getBooleanValue('bPHPMailerAutoTLS') ? gettext('Yes') : gettext('No'),
        'timeout'  => SystemConfig::getIntValue('iSMTPTimeout') . 's',
    ];

    $sendResult = [
        'attempted' => false,
        'success'   => false,
        'error'     => null,
        'debugLog'  => '',
        'from'      => null,
        'fromName'  => null,
        'to'        => null,
    ];

    if ($send && $configError === null) {
        $email = new TestEmail([$churchEmail]);
        $sendResult['attempted'] = true;
        $sendResult['from']     = $churchEmail;
        $sendResult['fromName'] = ChurchMetaData::getChurchName();
        $sendResult['to']       = $churchEmail;

        // Capture PHPMailer's HTML debug output (Debugoutput='html' echoes
        // directly during send) so we can show it inline instead of bleeding
        // into the rendered page.
        ob_start();
        try {
            $sendResult['success'] = $email->send();
        } catch (\Throwable $e) {
            $sendResult['success'] = false;
            $sendResult['error']   = $e->getMessage();
        }
        $sendResult['debugLog'] = ob_get_clean() ?: '';

        if (!$sendResult['success'] && empty($sendResult['error'])) {
            $sendResult['error'] = $email->getError();
        }
    }

    $pageArgs = [
        'sRootPath'    => SystemURLs::getRootPath(),
        'sPageTitle'   => gettext('Email Debug'),
        'sPageSubtitle' => gettext('Send a test message to verify your SMTP configuration'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('Admin'), '/admin/'],
            [gettext('Email Settings'), '/admin/email'],
            [gettext('Debug')],
        ]),
        'configError'  => $configError,
        'configErrorFixUrl' => $configErrorFixUrl,
        'smtpSettings' => $smtpSettings,
        'sendResult'   => $sendResult,
        'emailDashboardUrl' => SystemURLs::getRootPath() . '/admin/email',
        'csrfToken'    => CSRFUtils::generateToken(),
    ];

    return $renderer->render($response, 'email-debug.php', $pageArgs);
}

$app->get('/email/debug', fn (Request $request, Response $response): Response => renderAdminEmailDebug($response, false));
$app->post('/email/debug', fn (Request $request, Response $response): Response => renderAdminEmailDebug($response, true))
    ->add(new CSRFMiddleware());
