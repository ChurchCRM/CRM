<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\AddressSuggestionService;
use ChurchCRM\Slim\Middleware\Request\Auth\EditRecordsRoleAuthMiddleware;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/address-suggestions', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'address-suggestions.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Address Suggestions'),
        'sPageSubtitle' => gettext('Geocoding matched a different address. Nothing changes until you accept it.'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Address Suggestions')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Map Settings'), 'url' => '/admin/people#peopleMap', 'icon' => 'fa-sliders'],
        ]),
        'suggestions' => (new AddressSuggestionService())->pending(),
        'csrfToken' => CSRFUtils::generateToken(),
    ]);
})->add(EditRecordsRoleAuthMiddleware::class);
