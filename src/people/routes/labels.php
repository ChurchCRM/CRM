<?php

/**
 * People module — labels
 *
 * GET /people/labels             Mailing labels for the cart or a People Report, as a PDF sheet or a CSV.
 * GET /people/labels/name-tags   Name tags for the cart.
 * GET /people/labels/newsletter  One label per family that gets the newsletter by mail.
 * GET /people/labels/confirm     One label per family, for the data confirmation mailing.
 *
 * Open to every staff user, as the cart, People Reports and Letters and Labels that link here are.
 * The CSV requires canExportPeopleLists().
 */

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Cart;
use ChurchCRM\Service\Export\ExportJobService;
use ChurchCRM\Service\Export\ExportKind;
use ChurchCRM\Service\LabelSheetService;
use ChurchCRM\Slim\Middleware\Request\Auth\StaffRoleAuthMiddleware;
use ChurchCRM\Utils\InputUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpForbiddenException;
use Slim\Routing\RouteCollectorProxy;

/**
 * Remembers a label form choice for 90 days, so the label forms open with it next time.
 */
function rememberLabelChoice(string $name, string $value): void
{
    setcookie($name, $value, ['expires' => time() + 60 * 60 * 24 * 90, 'path' => '/', 'samesite' => 'Lax']);
}

/**
 * A query-string value as text; an array or a missing value is empty.
 */
function labelQueryText(Request $request, string $key): string
{
    $value = $request->getQueryParams()[$key] ?? null;

    return is_string($value) ? $value : '';
}

/**
 * The stock, font and font size every label form sends, remembered for the next visit.
 *
 * @param int|null $defaultSize the point size for "default"; the stock's own size when null
 * @return array{type: string, font: string, size: int}
 */
function readLabelSheetOptions(Request $request, ?int $defaultSize = null): array
{
    $type = labelQueryText($request, 'labeltype');
    if (!LabelSheetService::hasFormat($type)) {
        throw new HttpBadRequestException($request, gettext('Invalid request data'));
    }
    $font = in_array(labelQueryText($request, 'labelfont'), LabelSheetService::fontNames(), true) ? labelQueryText($request, 'labelfont') : 'Helvetica';
    $requestedSize = labelQueryText($request, 'labelfontsize');
    $size = LabelSheetService::fontSize($requestedSize, $defaultSize ?? LabelSheetService::defaultFontSize($type));

    rememberLabelChoice('labeltype', $type);
    rememberLabelChoice('labelfont', $font);
    rememberLabelChoice('labelfontsize', $requestedSize === 'default' ? 'default' : (string) $size);

    return ['type' => $type, 'font' => $font, 'size' => $size];
}

$app->group('/labels', function (RouteCollectorProxy $group): void {
    $group->get('', function (Request $request, Response $response): Response {
        $query = $request->getQueryParams();
        $text = static fn (string $key): string => labelQueryText($request, $key);
        ['type' => $labelType, 'font' => $fontName, 'size' => $fontSize] = readLabelSheetOptions($request, 10);

        $mode = $text('groupbymode') === 'fam' ? 'fam' : 'indiv';
        $presort = !empty($text('bulkmailpresort'));
        $quiet = !empty($text('bulkmailquiet'));
        $toParents = $text('toparents') === '1';

        if ($text('groupbymode') !== '') {
            rememberLabelChoice('groupbymode', $mode);
        }
        rememberLabelChoice('bulkmailpresort', $presort ? '1' : '');
        rememberLabelChoice('bulkmailquiet', $quiet ? '1' : '');
        rememberLabelChoice('toparents', $toParents ? '1' : '');

        $reportSlug = $text('report');
        $csv = strtoupper($text('filetype')) === 'CSV';
        if ($csv && !AuthenticationManager::getCurrentUser()->canExportPeopleLists()) {
            throw new HttpForbiddenException($request, gettext('Access Denied'));
        }

        return (new ExportJobService())->accept($request, $response, AuthenticationManager::getCurrentUser(), ExportKind::PEOPLE_LABELS, gettext('Mailing Labels'), [
            'type' => $labelType,
            'font' => $fontName,
            'size' => $fontSize,
            'startCol' => max(1, InputUtils::filterInt($text('startcol'))),
            'startRow' => max(1, InputUtils::filterInt($text('startrow'))),
            'mode' => $mode,
            'bulk' => $presort ? ($quiet ? 'quiet' : 'noted') : 'none',
            'toParents' => $toParents,
            'onlyFull' => $text('onlyfull') === '1',
            'csv' => $csv,
            'report' => $reportSlug,
            'query' => $query,
            'cartIds' => $reportSlug === '' ? array_values(array_map(intval(...), array_filter(explode(',', Cart::getCartIdString())))) : [],
        ]);
    });

    $group->get('/name-tags', function (Request $request, Response $response): Response {
        ['type' => $labelType, 'font' => $fontName, 'size' => $fontSize] = readLabelSheetOptions($request);

        return (new ExportJobService())->accept($request, $response, AuthenticationManager::getCurrentUser(), ExportKind::PEOPLE_NAME_TAGS, gettext('Name Tags'), [
            'type' => $labelType,
            'font' => $fontName,
            'size' => $fontSize,
            'cartIds' => array_values(array_map(intval(...), array_filter(explode(',', Cart::getCartIdString())))),
        ]);
    });

    $familyLabels = static fn (string $kind, string $title): callable => static function (Request $request, Response $response) use ($kind, $title): Response {
        ['type' => $labelType, 'font' => $fontName, 'size' => $fontSize] = readLabelSheetOptions($request);

        return (new ExportJobService())->accept($request, $response, AuthenticationManager::getCurrentUser(), $kind, $title, [
            'type' => $labelType,
            'font' => $fontName,
            'size' => $fontSize,
            'familyName' => labelQueryText($request, 'recipientnamingmethod') === 'familyname',
        ]);
    };
    $group->get('/newsletter', $familyLabels(ExportKind::PEOPLE_NEWSLETTER_LABELS, gettext('Newsletter labels')));
    $group->get('/confirm', $familyLabels(ExportKind::PEOPLE_CONFIRM_LABELS, gettext('Confirm data labels')));
})->add(StaffRoleAuthMiddleware::class);
