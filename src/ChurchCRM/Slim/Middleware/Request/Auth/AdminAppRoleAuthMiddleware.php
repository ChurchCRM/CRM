<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The gate of the whole /admin app. Administrators pass everywhere. Finance settings also open to
 * whoever may change them, the people exports to export.people, the email log to communication.log.read,
 * Email Settings and the setting names in EMAIL_SETTINGS to email.settings.manage, and
 * the Group Member Roles Editor to groups.roles.manage,
 * by exact path, so a new page is
 * administrators-only until it is listed here.
 */
class AdminAppRoleAuthMiddleware extends AdminRoleAuthMiddleware
{
    private const array FINANCE_PATHS = [
        '/finance',
        '/finance/pledge-reminders',
        '/finance/zero-givers',
        '/finance/options',
        '/finance/quickbooks',
        '/api/finance/quickbooks',
        '/import/finance',
        '/system/report-settings',
        '/api/system/letterhead',
        '/api/system/tax-signature',
        '/api/system/tax-signature/image',
    ];

    /** Path => the one permission that opens it. */
    private const array PERMISSION_PATHS = [
        '/export/csv' => 'export.people',
        '/api/database/people/export/chmeetings' => 'export.people',
        '/email/log' => 'communication.log.read',
        '/system/options' => 'groups.roles.manage',
    ];

    /** Writes of the option lists, which the route opens to groups.roles.manage only for a group's role list. */
    private const string OPTIONS_WRITE_PATH = '#^/api/options/[0-9]+(?:/[0-9]+(?:/(?:reorder|default))?)?\z#';

    /**
     * Email settings a role with email.settings.manage may change. The SMTP server and its credentials stay
     * with administrators: a delegate who can point SMTP at their own server receives administrator password
     * reset links. The copy address and deposit notification stay with administrators too, since they send
     * deposit totals. Email Debug stays with administrators.
     */
    public const array EMAIL_SETTINGS = [
        'bEnabledEmail',
        'iDoNotEmailPropertyId',
        'sEmailPreheader',
    ];

    public const array FINANCE_SETTINGS = [
        'sReminder1',
        'sReminderSigner',
        'sReminderNoPledge',
        'sReminderNoPayments',
        'sZeroGivers',
        'sZeroGivers2',
        'sZeroGivers3',
        'iFYMonth',
        'iMaxTaxYears',
        'sDepositSlipType',
        'bDisplayBillCounts',
        'bUseScannedChecks',
        'bRequireCheckNumber',
        'bEnableNonDeductible',
        'bUseDonationEnvelopes',
        'bPersonEnvelopeNumbers',
        'bFinanceShowGivenBy',
    ];

    private bool $financeSettingsRequest = false;

    private ?string $pathPermission = null;

    public function process(Request $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Decoded the way the router decodes it, so both read the same path.
        $path = rawurldecode($request->getUri()->getPath());
        $basePath = SlimUtils::getBasePath('/admin');
        $this->financeSettingsRequest = self::isFinanceSettingsPath($path, $basePath);
        $this->pathPermission = self::permissionForPath($path, $basePath, $request->getMethod());

        return parent::process($request, $handler);
    }

    public static function permissionForPath(string $path, string $basePath, string $method = 'GET'): ?string
    {
        if (!str_starts_with($path, $basePath . '/')) {
            return null;
        }
        $path = substr($path, strlen($basePath));
        if (in_array(strtoupper($method), ['POST', 'PATCH', 'DELETE'], true) && preg_match(self::OPTIONS_WRITE_PATH, $path) === 1) {
            return 'groups.roles.manage';
        }
        if (isset(self::PERMISSION_PATHS[$path])) {
            return self::PERMISSION_PATHS[$path];
        }
        if ($path === '/email' || self::isEmailSettingsConfigPath($path)) {
            return 'email.settings.manage';
        }

        return null;
    }

    public static function isEmailSettingsConfigPath(string $path): bool
    {
        return preg_match('#^/api/system/config/([A-Za-z0-9]+)/?\z#', $path, $match) === 1
            && in_array($match[1], self::EMAIL_SETTINGS, true);
    }

    public static function isFinanceSettingsPath(string $path, string $basePath): bool
    {
        if (!str_starts_with($path, $basePath . '/')) {
            return false;
        }
        $path = substr($path, strlen($basePath));
        if (preg_match('#^/api/system/config/([A-Za-z0-9]+)/?\z#', $path, $match) === 1) {
            return in_array($match[1], self::FINANCE_SETTINGS, true);
        }

        return in_array($path, self::FINANCE_PATHS, true)
            || preg_match('#^/import/finance/summary/[a-f0-9]{32}\z#', $path) === 1;
    }

    protected function hasRole(): bool
    {
        if ($this->pathPermission !== null) {
            return (new AuthorizationService())->can($this->user, $this->pathPermission);
        }

        return parent::hasRole() || ($this->financeSettingsRequest && $this->user->isManageFinanceSettingsEnabled());
    }

    protected function noRoleMessage(): string
    {
        return $this->pathPermission === null ? parent::noRoleMessage() : gettext('Access Denied');
    }

    protected function getRoleName(): string
    {
        return $this->pathPermission ?? parent::getRoleName();
    }
}
