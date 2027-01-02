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
use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\FamilyLabelService;
use ChurchCRM\Service\LabelSheetService;
use ChurchCRM\Service\MailingLabelService;
use ChurchCRM\Service\PeopleReportService;
use ChurchCRM\Slim\Middleware\Request\Auth\StaffRoleAuthMiddleware;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\PdfResponse;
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

function respondWithLabelPdf(Response $response, string $pdf, string $baseName): Response
{
    $label = $baseName . '-' . date(SystemConfig::getValue('sDateFilenameFormat'));
    return PdfResponse::create($response, $pdf, $label);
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

        // A People Report can address some rows by person and others by household; the cart uses the chosen grouping.
        $reportSlug = $text('report');
        if ($reportSlug !== '') {
            $entries = (new PeopleReportService())->labelEntries($reportSlug, $query, $mode);
        } else {
            $entries = array_fill_keys(array_map(intval(...), array_filter(explode(',', Cart::getCartIdString()))), [$mode]);
        }

        $bulk = $presort ? ($quiet ? MailingLabelService::BULK_QUIET : MailingLabelService::BULK_NOTED) : MailingLabelService::BULK_NONE;
        $labels = Bootstrapper::inChurchLocale(
            static fn (): array => MailingLabelService::labels($entries, $bulk, $toParents, $text('onlyfull') === '1'),
        );

        if (strtoupper($text('filetype')) === 'CSV') {
            if (!AuthenticationManager::getCurrentUser()->canExportPeopleLists()) {
                throw new HttpForbiddenException($request, gettext('Access Denied'));
            }
            ['headers' => $headers, 'rows' => $rows] = MailingLabelService::csv($labels, $bulk);
            $exporter = new CsvExporter();
            $exporter->insertHeaders($headers);
            $exporter->insertRows($rows);
            $response->getBody()->write($exporter->getContent());

            return $response
                ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
                ->withHeader('Content-Disposition', 'attachment; filename="Labels-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv"')
                ->withHeader('Cache-Control', 'no-store');
        }

        $cells = array_map(static fn (array $label): array => ['text' => MailingLabelService::text($label, $bulk)], $labels);
        $pdf = (new LabelSheetService())->renderPdf(
            $labelType,
            $cells,
            max(1, InputUtils::filterInt($text('startcol'))),
            max(1, InputUtils::filterInt($text('startrow'))),
            $fontName,
            $fontSize
        );

        return respondWithLabelPdf($response, $pdf, 'Labels');
    });

    $group->get('/name-tags', function (Request $request, Response $response): Response {
        ['type' => $labelType, 'font' => $fontName, 'size' => $fontSize] = readLabelSheetOptions($request);
        $layout = LabelSheetService::layout($labelType);
        $personIds = array_map(intval(...), array_filter(explode(',', Cart::getCartIdString())));

        $pdf = (new LabelSheetService())->renderPdf(
            $labelType,
            FamilyLabelService::nameTagCells($personIds, $layout['width'], $layout['height'], $fontSize),
            1,
            1,
            $fontName,
            $fontSize
        );

        return respondWithLabelPdf($response, $pdf, 'NameTags');
    });

    $familyLabels = static fn (bool $newsletterOnly, string $baseName): callable => static function (Request $request, Response $response) use ($newsletterOnly, $baseName): Response {
        ['type' => $labelType, 'font' => $fontName, 'size' => $fontSize] = readLabelSheetOptions($request);
        $familyNames = labelQueryText($request, 'recipientnamingmethod') === 'familyname';
        $cells = Bootstrapper::inChurchLocale(
            static fn (): array => FamilyLabelService::familyCells($newsletterOnly, $familyNames),
        );

        return respondWithLabelPdf($response, (new LabelSheetService())->renderPdf($labelType, $cells, 1, 1, $fontName, $fontSize), $baseName);
    };
    $group->get('/newsletter', $familyLabels(true, 'NewsLetterLabels'));
    $group->get('/confirm', $familyLabels(false, 'ConfirmDataLabels'));
})->add(StaffRoleAuthMiddleware::class);
