<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\FinanceImportPreviewChangedException;
use ChurchCRM\Exceptions\FinanceImportRepairException;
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
            } elseif ($action === 'repair') {
                // A refused commit links back to the step that can repair it; the draft is still at preview.
                $repairStep = filter_var($body['repairStep'] ?? null, FILTER_VALIDATE_INT);
                if (($draft['step'] ?? 1) !== 6 || !in_array($repairStep, [4, 5], true)) {
                    throw new InvalidArgumentException(gettext('This import can no longer return to that step. Review the current step before continuing.'));
                }
                $draft['step'] = $repairStep;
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
                        $records = null;
                        try {
                            if ($skipInvalid) {
                                // Read the posted settings without skipping, so a stale confirmation is judged against the list they produce.
                                try {
                                    $records = FinanceImportCsv::map($draft['csv'], $draft['mode'], $draft['mapping'], $draft['dateOrder'], $draft['decimal']);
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
                            $records ??= FinanceImportCsv::map($draft['csv'], $draft['mode'], $draft['mapping'], $draft['dateOrder'], $draft['decimal'], $skipInvalid);
                        } catch (ImportRowsInvalidException $error) {
                            $draft['rowErrors'] = $error->errors;
                            if ($skipRefreshed) {
                                throw new InvalidArgumentException(gettext('The column matches or parsing settings changed, or these records were not listed yet. Review the updated list of records that cannot be read before skipping them.'));
                            }
                            throw new InvalidArgumentException(sprintf(ngettext('%d record cannot be read. Fix it in the file and upload it again, or skip it and continue.', '%d records cannot be read. Fix them in the file and upload it again, or skip them and continue.', count($error->errors)), count($error->errors)));
                        }
                        $draft = financeImportReplaceRecords($draft, $records);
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
                                $service->commit($summaryId, $draft['records'], $draft['resolved'], $draft['funds'], $draft['overrides'], $draft['reviewed'] ?? [], $draft['preview'] ?? [], $draft['filename'] ?? '');
                                unset($_SESSION['financeImportDraft'][$userId]);
                            } catch (FinanceImportPreviewChangedException $error) {
                                // Nothing was saved: show the recomputed preview for a fresh confirmation.
                                // A row whose match disappeared stays listed for a new choice, as on a refresh.
                                $gone = array_map(
                                    static fn (array $match): array => ['reason' => $match['reason'] ?? 'duplicate', 'record' => 0, 'payments' => [], 'check' => null, 'gone' => true],
                                    array_diff_key(financeImportPriorReview($draft), $error->preview['matches']),
                                );
                                $draft['overrides'] = array_filter($draft['overrides'] ?? [], static fn (array $match, int $number): bool => ($error->preview['matches'][$number] ?? null) === $match && in_array($number, $error->preview['included'], true), ARRAY_FILTER_USE_BOTH);
                                $draft['preview'] = $service->preview($draft['records'], $draft['resolved'], $draft['funds'], $draft['overrides'], reviewed: $gone + ($draft['reviewed'] ?? []));
                                $draft['reviewed'] = $gone + $draft['preview']['matches'] + ($draft['reviewed'] ?? []);
                                throw new InvalidArgumentException($error->getMessage());
                            } catch (InvalidArgumentException $error) {
                                $summaryId = $service->recordRefusal($draft['preview'], $error->getMessage(), $error instanceof FinanceImportRepairException ? $error->repairStep : null, $draft['id'] ?? null);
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
        // Offer the repair step only while the refused draft is still waiting at preview.
        $draft = $_SESSION['financeImportDraft'][$userId] ?? [];
        $repairRevision = isset($summary['repairStep'], $summary['draftId'])
            && ($draft['id'] ?? null) === $summary['draftId']
            && ($draft['step'] ?? null) === 6
            ? ($draft['revision'] ?? '')
            : null;

        return renderFinanceImport($response, ['summary' => $summary, 'repairRevision' => $repairRevision]);
    });
})->add(FinanceRoleAuthMiddleware::class);

/**
 * @param array<string, mixed> $draft
 */
function financeImportNeedsReviewRefresh(array $draft): bool
{
    return ($draft['step'] ?? 1) === 6 && ($draft['duplicateReviewVersion'] ?? null) !== FinanceImportService::DUPLICATE_REVIEW_VERSION;
}

/*
 * Review evidence belongs to a gift and is never forgotten while the draft lives: a row that needed a
 * choice imports only when the current preview includes it. Previews and refreshes only add evidence;
 * a new file or mapping moves it with its gift (financeImportReplaceRecords).
 */
/**
 * @param array<string, mixed> $draft
 */
function financeImportRefreshReview(array $draft, FinanceImportService $service): array
{
    // Listed for review even when its match has disappeared, or its family is skipped for now.
    $gone = array_map(
        static fn (array $match): array => ['reason' => $match['reason'] ?? 'duplicate', 'record' => 0, 'payments' => [], 'check' => null, 'gone' => true],
        financeImportPriorReview($draft),
    );
    $draft['overrides'] = [];
    $draft['preview'] = $service->preview($draft['records'], $draft['resolved'], $draft['funds'], reviewed: $gone);
    $draft['reviewed'] = $draft['preview']['matches'] + $gone;
    $draft['duplicateReviewVersion'] = FinanceImportService::DUPLICATE_REVIEW_VERSION;

    return $draft;
}

/**
 * Row numbers change meaning with a new file or mapping, so evidence is kept per gift. An unchanged row
 * keeps its own; a gift on another row number takes the evidence of a row that is gone; the rest waits
 * in $draft['gifts'] until the gift comes back.
 *
 * @param array<string, mixed> $draft
 */
function financeImportReplaceRecords(array $draft, array $records): array
{
    $gift = static fn (array $record): string => serialize([$record['type'], $record['family'], $record['fund'], $record['date'], $record['cents'], $record['check']]);
    $gifts = $draft['gifts'] ?? [];
    $prior = financeImportPriorReview($draft);
    foreach ($draft['records'] ?? [] as $number => $record) {
        $gifts[$gift($record)][$number] = $prior[$number] ?? null;
    }

    $rows = [];
    foreach ($records as $number => $record) {
        $rows[$gift($record)][] = $number;
    }
    $reviewed = [];
    foreach ($rows as $key => $numbers) {
        $known = $gifts[$key] ?? [];
        $current = array_intersect_key($known, array_flip($numbers));
        $moved = array_filter(array_diff_key($known, $current), is_array(...));
        foreach ($numbers as $number) {
            if (!array_key_exists($number, $current)) {
                $from = array_key_first($moved);
                $current[$number] = $from === null ? null : $moved[$from];
                unset($moved[$from ?? '']);
            }
        }
        $gifts[$key] = $current + $moved;
        $reviewed += array_filter($current, is_array(...));
    }

    unset($draft['preview']);

    return ['records' => $records, 'reviewed' => $reviewed, 'gifts' => $gifts] + $draft;
}

/**
 * The duplicate matches a pending step-six draft was reviewed against, keyed by CSV record number.
 * Drafts from before match-specific review kept them only in the stored preview.
 *
 * @param array<string, mixed> $draft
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

/**
 * @param array<string, mixed> $args
 */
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

/**
 * @param array<string, mixed> $body
 */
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
