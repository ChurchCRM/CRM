<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/people/merge', 'adminPersonMergePage');

function adminPersonMergePage(Request $request, Response $response): Response
{
    $params = $request->getQueryParams();
    $winnerId = InputUtils::filterInt($params['winner'] ?? null);
    $duplicateId = InputUtils::filterInt($params['duplicate'] ?? null);
    $winner = $winnerId > 0 ? PersonQuery::create()->findPk($winnerId) : null;
    $duplicate = $duplicateId > 0 ? PersonQuery::create()->findPk($duplicateId) : null;

    $plan = $winner !== null && $duplicate !== null
        ? (new PersonMergeService())->preview($winner, $duplicate, (int) AuthenticationManager::getCurrentUser()->getId())
        : null;

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'person-merge.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Merge Duplicate People'),
        'sPageSubtitle' => gettext('Combine two records of the same person into the one you keep'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Merge Duplicate People')],
        ]),
        'winner' => $winner,
        'duplicate' => $duplicate,
        'plan' => $plan,
        'csrfToken' => $plan !== null && $plan['blockers'] === [] ? CSRFUtils::generateToken() : null,
    ]);
}
