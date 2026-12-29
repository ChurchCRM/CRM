<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\Service\FamilyMergeService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/families/merge', 'adminFamilyMergePage');

function adminFamilyMergePage(Request $request, Response $response): Response
{
    $params = $request->getQueryParams();
    $winnerId = InputUtils::filterInt($params['winner'] ?? null);
    $duplicateId = InputUtils::filterInt($params['duplicate'] ?? null);
    $winner = $winnerId > 0 ? FamilyQuery::create()->findPk($winnerId) : null;
    $duplicate = $duplicateId > 0 ? FamilyQuery::create()->findPk($duplicateId) : null;

    $plan = $winner !== null && $duplicate !== null
        ? (new FamilyMergeService())->preview($winner, $duplicate)
        : null;

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'family-merge.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Merge Duplicate Families'),
        'sPageSubtitle' => gettext('Combine two records of the same household into the family you keep'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Merge Duplicate Families')],
        ]),
        'winner' => $winner,
        'duplicate' => $duplicate,
        'plan' => $plan,
        'csrfToken' => $plan !== null && $plan['blockers'] === [] ? CSRFUtils::generateToken() : null,
    ]);
}
