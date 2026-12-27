<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DonatedItemQuery;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\PaddleNumQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\FundRaiserService;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /fundraiser/{fundraiserId}/batch-winner — form (migrated from BatchWinnerEntry.php)
$app->get('/{fundraiserId}/batch-winner', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    // Item codes look like "A1", "B23"; sort by letter, then the numeric suffix
    // (mirrors the legacy ORDER BY SUBSTR(di_Item,1,1), CONVERT(SUBSTR(di_Item,2,3),SIGNED)).
    $donatedItemModels = [];
    foreach (DonatedItemQuery::create()->filterByFrId($fundraiserId)->find() as $donatedItem) {
        $donatedItemModels[] = $donatedItem;
    }
    usort($donatedItemModels, function ($a, $b): int {
        $aItem = (string) $a->getItem();
        $bItem = (string) $b->getItem();
        $letterCmp = strcmp(substr($aItem, 0, 1), substr($bItem, 0, 1));
        return $letterCmp !== 0 ? $letterCmp : ((int) substr($aItem, 1, 3)) <=> ((int) substr($bItem, 1, 3));
    });
    $donatedItems = [];
    foreach ($donatedItemModels as $donatedItem) {
        $donatedItems[] = [
            'di_ID'    => $donatedItem->getId(),
            'di_Item'  => $donatedItem->getItem(),
            'di_title' => $donatedItem->getTitle(),
        ];
    }

    $paddleModels = [];
    $buyerIds     = [];
    foreach (PaddleNumQuery::create()->filterByPnFrId($fundraiserId)->filterByPnPerId(null, Criteria::ISNOTNULL)->orderByPnNum()->find() as $paddle) {
        $paddleModels[] = $paddle;
        $buyerIds[]     = $paddle->getPnPerId();
    }
    $buyers = [];
    foreach (PersonQuery::create()->filterById($buyerIds)->find() as $buyer) {
        $buyers[$buyer->getId()] = $buyer;
    }
    $paddles = [];
    foreach ($paddleModels as $paddle) {
        $buyer = $buyers[$paddle->getPnPerId()] ?? null;
        $paddles[] = [
            'pn_Num'         => $paddle->getPnNum(),
            'pn_per_ID'      => $paddle->getPnPerId(),
            'buyerFirstName' => $buyer?->getFirstName() ?? '',
            'buyerLastName'  => $buyer?->getLastName() ?? '',
        ];
    }

    $flash = FlashService::take();

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'batch-winner.php', [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('Batch Winner Entry'),
        'sPageSubtitle' => gettext('Record multiple fundraiser drawing winners at once'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('Fundraiser'), '/fundraiser/'],
            [gettext('Edit Fundraiser'), '/fundraiser/editor/' . $fundraiserId],
            [gettext('Batch Winner Entry')],
        ]),
        'fundraiserId' => $fundraiserId,
        'donatedItems' => $donatedItems,
        'paddles'      => $paddles,
        'sGlobalMessage'      => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
    ]);
});

// POST /fundraiser/{fundraiserId}/batch-winner — enter winners (migrated from BatchWinnerEntry.php)
$app->post('/{fundraiserId}/batch-winner', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $body         = (array) $request->getParsedBody();

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    $con = Propel::getWriteConnection('default');
    return $con->transaction(function () use ($fundraiserId, $body, $response, $con): Response {
        FundRaiserService::lockForItemWrite($fundraiserId, $con);
        $fundRaiserService = new FundRaiserService();
        $sales             = [];
        for ($row = 0; $row < 10; $row++) {
            $buyer = (int) ($body["Paddle$row"] ?? 0);
            $buyer = $buyer === 0 ? null : $buyer;
            $di    = (int) ($body["Item$row"] ?? 0);
            $price = InputUtils::sanitizeText($body["SellPrice$row"] ?? '0');

            if ($buyer !== null && $di > 0 && (float) $price > 0) {
                // Scope to fundraiserId to prevent cross-fundraiser item updates
                $donatedItem = DonatedItemQuery::create()
                    ->filterById($di)
                    ->filterByFrId($fundraiserId)
                    ->findOne();
                if ($donatedItem === null) {
                    continue;
                }
                $blocker = $fundRaiserService->getBuyerBlocker($fundraiserId, $buyer, $con);
                if ($blocker !== null) {
                    FlashService::set($blocker, 'danger');

                    return $response
                        ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/batch-winner')
                        ->withStatus(302);
                }
                $sales[] = [$donatedItem, $buyer, $price];
            }
        }

        foreach ($sales as [$donatedItem, $buyer, $price]) {
            $donatedItem
                ->setBuyerId($buyer)
                ->setSellprice($price);
            $donatedItem->save($con);
        }

        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/editor/' . $fundraiserId)
            ->withStatus(302);
    });
});
