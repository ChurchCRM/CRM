<?php

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$app->post('/historical-payment-writer/payments', function (Request $request, Response $response): Response {
    $body = (array) $request->getParsedBody();
    try {
        $groupKey = PledgeWriter::forCurrentUser()->create(new PledgeGroupInput(
            type: Pledge::TYPE_PAYMENT,
            familyId: (int) $body['familyId'],
            date: (string) $body['date'],
            funds: [['fundId' => 1, 'amount' => (float) $body['amount'], 'nonDeductible' => 0.0, 'comment' => (string) $body['comment']]],
            method: 'CASH',
            depositId: (int) $body['depositId'],
        ), historical: true);
    } catch (DomainException $e) {
        return SlimUtils::renderJSON($response->withStatus(409), ['message' => $e->getMessage()]);
    }

    return SlimUtils::renderJSON($response, ['groupKey' => $groupKey]);
})->add(AdminRoleAuthMiddleware::class);
