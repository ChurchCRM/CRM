<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\LocationService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\PhpRenderer;

$app->get('/', function (Request $request, Response $response): Response {
    $places = array_map(
        static fn (array $place): array => $place + ['LastUsed' => DateTimeUtils::formatDate($place['LastUsedAt'])],
        (new LocationService())->list()
    );

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'list.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Places'),
        'sPageSubtitle' => gettext('Buildings and addresses your church uses, most used first'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([[gettext('Places')]]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Add Place'), 'url' => '/locations/new', 'icon' => 'fa-plus', 'class' => 'btn-primary', 'adminOnly' => false],
        ]),
        'places' => $places,
    ]);
});

$renderEditor = static function (Response $response, ?array $place): Response {
    $title = $place === null ? gettext('Add Place') : gettext('Edit Place');

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'editor.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => $title,
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('Places'), '/locations/'],
            [$title],
        ]),
        'place' => $place,
        'timezones' => DateTimeZone::listIdentifiers(),
    ]);
};

$app->get('/new', fn (Request $request, Response $response): Response => $renderEditor($response, null));

$app->get('/{id:[0-9]+}', function (Request $request, Response $response, array $args) use ($renderEditor): Response {
    $place = (new LocationService())->get((int) $args['id']) ?? throw new HttpNotFoundException($request);

    return $renderEditor($response, $place);
});
