<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\FinanceSettingsRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

/**
 * Admin REST API for statement-related SystemConfig keys.
 *
 * Finance settings: FinanceSettingsRoleAuthMiddleware on the group, inside the module's Finance role gate.
 * Saves also need the session CSRF token in X-CSRF-Token (API-key requests skip it).
 *
 * Mounted at /finance/api/config/{configName} via src/finance/index.php.
 */

$allowedKeys = [
    'sGivingStatementMode',
    'sGivingStatementPeriod',
    'sGivingStatementOpening',
    'sGivingStatementClosing',
    'sGivingStatementQuestions',
    'sTaxSigner',
    'sCharityLegalName',
    'sCharityRegisteredAddress',
    'sCharityRegistrationNumber',
    'sReceiptIssueLocality',
    'sReceiptClosing',
    'iCanadianReceiptPageSize',
    'iPDFOutputType',
    'sGivingStatementTerms',
];

$app->group('/api/config/{configName}', function (RouteCollectorProxy $group) use ($allowedKeys): void {

    $group->get('', function (Request $request, Response $response, array $args) use ($allowedKeys): Response {
        $configName = $args['configName'];

        if (!in_array($configName, $allowedKeys, true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Configuration item not found'), [], 404, null, $request);
        }

        $configItem = SystemConfig::getConfigItem($configName);
        if ($configItem === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Configuration item not found'), [], 404, null, $request);
        }

        return SlimUtils::renderJSON($response, ['value' => SystemConfig::getValue($configName)]);
    });

    $group->post('', function (Request $request, Response $response, array $args) use ($allowedKeys): Response {
        $configName = $args['configName'];

        if (!in_array($configName, $allowedKeys, true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Configuration item not found'), [], 404, null, $request);
        }

        $configItem = SystemConfig::getConfigItem($configName);
        if ($configItem === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Configuration item not found'), [], 404, null, $request);
        }

        $input = $request->getParsedBody();
        $value = $input['value'] ?? '';

        $blankAllowed = $value === '' && $configItem->getDefault() === '';
        if ($configItem->getType() === 'number' && !is_numeric($value) && !$blankAllowed) {
            return SlimUtils::renderErrorJSON($response, gettext('This setting must be a number'), [], 400, null, $request);
        }

        if ($configName === 'sGivingStatementTerms' && GivingStatementService::statementTermsSet() !== GivingStatementService::TERMS_OTHER) {
            return SlimUtils::renderErrorJSON($response, gettext('Statement terms are fixed for churches in the United States and Canada.'), [], 400, null, $request);
        }

        SystemConfig::setValue($configName, $value);

        return SlimUtils::renderJSON($response, ['value' => SystemConfig::getValue($configName)]);
    })->add(new CSRFMiddleware());
})->add(FinanceSettingsRoleAuthMiddleware::class);
