<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\data\Countries;
use ChurchCRM\dto\Classification;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\EnvelopeService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Service\PersonService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\SessionOnlyMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\AddressDefaults;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/person', function (RouteCollectorProxy $group): void {
    $group->map(['GET', 'POST'], '/new', 'personEditor')->add(new CSRFMiddleware())->add(new SessionOnlyMiddleware());
    $group->map(['GET', 'POST'], '/{id:[0-9]+}/edit', 'personEditor')->add(new CSRFMiddleware())->add(new SessionOnlyMiddleware());
    $group->map(['GET', 'POST'], '/{id:[0-9]+}/group-retry', 'personGroupRetry')->add(new CSRFMiddleware())->add(new SessionOnlyMiddleware());
});

function personEditorDenied(Response $response): Response
{
    return SlimUtils::renderRedirect($response, DashboardLandingService::urlFor(AuthenticationManager::getCurrentUser()));
}

/**
 * @return array<string, mixed>
 */
function personEditorStoredForm(?Person $person): array
{
    if ($person === null) {
        return [
            'title' => '', 'firstName' => '', 'middleName' => '', 'lastName' => '', 'suffix' => '', 'gender' => 0,
            'address1' => '', 'address2' => '',
            'city' => AddressDefaults::city(), 'state' => AddressDefaults::state(),
            'zip' => AddressDefaults::zip(), 'country' => AddressDefaults::country(),
            'homePhone' => '', 'workPhone' => '', 'cellPhone' => '',
            'noFormatHomePhone' => false, 'noFormatWorkPhone' => false, 'noFormatCellPhone' => false,
            'email' => '', 'workEmail' => '',
            'birthMonth' => 0, 'birthDay' => 0, 'birthYear' => null, 'hideAge' => false,
            'familyId' => 0, 'familyRoleId' => 0, 'classificationId' => 0, 'gradeId' => null, 'isGuardian' => false, 'isGuardianOriginal' => false,
            'membershipDate' => '', 'friendDate' => date('Y-m-d'), 'isDeceased' => false, 'dateDeceased' => '',
            'facebook' => '', 'twitter' => '', 'linkedIn' => '', 'telegram' => '', 'max' => '', 'vk' => '', 'externalId' => '',
            'envelope' => '',
            'envelopeOriginal' => '0',
        ];
    }

    $storedDate = static fn ($value): string => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : '';
    $dateDeceased = $storedDate($person->getDateDeceased());

    return [
        'title' => $person->getTitle() ?? '',
        'firstName' => $person->getFirstName() ?? '',
        'middleName' => $person->getMiddleName() ?? '',
        'lastName' => $person->getLastName() ?? '',
        'suffix' => $person->getSuffix() ?? '',
        'gender' => (int) $person->getGender(),
        'address1' => $person->getAddress1() ?? '',
        'address2' => $person->getAddress2() ?? '',
        'city' => $person->getCity() ?? '',
        'state' => $person->getState() ?? '',
        'zip' => $person->getZip() ?? '',
        'country' => $person->getCountry() ?? '',
        'homePhone' => $person->getHomePhone() ?? '',
        'workPhone' => $person->getWorkPhone() ?? '',
        'cellPhone' => $person->getCellPhone() ?? '',
        // A stored number keeps the format it was typed in.
        'noFormatHomePhone' => !empty($person->getHomePhone()),
        'noFormatWorkPhone' => !empty($person->getWorkPhone()),
        'noFormatCellPhone' => !empty($person->getCellPhone()),
        'email' => $person->getEmail() ?? '',
        'workEmail' => $person->getWorkEmail() ?? '',
        'birthMonth' => (int) $person->getBirthMonth(),
        'birthDay' => (int) $person->getBirthDay(),
        'birthYear' => is_numeric($person->getBirthYear()) && (int) $person->getBirthYear() > 0 ? (int) $person->getBirthYear() : null,
        'hideAge' => ((int) $person->getFlags() & 1) !== 0,
        'familyId' => (int) $person->getFamId(),
        'familyRoleId' => (int) $person->getFmrId(),
        'classificationId' => (int) $person->getClsId(),
        'gradeId' => GradeService::resolve($person->getGradeId()),
        'isGuardian' => (bool) $person->getIsGuardian(),
        'isGuardianOriginal' => (bool) $person->getIsGuardian(),
        'membershipDate' => $storedDate($person->getMembershipDate()),
        'friendDate' => $storedDate($person->getFriendDate()),
        'isDeceased' => $dateDeceased !== '',
        'dateDeceased' => $dateDeceased,
        'facebook' => $person->getFacebook() ?? '',
        'twitter' => $person->getTwitter() ?? '',
        'linkedIn' => $person->getLinkedIn() ?? '',
        'telegram' => $person->getTelegram() ?? '',
        'max' => $person->getMax() ?? '',
        'vk' => $person->getVk() ?? '',
        'externalId' => $person->getExternalId() ?? '',
        'envelope' => ((int) ($person->getEnvelope() ?? 0)) > 0 ? (string) (int) $person->getEnvelope() : '',
        'envelopeOriginal' => (string) (int) ($person->getEnvelope() ?? 0),
    ];
}

/**
 * Reads the posted form. Dates come back ISO; a date that does not parse is kept as typed
 * and reported in $errors.
 *
 * @param array<string, mixed> $body
 * @param array<string, string> $errors
 * @return array<string, mixed>
 */
function personEditorPostedForm(array $body, ?Person $person, array &$errors): array
{
    $text = static fn (string $key): string => InputUtils::sanitizeText((string) ($body[$key] ?? ''));

    $zip = $text('Zip');
    if (SystemConfig::getBooleanValue('bForceUppercaseZip')) {
        $zip = strtoupper($zip);
    }

    // The country list is filled by script; a select it never filled posts no Country.
    $country = array_key_exists('Country', $body) || $person === null ? $text('Country') : ($person->getCountry() ?? '');

    $form = [
        'title' => $text('Title'),
        'firstName' => $text('FirstName'),
        'middleName' => $text('MiddleName'),
        'lastName' => $text('LastName'),
        'suffix' => $text('Suffix'),
        'gender' => InputUtils::filterInt($body['Gender'] ?? 0),
        'address1' => $text('Address1'),
        'address2' => $text('Address2'),
        'city' => $text('City'),
        'state' => array_key_exists('State', $body) ? $text('State') : $text('StateTextbox'),
        'zip' => $zip,
        'country' => $country,
        'homePhone' => $text('HomePhone'),
        'workPhone' => $text('WorkPhone'),
        'cellPhone' => $text('CellPhone'),
        'noFormatHomePhone' => isset($body['NoFormat_HomePhone']),
        'noFormatWorkPhone' => isset($body['NoFormat_WorkPhone']),
        'noFormatCellPhone' => isset($body['NoFormat_CellPhone']),
        'email' => $text('Email'),
        'workEmail' => $text('WorkEmail'),
        'birthMonth' => InputUtils::filterInt($body['BirthMonth'] ?? 0),
        'birthDay' => InputUtils::filterInt($body['BirthDay'] ?? 0),
        'birthYear' => trim((string) ($body['BirthYear'] ?? '')) === '' ? null : InputUtils::filterInt($body['BirthYear']),
        'hideAge' => isset($body['HideAge']),
        'familyId' => InputUtils::filterInt($body['Family'] ?? 0),
        'familyRoleId' => InputUtils::filterInt($body['FamilyRole'] ?? 0),
        'classificationId' => InputUtils::filterInt($body['Classification'] ?? 0),
        'gradeId' => GradeService::resolve($body['Grade'] ?? null),
        'isGuardian' => isset($body['IsGuardian']),
        'isGuardianOriginal' => array_key_exists('IsGuardianOriginal', $body)
            ? ($body['IsGuardianOriginal'] === '1')
            : (bool) ($person?->getIsGuardian() ?? false),
        'membershipDate' => trim((string) ($body['MembershipDate'] ?? '')),
        'friendDate' => trim((string) ($body['FriendDate'] ?? '')),
        'isDeceased' => isset($body['IsDeceased']),
        'dateDeceased' => trim((string) ($body['DateDeceased'] ?? '')),
        'facebook' => $text('Facebook'),
        'twitter' => $text('Twitter'),
        'linkedIn' => $text('LinkedIn'),
        'telegram' => $text('Telegram'),
        'max' => $text('Max'),
        'vk' => $text('VK'),
        'externalId' => $text('ExternalID'),
        // An absent EnvID keeps the stored number. Finance may still post EnvID while person envelopes are off.
        'envelope' => array_key_exists('EnvID', $body)
            ? InputUtils::filterInt($body['EnvID'])
            : (int) ($person?->getEnvelope() ?? 0),
        'envelopeOriginal' => array_key_exists('originalEnvID', $body)
            ? (int) $body['originalEnvID']
            : (int) ($person?->getEnvelope() ?? 0),
    ];

    $dates = [
        'friendDate' => gettext('Not a valid Friend Date'),
        'membershipDate' => gettext('Not a valid Membership Date'),
    ];
    if ($form['isDeceased']) {
        $dates['dateDeceased'] = gettext('Not a valid date of death');
    }
    foreach ($dates as $key => $message) {
        if ($form[$key] === '') {
            continue;
        }
        $iso = DateTimeUtils::parseAndValidate($form[$key], 'past');
        if ($iso === false || ($key === 'dateDeceased' && $iso > date('Y-m-d'))) {
            $errors[$key] = $message;
        } else {
            $form[$key] = $iso;
        }
    }

    return $form;
}

/**
 * @param array<string, mixed> $args
 */
function personEditor(Request $request, Response $response, array $args): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $personId = (int) ($args['id'] ?? 0);
    $isNew = $personId === 0;
    $person = null;

    if ($isNew) {
        if (!$user->isAddRecordsEnabled()) {
            return personEditorDenied($response);
        }
    } else {
        $person = PersonQuery::create()->findOneById($personId);
        if ($person === null || !$user->isEditRecordsEnabled()) {
            return personEditorDenied($response);
        }
    }

    $customFieldService = new CustomFieldService();
    $customFields = PersonCustomMasterQuery::create()->orderByOrder()->find();
    $canAssignGroups = $isNew && $user->isManageGroupsEnabled();
    $availableGroups = $canAssignGroups ? GroupQuery::create()->orderByName()->find() : [];
    $availableGroupIds = [];
    foreach ($availableGroups as $group) {
        $availableGroupIds[] = (int) $group->getId();
    }

    $selectedGroupIds = [];
    $errors = [];
    $customErrors = [];
    $isPost = $request->getMethod() === 'POST';

    if ($isPost) {
        $body = (array) $request->getParsedBody();
        $form = personEditorPostedForm($body, $person, $errors);

        if ($canAssignGroups && isset($body['GroupIds']) && is_array($body['GroupIds'])) {
            $selectedGroupIds = array_values(array_unique(array_intersect(
                array_map(intval(...), array_filter($body['GroupIds'], is_scalar(...))),
                $availableGroupIds
            )));
        }

        $personService = new PersonService();
        $errors += $personService->validateRecord($person, $form, $user);

        if ($user->isFinanceEnabled() && EnvelopeService::personEnvelopesEnabled() && array_key_exists('EnvID', $body)) {
            $parsed = EnvelopeService::parseEnvelope((string) $body['EnvID']);
            if ($parsed === null) {
                $errors['envelope'] = sprintf(gettext('Envelope numbers must be whole numbers from 0 to %d. Nothing was saved.'), EnvelopeService::MAX_ENVELOPE);
                $form['envelope'] = (string) $body['EnvID'];
            } else {
                $form['envelope'] = $parsed;
                $current = (int) ($person?->getEnvelope() ?? 0);
                $original = EnvelopeService::parseEnvelope((string) ($form['envelopeOriginal'] ?? ''));
                if ($original === null) {
                    $errors['envelope'] = gettext('An envelope number on this page changed since it was loaded. Nothing was saved.');
                } elseif ($parsed === $original) {
                    // The clerk left the field alone. The write keeps whatever the database holds now.
                    $form['envelope'] = $original;
                } elseif ($current !== $original) {
                    $errors['envelope'] = gettext('An envelope number on this page changed since it was loaded. Nothing was saved.');
                    $form['envelope'] = (string) $body['EnvID'];
                } elseif ($parsed !== $current) {
                    $conflict = EnvelopeService::crossConflicts([$isNew ? 0 : $personId => $parsed], null)['people'][$isNew ? 0 : $personId] ?? null;
                    if ($conflict !== null) {
                        $errors['envelope'] = $conflict;
                    }
                }
            }
        }

        $customData = [];
        $customValid = true;
        foreach ($customFields as $customField) {
            $fieldId = $customField->getId();
            if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
                $value = CustomFieldUtils::cleanInput($body[$fieldId] ?? '');
                $customValid = CustomFieldUtils::validate($customField->getTypeId(), $value, $fieldId, $customErrors) && $customValid;
                $customData[$fieldId] = $value;
            }
        }

        if ($errors === [] && $customValid) {
            try {
                $saved = $personService->saveRecord($person, $form, $customData, $user, $selectedGroupIds);
            } catch (\InvalidArgumentException $e) {
                FlashService::set(InputUtils::escapeHTML($e->getMessage()), 'danger');

                return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . ($personId > 0 ? '/people/person/' . $personId . '/edit' : '/people/person/new'));
            }
            $personId = (int) $saved['person']->getId();
            if ($saved['familyMessage'] !== null) {
                FlashService::set(InputUtils::escapeHTML($saved['familyMessage']), 'warning');
            }

            $failedGroupIds = $saved['failedGroupIds'];
            if ($saved['customError'] !== null) {
                FlashService::set(InputUtils::escapeHTML($saved['customError']), 'danger');
            }

            // Groups that failed go to the retry screen first, so they are not lost behind a custom-value error.
            if ($failedGroupIds !== []) {
                return SlimUtils::renderRedirect(
                    $response,
                    SystemURLs::getRootPath() . '/people/person/' . $personId . '/group-retry?groupIds=' . implode(',', $failedGroupIds)
                );
            }

            if ($saved['customError'] !== null) {
                // Staff who may add but not edit cannot open the editor; send them to the saved person instead.
                return SlimUtils::renderRedirect(
                    $response,
                    $user->isEditRecordsEnabled() ? SystemURLs::getRootPath() . '/people/person/' . $personId . '/edit' : Person::getViewURIForId($personId)
                );
            }

            if (isset($body['PersonSubmit'])) {
                return SlimUtils::renderRedirect($response, Person::getViewURIForId($personId));
            }

            $familyId = (int) $saved['person']->getFamId();

            return SlimUtils::renderRedirect(
                $response,
                SystemURLs::getRootPath() . '/people/person/new' . ($familyId > 0 ? '?familyId=' . $familyId : '')
            );
        }
        $customValues = $customData;
    } else {
        $form = personEditorStoredForm($person);
        if ($isNew) {
            $form['familyId'] = InputUtils::filterInt($request->getQueryParams()['familyId'] ?? 0);
        }
        $customValues = $isNew ? [] : $customFieldService->getPersonValues($personId);
    }

    $form['country'] = Countries::toISO($form['country']);

    $editorFamily = $person?->getFamily();
    $familyHas = static fn (?string $value): bool => trim((string) $value) !== '';
    $familyFields = [
        'address1' => $familyHas($editorFamily?->getAddress1()),
        'address2' => $familyHas($editorFamily?->getAddress2()),
        'city' => $familyHas($editorFamily?->getCity()),
        'state' => $familyHas($editorFamily?->getState()),
        'zip' => $familyHas($editorFamily?->getZip()),
        'country' => $familyHas($editorFamily?->getCountry()),
        'homePhone' => $familyHas($editorFamily?->getHomePhone()),
    ];

    $emailLocked = false;
    $emailHint = '';
    if ($person !== null) {
        $emailPolicy = new SignInEmailPolicy();
        if (!$user->isAdmin() && $emailPolicy->needsAdministrator($person)) {
            $emailLocked = true;
            $emailHint = gettext('Only an administrator can change the email of a person who has a staff account or portal permissions.');
        } elseif ($emailPolicy->hasSignedIn(PersonSigninQuery::create()->findPk($personId))) {
            $emailHint = gettext('This person has signed in to the Member Portal. Changing this email signs them out everywhere, and the new address cannot be used to sign in until it is confirmed.');
        }
    }

    $visibleCustomFields = [];
    foreach ($customFields as $customField) {
        if (!CustomFieldService::isValidColumnName($customField->getId())) {
            continue;
        }
        if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
            $visibleCustomFields[] = $customField;
        }
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    // PageInit.php (required by view.php) took the previous request's message out of the session.
    global $sGlobalMessage, $sGlobalMessageClass;

    return $renderer->render($response, 'person-editor.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sGlobalMessage' => $sGlobalMessage ?? '',
        'sGlobalMessageClass' => $sGlobalMessageClass ?? 'success',
        'sPageTitle' => gettext('Person Editor'),
        'sPageSubtitle' => gettext('Add or edit individual person records'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [$isNew ? gettext('New Person') : gettext('Edit Person')],
        ]),
        'formAction' => SystemURLs::getRootPath() . '/people/person/' . ($isNew ? 'new' : $personId . '/edit'),
        'cancelUrl' => $isNew ? SystemURLs::getRootPath() . '/people/list' : Person::getViewURIForId($personId),
        'isNew' => $isNew,
        'form' => $form,
        'errors' => $errors,
        'customErrors' => $customErrors,
        'hasErrors' => $isPost,
        'customFields' => $visibleCustomFields,
        'hasCustomFields' => count($customFields) > 0,
        'skippedCustomFields' => $customFieldService->skippedPersonFields(true),
        'customValues' => $customValues,
        'firstPass' => !$isPost,
        'familyFields' => $familyFields,
        'emailLocked' => $emailLocked,
        'emailHint' => $emailHint,
        'canAssignGroups' => $canAssignGroups,
        'availableGroups' => $availableGroups,
        'selectedGroupIds' => $selectedGroupIds,
        'families' => FamilyQuery::create()->orderByName()->find(),
        'familyRoles' => ListOptionQuery::create()->filterById(2)->orderByOptionSequence()->find(),
        'classifications' => Classification::getAll(),
        'canAddRecords' => $user->isAddRecordsEnabled(),
    ]);
}

/**
 * Retries the group assignments that failed when a person was added, without saving the person again.
 *
 * @param array<string, mixed> $args
 */
function personGroupRetry(Request $request, Response $response, array $args): Response
{
    $personId = (int) $args['id'];
    $person = PersonQuery::create()->findOneById($personId);
    if ($person === null || !AuthenticationManager::getCurrentUser()->isManageGroupsEnabled()) {
        return personEditorDenied($response);
    }

    $availableGroups = GroupQuery::create()->orderByName()->find();
    $availableGroupIds = [];
    foreach ($availableGroups as $group) {
        $availableGroupIds[] = (int) $group->getId();
    }
    $retryGroupIds = array_map(intval(...), explode(',', (string) ($request->getQueryParams()['groupIds'] ?? '')));
    $selectedGroupIds = array_values(array_intersect($retryGroupIds, $availableGroupIds));
    if ($selectedGroupIds === []) {
        return personEditorDenied($response);
    }

    if ($request->getMethod() === 'POST') {
        $posted = ((array) $request->getParsedBody())['GroupIds'] ?? [];
        $requested = is_array($posted) ? array_map(intval(...), array_filter($posted, is_scalar(...))) : [];
        $retry = array_values(array_unique(array_intersect($requested, $selectedGroupIds)));

        // Groups left unselected stay for a later attempt.
        $failed = array_values(array_unique(array_merge(
            array_diff($selectedGroupIds, $retry),
            (new PersonService())->addToGroups($personId, $retry)
        )));
        if ($failed !== []) {
            return SlimUtils::renderRedirect(
                $response,
                SystemURLs::getRootPath() . '/people/person/' . $personId . '/group-retry?groupIds=' . implode(',', $failed)
            );
        }

        return SlimUtils::renderRedirect($response, Person::getViewURIForId($personId));
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    // PageInit.php (required by view.php) took the previous request's message out of the session.
    global $sGlobalMessage, $sGlobalMessageClass;

    return $renderer->render($response, 'person-group-retry.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sGlobalMessage' => $sGlobalMessage ?? '',
        'sGlobalMessageClass' => $sGlobalMessageClass ?? 'success',
        'sPageTitle' => gettext('Person Editor'),
        'sPageSubtitle' => gettext('Add or edit individual person records'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Edit Person')],
        ]),
        'formAction' => SystemURLs::getRootPath() . '/people/person/' . $personId . '/group-retry?groupIds=' . implode(',', $selectedGroupIds),
        'cancelUrl' => Person::getViewURIForId($personId),
        'availableGroups' => $availableGroups,
        'selectedGroupIds' => $selectedGroupIds,
    ]);
}
