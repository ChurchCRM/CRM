<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Slim\Middleware\Request\Auth\FinanceSettingsRoleAuthMiddleware;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/statements/settings', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $sectionDefinitions = [
        'statementWording' => [gettext('Statement Wording'), 'fa-solid fa-file-lines', [
            'sGivingStatementMode', 'sGivingStatementPeriod', 'sGivingStatementOpening', 'sGivingStatementClosing', 'sGivingStatementQuestions', 'sTaxSigner',
        ]],
        'statementTax' => [gettext('Charity on receipts'), 'fa-solid fa-building-columns', [
            'sCharityLegalName', 'sCharityRegisteredAddress', 'sCharityRegistrationNumber',
            'sReceiptIssueLocality', 'sReceiptClosing', 'iCanadianReceiptPageSize',
        ]],
        'statementOutput' => [gettext('PDF Output'), 'fa-solid fa-file-pdf', [
            'iPDFOutputType',
        ]],
    ];

    $labels = [
        'sGivingStatementMode' => gettext('Statements go to'),
        'sGivingStatementPeriod' => gettext('Statement Year'),
        'sGivingStatementOpening' => gettext('Opening Line'),
        'sGivingStatementClosing' => gettext('Closing Line'),
        'sGivingStatementQuestions' => gettext('Questions Line'),
        'sTaxSigner'     => gettext('Signer'),
        'sCharityLegalName' => gettext('Charity Legal Name'),
        'sCharityRegisteredAddress' => gettext('Charity Registered Address'),
        'sCharityRegistrationNumber' => gettext('Charity Registration Number'),
        'sReceiptIssueLocality' => gettext('Receipt Issue Locality'),
        'sReceiptClosing' => gettext('Receipt Closing'),
        'iCanadianReceiptPageSize' => gettext('Families per Receipt Page'),
        'iPDFOutputType' => gettext('PDF Handling'),
    ];
    $help = [
        'sGivingStatementMode' => gettext('Household: one statement per family. Individual: one per person. Both: members who are not a head of household get their own.')
            . ' ' . gettext('Emailed statements and Canadian receipts are always per household.'),
        'sGivingStatementPeriod' => gettext('Donors file taxes on the calendar year, so statements cover January 1 to December 31 by default. Choose the church fiscal year only if your donors need statements for it.')
            . ' ' . gettext('This applies to Year-End Giving, family statements, emailed statements and the Member Portal.'),
        'sCharityLegalName' => gettext('The name the charity is registered under. It can differ from the church name.'),
        'sCharityRegisteredAddress' => gettext('The charity\'s registered address. Blank uses the address on Church Info.'),
        'sCharityRegistrationNumber' => gettext('The charity registration number printed on official receipts. Blank uses the Tax ID on Church Info.'),
        'sReceiptIssueLocality' => gettext('The place where receipts are issued. Blank uses the city on Church Info.'),
        'sReceiptClosing' => gettext('The closing phrase above the signer, for example Sincerely.'),
        'iCanadianReceiptPageSize' => gettext('Canadian receipts are reviewed and issued this many families at a time, from 1 to 100. Lower it if issuing a page takes too long on your server.'),
    ];

    // Statement terms follow the church country (#13312). Only a church outside the US and Canada can edit them.
    $termsSet = GivingStatementService::statementTermsSet();
    if ($termsSet === GivingStatementService::TERMS_OTHER) {
        $sectionDefinitions['statementWording'][2][] = 'sGivingStatementTerms';
        $labels['sGivingStatementTerms'] = gettext('Statement Terms');
        $help['sGivingStatementTerms'] = gettext('Printed under the totals on every giving statement. Blank uses the default wording.');
    }

    $sections = [];
    foreach ($sectionDefinitions as $id => [$title, $icon, $keys]) {
        $settings = array_map(function (array $setting) use ($labels, $help): array {
            $setting['label'] = $labels[$setting['name']] ?? $setting['label'];
            $setting['tooltip'] = $help[$setting['name']] ?? '';
            if ($setting['tooltip'] === '') {
                unset($setting['tooltip']);
            }

            if (in_array($setting['name'], ['sGivingStatementOpening', 'sGivingStatementClosing', 'sGivingStatementQuestions', 'sGivingStatementTerms', 'sCharityRegisteredAddress'], true)) {
                $setting['type'] = 'textarea';
            }

            return $setting;
        }, SystemConfig::getSettingsConfig($keys));

        $sections[] = ['id' => $id, 'title' => $title, 'icon' => $icon, 'settings' => $settings];
    }

    $managesGiving = AuthenticationManager::getCurrentUser()->isFinanceEnabled();
    $pageArgs = [
        'sRootPath'    => SystemURLs::getRootPath(),
        'sPageTitle'   => gettext('Statement Settings'),
        'sPageSubtitle' => gettext('Letter wording, charity details, and PDF handling for giving statements'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            $managesGiving ? [gettext('Year-End Giving'), '/finance/reports/year-end'] : [gettext('Finance Settings'), '/admin/finance'],
            [gettext('Statement Settings')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ...($managesGiving ? [['label' => gettext('Giving Statements'), 'url' => '/finance/reports/giving-statements', 'icon' => 'fa-file-invoice-dollar', 'adminOnly' => false]] : []),
            ['label' => gettext('Report Settings'), 'url' => '/admin/system/report-settings', 'icon' => 'fa-signature', 'adminOnly' => false],
        ]),
        'managesGiving' => $managesGiving,
        'sections'     => $sections,
        'termsSet'     => $termsSet,
        'fixedTerms'   => $termsSet === GivingStatementService::TERMS_CANADA
            ? GivingStatementService::canadaStatementTerms()
            : gettext('No goods or services were provided in exchange for these contributions, other than intangible religious benefits.'),
    ];

    return $renderer->render($response, 'statements.php', $pageArgs);
})->add(FinanceSettingsRoleAuthMiddleware::class);
