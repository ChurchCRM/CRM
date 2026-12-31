<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\PeopleSettingsAccess;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The gate of the whole /admin app. Administrators pass everywhere. Finance settings also open to
 * whoever may change them, the people exports to export.people, the email log to communication.log.read and
 * the Group Member Roles Editor to groups.roles.manage, People Settings and its lists to people.settings.manage,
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

    /** Path => the permissions that open it; any one of them is enough. */
    private const array PERMISSION_PATHS = [
        '/export/csv' => ['export.people'],
        '/api/database/people/export/chmeetings' => ['export.people'],
        '/email/log' => ['communication.log.read'],
        // The route opens only the group role lists to groups.roles.manage and only the people lists to people.settings.manage.
        '/system/options' => ['groups.roles.manage', PeopleSettingsAccess::PERMISSION],
        '/people' => [PeopleSettingsAccess::PERMISSION],
        '/people/important-dates' => [PeopleSettingsAccess::PERMISSION],
        '/people/custom-fields' => [PeopleSettingsAccess::PERMISSION],
        '/people/family-custom-fields' => [PeopleSettingsAccess::PERMISSION],
        '/api/important-date-types' => [PeopleSettingsAccess::PERMISSION],
        '/api/system/custom-fields/person' => [PeopleSettingsAccess::PERMISSION],
        '/api/system/custom-fields/person/' => [PeopleSettingsAccess::PERMISSION],
        // The route refuses group properties to anyone but administrators.
        '/api/properties/definitions' => [PeopleSettingsAccess::PERMISSION],
    ];

    /** People Settings paths that carry an id. Routes that also serve group properties check the record. */
    private const array PEOPLE_SETTINGS_PATTERNS = [
        '#^/api/important-date-types/[0-9]+\z#',
        '#^/api/system/custom-fields/(?:person|family)/c[0-9]+(?:/order)?\z#',
        '#^/api/system/custom-fields/(?:person|family)/repair\z#',
        '#^/properties/(?:person|family)/new\z#',
        '#^/properties/[0-9]+/edit\z#',
        '#^/api/properties/definition/[0-9]+\z#',
        '#^/api/options/1/[0-9]+/(?:inactive|directory)\z#',
    ];

    /** Writes of the option lists. The route opens a group's role list to groups.roles.manage and the people lists to people.settings.manage. */
    private const string OPTIONS_WRITE_PATH = '#^/api/options/[0-9]+(?:/[0-9]+(?:/(?:reorder|default))?)?\z#';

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

    /** @var list<string> */
    private array $pathPermissions = [];

    public function process(Request $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Decoded the way the router decodes it, so both read the same path.
        $path = rawurldecode($request->getUri()->getPath());
        $basePath = SlimUtils::getBasePath('/admin');
        $this->financeSettingsRequest = self::isFinanceSettingsPath($path, $basePath);
        $this->pathPermissions = self::permissionsForPath($path, $basePath, $request->getMethod());

        return parent::process($request, $handler);
    }

    /**
     * The permissions that open a path, any one of them enough; an empty list means administrators only.
     *
     * @return list<string>
     */
    public static function permissionsForPath(string $path, string $basePath, string $method = 'GET'): array
    {
        if (!str_starts_with($path, $basePath . '/')) {
            return [];
        }
        $path = substr($path, strlen($basePath));
        if (in_array(strtoupper($method), ['POST', 'PATCH', 'DELETE'], true) && preg_match(self::OPTIONS_WRITE_PATH, $path) === 1) {
            return ['groups.roles.manage', PeopleSettingsAccess::PERMISSION];
        }
        if (preg_match('#^/api/system/config/([A-Za-z0-9]+)/?\z#', $path, $match) === 1) {
            if (in_array($match[1], PeopleSettingsAccess::configKeys(), true)) {
                return [PeopleSettingsAccess::PERMISSION];
            }
            if (strtoupper($method) === 'GET' && in_array($match[1], PeopleSettingsAccess::CHURCH_ADDRESS_READ_KEYS, true)) {
                return [PeopleSettingsAccess::PERMISSION];
            }

            return [];
        }
        foreach (self::PEOPLE_SETTINGS_PATTERNS as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return [PeopleSettingsAccess::PERMISSION];
            }
        }

        return self::PERMISSION_PATHS[$path] ?? [];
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
        if ($this->pathPermissions !== []) {
            $authorization = new AuthorizationService();
            foreach ($this->pathPermissions as $permission) {
                if ($authorization->can($this->user, $permission)) {
                    return true;
                }
            }

            return false;
        }

        return parent::hasRole() || ($this->financeSettingsRequest && $this->user->isManageFinanceSettingsEnabled());
    }

    protected function noRoleMessage(): string
    {
        return $this->pathPermissions === [] ? parent::noRoleMessage() : gettext('Access Denied');
    }

    protected function getRoleName(): string
    {
        return $this->pathPermissions[0] ?? parent::getRoleName();
    }
}
