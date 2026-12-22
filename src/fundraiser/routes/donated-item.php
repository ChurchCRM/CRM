<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DonatedItem;
use ChurchCRM\model\ChurchCRM\DonatedItemQuery;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\MultibuyQuery;
use ChurchCRM\model\ChurchCRM\PaddleNumQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\FundRaiserService;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\MiscUtils;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /fundraiser/{fundraiserId}/donated-items/editor[/{itemId}] — editor (migrated from DonatedItemEditor.php)
$app->get('/{fundraiserId}/donated-items/editor[/{itemId}]', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $itemId       = (int) ($args['itemId'] ?? 0);

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    // Defaults
    $sItem         = '';
    $bMultibuy     = 0;
    $iDonor        = null;
    $iBuyer        = null;
    $sTitle        = '';
    $sDescription  = '';
    $nSellPrice    = 0.0;
    $nEstPrice     = 0.0;
    $nMaterialValue = 0.0;
    $nMinimumPrice = 0.0;
    $sPictureURL   = '';

    if ($itemId > 0) {
        // Scope to fundraiserId to prevent cross-fundraiser item editing
        $donatedItemRecord = DonatedItemQuery::create()
            ->filterById($itemId)
            ->filterByFrId($fundraiserId)
            ->findOne();
        if ($donatedItemRecord === null) {
            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/editor/' . $fundraiserId)
                ->withStatus(302);
        }
        $sItem         = $donatedItemRecord->getItem();
        $bMultibuy     = $donatedItemRecord->getMultibuy();
        $iDonor        = $donatedItemRecord->getDonorId();
        $iBuyer        = $donatedItemRecord->getBuyerId();
        $sTitle        = $donatedItemRecord->getTitle();
        $sDescription  = $donatedItemRecord->getDescription();
        $nSellPrice    = $donatedItemRecord->getSellprice();
        $nEstPrice     = $donatedItemRecord->getEstprice();
        $nMaterialValue = $donatedItemRecord->getMaterialValue();
        $nMinimumPrice = $donatedItemRecord->getMinimum();
        $sPictureURL   = $donatedItemRecord->getPicture();
    }

    // Inner join (mirrors legacy JOIN family_fam): people without a family record are excluded.
    $people = [];
    foreach (
        PersonQuery::create()
            ->joinFamily()
            ->orderByLastName()
            ->orderByFirstName()
            ->find() as $person
    ) {
        $family  = $person->getFamily();
        $people[] = [
            'per_ID'        => $person->getId(),
            'per_FirstName' => $person->getFirstName(),
            'per_LastName'  => $person->getLastName(),
            'fam_Address1'  => $family->getAddress1(),
            'fam_City'      => $family->getCity(),
            'fam_State'     => $family->getState(),
        ];
    }

    $paddleModels = [];
    $buyerIds     = [];
    foreach (PaddleNumQuery::create()->filterByPnFrId($fundraiserId)->filterByPnPerId(null, Criteria::ISNOTNULL)->orderByPnNum()->find() as $paddle) {
        $paddleModels[] = $paddle;
        $buyerIds[]     = $paddle->getPnPerId();
    }
    $buyerPeople = [];
    foreach (PersonQuery::create()->filterById($buyerIds)->find() as $buyerPerson) {
        $buyerPeople[$buyerPerson->getId()] = $buyerPerson;
    }
    $buyers = [];
    foreach ($paddleModels as $paddle) {
        $buyerPerson = $buyerPeople[$paddle->getPnPerId()] ?? null;
        $buyers[] = [
            'pn_ID'          => $paddle->getPnId(),
            'pn_Num'         => $paddle->getPnNum(),
            'pn_per_ID'      => $paddle->getPnPerId(),
            'buyerFirstName' => $buyerPerson?->getFirstName() ?? '',
            'buyerLastName'  => $buyerPerson?->getLastName() ?? '',
        ];
    }

    $flash = FlashService::take();

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'donated-item-editor.php', [
        'sRootPath'      => SystemURLs::getRootPath(),
        'sPageTitle'     => gettext('Donated Item Editor'),
        'sPageSubtitle'  => gettext('Add or edit items donated for fundraising events'),
        'aBreadcrumbs'   => PageHeader::breadcrumbs([
            [gettext('Fundraiser'), '/fundraiser/'],
            [gettext('Edit Fundraiser'), '/fundraiser/editor/' . $fundraiserId],
            [gettext('Donated Item')],
        ]),
        'fundraiserId'   => $fundraiserId,
        'itemId'         => $itemId,
        'sItem'          => $sItem,
        'bMultibuy'      => $bMultibuy,
        'iDonor'         => $iDonor,
        'iBuyer'         => $iBuyer,
        'sTitle'         => $sTitle,
        'sDescription'   => $sDescription,
        'nSellPrice'     => $nSellPrice,
        'nEstPrice'      => $nEstPrice,
        'nMaterialValue' => $nMaterialValue,
        'nMinimumPrice'  => $nMinimumPrice,
        'sPictureURL'    => $sPictureURL,
        'people'         => $people,
        'buyers'         => $buyers,
        'canAddRecords'  => AuthenticationManager::getCurrentUser()->isAddRecordsEnabled(),
        'sGlobalMessage'      => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
    ]);
});

// POST /fundraiser/{fundraiserId}/donated-items/editor[/{itemId}] — save (migrated from DonatedItemEditor.php)
$app->post('/{fundraiserId}/donated-items/editor[/{itemId}]', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $itemId       = (int) ($args['itemId'] ?? 0);
    $body         = (array) $request->getParsedBody();

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    $con = Propel::getWriteConnection('default');
    return $con->transaction(function () use ($fundraiserId, $body, $response, $con, $itemId): Response {
        FundRaiserService::lockForItemWrite($fundraiserId, $con);
        $sItem         = InputUtils::sanitizeText($body['Item'] ?? '');
        $bMultibuy     = (int) InputUtils::legacyFilterInput($body['Multibuy'] ?? '0', 'int');
        $iDonor        = (int) InputUtils::legacyFilterInput($body['Donor'] ?? '0', 'int');
        $iBuyer        = (int) InputUtils::legacyFilterInput($body['Buyer'] ?? '0', 'int');
        $sTitle        = InputUtils::sanitizeText($body['Title'] ?? '');
        $sDescription  = InputUtils::sanitizeText($body['Description'] ?? '');
        // DECIMAL columns reject empty/non-numeric strings, so coerce blank price fields to 0.0.
        $nSellPrice     = (float) InputUtils::sanitizeText($body['SellPrice'] ?? '');
        $nEstPrice      = (float) InputUtils::sanitizeText($body['EstPrice'] ?? '');
        $nMaterialValue = (float) InputUtils::sanitizeText($body['MaterialValue'] ?? '');
        $nMinimumPrice  = (float) InputUtils::sanitizeText($body['MinimumPrice'] ?? '');
        $sPictureURL   = InputUtils::sanitizeText($body['PictureURL'] ?? '');

        if (!$bMultibuy) { $bMultibuy = 0; }
        $iDonor = $iDonor === 0 ? null : $iDonor;
        $iBuyer = $iBuyer === 0 ? null : $iBuyer;

        $blocker = $iDonor !== null && PersonQuery::create()->findPk($iDonor) === null
            ? gettext('Invalid person ID')
            : (new FundRaiserService())->getBuyerBlocker($fundraiserId, $iBuyer);
        if ($blocker !== null) {
            FlashService::set($blocker, 'danger');

            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/donated-items/editor' . ($itemId > 0 ? '/' . $itemId : ''))
                ->withStatus(302);
        }

        $currentUser = AuthenticationManager::getCurrentUser();

        if ($itemId < 1) {
            $donatedItem = new DonatedItem();
            $donatedItem
                ->setFrId($fundraiserId)
                ->setItem($sItem)
                ->setMultibuy($bMultibuy)
                ->setDonorId($iDonor)
                ->setBuyerId($iBuyer)
                ->setTitle(html_entity_decode($sTitle))
                ->setDescription(html_entity_decode($sDescription))
                ->setSellprice($nSellPrice)
                ->setEstprice($nEstPrice)
                ->setMaterialValue($nMaterialValue)
                ->setMinimum($nMinimumPrice)
                ->setPicture($sPictureURL)
                ->setEnteredby($currentUser->getId())
                ->setEntereddate(date('YmdHis'));
            $donatedItem->save($con);
            $itemId = $donatedItem->getId();
        } else {
            // Scope to fundraiserId to prevent cross-fundraiser writes or moving items between fundraisers
            $donatedItem = DonatedItemQuery::create()
                ->filterById($itemId)
                ->filterByFrId($fundraiserId)
                ->findOne();
            if ($donatedItem === null) {
                return $response
                    ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/editor/' . $fundraiserId)
                    ->withStatus(302);
            }
            $donatedItem
                ->setItem($sItem)
                ->setMultibuy($bMultibuy)
                ->setDonorId($iDonor)
                ->setBuyerId($iBuyer)
                ->setTitle(html_entity_decode($sTitle))
                ->setDescription(html_entity_decode($sDescription))
                ->setSellprice($nSellPrice)
                ->setEstprice($nEstPrice)
                ->setMaterialValue($nMaterialValue)
                ->setMinimum($nMinimumPrice)
                ->setPicture($sPictureURL)
                ->setEnteredby($currentUser->getId())
                ->setEntereddate(date('YmdHis'));
            $donatedItem->save($con);
        }

        if (isset($body['DonatedItemSubmitAndAdd'])) {
            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/donated-items/editor')
                ->withStatus(302);
        }

        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/editor/' . $fundraiserId)
            ->withStatus(302);
    });
});

// POST /fundraiser/{fundraiserId}/donated-items/{itemId}/replicate — replicate (migrated from DonatedItemReplicate.php)
$app->post('/{fundraiserId}/donated-items/{itemId}/replicate', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $itemId       = (int) $args['itemId'];
    $body         = (array) $request->getParsedBody();
    $iCount       = (int) InputUtils::legacyFilterInput($body['Count'] ?? '0', 'int');

    // Scope to fundraiserId to prevent cross-fundraiser replication
    $donatedItem = DonatedItemQuery::create()
        ->filterById($itemId)
        ->filterByFrId($fundraiserId)
        ->findOne();
    if ($donatedItem === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/editor/' . $fundraiserId)
            ->withStatus(302);
    }

    $startItem = $donatedItem->getItem();

    if (strlen((string) $startItem) === 2) {
        $letter    = mb_substr((string) $startItem, 0, 1);
        $number    = mb_substr((string) $startItem, 1, 1);
        $startItem = $letter . '0' . $number;
    }

    $letterNum   = ord('a');
    $currentUser = AuthenticationManager::getCurrentUser();

    for ($i = 0; $i < $iCount; $i++) {
        // Use Propel clone instead of INSERT…SELECT string interpolation to avoid
        // second-order SQL injection via the stored di_item value.
        $newItem = $donatedItem->copy();
        $newItem->setItem($startItem . chr($letterNum));
        $newItem->setEnteredby($currentUser->getId());
        $newItem->setEntereddate(date('YmdHis'));
        $newItem->save();
        $letterNum++;
    }

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/editor/' . $fundraiserId)
        ->withStatus(302);
});

// POST /fundraiser/{fundraiserId}/donated-items/{itemId}/delete — delete (migrated from DonatedItemDelete.php)
// The entire /fundraiser module requires ManageFundraisers (and CSRF for POST).
// DeleteRecords applies to person/family deletion, not fundraiser items.
$app->post('/{fundraiserId}/donated-items/{itemId}/delete', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $itemId       = (int) $args['itemId'];

    if ($itemId > 0 && $fundraiserId > 0) {
        $con = Propel::getWriteConnection('default');
        $con->transaction(function () use ($fundraiserId, $itemId, $con): void {
            if (!FundRaiserService::lockForPaddleChange($fundraiserId, $con)) {
                return;
            }
            $item = DonatedItemQuery::create()->filterByFrId($fundraiserId)->findOneById($itemId, $con);
            if ($item === null) {
                return;
            }
            if (MultibuyQuery::create()->filterByMbItemId($itemId)->exists($con)) {
                FlashService::set(sprintf(gettext('Recorded history: %s.'), gettext('Purchased Items')), 'danger');
                return;
            }
            $item->delete($con);
        });
    }

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/editor/' . $fundraiserId)
        ->withStatus(302);
});
