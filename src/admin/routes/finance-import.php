<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\ImportRowsInvalidException;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\Service\FinanceImportCsv;
use ChurchCRM\Service\FinanceImportService;
use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\FinanceRoleAuthMiddleware;
use ChurchCRM\Utils\LoggerUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/import/finance', function (RouteCollectorProxy $group): void {
    $group->get('', function (Request $request, Response $response): Response {
        $userId = AuthenticationManager::getCurrentUser()->getId();
        $draft = $_SESSION['financeImportDraft'][$userId] ?? [];
        $error = $_SESSION['financeImportError'][$userId] ?? '';
        unset($_SESSION['financeImportError'][$userId]);
        if (financeImportNeedsReviewRefresh($draft)) {
            $draft = financeImportRefreshReview($draft, new FinanceImportService());
            $draft['revision'] = bin2hex(random_bytes(16));
            $_SESSION['financeImportDraft'][$userId] = $draft;
            $error = gettext('The duplicate review policy changed. Review the updated preview before importing.');
        }

        return renderFinanceImport($response, [
            'draft' => $draft,
            'error' => $error,
            'receipts' => $draft === [] ? (new FinanceImportService())->recentReceipts($userId) : [],
        ]);
    });

    $group->post('', function (Request $request, Response $response): Response {
        $body = (array) $request->getParsedBody();
        $userId = AuthenticationManager::getCurrentUser()->getId();
        $draft = $_SESSION['financeImportDraft'][$userId] ?? [];
        $url = SystemURLs::getRootPath() . '/admin/import/finance';

        if (($body['revision'] ?? '') !== ($draft['revision'] ?? '')) {
            $_SESSION['financeImportError'][$userId] = gettext('This import changed in another tab. Review the current step before continuing.');

            return $response->withStatus(303)->withHeader('Location', $url);
        }

        try {
            $action = $body['action'] ?? 'next';
            if ($action === 'cancel') {
                unset($_SESSION['financeImportDraft'][$userId]);

                return $response->withStatus(303)->withHeader('Location', $url);
            }

            $service = new FinanceImportService();
            if ($action === 'back') {
                $draft['step'] = max(1, ($draft['step'] ?? 1) - 1);
            } else {
                switch ($draft['step'] ?? 1) {
                    case 1:
                        $mode = $body['mode'] ?? '';
                        if (!is_string($mode) || !isset(FinanceImportCsv::types()[$mode])) {
                            throw new InvalidArgumentException(gettext('Choose what to import.'));
                        }
                        $draft = ['step' => 2, 'mode' => $mode, 'id' => bin2hex(random_bytes(16))];
                        break;
                    case 2:
                        $previousSource = ImportSourceProfiles::resolve($draft['source'] ?? null);
                        $source = ImportSourceProfiles::resolve($body['source'] ?? $previousSource);
                        $file = $request->getUploadedFiles()['csv'] ?? null;
                        $reuseFile = ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) && isset($draft['csv']);
                        if (!$reuseFile) {
                            if ($file !== null && (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file->getSize() > FinanceImportCsv::MAX_BYTES)) {
                                throw new InvalidArgumentException(FinanceImportCsv::tooLargeMessage());
                            }
                            if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
                                throw new InvalidArgumentException(gettext('Please select a CSV file'));
                            }
                            if ($file->getError() !== UPLOAD_ERR_OK) {
                                throw new InvalidArgumentException(gettext('File upload error'));
                            }
                            $draft['csv'] = FinanceImportCsv::read($file->getStream()->getContents());
                            $draft['filename'] = (string) $file->getClientFilename();
                        }
                        if (!$reuseFile || $source !== $previousSource) {
                            unset($draft['mapping'], $draft['rowErrors'], $draft['familyChoices'], $draft['fundChoices'], $draft['fundNames'], $draft['overrides']);
                        }
                        $draft['source'] = $source;
                        $draft['step'] = 3;
                        break;
                    case 3:
                        // The skip confirmation refers to the settings and unreadable-record list that were displayed.
                        $displayedRowErrors = $draft['rowErrors'] ?? null;
                        $displayedSignature = is_array($displayedRowErrors)
                            ? FinanceImportCsv::rowErrorSignature($draft['mode'], $draft['mapping'] ?? [], $draft['dateOrder'] ?? '', $draft['decimal'] ?? '', $displayedRowErrors)
                            : null;
                        $draft['mapping'] = (array) ($body['mapping'] ?? []);
                        $draft['dateOrder'] = is_string($body['dateOrder'] ?? null) ? $body['dateOrder'] : '';
                        $draft['decimal'] = is_string($body['decimal'] ?? null) ? $body['decimal'] : '';
                        unset($draft['rowErrors']);
                        $skipInvalid = $action === 'skip-invalid';
                        $skipRefreshed = false;
                        try {
                            if ($skipInvalid) {
                                // Read the posted settings without skipping, so a stale confirmation is judged against the list they produce.
                                try {
                                    $records = FinanceImportCsv::map($draft['csv'], $draft['mode'], $draft['mapping'], $draft['dateOrder'], $draft['decimal']);
                                    $skipInvalid = false;
                                } catch (ImportRowsInvalidException $error) {
                                    $token = $body['rowErrorToken'] ?? null;
                                    $postedSignature = FinanceImportCsv::rowErrorSignature($draft['mode'], $draft['mapping'], $draft['dateOrder'], $draft['decimal'], $error->errors);
                                    if (!is_string($token) || $displayedSignature === null || !hash_equals($displayedSignature, $token) || !hash_equals($displayedSignature, $postedSignature)) {
                                        $skipInvalid = false;
                                        $skipRefreshed = true;
                                        throw $error;
                                    }
                                }
                            }
                            if ($skipInvalid || $action !== 'skip-invalid') {
                                $records = FinanceImportCsv::map($draft['csv'], $draft['mode'], $draft['mapping'], $draft['dateOrder'], $draft['decimal'], $skipInvalid);
                            }
                        } catch (ImportRowsInvalidException $error) {
                            $draft['rowErrors'] = $error->errors;
                            if ($skipRefreshed) {
                                throw new InvalidArgumentException(gettext('The column matches or parsing settings changed, or these records were not listed yet. Review the updated list of records that cannot be read before skipping them.'));
                            }
                            throw new InvalidArgumentException(sprintf(ngettext('%d record cannot be read. Fix it in the file and upload it again, or skip it and continue.', '%d records cannot be read. Fix them in the file and upload it again, or skip them and continue.', count($error->errors)), count($error->errors)));
                        }
                        $draft['reviewed'] = financeImportCarryReview(financeImportPriorReview($draft), $draft['records'] ?? [], $records);
                        unset($draft['preview']);
                        $draft['records'] = $records;
                        $draft['matchDetails'] = $service->matchFamilies($draft['records'], $service->families());
                        $draft['matches'] = array_map(static fn (array $match): ?int => $match['id'], $draft['matchDetails']);
                        unset($draft['familyChoices'], $draft['fundChoices'], $draft['fundNames'], $draft['overrides']);
                        $draft['step'] = 4;
                        break;
                    case 4:
                        $families = $service->families();
                        $details = $service->matchFamilies($draft['records'], $families);
                        $familyChoices = financeImportChoices($body, 'family');
                        // Refuse a malformed choice before it reaches the draft, which the page renders as text.
                        foreach ($familyChoices as $number => $choice) {
                            if (!is_string($choice) && !is_int($choice)) {
                                throw new InvalidArgumentException(sprintf(gettext('Choose an existing family or skip CSV record %d.'), (int) $number));
                            }
                        }
                        $draft['familyChoices'] = $familyChoices;
                        $isSkipRow = isset($body['skipRow']) && ctype_digit((string) $body['skipRow']);
                        if ($isSkipRow) {
                            $skipRow = (int) $body['skipRow'];
                            if (array_key_exists($skipRow, $draft['matches'] ?? [])) {
                                $draft['familyChoices'][$skipRow] = 'skip';
                            }
                        }
                        $previousDetails = $draft['matchDetails'] ?? [];
                        if ($details !== $previousDetails) {
                            foreach ($details as $number => $detail) {
                                if ($detail === ($previousDetails[$number] ?? null)) {
                                    continue;
                                }
                                $needsChoice = isset($draft['familyChoices'][$number]) || $detail['overlaps'] !== [];
                                $draft['matches'][$number] = $needsChoice && $detail['overlaps'] === [] ? null : $detail['id'];
                                if ($needsChoice && ($draft['familyChoices'][$number] ?? '') !== 'skip') {
                                    $draft['familyChoices'][$number] = '';
                                }
                            }
                            $draft['matchDetails'] = $details;
                            throw new InvalidArgumentException(gettext('Family matches changed while you were reviewing them. Review the updated matches before continuing.'));
                        }
                        if ($isSkipRow) {
                            break;
                        }
                        // Keep refreshed rows in manual review when their need for a choice outlasts an overlap.
                        foreach (array_keys($draft['matches'], null, true) as $number) {
                            $details[$number]['id'] = null;
                        }
                        if ($action === 'skip-unmatched') {
                            foreach (array_keys($draft['matches'], null, true) as $number) {
                                if (empty($draft['familyChoices'][$number])) {
                                    $draft['familyChoices'][$number] = 'skip';
                                }
                            }
                        }
                        $draft['resolved'] = $service->resolveFamilies($details, $draft['familyChoices'], $families);
                        $sources = $service->sourceFunds($draft['records'], $draft['resolved']);
                        if ($sources !== ($draft['sources'] ?? [])) {
                            unset($draft['fundChoices'], $draft['fundNames']);
                        }
                        $draft['sources'] = $sources;
                        $draft['step'] = 5;
                        break;
                    case 5:
                        $fundChoices = financeImportChoices($body, 'fund');
                        $fundNames = financeImportChoices($body, 'fundName');
                        // Refuse a malformed choice or name before it reaches the draft, which the page renders as text.
                        foreach ($fundChoices as $choice) {
                            if (!is_string($choice) && !is_int($choice)) {
                                throw new InvalidArgumentException(gettext('Choose an existing fund or create one for each source value.'));
                            }
                        }
                        foreach ($fundNames as $name) {
                            if (!is_string($name) && !is_int($name)) {
                                throw new InvalidArgumentException(gettext('Enter a name of 1 to 30 characters for each new fund.'));
                            }
                        }
                        $draft['fundChoices'] = $fundChoices;
                        $draft['fundNames'] = $fundNames;
                        $draft['funds'] = $service->mapFunds($draft['sources'], $draft['fundChoices'], $draft['fundNames']);
                        $draft = financeImportRefreshReview($draft, $service);
                        $draft['step'] = 6;
                        break;
                    case 6:
                        if (financeImportNeedsReviewRefresh($draft)) {
                            $draft = financeImportRefreshReview($draft, $service);
                            throw new InvalidArgumentException(gettext('The duplicate review policy changed. Review the updated preview before importing.'));
                        }
                        if ($action === 'commit') {
                            $summaryId = $draft['id'];
                            try {
                                $service->commit($summaryId, $draft['records'], $draft['resolved'], $draft['funds'], $draft['overrides'], $draft['reviewed'] ?? [], $draft['filename'] ?? '');
                                unset($_SESSION['financeImportDraft'][$userId]);
                            } catch (InvalidArgumentException $error) {
                                $summaryId = $service->recordRefusal($draft['preview'], $error->getMessage());
                            }

                            return $response->withStatus(303)->withHeader('Location', $url . '/summary/' . $summaryId);
                        }
                        $requested = financeImportChoices($body, 'include');
                        $overrides = array_intersect_key($draft['preview']['matches'] ?? [], $requested);
                        $preview = $service->preview($draft['records'], $draft['resolved'], $draft['funds'], $overrides, reviewed: $draft['reviewed'] ?? []);
                        $draft['preview'] = $preview;
                        $draft['overrides'] = array_filter($overrides, static fn (array $match, int $number): bool => ($preview['matches'][$number] ?? null) === $match && in_array($number, $preview['included'], true), ARRAY_FILTER_USE_BOTH);
                        // Gone evidence outlives a temporary CSV match, so the row keeps its Include control.
                        $gone = array_filter($draft['reviewed'] ?? [], static fn (array $match): bool => ($match['gone'] ?? false) === true);
                        $draft['reviewed'] = $gone + $preview['matches'] + ($draft['reviewed'] ?? []);
                        break;
                }
            }
        } catch (InvalidArgumentException $error) {
            $_SESSION['financeImportError'][$userId] = $error->getMessage();
        } catch (Throwable $error) {
            LoggerUtils::getAppLogger()->error('Finance import failed', ['exception' => $error::class]);
            $_SESSION['financeImportError'][$userId] = gettext('The import could not be completed. Try again or contact your ChurchCRM administrator.');
        }

        if ($draft !== []) {
            $draft['revision'] = bin2hex(random_bytes(16));
            $_SESSION['financeImportDraft'][$userId] = $draft;
        }

        return $response->withStatus(303)->withHeader('Location', $url);
    })->add(new CSRFMiddleware());

    $group->get('/summary/{id:[a-f0-9]{32}}', function (Request $request, Response $response, array $args): Response {
        $userId = AuthenticationManager::getCurrentUser()->getId();
        $summary = (new FinanceImportService())->receipt($args['id'], $userId);
        if ($summary === null) {
            throw new HttpNotFoundException($request);
        }

        return renderFinanceImport($response, ['summary' => $summary]);
    });
})->add(FinanceRoleAuthMiddleware::class);

function financeImportNeedsReviewRefresh(array $draft): bool
{
    return ($draft['step'] ?? 1) === 6 && ($draft['duplicateReviewVersion'] ?? null) !== FinanceImportService::DUPLICATE_REVIEW_VERSION;
}

function financeImportRefreshReview(array $draft, FinanceImportService $service): array
{
    $priorReview = financeImportPriorReview($draft);
    $draft['overrides'] = [];
    $preview = $service->preview($draft['records'], $draft['resolved'], $draft['funds']);
    $reviewed = $preview['matches'];
    // A row reviewed against a match that has since disappeared would otherwise leave the duplicate
    // list and join the import totals. Keep it for review until the treasurer makes a new choice.
    foreach ($priorReview as $number => $match) {
        if (!isset($reviewed[$number]) && in_array($number, $preview['included'], true)) {
            $reviewed[$number] = ['reason' => $match['reason'] ?? 'duplicate', 'record' => 0, 'payments' => [], 'check' => null, 'gone' => true];
        }
    }
    if ($reviewed !== $preview['matches']) {
        // Withholding an earlier gone row can remove the provisional CSV-duplicate match of a later
        // identical row that was also reviewed. Keep every such previously reviewed row listed and
        // selectable as gone, recomputing until no further reviewed row drops out of the list.
        do {
            $preview = $service->preview($draft['records'], $draft['resolved'], $draft['funds'], [], reviewed: $reviewed);
            $added = false;
            foreach ($priorReview as $number => $match) {
                if (isset($preview['matches'][$number]) || ($reviewed[$number]['gone'] ?? false) === true) {
                    continue;
                }
                if (!in_array($preview['skipped'][$number] ?? null, ['duplicate', 'duplicateCheck'], true)) {
                    continue;
                }
                $reviewed[$number] = ['reason' => $match['reason'] ?? 'duplicate', 'record' => 0, 'payments' => [], 'check' => null, 'gone' => true];
                $added = true;
            }
        } while ($added);
    }
    $draft['preview'] = $preview;
    // Keep the evidence for every row the refreshed preview actually lists, including matches that
    // became visible only on the later preview, so Commit sees the same review the treasurer saw.
    $draft['reviewed'] = $preview['matches'] + $reviewed;
    $draft['duplicateReviewVersion'] = FinanceImportService::DUPLICATE_REVIEW_VERSION;

    return $draft;
}

/**
 * Keeps review evidence only with the gift it describes. A new file or mapping can put another gift
 * on a record number, or move a reviewed (perhaps excluded) gift to a different one.
 */
function financeImportCarryReview(array $reviewed, array $before, array $after): array
{
    $gift = static fn (array $record): array => [$record['type'] ?? null, $record['family'] ?? null, $record['fund'] ?? null, $record['date'] ?? null, $record['cents'] ?? null, $record['check'] ?? null];
    $before = array_map($gift, $before);
    $after = array_map($gift, $after);
    $carried = $moved = [];
    foreach ($reviewed as $number => $match) {
        if (isset($before[$number]) && ($after[$number] ?? null) === $before[$number]) {
            $carried[$number] = $match;
        } else {
            $moved[$number] = $match;
        }
    }
    foreach ($moved as $number => $match) {
        foreach (array_keys($after, $before[$number] ?? null, true) as $candidate) {
            if (!isset($carried[$candidate])) {
                $carried[$candidate] = $match;
                break;
            }
        }
    }

    return $carried;
}

/**
 * The duplicate matches a pending step-six draft was reviewed against, keyed by CSV record number.
 * Drafts from before match-specific review kept them only in the stored preview.
 */
function financeImportPriorReview(array $draft): array
{
    $prior = [];
    foreach ([$draft['reviewed'] ?? null, $draft['preview']['matches'] ?? null] as $matches) {
        if (is_array($matches)) {
            foreach ($matches as $number => $match) {
                if (is_array($match)) {
                    $prior[$number] ??= $match;
                }
            }
        }
    }
    foreach ((array) ($draft['overrides'] ?? []) as $number => $match) {
        $prior[$number] ??= is_array($match) ? $match : [];
    }
    foreach ((array) ($draft['preview']['duplicates'] ?? []) as $number) {
        if (is_int($number)) {
            $prior[$number] ??= [];
        }
    }

    return $prior;
}

function renderFinanceImport(Response $response, array $args): Response
{
    $draft = $args['draft'] ?? [];
    $step = $draft['step'] ?? 1;
    $service = new FinanceImportService();
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response->withHeader('Cache-Control', 'no-store'), 'finance-import.php', [
        'sPageTitle' => gettext('Import Finance Records'),
        'sPageSubtitle' => gettext('Bring in pledges or giving history after your families are in ChurchCRM.'),
        'aBreadcrumbs' => importFlowBreadcrumbs(gettext('Import Finance Records')),
        'step' => $step,
        'families' => in_array($step, [4, 6], true) ? array_column($service->families(), null, 'Id') : [],
        'fundOptions' => $step === 5 ? DonationFundQuery::create()->orderByName()->select(['Id', 'Name'])->find()->getData() : [],
        ...$args,
    ]);
}

function financeImportChoices(array $body, string $name): array
{
    $packed = $body[$name . 'Choices'] ?? null;
    if (is_string($packed)) {
        $choices = json_decode($packed, true);
        if (is_array($choices)) {
            return $choices;
        }
    }

    return (array) ($body[$name] ?? []);
}
