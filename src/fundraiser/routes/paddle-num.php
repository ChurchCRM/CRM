<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\Multibuy;
use ChurchCRM\model\ChurchCRM\MultibuyQuery;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\model\ChurchCRM\PaddleNum;
use ChurchCRM\model\ChurchCRM\PaddleNumQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\FundRaiserService;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /fundraiser/{fundraiserId}/paddle-numbers — buyer list (migrated from PaddleNumList.php)
$app->get('/{fundraiserId}/paddle-numbers', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    $paddleModels = [];
    $buyerIds     = [];
    foreach (PaddleNumQuery::create()->filterByPnFrId($fundraiserId)->orderByPnNum()->find() as $paddle) {
        $paddleModels[] = $paddle;
        if ($paddle->getPnPerId() !== null) {
            $buyerIds[] = $paddle->getPnPerId();
        }
    }
    $buyers = [];
    foreach (PersonQuery::create()->filterById($buyerIds)->find() as $buyer) {
        $buyers[$buyer->getId()] = $buyer;
    }
    $paddleNums = [];
    foreach ($paddleModels as $paddle) {
        $buyer = $buyers[$paddle->getPnPerId()] ?? null;
        $paddleNums[] = [
            'pn_ID'          => $paddle->getPnId(),
            'pn_fr_ID'       => $paddle->getPnFrId(),
            'pn_Num'         => $paddle->getPnNum(),
            'pn_per_ID'      => $paddle->getPnPerId(),
            'buyerFirstName' => $buyer?->getFirstName() ?? '',
            'buyerLastName'  => $buyer?->getLastName() ?? '',
        ];
    }

    $params = $request->getQueryParams();
    $selectAll = isset($params['selectAll']);

    $flash = FlashService::take();
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'paddle-num-list.php', [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('Buyers for this fundraiser'),
        'sPageSubtitle' => gettext('View buyer numbers and paddle assignments'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('Fundraiser'), '/fundraiser/'],
            [gettext('Edit Fundraiser'), '/fundraiser/editor/' . $fundraiserId],
            [gettext('Buyers')],
        ]),
        'fundraiserId' => $fundraiserId,
        'fundraiser'   => $fundraiser,
        'paddleNums'   => $paddleNums,
        'selectAll'    => $selectAll,
        'sGlobalMessage' => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
    ]);
});

// GET /fundraiser/{fundraiserId}/paddle-numbers/editor[/{paddleId}] — editor (migrated from PaddleNumEditor.php)
$app->get('/{fundraiserId}/paddle-numbers/editor[/{paddleId}]', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $paddleId     = (int) ($args['paddleId'] ?? 0);

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    $iNum  = 0;
    $iPerID = null;

    if ($paddleId > 0) {
        // Scope to fundraiserId to prevent cross-fundraiser editing
        $thePaddleNum = PaddleNumQuery::create()
            ->filterByPnId($paddleId)
            ->filterByPnFrId($fundraiserId)
            ->findOne();
        if ($thePaddleNum === null) {
            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers')
                ->withStatus(302);
        }
        $iNum   = $thePaddleNum->getPnNum();
        $iPerID = $thePaddleNum->getPnPerId();
    } else {
        $iNum = (new FundRaiserService())->getNextPaddleNumber($fundraiserId);
    }

    // Get multibuy counts for this person
    $multibuyItems = [];
    foreach ((new FundRaiserService())->getMultibuyItemsForBuyer($fundraiserId, $iPerID) as $multibuyItem) {
        $diId    = $multibuyItem->getId();
        $mbCount = 0;
        if ($iPerID > 0) {
            $numBought = MultibuyQuery::create()
                ->filterByMbPerId($iPerID)
                ->filterByMbItemId($diId)
                ->findOne();
            $mbCount = $numBought !== null ? (int) $numBought->getMbCount() : 0;
        }
        $multibuyItems[] = [
            'di_ID'    => $diId,
            'di_title' => $multibuyItem->getTitle(),
            'mb_count' => $mbCount,
        ];
    }

    // Get people for drop-down. Inner join (mirrors legacy JOIN family_fam):
    // people without a family record are excluded.
    $people = [];
    foreach (
        PersonQuery::create()
            ->joinFamily()
            ->orderByLastName()
            ->orderByFirstName()
            ->find() as $person
    ) {
        $family   = $person->getFamily();
        $people[] = [
            'per_ID'        => $person->getId(),
            'per_FirstName' => $person->getFirstName(),
            'per_LastName'  => $person->getLastName(),
            'fam_Address1'  => $family->getAddress1(),
            'fam_City'      => $family->getCity(),
            'fam_State'     => $family->getState(),
        ];
    }

    $flash = FlashService::take();

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'paddle-num-editor.php', [
        'sRootPath'      => SystemURLs::getRootPath(),
        'sPageTitle'     => gettext('Buyer Number Editor'),
        'sPageSubtitle'  => gettext('Assign and manage fundraiser buyer numbers'),
        'aBreadcrumbs'   => PageHeader::breadcrumbs([
            [gettext('Fundraiser'), '/fundraiser/'],
            [gettext('Buyers'), '/fundraiser/' . $fundraiserId . '/paddle-numbers'],
            [gettext('Edit Buyer')],
        ]),
        'fundraiserId'   => $fundraiserId,
        'paddleId'       => $paddleId,
        'fundraiser'     => $fundraiser,
        'iNum'           => $iNum,
        'iPerID'         => $iPerID,
        'multibuyItems'  => $multibuyItems,
        'people'         => $people,
        'canAddRecords'  => AuthenticationManager::getCurrentUser()->isAddRecordsEnabled(),
        'sGlobalMessage'      => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
    ]);
});

// POST /fundraiser/{fundraiserId}/paddle-numbers/editor[/{paddleId}] — save (migrated from PaddleNumEditor.php)
$app->post('/{fundraiserId}/paddle-numbers/editor[/{paddleId}]', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $paddleId     = (int) ($args['paddleId'] ?? 0);
    $body         = (array) $request->getParsedBody();

    $fundraiser = FundRaiserQuery::create()->findOneById($fundraiserId);
    if ($fundraiser === null) {
        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')
            ->withStatus(302);
    }

    $_SESSION['iCurrentFundraiser'] = $fundraiserId;

    $iNum = (int) InputUtils::sanitizeText($body['Num'] ?? '0');
    $con  = Propel::getWriteConnection('default');
    $save = function () use ($fundraiserId, $body, $response, $con, $paddleId, $iNum): Response {
        if (!FundRaiserService::lockForPaddleChange($fundraiserId, $con)) {
            return $response->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/')->withStatus(302);
        }
        $iPerID = (int) InputUtils::sanitizeText($body['PerID'] ?? '0');

        // An unassigned paddle can be reserved before its buyer is known.
        if ($iPerID < 0 || ($iPerID > 0 && PersonQuery::create()->findPk($iPerID) === null)) {
            FlashService::set(gettext('Please select a valid buyer.'), 'danger');

            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor' . ($paddleId > 0 ? '/' . $paddleId : ''))
                ->withStatus(302);
        }

        $iPerID = $iPerID === 0 ? null : $iPerID;

        if ((new FundRaiserService())->isPaddleNumberTaken($fundraiserId, $iNum, $paddleId)) {
            FlashService::set(sprintf(gettext('Buyer number %d is already taken in this fundraiser.'), $iNum), 'danger');

            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor' . ($paddleId > 0 ? '/' . $paddleId : ''))
                ->withStatus(302);
        }

        $existingPaddle = null;
        if ($paddleId > 0) {
            $existingPaddle = PaddleNumQuery::create()
                ->filterByPnId($paddleId)
                ->filterByPnFrId($fundraiserId)
                ->findOne($con);
            if ($existingPaddle === null) {
                return $response
                    ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers')
                    ->withStatus(302);
            }
            $oldPerson = $existingPaddle->getPnPerId();
            if (array_key_exists('OriginalPerID', $body) && (int) $body['OriginalPerID'] !== (int) $oldPerson) {
                FlashService::set(gettext('This form expired. Reload the page and try again.'), 'danger');

                return $response
                    ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor/' . $paddleId)
                    ->withStatus(302);
            }
            if ($oldPerson !== null && $oldPerson !== $iPerID
                && (new FundRaiserService())->hasPaddleMultibuyPurchases($fundraiserId, $oldPerson, $paddleId, $con)) {
                FlashService::set(sprintf(gettext('Recorded history: %s.'), gettext('Purchased Items')), 'danger');

                return $response
                    ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor/' . $paddleId)
                    ->withStatus(302);
            }
        }

        // Quantities on a reassigned paddle belong to the previous owner.
        $sameOwner = $existingPaddle !== null && $existingPaddle->getPnPerId() === $iPerID;
        $alreadyAssigned = $iPerID !== null && PaddleNumQuery::create()
            ->filterByPnFrId($fundraiserId)->filterByPnPerId($iPerID)->exists($con);
        $firstAssignment = $existingPaddle?->getPnPerId() === null && !$alreadyAssigned;
        $canEditQuantities = $iPerID !== null && ($sameOwner || $firstAssignment);
        $editorLocation = SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor' . ($paddleId > 0 ? '/' . $paddleId : '');

        $changes = [];
        foreach ((new FundRaiserService())->getMultibuyItemsForBuyer($fundraiserId, $iPerID, $con) as $multibuyItem) {
            $diId = $multibuyItem->getId();
            $mbName = 'MBItem' . $diId;
            if (!array_key_exists($mbName, $body)) {
                continue;
            }
            if ($existingPaddle !== null && !array_key_exists('OriginalPerID', $body)) {
                FlashService::set(gettext('This form expired. Reload the page and try again.'), 'danger');

                return $response->withHeader('Location', $editorLocation)->withStatus(302);
            }
            $count = (int) InputUtils::legacyFilterInput($body[$mbName], 'int');
            $purchase = $iPerID === null ? null : MultibuyQuery::create()
                ->filterByMbPerId($iPerID)
                ->filterByMbItemId($diId)
                ->findOne($con);

            // A new assignment may restore a historical buyer. Load their
            // saved quantities before accepting any edits to those purchases.
            if (!$canEditQuantities || (!$sameOwner && $purchase !== null)) {
                if ($count > 0) {
                    FlashService::set(
                        $iPerID === null ? gettext('Please select a valid buyer.') : gettext('Save the buyer number before entering purchases.'),
                        'danger'
                    );

                    return $response->withHeader('Location', $editorLocation)->withStatus(302);
                }
                continue;
            }
            if ($sameOwner && (!array_key_exists('Original' . $mbName, $body)
                || (int) $body['Original' . $mbName] !== (int) ($purchase?->getMbCount() ?? 0))) {
                FlashService::set(gettext('This form expired. Reload the page and try again.'), 'danger');

                return $response->withHeader('Location', $editorLocation)->withStatus(302);
            }
            $changes[] = [$diId, $purchase, $count];
        }

        foreach ($changes as [$diId, $purchase, $count]) {
            if ($count > 0) {
                $purchase ??= (new Multibuy())->setMbPerId($iPerID)->setMbItemId($diId);
                $purchase->setMbCount($count);
                $purchase->save($con);
            } elseif ($purchase !== null) {
                $purchase->delete($con);
            }
        }

        if ($paddleId <= 0) {
            // New paddle number
            $newPaddle = (new PaddleNum())
                ->setPnFrId($fundraiserId)
                ->setPnNum($iNum)
                ->setPnPerId($iPerID);
            $newPaddle->save($con);
            $paddleId = $newPaddle->getPnId();
        } else {
            $existingPaddle
                ->setPnNum($iNum)
                ->setPnPerId($iPerID)
                ->save($con);
        }

        $action = '';
        if (isset($body['PaddleNumSubmit'])) {
            $action = 'save';
        } elseif (isset($body['PaddleNumSubmitAndAdd'])) {
            $action = 'add';
        } elseif (isset($body['GenerateStatement'])) {
            $action = 'statement';
        }

        return match ($action) {
            'save'      => $response->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor/' . $paddleId)->withStatus(302),
            'add'       => $response->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor')->withStatus(302),
            'statement' => $response->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/reports/statement?paddleId=' . $paddleId)->withStatus(302),
            default     => $response->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers')->withStatus(302),
        };
    };

    try {
        return $con->transaction($save);
    } catch (\Throwable $error) {
        if (!FundRaiserService::isPaddleNumberConflict($error)) {
            throw $error;
        }
        FlashService::set(sprintf(gettext('Buyer number %d is already taken in this fundraiser.'), $iNum), 'danger');

        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers/editor' . ($paddleId > 0 ? '/' . $paddleId : ''))
            ->withStatus(302);
    }
});

// POST /fundraiser/{fundraiserId}/paddle-numbers/{paddleId}/delete — delete a paddle number
// The entire /fundraiser module requires ManageFundraisers (and CSRF for POST).
// DeleteRecords applies to person/family deletion, not fundraiser paddles.
$app->post('/{fundraiserId}/paddle-numbers/{paddleId}/delete', function (Request $request, Response $response, array $args): Response {
    $fundraiserId = (int) $args['fundraiserId'];
    $paddleId     = (int) $args['paddleId'];

    if ($paddleId > 0 && $fundraiserId > 0) {
        $con = Propel::getWriteConnection('default');
        $con->transaction(function () use ($fundraiserId, $paddleId, $con): void {
            if (!FundRaiserService::lockForPaddleChange($fundraiserId, $con)) {
                return;
            }
            $paddle = PaddleNumQuery::create()->filterByPnFrId($fundraiserId)->findOneByPnId($paddleId, $con);
            if ($paddle === null) {
                return;
            }
            $personId = $paddle->getPnPerId();
            if ($personId !== null && (new FundRaiserService())->hasPaddleMultibuyPurchases($fundraiserId, $personId, $paddleId, $con)) {
                FlashService::set(sprintf(gettext('Recorded history: %s.'), gettext('Purchased Items')), 'danger');
                return;
            }
            $paddle->delete($con);
        });
    }

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/fundraiser/' . $fundraiserId . '/paddle-numbers')
        ->withStatus(302);
});
