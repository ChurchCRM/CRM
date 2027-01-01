<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\data\Countries;
use ChurchCRM\dto\Classification;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\EnvelopeService;
use ChurchCRM\Service\FamilyService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\SessionOnlyMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\AddressDefaults;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

const FAMILY_EDITOR_NEW_MEMBER_ROWS = 4;
const FAMILY_EDITOR_MAX_MEMBER_ROWS = 500;

$app->group('/family', function (RouteCollectorProxy $group): void {
    $group->map(['GET', 'POST'], '/new', 'familyEditor')->add(new CSRFMiddleware())->add(new SessionOnlyMiddleware());
    $group->map(['GET', 'POST'], '/{id:[0-9]+}/edit', 'familyEditor')->add(new CSRFMiddleware())->add(new SessionOnlyMiddleware());
});

function familyEditorDenied(Response $response, string $role): Response
{
    LoggerUtils::getAppLogger()->warning('Security redirect: the user lacks a role', ['role' => $role]);

    return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/v2/access-denied?role=' . urlencode($role));
}

/**
 * @return array<string, mixed>
 */
function familyEditorStoredForm(?Family $family): array
{
    if ($family === null) {
        return [
            'name' => '', 'externalId' => '',
            'address1' => '', 'address2' => '',
            'city' => AddressDefaults::city(), 'state' => AddressDefaults::state(),
            'zip' => AddressDefaults::zip(), 'country' => AddressDefaults::country(),
            // A new family's second address starts empty; it is not seeded from the defaults.
            'secondAddress1' => '', 'secondAddress2' => '', 'secondCity' => '', 'secondState' => '',
            'secondZip' => '', 'secondCountry' => '', 'secondIsMailing' => false,
            'homePhone' => '', 'facebook' => '', 'telegram' => '', 'max' => '', 'vk' => '', 'noFormatHomePhone' => false, 'sendNewsletter' => true,
            'envelope' => '', 'weddingDate' => '', 'latitude' => 0.0, 'longitude' => 0.0,
            'originalLatitude' => '', 'originalLongitude' => '', 'keepCoordinates' => false,
        ];
    }

    return [
        'name' => (string) $family->getName(),
        'externalId' => $family->getExternalId() ?? '',
        'address1' => (string) $family->getAddress1(),
        'address2' => (string) $family->getAddress2(),
        'city' => (string) $family->getCity(),
        'state' => (string) $family->getState(),
        'zip' => (string) $family->getZip(),
        'country' => (string) $family->getCountry(),
        'secondAddress1' => (string) $family->getSecondAddress1(),
        'secondAddress2' => (string) $family->getSecondAddress2(),
        'secondCity' => (string) $family->getSecondCity(),
        'secondState' => (string) $family->getSecondState(),
        'secondZip' => (string) $family->getSecondZip(),
        'secondCountry' => (string) $family->getSecondCountry(),
        'secondIsMailing' => (bool) $family->getSecondIsMailing(),
        'homePhone' => (string) $family->getHomePhone(),
        'facebook' => $family->getFacebook() ?? '',
        'telegram' => $family->getTelegram() ?? '',
        'max' => $family->getMax() ?? '',
        'vk' => $family->getVk() ?? '',
        // A stored number keeps the format it was typed in.
        'noFormatHomePhone' => !empty($family->getHomePhone()),
        'sendNewsletter' => $family->getSendNewsletter() === 'TRUE',
        'envelope' => $family->getEnvelope() ?? '',
        'weddingDate' => $family->getWeddingdate('Y-m-d') ?? '',
        'latitude' => $family->getLatitude(),
        'longitude' => $family->getLongitude(),
        'originalLatitude' => $family->getLatitude() ? (string) $family->getLatitude() : '',
        'originalLongitude' => $family->getLongitude() ? (string) $family->getLongitude() : '',
        'keepCoordinates' => false,
    ];
}

/**
 * @param array<string, mixed> $body
 * @return array<string, mixed>
 */
function familyEditorPostedForm(array $body, ?Family $family): array
{
    $text = static fn (string $key): string => InputUtils::sanitizeText((string) ($body[$key] ?? ''));
    // Commas break the address CSV export.
    $street = static fn (string $key): string => str_replace(',', '', $text($key));
    $uppercaseZip = SystemConfig::getBooleanValue('bForceUppercaseZip');
    $coordinate = static function (string $key) use ($body): ?float {
        if (!array_key_exists($key, $body)) {
            return 0.0;
        }

        return is_numeric(trim((string) $body[$key])) ? InputUtils::filterFloat((string) $body[$key]) : null;
    };
    $untouched = static fn (string $key): bool => trim((string) ($body[$key] ?? '')) === trim((string) ($body['Original' . $key] ?? ''));
    // The country lists are filled by script; a select it never filled posts nothing.
    $country = static fn (string $key, ?string $stored): string => array_key_exists($key, $body) || $family === null ? $text($key) : ($stored ?? '');

    $form = [
        'name' => $text('Name'),
        'externalId' => $text('ExternalID'),
        'address1' => $street('Address1'),
        'address2' => $street('Address2'),
        'city' => $text('City'),
        'state' => $text(($body['stateType'] ?? '') === 'dropDown' ? 'State' : 'StateTextbox'),
        'zip' => $uppercaseZip ? strtoupper($text('Zip')) : $text('Zip'),
        'country' => $country('Country', $family?->getCountry()),
        'secondAddress1' => $street('SecondAddress1'),
        'secondAddress2' => $street('SecondAddress2'),
        'secondCity' => $text('SecondCity'),
        'secondState' => $text(($body['secondStateType'] ?? '') === 'dropDown' ? 'SecondState' : 'SecondStateTextbox'),
        'secondZip' => $uppercaseZip ? strtoupper($text('SecondZip')) : $text('SecondZip'),
        'secondCountry' => $country('SecondCountry', $family?->getSecondCountry()),
        'secondIsMailing' => isset($body['SecondIsMailing']),
        'homePhone' => $text('HomePhone'),
        'facebook' => $text('Facebook'),
        'telegram' => $text('Telegram'),
        'max' => $text('Max'),
        'vk' => $text('VK'),
        'noFormatHomePhone' => isset($body['NoFormat_HomePhone']),
        'sendNewsletter' => isset($body['SendNewsLetter']),
        'envelope' => array_key_exists('Envelope', $body) ? InputUtils::filterInt($body['Envelope']) : (int) ($family?->getEnvelope() ?? 0),
        'weddingDate' => $text('WeddingDate'),
        'latitude' => $coordinate('Latitude'),
        'longitude' => $coordinate('Longitude'),
        'originalLatitude' => $text('OriginalLatitude'),
        'originalLongitude' => $text('OriginalLongitude'),
        // Coordinates the editor did not change may have been looked up since the page opened.
        'keepCoordinates' => $family !== null && $untouched('Latitude') && $untouched('Longitude'),
    ];

    // The second country select has no blank option, so it always posts a value. A block with
    // neither a street line nor a city is no second address.
    if (trim($form['secondAddress1']) === '' && trim($form['secondCity']) === '') {
        $form['secondAddress2'] = '';
        $form['secondState'] = '';
        $form['secondZip'] = '';
        $form['secondCountry'] = '';
    }

    return $form;
}

/**
 * @return array<string, mixed>
 */
function familyEditorBlankMember(int $roleId = 0): array
{
    return [
        'personId' => 0, 'firstName' => '', 'middleName' => '', 'lastName' => '', 'suffix' => '',
        'gender' => null, 'roleId' => $roleId, 'birthMonth' => 0, 'birthDay' => 0, 'birthYear' => null,
        'classificationId' => 0, 'gradeId' => null, 'deceased' => false, 'isGuardian' => false, 'isGuardianOriginal' => false,
    ];
}

/**
 * @param array<string, mixed> $args
 */
function familyEditor(Request $request, Response $response, array $args): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $familyId = (int) ($args['id'] ?? 0);
    $isNew = $familyId === 0;
    $family = null;

    if ($isNew) {
        if (!$user->isAddRecordsEnabled()) {
            return familyEditorDenied($response, 'AddRecords');
        }
    } else {
        if (!$user->isEditRecordsEnabled()) {
            return familyEditorDenied($response, 'EditRecords');
        }
        $family = FamilyQuery::create()->findOneById($familyId);
        if ($family === null) {
            return SlimUtils::renderRedirect($response, DashboardLandingService::urlFor($user));
        }
    }

    $customFieldService = new CustomFieldService();
    $customFields = FamilyCustomMasterQuery::create()->orderByOrder()->find();
    $errors = [];
    $customErrors = [];
    $isPost = $request->getMethod() === 'POST';

    if ($isPost) {
        $body = (array) $request->getParsedBody();
        $rowCount = filter_var($body['FamCount'] ?? null, FILTER_VALIDATE_INT);
        if ($rowCount === false || $rowCount < 0 || $rowCount > FAMILY_EDITOR_MAX_MEMBER_ROWS) {
            throw new HttpBadRequestException($request);
        }

        $form = familyEditorPostedForm($body, $family);
        $form['envelope'] = EnvelopeService::familyEnvelopeForEditor(
            $user->isFinanceEnabled(),
            (int) $form['envelope'],
            (int) ($family?->getEnvelope() ?? 0),
        );
        $members = [];
        for ($row = 1; $row <= $rowCount; $row++) {
            $birthYear = trim((string) ($body['BirthYear' . $row] ?? ''));
            $members[$row] = [
                'personId' => InputUtils::filterInt($body['PersonID' . $row] ?? 0),
                'firstName' => InputUtils::sanitizeText((string) ($body['FirstName' . $row] ?? '')),
                'middleName' => InputUtils::sanitizeText((string) ($body['MiddleName' . $row] ?? '')),
                'lastName' => InputUtils::sanitizeText((string) ($body['LastName' . $row] ?? '')),
                'suffix' => InputUtils::sanitizeText((string) ($body['Suffix' . $row] ?? '')),
                'gender' => InputUtils::filterInt($body['Gender' . $row] ?? 0),
                'roleId' => InputUtils::filterInt($body['Role' . $row] ?? 0),
                'birthMonth' => InputUtils::filterInt($body['BirthMonth' . $row] ?? 0),
                'birthDay' => InputUtils::filterInt($body['BirthDay' . $row] ?? 0),
                'birthYear' => $birthYear === '' ? null : InputUtils::filterInt($birthYear),
                'classificationId' => InputUtils::filterInt($body['Classification' . $row] ?? 0),
                'gradeId' => GradeService::resolve($body['Grade' . $row] ?? null),
                'isGuardian' => isset($body['IsGuardian' . $row]),
                'isGuardianOriginal' => array_key_exists('IsGuardianOriginal' . $row, $body)
                    ? ($body['IsGuardianOriginal' . $row] === '1')
                    : null,
            ];
        }

        $familyService = new FamilyService();
        $existing = [];
        if (!$isNew) {
            try {
                $existing = $familyService->getMembersForUpdate($familyId, array_map(static fn (array $m): int => $m['personId'], $members));
            } catch (\InvalidArgumentException) {
                throw new HttpBadRequestException($request);
            }
        }

        foreach ($members as $row => $member) {
            $members[$row]['deceased'] = isset($existing[$member['personId']]) && $existing[$member['personId']]->isDeceased();
        }

        $errors = $familyService->validateRecord($isNew, $form, $members);

        if ($user->isFinanceEnabled() && EnvelopeService::personEnvelopesEnabled()) {
            $envelope = (int) $form['envelope'];
            $current = (int) ($family?->getEnvelope() ?? 0);
            if ($envelope > 0 && $envelope !== $current) {
                $familyKey = $isNew ? 0 : $familyId;
                $conflict = EnvelopeService::crossConflicts([], [$familyKey => $envelope])['families'][$familyKey] ?? null;
                if ($conflict !== null) {
                    $errors['envelope'] = $conflict;
                }
            }
        }

        if ($form['weddingDate'] !== '') {
            $weddingDate = DateTimeUtils::parseAndValidate($form['weddingDate'], 'past');
            if ($weddingDate === false) {
                $errors['weddingDate'] = gettext('Not a valid Wedding Date');
            } else {
                $form['weddingDate'] = $weddingDate;
            }
        }

        $customData = [];
        $customValid = true;
        foreach ($customFields as $customField) {
            $fieldId = $customField->getField();
            if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
                $value = CustomFieldUtils::cleanInput($body[$fieldId] ?? '');
                $customValid = CustomFieldUtils::validate($customField->getTypeId(), $value, $fieldId, $customErrors) && $customValid;
                $customData[$fieldId] = $value;
            }
        }

        if ($errors === [] && $customValid) {
            $toSave = $form;
            $toSave['weddingDate'] = $form['weddingDate'] !== '' ? $form['weddingDate'] : null;
            try {
                $saved = $familyService->saveRecord($family, $toSave, $members, $customData, $user, $existing);
            } catch (\InvalidArgumentException $e) {
                FlashService::set(InputUtils::escapeHTML($e->getMessage()), 'danger');

                return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . ($familyId > 0 ? '/people/family/' . $familyId . '/edit' : '/people/family/new'));
            }
            if ($saved['familyMessage'] !== null) {
                FlashService::set(InputUtils::escapeHTML($saved['familyMessage']), 'warning');
            }

            return SlimUtils::renderRedirect(
                $response,
                SystemURLs::getRootPath() . (isset($body['FamilySubmit']) ? '/people/family/' . (int) $saved['family']->getId() : '/people/family/new')
            );
        }
        $customValues = $customData;
    } else {
        $form = familyEditorStoredForm($family);
        $members = [];
        if ($isNew) {
            $headRole = (int) SystemConfig::getValue('sDirRoleHead');
            for ($row = 1; $row <= FAMILY_EDITOR_NEW_MEMBER_ROWS; $row++) {
                $members[$row] = familyEditorBlankMember($row === 1 ? $headRole : 0);
            }
            $customValues = [];
        } else {
            $row = 0;
            foreach (PersonQuery::create()->filterByFamId($familyId)->orderByFmrId()->find() as $member) {
                $birthYear = $member->getBirthYear();
                $members[++$row] = [
                    'personId' => (int) $member->getId(),
                    'firstName' => (string) $member->getFirstName(),
                    'middleName' => (string) $member->getMiddleName(),
                    'lastName' => (string) $member->getLastName(),
                    'suffix' => (string) $member->getSuffix(),
                    'gender' => (int) $member->getGender(),
                    'roleId' => (int) $member->getFmrId(),
                    'birthMonth' => (int) $member->getBirthMonth(),
                    'birthDay' => (int) $member->getBirthDay(),
                    'birthYear' => $birthYear !== null && (int) $birthYear > 0 ? (int) $birthYear : null,
                    'classificationId' => (int) $member->getClsId(),
                    'gradeId' => GradeService::resolve($member->getGradeId()),
                    'deceased' => $member->isDeceased(),
                    'isGuardian' => (bool) $member->getIsGuardian(),
                    'isGuardianOriginal' => (bool) $member->getIsGuardian(),
                ];
            }
            $customValues = $customFieldService->getFamilyValues($familyId);
        }
    }

    $form['country'] = Countries::toISO($form['country']);
    $form['secondCountry'] = Countries::toISO($form['secondCountry']);

    $visibleCustomFields = [];
    foreach ($customFields as $customField) {
        if (!CustomFieldService::isValidColumnName($customField->getField())) {
            continue;
        }
        if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
            $visibleCustomFields[] = $customField;
        }
    }

    $familyRoles = ListOptionQuery::create()->filterById(2)->orderByOptionSequence()->find();
    $classifications = Classification::getAll();

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    // PageInit.php (required by view.php) took the previous request's message out of the session.
    global $sGlobalMessage, $sGlobalMessageClass;

    return $renderer->render($response, 'family-editor.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sGlobalMessage' => $sGlobalMessage ?? '',
        'sGlobalMessageClass' => $sGlobalMessageClass ?? 'success',
        'sPageTitle' => gettext('Family Editor'),
        'sPageSubtitle' => gettext('Create and edit family information and relationships'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Families'), '/people/family'],
            [$isNew ? gettext('New Family') : gettext('Edit Family')],
        ]),
        'formAction' => SystemURLs::getRootPath() . '/people/family/' . ($isNew ? 'new' : $familyId . '/edit'),
        'cancelUrl' => SystemURLs::getRootPath() . '/people/family' . ($isNew ? '' : '/' . $familyId),
        'isNew' => $isNew,
        'form' => $form,
        'members' => $members,
        'errors' => $errors,
        'customErrors' => $customErrors,
        'hasErrors' => $isPost,
        'customFields' => $visibleCustomFields,
        'hasCustomFields' => count($customFields) > 0,
        'skippedCustomFields' => $customFieldService->skippedFamilyFields(true),
        'customValues' => $customValues,
        'firstPass' => !$isPost,
        'familyRoles' => $familyRoles,
        'classifications' => $classifications,
        'canAddRecords' => $user->isAddRecordsEnabled(),
        'scriptConfig' => ['memberCount' => count($members)],
    ]);
}
