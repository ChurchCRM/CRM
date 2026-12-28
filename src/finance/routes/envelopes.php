<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Classification;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\EnvelopeService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/envelopes', 'financeEnvelopeManager');
$app->post('/envelopes', 'financeEnvelopeManager')->add(new CSRFMiddleware('envelope_manager'));

/**
 * Envelope Manager: lists families, and when person envelopes are enabled, people,
 * with their envelope numbers, and saves the changed ones.
 * The zero and assign actions only fill in the form; nothing is stored until it is saved.
 */
function financeEnvelopeManager(Request $request, Response $response): Response
{
    $isPost = $request->getMethod() === 'POST';
    $input = $isPost ? (array) $request->getParsedBody() : $request->getQueryParams();
    $classificationId = InputUtils::filterInt($input['classification'] ?? 0);
    $sortBy = ($input['sortBy'] ?? '') === 'envelope' ? 'envelope' : 'name';
    $action = $isPost ? (string) ($input['action'] ?? '') : '';
    $assignStartNumber = (string) ($input['assignStartNumber'] ?? '1');
    $showPeople = EnvelopeService::personEnvelopesEnabled();
    $postedShow = $isPost ? (string) ($input['show'] ?? '') : '';
    $show = 'families';
    if ($showPeople) {
        $requested = (string) ($input['show'] ?? 'families');
        if ($requested === 'people' || $requested === 'everyone') {
            $show = $requested;
        }
    }
    $includeFamilies = $show !== 'people';
    $canEditPersonEnvelopes = AuthenticationManager::getCurrentUser()->isEditRecordsEnabled();
    $includePeople = $show === 'people' || $show === 'everyone';

    $slots = EnvelopeService::holderRows($classificationId, $show);
    foreach ($slots as &$slot) {
        $slot['value'] = (string) $slot['envelope'];
        $slot['invalid'] = false;
    }
    unset($slot);

    $errorMessage = '';
    $isUnsaved = false;

    if ($action === 'zero') {
        foreach ($slots as &$slot) {
            if ($slot['kind'] === 'person' && !$canEditPersonEnvelopes) {
                continue;
            }
            $slot['value'] = '0';
        }
        unset($slot);
        $isUnsaved = true;
    } elseif ($action === 'assign') {
        $nextEnvelope = EnvelopeService::parseEnvelope($assignStartNumber);
        if ($nextEnvelope === null || $nextEnvelope + count($slots) - 1 > EnvelopeService::MAX_ENVELOPE) {
            $errorMessage = sprintf(gettext('Enter a starting number from 0 to %d.'), EnvelopeService::MAX_ENVELOPE);
        } else {
            foreach ($slots as &$slot) {
                if ($slot['kind'] === 'person' && !$canEditPersonEnvelopes) {
                    continue;
                }
                $slot['value'] = (string) $nextEnvelope++;
            }
            unset($slot);
            $isUnsaved = true;
        }
    } elseif ($action === 'save') {
        $invalid = false;
        $familySave = [];
        $personSave = [];
        $familyOriginals = [];
        $personOriginals = [];
        $payloadError = envelopeManagerSaveInput($input);
        if ($payloadError !== null) {
            $errorMessage = $payloadError;
            $isUnsaved = true;
        } elseif (($postedShow === 'people' || $postedShow === 'everyone') && !$showPeople) {
            $errorMessage = gettext('Person envelope numbers were turned off. Reload the page. Nothing was saved.');
            $isUnsaved = true;
        } elseif (EnvelopeService::personChangeWithoutEditRecords(
            $canEditPersonEnvelopes,
            is_array($input['personEnvelopes'] ?? null) ? $input['personEnvelopes'] : [],
            is_array($input['originalPersonEnvelopes'] ?? null) ? $input['originalPersonEnvelopes'] : [],
        )) {
            $errorMessage = gettext('You need Edit Records permission to change a person\'s envelope number.');
            $isUnsaved = true;
        }
        foreach ($slots as &$slot) {
            if ($errorMessage !== '') {
                break;
            }
            $field = $slot['kind'] === 'person' ? 'personEnvelopes' : 'envelopes';
            $originalField = $slot['kind'] === 'person' ? 'originalPersonEnvelopes' : 'originalEnvelopes';
            $bag = $input[$field] ?? [];
            $originalBag = $input[$originalField] ?? [];
            $submitted = is_array($bag) ? ($bag[$slot['id']] ?? null) : null;
            $originalRaw = is_array($originalBag) ? ($originalBag[$slot['id']] ?? null) : null;
            if (!is_string($submitted) || ($slot['kind'] === 'person' && !$canEditPersonEnvelopes)) {
                continue;
            }
            $slot['value'] = $submitted;
            if (is_string($originalRaw)) {
                $slot['original'] = $originalRaw;
            }
            $envelope = EnvelopeService::parseEnvelope($submitted);
            $original = is_string($originalRaw) ? EnvelopeService::parseEnvelope($originalRaw) : null;
            if ($envelope === null) {
                $slot['invalid'] = true;
                $invalid = true;
            } elseif ($original !== null && $envelope === $original) {
                continue;
            } elseif ($slot['kind'] === 'person') {
                $personSave[$slot['id']] = $envelope;
                if ($original !== null) {
                    $personOriginals[$slot['id']] = $original;
                }
            } else {
                $familySave[$slot['id']] = $envelope;
                if ($original !== null) {
                    $familyOriginals[$slot['id']] = $original;
                }
            }
        }
        unset($slot);

        if ($errorMessage === '' && envelopeChangedHolderLeftScope($slots, $input)) {
            $errorMessage = gettext('An envelope number on this page changed since it was loaded. Nothing was saved.');
            $isUnsaved = true;
        }

        if ($errorMessage !== '') {
            $isUnsaved = true;
        } elseif ($includePeople && !$includeFamilies && !$canEditPersonEnvelopes) {
            $errorMessage = gettext('You need Edit Records permission to change a person\'s envelope number.');
            $isUnsaved = true;
        } elseif ($invalid) {
            $errorMessage = sprintf(gettext('Envelope numbers must be whole numbers from 0 to %d. Nothing was saved.'), EnvelopeService::MAX_ENVELOPE);
            $isUnsaved = true;
        } else {
            $peopleToSave = $includePeople ? $personSave : [];
            $familiesToSave = $includeFamilies ? $familySave : null;
            try {
                $saved = EnvelopeService::commitAssignments($peopleToSave, $familiesToSave, $showPeople, $personOriginals, $familyOriginals);
            } catch (\InvalidArgumentException $e) {
                $errorMessage = $e->getMessage();
                $isUnsaved = true;
                $saved = null;
            }
            $conflicts = $saved['conflicts'] ?? ['people' => [], 'families' => []];
            if ($saved !== null && ($conflicts['people'] !== [] || $conflicts['families'] !== [])) {
                foreach ($slots as &$slot) {
                    $messages = $slot['kind'] === 'person' ? $conflicts['people'] : $conflicts['families'];
                    if (isset($messages[$slot['id']])) {
                        $slot['invalid'] = true;
                    }
                }
                unset($slot);
                $errorMessage = implode(' ', array_unique([...$conflicts['people'], ...$conflicts['families']]));
                $isUnsaved = true;
            } elseif ($saved !== null) {
                $updated = $saved['updated'];
                FlashService::set(sprintf(ngettext('%d envelope number saved.', '%d envelope numbers saved.', $updated), $updated));

                $redirect = ['classification' => $classificationId, 'sortBy' => $sortBy];
                if ($showPeople) {
                    $redirect['show'] = $show;
                }

                return SlimUtils::renderRedirect(
                    $response,
                    SystemURLs::getRootPath() . '/finance/envelopes?' . http_build_query($redirect)
                );
            }
        }
    }

    if ($sortBy === 'envelope') {
        usort($slots, static fn (array $a, array $b): int => (int) $a['value'] <=> (int) $b['value']);
    }

    $rows = [];
    foreach ($slots as $slot) {
        $rows[] = [
            'kind' => $slot['kind'],
            'id' => $slot['id'],
            'label' => $slot['label'],
            'envelope' => $slot['value'],
            'original' => $slot['original'] ?? (string) $slot['envelope'],
            'invalid' => $slot['invalid'],
            'duplicate' => false,
        ];
    }
    $seenEnvelopes = [];
    foreach ($rows as &$row) {
        $envelope = (int) $row['envelope'];
        $row['duplicate'] = $envelope !== 0 && isset($seenEnvelopes[$envelope]);
        $seenEnvelopes[$envelope] = true;
    }
    unset($row);
    if ($showPeople && $rows !== []) {
        $familyMap = [];
        $personMap = [];
        foreach ($rows as $row) {
            $envelope = EnvelopeService::parseEnvelope((string) $row['envelope']);
            if ($envelope === null) {
                continue;
            }
            if ($row['kind'] === 'person') {
                $personMap[$row['id']] = $envelope;
            } else {
                $familyMap[$row['id']] = $envelope;
            }
        }
        $conflicts = EnvelopeService::crossConflicts(
            $includePeople ? $personMap : [],
            $includeFamilies ? $familyMap : null,
        );
        foreach ($rows as &$row) {
            $messages = $row['kind'] === 'person' ? $conflicts['people'] : $conflicts['families'];
            if (isset($messages[$row['id']])) {
                $row['duplicate'] = true;
            }
        }
        unset($row);
    }

    $flash = FlashService::take();
    $sGlobalMessage = $flash['message'] ?? '';
    $sGlobalMessageClass = $flash['class'] ?? 'success';

    $classifications = [];
    foreach (Classification::getAll() as $option) {
        $classifications[(int) $option->getOptionId()] = $option->getOptionName();
    }

    $saveLabel = $includePeople ? gettext('Update Envelopes') : gettext('Update Family Records');
    $unsavedMessage = $includePeople
        ? gettext('These envelope numbers are not saved until you select Update Envelopes.')
        : gettext('These envelope numbers are not saved until you select Update Family Records.');
    $confirmMessage = $includePeople
        ? gettext('This will overwrite the envelope numbers on this page. Continue?')
        : gettext('This will overwrite the family envelope numbers in the database with those selected on this page.  Continue?');
    $cardTitle = match ($show) {
        'people' => gettext('People'),
        'everyone' => gettext('Envelope Numbers'),
        default => gettext('Families'),
    };
    $nameHeading = $includePeople ? gettext('Name') : gettext('Family');
    $classificationLabel = $show === 'families'
        ? gettext('Families with at least one member in')
        : gettext('Classification');
    $emptyMessage = $show === 'people' ? gettext('No people found') : gettext('No families found.');

    $reportQuery = ['classification' => $classificationId, 'sortBy' => $sortBy];
    if ($show !== 'families') {
        $reportQuery['show'] = $show;
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'envelopes.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Envelope Manager'),
        'sPageSubtitle' => gettext('Assign and manage donation envelope numbers'),
        'aBreadcrumbs' => PageHeader::breadcrumbs(array_values(array_filter([
            [gettext('Finance'), '/finance/'],
            AuthenticationManager::getCurrentUser()->isManageFinanceSettingsEnabled() ? [gettext('Finance Settings'), '/admin/finance'] : null,
            [gettext('Envelope Manager')],
        ]))),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Envelope Numbers'), 'url' => '/finance/reports/envelope-numbers?' . http_build_query($reportQuery), 'icon' => 'fa-print', 'adminOnly' => false],
            PageHeader::financeSettingsLink(),
        ]),
        'sGlobalMessage' => $sGlobalMessage,
        'sGlobalMessageClass' => $sGlobalMessageClass,
        'classifications' => $classifications,
        'classificationId' => $classificationId,
        'sortBy' => $sortBy,
        'assignStartNumber' => $assignStartNumber,
        'rows' => $rows,
        'errorMessage' => $errorMessage,
        'isUnsaved' => $isUnsaved,
        'showPeople' => $showPeople,
        'show' => $show,
        'includePeople' => $includePeople,
        'saveLabel' => $saveLabel,
        'unsavedMessage' => $unsavedMessage,
        'confirmMessage' => $confirmMessage,
        'cardTitle' => $cardTitle,
        'nameHeading' => $nameHeading,
        'classificationLabel' => $classificationLabel,
        'emptyMessage' => $emptyMessage,
        'canEditPersonEnvelopes' => $canEditPersonEnvelopes,
    ]);
}

/**
 * Turns a packed save back into the per-row fields. A manager form that arrives
 * without every row is rejected so a truncated POST cannot save a partial page.
 *
 * @param array<string, mixed> $input
 */
function envelopeManagerSaveInput(array &$input): ?string
{
    $incomplete = gettext('The envelope form was incomplete. Nothing was saved.');
    $payload = $input['envelopePayload'] ?? '';
    if (is_string($payload) && $payload !== '') {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded) || ($decoded['complete'] ?? false) !== true || !isset($decoded['rows']) || !is_array($decoded['rows'])) {
            return $incomplete;
        }
        $input['envelopes'] = [];
        $input['personEnvelopes'] = [];
        $input['originalEnvelopes'] = [];
        $input['originalPersonEnvelopes'] = [];
        foreach ($decoded['rows'] as $row) {
            if (!is_array($row) || !isset($row['kind'], $row['id'], $row['original'], $row['value'])) {
                return $incomplete;
            }
            $id = (int) $row['id'];
            $value = (string) $row['value'];
            $original = (string) $row['original'];
            if ($row['kind'] === 'person') {
                $input['personEnvelopes'][$id] = $value;
                $input['originalPersonEnvelopes'][$id] = $original;
            } elseif ($row['kind'] === 'family') {
                $input['envelopes'][$id] = $value;
                $input['originalEnvelopes'][$id] = $original;
            } else {
                return $incomplete;
            }
        }
        $expected = InputUtils::filterInt($input['envelopeRowCount'] ?? -1);
        if ($expected < 0 || count($decoded['rows']) !== $expected) {
            return $incomplete;
        }

        return null;
    }

    if (EnvelopeService::unpackedEnvelopeForm($input)) {
        return gettext('Saving envelope numbers needs JavaScript. Reload the page and try again.');
    }

    return null;
}

/**
 * True when a submitted change belongs to a holder who is no longer on this list.
 * Saving the rest would clear one side of a transfer and skip the other.
 *
 * @param array<int, array{kind: string, id: int}> $slots
 * @param array<string, mixed> $input
 */
function envelopeChangedHolderLeftScope(array $slots, array $input): bool
{
    $inScope = [];
    foreach ($slots as $slot) {
        $inScope[$slot['kind'] . ':' . $slot['id']] = true;
    }
    foreach (['family' => 'envelopes', 'person' => 'personEnvelopes'] as $kind => $field) {
        $bag = $input[$field] ?? [];
        $originalBag = $input[$kind === 'person' ? 'originalPersonEnvelopes' : 'originalEnvelopes'] ?? [];
        if (!is_array($bag)) {
            continue;
        }
        foreach ($bag as $id => $submitted) {
            if (!is_string($submitted) || isset($inScope[$kind . ':' . (int) $id])) {
                continue;
            }
            $envelope = EnvelopeService::parseEnvelope($submitted);
            $originalRaw = is_array($originalBag) ? ($originalBag[$id] ?? $originalBag[(int) $id] ?? null) : null;
            $original = is_string($originalRaw) ? EnvelopeService::parseEnvelope($originalRaw) : null;
            if ($original !== null && $envelope !== null && $envelope === $original) {
                continue;
            }
            if ($original === null && $envelope !== null && $envelope === envelopeHolderNumber($kind, (int) $id)) {
                continue;
            }

            return true;
        }
    }

    return false;
}

function envelopeHolderNumber(string $kind, int $id): ?int
{
    if ($kind === 'person') {
        $person = PersonQuery::create()->findOneById($id);

        return $person === null ? null : (int) ($person->getEnvelope() ?? 0);
    }
    $family = FamilyQuery::create()->findOneById($id);

    return $family === null ? null : (int) $family->getEnvelope();
}
