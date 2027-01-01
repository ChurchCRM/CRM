<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\LifecycleRegisterService;
use ChurchCRM\Slim\Middleware\Request\Auth\ChurchRegisterReadRoleAuthMiddleware;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/register', function (Request $request, Response $response): Response {
    $service = new LifecycleRegisterService();
    $params = $request->getQueryParams();

    $years = $service->years();
    $year = (int) ($params['year'] ?? 0);
    if ($year < 1600 || $year > 9999) {
        $year = DateTimeUtils::getCurrentYear();
    }
    if (!in_array($year, $years, true)) {
        $years[] = $year;
        rsort($years);
    }

    $types = $service->types(false);
    $typeId = (int) ($params['type'] ?? 0);
    $selectedType = null;
    foreach ($types as $type) {
        if ((int) $type->getId() === $typeId) {
            $selectedType = $type;
        }
    }
    if ($selectedType === null) {
        $typeId = 0;
    }

    $title = $selectedType === null
        ? sprintf(gettext('Church Register %d'), $year)
        : sprintf(gettext('%1$s Register %2$d'), $selectedType->getDisplayName(), $year);

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'register.php', [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => $title,
        'sPageSubtitle'      => gettext('Baptisms, marriages, funerals and other milestones recorded on people'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Church Register')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Print'), 'js' => true, 'id' => 'register-print', 'icon' => 'fa-print', 'data' => ['print' => ''], 'adminOnly' => false],
        ]),
        'years'              => $years,
        'year'               => $year,
        'types'              => $types,
        'typeId'             => $typeId,
        'tiles'              => $service->countsForYear($year),
        'rows'               => $service->register($year, $typeId),
    ]);
})->add(ChurchRegisterReadRoleAuthMiddleware::class);
