<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DonatedItemQuery;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\Service\FundRaiserService;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /fundraiser/{fundraiserId}/donors — confirmation page (migrated from AddDonors.php)
$app->get('/{fundraiserId}/donors', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'donors.php', [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('Add Donors to Buyer List'),
        'sPageSubtitle' => gettext('Auto-assign paddle numbers to all item donors'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('Fundraiser'), '/fundraiser/'],
            [gettext('Add Donors'), '/fundraiser/' . $fundraiserId . '/editor'],
            [gettext('Add to Buyer List')],
        ]),
        'fundraiserId' => $fundraiserId,
        'fundraiser'   => $fundraiser,
    ]);
});

// POST /fundraiser/{fundraiserId}/donors — add donor paddle numbers (migrated from AddDonors.php)
$app->post('/{fundraiserId}/donors', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];

    if ($fundraiserId <= 0) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    $con = Propel::getWriteConnection('default');
    $con->transaction(function () use ($fundraiserId, $con): void {
        if (!FundRaiserService::lockForPaddleChange($fundraiserId, $con)) {
            return;
        }

        // Everyone listed as the donor of an item in this fundraiser
        $donorIds = [];
        foreach (DonatedItemQuery::create()->filterByFrId($fundraiserId)->orderByDonorId()->find($con) as $donatedItem) {
            if ($donatedItem->getDonorId() !== null) {
                $donorIds[] = $donatedItem->getDonorId();
            }
        }

        (new FundRaiserService())->addBuyers($fundraiserId, $donorIds);
    });

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers')
        ->withStatus(302);
});
