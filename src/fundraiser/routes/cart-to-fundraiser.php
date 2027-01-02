<?php

use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\FundRaiserService;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /fundraiser/cart-to-fundraiser — pick the fundraiser whose buyer list gets the cart
$app->get('/cart-to-fundraiser', function (Request $request, Response $response): Response {
    $flash = FlashService::take();

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'cart-to-fundraiser.php', [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('Add Cart to Fundraiser'),
        'sPageSubtitle' => gettext('Give everyone in the cart a buyer number'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('Fundraiser'), '/fundraiser/'],
            [gettext('Add Cart to Fundraiser')],
        ]),
        'cartPeople'          => Cart::hasPeople() ? Cart::getCartPeople() : [],
        'fundraisers'         => FundRaiserQuery::create()->orderByDate('desc')->orderById('desc')->find(),
        'sGlobalMessage'      => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
    ]);
});

// POST /fundraiser/cart-to-fundraiser — add the cart to the buyer list, then empty the cart
$app->post('/cart-to-fundraiser', function (Request $request, Response $response): Response {
    $body         = (array) $request->getParsedBody();
    $fundraiserId = (int) ($body['fundraiserId'] ?? 0);

    $redirectBack = function (string $message) use ($response): Response {
        FlashService::set($message, 'danger');

        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/cart-to-fundraiser')
            ->withStatus(302);
    };

    if (!Cart::hasPeople()) {
        return $redirectBack(gettext('Your cart is empty'));
    }

    $result = $fundraiserId > 0 ? (new FundRaiserService())->addBuyers($fundraiserId, Cart::getPersonIds()) : null;
    if ($result === null) {
        return $redirectBack(gettext('Select a fundraiser to add the cart to.'));
    }

    Cart::emptyAll();
    FlashService::set(sprintf(
        gettext('Buyers added: %1$d. Already on the buyer list: %2$d.'),
        $result['added'],
        $result['existing']
    ));

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers')
        ->withStatus(302);
});
