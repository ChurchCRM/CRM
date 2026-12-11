<?php

require_once __DIR__ . '/Include/Config.php';
require_once __DIR__ . '/Include/PageInit.php';

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\data\Countries;
use ChurchCRM\data\States;
use ChurchCRM\dto\Photo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\dto\Classification;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\Portal\Auth\EmailChangeChannel;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Service\FamilyStatusService;
use ChurchCRM\Service\PersonDeletionService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\FamilyService;
use ChurchCRM\Service\GroupService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\MiscUtils;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\Propel;
use ChurchCRM\Utils\AddressDefaults;
use ChurchCRM\Service\CustomFieldService;

$sPageTitle = gettext('Person Editor');
$sPageSubtitle = gettext('Add or edit individual person records');

// Get the PersonID out of the querystring
$iPersonID = 0;
if (array_key_exists('PersonID', $_GET)) {
    $iPersonID = (int) InputUtils::legacyFilterInput($_GET['PersonID'], 'int');
}
$isNewPerson = $iPersonID === 0;

$sPreviousPage = '';
if (array_key_exists('previousPage', $_GET)) {
    $sPreviousPage = InputUtils::sanitizeText($_GET['previousPage']);
}

$queryParamFamilyId = null;
if (array_key_exists('FamilyID', $_GET)) {
    $queryParamFamilyId = InputUtils::legacyFilterInput($_GET['FamilyID'], 'int');
}

// Security: User must have Add or Edit Records permission to use this form in those manners
$canManageGroups = AuthenticationManager::getCurrentUser()->isManageGroupsEnabled();

$isGroupAssignmentRetry = isset($_GET['GroupAssignmentRetry'])
    && $_GET['GroupAssignmentRetry'] === '1';

if ($isGroupAssignmentRetry && ($isNewPerson || !$canManageGroups)) {
    DashboardLandingService::redirect();
}

$person = null;
if (!$isNewPerson) {
    $person = PersonQuery::create()->findOneById($iPersonID);
    if ($person === null) {
        DashboardLandingService::redirect();
    }

    $per_fam_ID = $person->getFamId();

    if (!$isGroupAssignmentRetry && !AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()) {
        DashboardLandingService::redirect();
    }
} elseif (!AuthenticationManager::getCurrentUser()->isAddRecordsEnabled()) {
    DashboardLandingService::redirect();
}

$customFieldService = new CustomFieldService();

$retryGroupIds = [];
if ($isGroupAssignmentRetry && isset($_GET['GroupIds'])) {
    $retryGroupIds = array_map('intval', explode(',', (string) $_GET['GroupIds']));
}

$availableGroups = (($isNewPerson || $isGroupAssignmentRetry) && $canManageGroups)
    ? GroupQuery::create()->orderByName()->find()
    : [];

$availableGroupIds = [];
foreach ($availableGroups as $group) {
    $availableGroupIds[] = (int) $group->getId();
}

$selectedGroupIds = array_values(array_intersect($retryGroupIds, $availableGroupIds));

if ($isGroupAssignmentRetry && $selectedGroupIds === []) {
    DashboardLandingService::redirect();
}

$customFields = PersonCustomMasterQuery::create()->orderByOrder()->find();
$numCustomFields = count($customFields);

//Initialize the error flag
$bErrorFlag = false;
$sFirstNameError = '';
$sMiddleNameError = '';
$sLastNameError = '';
$sEmailError = '';
$sWorkEmailError = '';
$sBirthDateError = '';
$sBirthYearError = '';
$sFriendDateError = '';
$sMembershipDateError = '';
$sDateDeceasedError = '';
$sExternalIdError = '';
$aCustomErrors = [];

$fam_Country = '';

$bNoFormat_HomePhone = false;
$bNoFormat_WorkPhone = false;
$bNoFormat_CellPhone = false;
$sFacebookError = false;
$sTwitterError = false;
$sLinkedInError = false;

//Set defaults as if we are adding a new Person
$sTitle = '';
$sFirstName = '';
$sMiddleName = '';
$sLastName = '';
$sSuffix = '';
$iGender = 0;
$sAddress1 = '';
$sAddress2 = '';
$sCity = AddressDefaults::city();
$sState = AddressDefaults::state();
$sZip = AddressDefaults::zip();
$sCountry = AddressDefaults::country();
$sHomePhone = '';
$sWorkPhone = '';
$sCellPhone = '';
$sEmail = '';
$sWorkEmail = '';
$iBirthMonth = 0;
$iBirthDay = 0;
$iBirthYear = 0;
$bHideAge = 0;
$iOriginalFamily = 0;
$iFamily = 0;
$iFamilyRole = 0;
$dMembershipDate = '';
$dFriendDate = date('Y-m-d');
$bIsDeceased = false;
$dDateDeceased = '';
$iClassification = 0;
$iGrade = null;
$iViewAgeFlag = 0;
$sPhoneCountry = '';

$sExternalId = '';
$sFacebook = '';
$sTwitter = '';
$sLinkedIn = '';

$sHomePhone = '';
$sWorkPhone = '';
$sCellPhone = '';

//The following values are True booleans if the family record has a value for the
//indicated field.  These are used to highlight field headers in red.
$bFamilyAddress1 = 0;
$bFamilyAddress2 = 0;
$bFamilyCity = 0;
$bFamilyState = 0;
$bFamilyZip = 0;
$bFamilyCountry = 0;
$bFamilyHomePhone = 0;
$bFamilyWorkPhone = 0;
$bFamilyCellPhone = 0;
$bHomeBound = false;
$aCustomData = [];

// Retry group assignments without updating person fields.
if ($isGroupAssignmentRetry && (
    isset($_POST['PersonSubmit']) || isset($_POST['PersonSubmitAndAdd'])
)) {
    http_response_code(403);
    exit;
}

if (isset($_POST['GroupAssignmentRetrySubmit'])) {
    if (!$isGroupAssignmentRetry || !$canManageGroups || $person === null) {
        http_response_code(403);
        exit;
    }

    if (!CSRFUtils::verifyRequest($_POST)) {
        http_response_code(403);
        exit;
    }

    $postedGroupIds = $_POST['GroupIds'] ?? [];

    if (!is_array($postedGroupIds)) {
        $postedGroupIds = [];
    }

    $requestedGroupIds = array_map(
        'intval',
        array_filter($postedGroupIds, 'is_scalar')
    );

    $selectedRetryGroupIds = array_values(array_unique(array_intersect(
        $requestedGroupIds,
        $selectedGroupIds,
        $availableGroupIds
    )));

    // Keep groups that were not selected for this attempt.
    $failedGroupIds = array_values(array_diff(
        $selectedGroupIds,
        $selectedRetryGroupIds
    ));

    $groupService = new GroupService();

    foreach ($selectedRetryGroupIds as $groupId) {
        if ($groupService->addUserToGroup($groupId, $iPersonID, 0) === false) {
            $failedGroupIds[] = $groupId;
        }
    }

    $failedGroupIds = array_values(array_unique($failedGroupIds));

    if ($failedGroupIds !== []) {
        RedirectUtils::redirect(
            'PersonEditor.php?PersonID=' . $iPersonID
                . '&GroupAssignmentRetry=1&GroupIds=' . implode(',', $failedGroupIds)
        );
    }

    RedirectUtils::redirect(Person::getViewURIForId($iPersonID));
}

//Is this the second pass?
if (isset($_POST['PersonSubmit']) || isset($_POST['PersonSubmitAndAdd'])) {
    if (!CSRFUtils::verifyRequest($_POST)) {
        http_response_code(403);
        exit;
    }
    if (($isNewPerson || $isGroupAssignmentRetry) && $canManageGroups) {
        $selectedGroupIds = (isset($_POST['GroupIds']) && is_array($_POST['GroupIds']))
            ? array_values(array_unique(array_intersect(
                array_map('intval', $_POST['GroupIds']),
                $availableGroupIds
            )))
            : [];
    }

    //Get all the variables from the request object and assign them locally
    $sTitle = InputUtils::sanitizeText($_POST['Title']);
    $sFirstName = InputUtils::sanitizeText($_POST['FirstName']);
    $sMiddleName = InputUtils::sanitizeText($_POST['MiddleName']);
    $sLastName = InputUtils::sanitizeText($_POST['LastName']);
    $sSuffix = InputUtils::sanitizeText($_POST['Suffix']);
    $iGender = InputUtils::legacyFilterInput($_POST['Gender'], 'int');

    // Person address stuff is normally suppressed in favor of family address info
    $sAddress1 = '';
    $sAddress2 = '';
    $sCity = '';
    $sZip = '';
    $sCountry = '';
    if (array_key_exists('Address1', $_POST)) {
        $sAddress1 = InputUtils::sanitizeText($_POST['Address1']);
    }
    if (array_key_exists('Address2', $_POST)) {
        $sAddress2 = InputUtils::sanitizeText($_POST['Address2']);
    }
    if (array_key_exists('City', $_POST)) {
        $sCity = InputUtils::sanitizeText($_POST['City']);
    }
    if (array_key_exists('Zip', $_POST)) {
        $sZip = InputUtils::sanitizeText($_POST['Zip']);
    }

    if (SystemConfig::getBooleanValue('bForceUppercaseZip')) {
        $sZip = strtoupper($sZip);
    }

    if (array_key_exists('Country', $_POST)) {
        $sCountry = InputUtils::sanitizeText($_POST['Country']);
    }

    $iFamily = InputUtils::legacyFilterInput($_POST['Family'], 'int');
    $iFamilyRole = InputUtils::legacyFilterInput($_POST['FamilyRole'], 'int');
    $family = null;

    // Person data is now authoritative - no family fallback
    // State handling: API determines which countries have states; JS toggles UI visibility
    $sState = '';
    if (array_key_exists('State', $_POST)) {
        $sState = InputUtils::sanitizeText($_POST['State']);
    } elseif (array_key_exists('StateTextbox', $_POST)) {
        $sState = InputUtils::sanitizeText($_POST['StateTextbox']);
    }

    $sHomePhone = InputUtils::sanitizeText($_POST['HomePhone']);
    $sWorkPhone = InputUtils::sanitizeText($_POST['WorkPhone']);
    $sCellPhone = InputUtils::sanitizeText($_POST['CellPhone']);
    $sEmail = InputUtils::sanitizeText($_POST['Email']);
    $sWorkEmail = InputUtils::sanitizeText($_POST['WorkEmail']);
    $iBirthMonth = InputUtils::legacyFilterInput($_POST['BirthMonth'], 'int');
    $iBirthDay = InputUtils::legacyFilterInput($_POST['BirthDay'], 'int');
    $iBirthYear = InputUtils::legacyFilterInput($_POST['BirthYear'], 'int');
    $bHideAge = isset($_POST['HideAge']);
    $dFriendDate = trim((string) $_POST['FriendDate']);
    $dMembershipDate = trim((string) $_POST['MembershipDate']);
    $bIsDeceased = isset($_POST['IsDeceased']);
    $dDateDeceased = trim((string) ($_POST['DateDeceased'] ?? ''));
    $iClassification = InputUtils::legacyFilterInput($_POST['Classification'], 'int');
    $iGrade = GradeService::resolve($_POST['Grade'] ?? null);
    $iEnvelope = (int) ($person?->getEnvelope() ?? 0);
    if (array_key_exists('EnvID', $_POST)) {
        $iEnvelope = InputUtils::legacyFilterInput($_POST['EnvID'], 'int');
    }
    if (array_key_exists('updateBirthYear', $_POST)) {
        $iupdateBirthYear = InputUtils::legacyFilterInput($_POST['updateBirthYear'], 'int');
    }

    $sExternalId = InputUtils::sanitizeText($_POST['ExternalID'] ?? '');
    $sFacebook = InputUtils::sanitizeText($_POST['Facebook']);
    $sTwitter = InputUtils::sanitizeText($_POST['Twitter']);
    $sLinkedIn = InputUtils::sanitizeText($_POST['LinkedIn']);

    $bNoFormat_HomePhone = isset($_POST['NoFormat_HomePhone']);
    $bNoFormat_WorkPhone = isset($_POST['NoFormat_WorkPhone']);
    $bNoFormat_CellPhone = isset($_POST['NoFormat_CellPhone']);

    //Adjust variables as needed
    if ($iFamily === 0) {
        $iFamilyRole = 0;
    }

    // External Person ID is stored as text so "007" and "0" are kept as typed.
    if (!Person::externalIdFits($sExternalId)) {
        $sExternalIdError = sprintf(
            gettext('External ID can be at most %d characters. This one has %d.'),
            Person::EXTERNAL_ID_MAX_LENGTH,
            mb_strlen($sExternalId, 'UTF-8')
        );
        $bErrorFlag = true;
    }

    //Validate the Last Name. Last name is always required.
    if (strlen($sLastName) < 1) {
        $sLastNameError = gettext('Enter a last name.');
        $bErrorFlag = true;
    }

    // If they entered a full date, see if it's valid
    if ($iBirthMonth > 0 xor $iBirthDay > 0) {
        $sBirthDateError = gettext('Invalid Birth Date: Missing birth month or day.');
        $bErrorFlag = true;
    } elseif ($iBirthYear > 0 && $iBirthMonth === 0 && $iBirthDay === 0) {
        $sBirthDateError = gettext('Invalid Birth Date: Missing birth month and day.');
        $bErrorFlag = true;
    } elseif (strlen($iBirthYear) > 0) {
        if ($iBirthYear === 0) { // If zero set to NULL
            $iBirthYear = null;
        } elseif ($iBirthYear < 0) {
            $sBirthYearError = gettext('Invalid Year');
            $bErrorFlag = true;
        } elseif ($iBirthMonth > 0 && $iBirthDay > 0) {
            if (!checkdate($iBirthMonth, $iBirthDay, $iBirthYear)) {
                $sBirthDateError = gettext('Invalid Birth Date.');
                $bErrorFlag = true;
            }
        }
    }

    // Validate Friend Date if one was entered
    if (strlen($dFriendDate) > 0) {
        $dateString = DateTimeUtils::parseAndValidate($dFriendDate, 'past');
        if ($dateString === false) {
            $sFriendDateError = '<span class="text-danger">'
                . gettext('Not a valid Friend Date') . '</span>';
            $bErrorFlag = true;
        } else {
            $dFriendDate = $dateString;
        }
    }

    // Validate Membership Date if one was entered
    if (strlen($dMembershipDate) > 0) {
        $dMembershipDate = DateTimeUtils::parseAndValidate($dMembershipDate, 'past');
        if ($dMembershipDate === false) {
            $sMembershipDateError = '<span class="text-danger">'
                . gettext('Not a valid Membership Date') . '</span>';
            $bErrorFlag = true;
        }
    }

    // Validate deceased date if checkbox is ticked and a date was entered
    if ($bIsDeceased && strlen($dDateDeceased) > 0) {
        $dDateDeceased = DateTimeUtils::parseAndValidate($dDateDeceased, 'past');
        if ($dDateDeceased === false) {
            $sDateDeceasedError = '<span class="text-danger">'
                . gettext('Not a valid date of death') . '</span>';
            $bErrorFlag = true;
        } elseif ($dDateDeceased > date('Y-m-d')) {
            $sDateDeceasedError = '<span class="text-danger">'
                . gettext('Not a valid date of death') . '</span>';
            $bErrorFlag = true;
            $dDateDeceased = false;
        }
    }

    if ($bIsDeceased && $iPersonID > 0 && (new UserService())->isLastSignInCapableAdmin($iPersonID)) {
        $sDateDeceasedError = '<span class="text-danger">'
            . gettext("Can't mark the only administrator who can sign in as deceased") . '</span>';
        $bErrorFlag = true;
    }

    // Validate Email
    if (strlen($sEmail) > 0) {
        if (!EmailAddress::isValid($sEmail)) {
            $sEmailError = '<span class="text-danger">'
                . EmailAddress::validationMessage() . '</span>';
            $bErrorFlag = true;
        }
    }

    // The personal email is the member sign-in identity (member sign-in design §9).
    $emailPolicy = new SignInEmailPolicy();
    if ($sEmailError === '' && $person instanceof Person) {
        $emailRefusal = $emailPolicy->changeRefusal($person, $sEmail, AuthenticationManager::getCurrentUser());
        if ($emailRefusal !== null) {
            $sEmailError = '<span class="text-danger">' . InputUtils::escapeHTML($emailRefusal) . '</span>';
            $bErrorFlag = true;
        }
    }

    // Validate Work Email
    if (strlen($sWorkEmail) > 0) {
        if (!EmailAddress::isValid($sWorkEmail)) {
            $sWorkEmailError = '<span class="text-danger">'
                . EmailAddress::validationMessage() . '</span>';
            $bErrorFlag = true;
        }
    }

    // Validate all the custom fields
    $aCustomData = [];
    foreach ($customFields as $customField) {
        $custom_Field = $customField->getId();
        if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
            $currentFieldData = CustomFieldUtils::cleanInput($_POST[$custom_Field] ?? '');

            $bErrorFlag |= !CustomFieldUtils::validate($customField->getTypeId(), $currentFieldData, $custom_Field, $aCustomErrors);

            $aCustomData[$custom_Field] = $currentFieldData;
        }
    }

    //If no errors, then let's update...
    if (!$bErrorFlag) {
        //If no birth year, set to NULL
        if (strlen($iBirthYear) !== 4) {
            $iBirthYear = null;
        }

        // New Family (add)
        // Family will be named by the Last Name.
        if ($iFamily === -1) {
            $family = new Family();
            $family
                ->setName($sLastName)
                ->setAddress1($sAddress1)
                ->setAddress2($sAddress2)
                ->setCity($sCity)
                ->setState($sState)
                ->setZip($sZip)
                ->setCountry($sCountry)
                ->setHomePhone($sHomePhone)
                ->setDateEntered(new DateTimeImmutable())
                ->setEnteredBy(AuthenticationManager::getCurrentUser()->getId());
            $family->save();
            $family->reload();
            $iFamily = $family->getId();
        }

        if ($bHideAge) {
            $per_Flags = 1;
        } else {
            $per_Flags = 0;
        }

        $person = new Person();

        // If a person already exists, update the preexisting record.
        $personAlreadyExist = $iPersonID > 0;
        $familyStatus = new FamilyStatusService();
        $wasActiveMember = null;
        if ($personAlreadyExist) {
            $person = PersonQuery::create()->findOneById($iPersonID);
            // The country list is filled by script; a select it never filled posts no Country.
            if (!array_key_exists('Country', $_POST)) {
                $sCountry = $person->getCountry() ?? '';
            }
            $wasActiveMember = $familyStatus->isActiveMember($person);
            $person
                ->setDateLastEdited(date('YmdHis'))
                ->setEditedBy(AuthenticationManager::getCurrentUser()->getId());
        } else {
            $person
                ->setDateEntered(date('YmdHis'))
                ->setEnteredBy(AuthenticationManager::getCurrentUser()->getId());
        }

        $clearingFamilyMemberAddress = $personAlreadyExist && $iFamily > 0 && trim((string) $sAddress1) === '';
        if ($clearingFamilyMemberAddress) {
            $sAddress1 = '';
            $sAddress2 = '';
            $sCity = '';
            $sState = '';
            $sZip = '';
            $sCountry = '';
        }

        $person
            ->setTitle($sTitle)
            ->setFirstName($sFirstName)
            ->setMiddleName($sMiddleName)
            ->setLastName($sLastName)
            ->setSuffix($sSuffix)
            ->setGender($iGender)
            ->setAddress1($sAddress1)
            ->setAddress2($sAddress2)
            ->setCity($sCity)
            ->setState($clearingFamilyMemberAddress ? '' : States::keepStoredIfSame($sCountry, $person->getState(), $sState))
            ->setZip($sZip)
            ->setCountry($clearingFamilyMemberAddress ? '' : Countries::keepStoredIfSame($person->getCountry(), $sCountry))
            ->setHomePhone($sHomePhone)
            ->setWorkPhone($sWorkPhone)
            ->setCellPhone($sCellPhone)
            ->setEmail($sEmail)
            ->setWorkEmail($sWorkEmail)
            ->setBirthYear($iBirthYear)
            ->setBirthMonth($iBirthMonth)
            ->setBirthDay($iBirthDay)
            ->setFamId($iFamily)
            ->setFmrId($iFamilyRole)
            ->setClsId($iClassification)
            ->setGradeId($iGrade)
            ->setFlags($per_Flags)
            ->setFacebook($sFacebook)
            ->setTwitter($sTwitter)
            ->setLinkedIn($sLinkedIn)
            ->setExternalId($sExternalId !== '' ? $sExternalId : null);

        if (strlen($dMembershipDate) > 0) {
            $person->setMembershipDate($dMembershipDate);
        } else {
            $person->setMembershipDate(null);
        }

        if (strlen($dFriendDate) > 0) {
            $person->setFriendDate($dFriendDate);
        } else {
            $person->setFriendDate(null);
        }

        if ($bIsDeceased) {
            $person->setDateDeceased(strlen($dDateDeceased) > 0 ? $dDateDeceased : date('Y-m-d'));
        } else {
            $person->setDateDeceased(null);
        }

        if (AuthenticationManager::getCurrentUser()->isFinanceEnabled()) {
            $person->setEnvelope($iEnvelope);
        }

        // The save and the sign-in changes it causes commit together, against the
        // address on record when the row is locked, not when the form was read.
        $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            // Family row first, then the person row: the same order a family merge locks.
            $destinationFamilyId = (int) $iFamily;
            if ($destinationFamilyId > 0) {
                PersonDeletionService::lockFamily($destinationFamilyId, $connection);
                if (!FamilyQuery::create()->filterById($destinationFamilyId)->exists($connection)) {
                    throw new InvalidArgumentException(gettext('That family no longer exists. Choose a family and try again.'));
                }
            }
            $sOldEmail = $personAlreadyExist
                ? (string) PersonQuery::create()->filterById($iPersonID)->lockForUpdate()->select(['Email'])->findOne($connection)
                : null;
            $person->save($connection);
            $person->reload(false, $connection);
            $emailPolicy->recordChange($person, $sOldEmail, EmailChangeChannel::STAFF, AuthenticationManager::getCurrentUser());
            $connection->commit();
        } catch (InvalidArgumentException $e) {
            $connection->rollBack();
            FlashService::set(InputUtils::escapeHTML($e->getMessage()), 'danger');
            RedirectUtils::redirect($iPersonID > 0 ? 'PersonEditor.php?PersonID=' . $iPersonID : 'PersonEditor.php');
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        if ($wasActiveMember !== null) {
            $familyMessage = $familyStatus->followMember($person, $wasActiveMember, AuthenticationManager::getCurrentUser()->getId());
            if ($familyMessage !== null) {
                FlashService::set(InputUtils::escapeHTML($familyMessage), 'warning');
            }
        }

        if ($person->hasOwnAddress() && $person->getGeocodeStatus() === Person::GEOCODE_UNTRIED) {
            (new FamilyService())->autoGeocodePerson($person);
        }

        $iPersonID = $person->getId();
        $failedGroupIds = [];

        if (($isNewPerson || $isGroupAssignmentRetry) && $canManageGroups) {
            $groupService = new GroupService();

            foreach ($selectedGroupIds as $groupId) {
                if ($groupService->addUserToGroup($groupId, $iPersonID, 0) === false) {
                    $failedGroupIds[] = $groupId;
                }
            }
        }

        if (!$personAlreadyExist) {
            $personCustom = new PersonCustom();
            $personCustom->setPerId($iPersonID);
            $personCustom->save();
        }

        $photo = new Photo('Person', $iPersonID);
        $photo->refresh();

        // Update the custom person fields.
        if ($numCustomFields > 0) {
            $customFieldService->savePersonValues((int) $iPersonID, $aCustomData);
        }

        if ($failedGroupIds !== []) {
            RedirectUtils::redirect(
                'PersonEditor.php?PersonID=' . $iPersonID
                    . '&GroupAssignmentRetry=1&GroupIds=' . implode(',', $failedGroupIds)
            );
        }

        // Check for redirection to another page after saving information: (ie. PersonEditor.php?previousPage=prev.php?a=1;b=2;c=3)
        if ($sPreviousPage !== '') {
            $returnUrl = RedirectUtils::validateRedirectUrl(str_replace(';', '&', $sPreviousPage) . $iPersonID, '');
            if ($returnUrl !== '') {
                RedirectUtils::redirect($returnUrl);
            }
        }
        if (isset($_POST['PersonSubmit'])) {
            //Send to the view of this person
            RedirectUtils::redirect(Person::getViewURIForId($iPersonID));
        } else {
            //Reload to editor to add another record, passing the family ID to pre-select it
            $redirectUrl = 'PersonEditor.php';
            if ($iFamily > 0) {
                $redirectUrl .= '?FamilyID=' . $iFamily;
            }
            RedirectUtils::redirect($redirectUrl);
        }
    }

    // Set the envelope in case the form failed.
    $per_Envelope = $iEnvelope;
} else {
    //FirstPass
    //Are we editing or adding?

    if (!$isNewPerson && !$isGroupAssignmentRetry) {
        $storedDate = static function ($value): string {
            return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : '';
        };

        $sTitle = $person->getTitle() ?? '';
        $sFirstName = $person->getFirstName() ?? '';
        $sMiddleName = $person->getMiddleName() ?? '';
        $sLastName = $person->getLastName() ?? '';
        $sSuffix = $person->getSuffix() ?? '';
        $iGender = (int) $person->getGender();
        $sAddress1 = $person->getAddress1() ?? '';
        $sAddress2 = $person->getAddress2() ?? '';
        $sCity = $person->getCity() ?? '';
        $sState = $person->getState() ?? '';
        $sZip = $person->getZip() ?? '';
        $sCountry = $person->getCountry() ?? '';
        $sEmail = $person->getEmail() ?? '';
        $sWorkEmail = $person->getWorkEmail() ?? '';
        $iBirthMonth = is_numeric($person->getBirthMonth()) ? (int) $person->getBirthMonth() : null;
        $iBirthDay = is_numeric($person->getBirthDay()) ? (int) $person->getBirthDay() : null;
        $iBirthYear = is_numeric($person->getBirthYear()) ? (int) $person->getBirthYear() : null;
        $iViewAgeFlag = (int) $person->getFlags();
        $bHideAge = ($iViewAgeFlag & 1) !== 0;
        $iOriginalFamily = $person->getFamId();
        $iFamily = (int) $person->getFamId();
        $iFamilyRole = (int) $person->getFmrId();
        $dMembershipDate = $storedDate($person->getMembershipDate());
        $dFriendDate = $storedDate($person->getFriendDate());
        $dDateDeceased = $storedDate($person->getDateDeceased());
        $bIsDeceased = $dDateDeceased !== '';
        $iClassification = (int) $person->getClsId();
        $iGrade = GradeService::resolve($person->getGradeId());

        $sExternalId = $person->getExternalId() ?? '';
        $sFacebook = $person->getFacebook() ?? '';
        $sTwitter = $person->getTwitter() ?? '';
        $sLinkedIn = $person->getLinkedIn() ?? '';

        $sPhoneCountry = $sCountry;

        $sHomePhone = $person->getHomePhone() ?? '';
        $sWorkPhone = $person->getWorkPhone() ?? '';
        $sCellPhone = $person->getCellPhone() ?? '';

        $bNoFormat_HomePhone = !empty($sHomePhone);
        $bNoFormat_CellPhone = !empty($sCellPhone);
        $bNoFormat_WorkPhone = !empty($sWorkPhone);

        $editorFamily = $person->getFamily();
        $bFamilyAddress1 = strlen($editorFamily?->getAddress1() ?? '');
        $bFamilyAddress2 = strlen($editorFamily?->getAddress2() ?? '');
        $bFamilyCity = strlen($editorFamily?->getCity() ?? '');
        $bFamilyState = strlen($editorFamily?->getState() ?? '');
        $bFamilyZip = strlen($editorFamily?->getZip() ?? '');
        $bFamilyCountry = strlen($editorFamily?->getCountry() ?? '');
        $bFamilyHomePhone = strlen($editorFamily?->getHomePhone() ?? '');

        $bFacebook = strlen($sFacebook);
        $bTwitter = strlen($sTwitter);
        $bLinkedIn = strlen($sLinkedIn);

        $aCustomData = $customFieldService->getPersonValues((int) $iPersonID);
    }
}

$classifications = Classification::getAll();
$families = FamilyQuery::create()->orderByName()->find();
$familyRoles = ListOptionQuery::create()->filterById(2)->orderByOptionSequence()->find();

$sCountry = Countries::toISO($sCountry);

$bEmailLocked = false;
$sEmailHint = '';
if ($person instanceof Person && !$person->isNew()) {
    $emailPolicy ??= new SignInEmailPolicy();
    if (!AuthenticationManager::getCurrentUser()->isAdmin() && $emailPolicy->needsAdministrator($person)) {
        $bEmailLocked = true;
        $sEmailHint = gettext('Only an administrator can change the email of a person who has a staff account or portal permissions.');
    } elseif ($emailPolicy->hasSignedIn(PersonSigninQuery::create()->findPk((int) $person->getId()))) {
        $sEmailHint = gettext('This person has signed in to the Member Portal. Changing this email signs them out everywhere, and the new address cannot be used to sign in until it is confirmed.');
    }
}

$aBreadcrumbs = PageHeader::breadcrumbs([
    [gettext('People'), '/people/dashboard'],
    [($iPersonID > 0) ? gettext('Edit Person') : gettext('New Person')],
]);
require_once __DIR__ . '/Include/Header.php';

?>
<?php if ($isGroupAssignmentRetry) { ?>
    <form
        method="post"
        action="PersonEditor.php?PersonID=<?= $iPersonID ?>&amp;GroupAssignmentRetry=1&amp;GroupIds=<?= implode(',', $selectedGroupIds) ?>"
        name="GroupAssignmentRetryForm"
        id="groupAssignmentRetryForm">
        <?= CSRFUtils::getTokenInputField() ?>

        <div class="alert alert-warning" role="alert">
            <?= gettext('The person was saved, but one or more group assignments failed. Select the groups below and retry.') ?>
        </div>

        <div class="card clearfix">
            <div class="card-header">
                <h3 class="card-title">
                    <?= gettext('Retry Group Assignment') ?>
                </h3>
            </div>

            <div class="card-body">
                <label for="groupIds">
                    <?= gettext('Groups') ?>:
                </label>

                <select
                    name="GroupIds[]"
                    id="groupIds"
                    class="form-select"
                    multiple
                    size="6">
                    <?php foreach ($availableGroups as $group) {
                        $groupId = (int) $group->getId();

                        if (!in_array($groupId, $selectedGroupIds, true)) {
                            continue;
                        }
                    ?>
                        <option value="<?= $groupId ?>" selected>
                            <?= InputUtils::escapeHTML($group->getName()) ?>
                        </option>
                    <?php } ?>
                </select>

                <div class="form-text">
                    <?= gettext('Select the groups you want to retry.') ?>
                </div>
            </div>
        </div>

        <div class="d-flex gap-2 mt-4">
            <button
                type="submit"
                name="GroupAssignmentRetrySubmit"
                value="1"
                class="btn btn-success">
                <?= gettext('Retry group assignments') ?>
            </button>

            <a
                href="<?= Person::getViewURIForId($iPersonID) ?>"
                class="btn btn-secondary">
                <?= gettext('Cancel') ?>
            </a>
        </div>
    </form>

<?php
    require_once __DIR__ . '/Include/Footer.php';
    exit;
}
?>
<form method="post" action="PersonEditor.php?PersonID=<?= $iPersonID ?><?= $isGroupAssignmentRetry ? '&GroupAssignmentRetry=1' : '' ?>" name="PersonEditor" id="personEditor">
    <?= CSRFUtils::getTokenInputField() ?>
    <?php if ($bErrorFlag) {
    ?>
        <div class="alert alert-danger alert-dismissable">
            <i class="fa-solid fa-ban"></i>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            <?= gettext('Invalid fields or selections. Changes not saved! Please correct and try again!') ?>
        </div>
    <?php
    } ?>
    <?php if ($isGroupAssignmentRetry) { ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <?= gettext('The person was saved, but one or more group assignments failed. The unsuccessful groups are selected below. Review them and save again to retry.') ?>
        </div>
    <?php } ?>
    <!-- Card 1: Name & Identity -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Name & Identity') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="Title"><?= gettext('Title') ?>:</label>
                    <input type="text" name="Title" id="Title"
                        value="<?= InputUtils::escapeAttribute(stripslashes($sTitle)) ?>"
                        class="form-control" placeholder="<?= gettext('Mr., Mrs., Dr.') ?>">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="FirstName"><?= gettext('First Name') ?>:</label>
                    <input type="text" name="FirstName" id="FirstName"
                        value="<?= InputUtils::escapeAttribute(stripslashes($sFirstName)) ?>"
                        class="form-control">
                    <?php if ($sFirstNameError) { ?>
                        <span class="text-danger small"><?= $sFirstNameError ?></span>
                    <?php } ?>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="MiddleName"><?= gettext('Middle') ?>:</label>
                    <input type="text" name="MiddleName" id="MiddleName"
                        value="<?= InputUtils::escapeAttribute(stripslashes($sMiddleName)) ?>"
                        class="form-control">
                    <?php if ($sMiddleNameError) { ?>
                        <span class="text-danger small"><?= $sMiddleNameError ?></span>
                    <?php } ?>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="LastName"><?= gettext('Last Name') ?>:</label>
                    <input type="text" name="LastName" id="LastName"
                        value="<?= InputUtils::escapeAttribute(stripslashes($sLastName)) ?>"
                        class="form-control">
                    <?php if ($sLastNameError) { ?>
                        <span class="text-danger small"><?= $sLastNameError ?></span>
                    <?php } ?>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="Suffix"><?= gettext('Suffix') ?>:</label>
                    <input type="text" name="Suffix" id="Suffix"
                        value="<?= InputUtils::escapeAttribute(stripslashes($sSuffix)) ?>"
                        placeholder="<?= gettext('Jr., Sr.') ?>" class="form-control">
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="Gender"><?= gettext('Gender') ?>:</label>
                    <select id="Gender" name="Gender" class="form-select">
                        <option value="0">-</option>
                        <option value="1" <?= $iGender === 1 ? 'selected' : '' ?>><?= gettext('M') ?></option>
                        <option value="2" <?= $iGender === 2 ? 'selected' : '' ?>><?= gettext('F') ?></option>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- Card 2: Birth & Family -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Birth & Family') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="BirthMonth"><?= gettext('Birth Month') ?>:</label>
                    <select id="BirthMonth" name="BirthMonth" class="form-select">
                        <option value="0" <?= $iBirthMonth === 0 ? 'selected' : '' ?>>-</option>
                        <option value="01" <?= $iBirthMonth === 1 ? 'selected' : '' ?>><?= gettext('Jan') ?></option>
                        <option value="02" <?= $iBirthMonth === 2 ? 'selected' : '' ?>><?= gettext('Feb') ?></option>
                        <option value="03" <?= $iBirthMonth === 3 ? 'selected' : '' ?>><?= gettext('Mar') ?></option>
                        <option value="04" <?= $iBirthMonth === 4 ? 'selected' : '' ?>><?= gettext('Apr') ?></option>
                        <option value="05" <?= $iBirthMonth === 5 ? 'selected' : '' ?>><?= gettext('May') ?></option>
                        <option value="06" <?= $iBirthMonth === 6 ? 'selected' : '' ?>><?= gettext('Jun') ?></option>
                        <option value="07" <?= $iBirthMonth === 7 ? 'selected' : '' ?>><?= gettext('Jul') ?></option>
                        <option value="08" <?= $iBirthMonth === 8 ? 'selected' : '' ?>><?= gettext('Aug') ?></option>
                        <option value="09" <?= $iBirthMonth === 9 ? 'selected' : '' ?>><?= gettext('Sep') ?></option>
                        <option value="10" <?= $iBirthMonth === 10 ? 'selected' : '' ?>><?= gettext('Oct') ?></option>
                        <option value="11" <?= $iBirthMonth === 11 ? 'selected' : '' ?>><?= gettext('Nov') ?></option>
                        <option value="12" <?= $iBirthMonth === 12 ? 'selected' : '' ?>><?= gettext('Dec') ?></option>
                    </select>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="BirthDay"><?= gettext('Day') ?>:</label>
                    <select id="BirthDay" name="BirthDay" class="form-select">
                        <option value="0">-</option>
                        <?php for ($x = 1; $x < 32; $x++) {
                            $sDay = $x < 10 ? '0' . $x : $x; ?>
                            <option value="<?= $sDay ?>" <?= $iBirthDay === $x ? 'selected' : '' ?>><?= $x ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="BirthYear"><?= gettext('Year') ?>:</label>
                    <input type="text" id="BirthYear" name="BirthYear" value="<?= $iBirthYear ?>"
                        maxlength="4" placeholder="YYYY" class="form-control">
                    <?php if ($sBirthYearError) { ?>
                        <span class="text-danger small"><?= $sBirthYearError ?></span>
                    <?php } ?>
                    <?php if ($sBirthDateError) { ?>
                        <span class="text-danger small"><?= $sBirthDateError ?></span>
                    <?php } ?>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="HideAge"><?= gettext('Hide Age') ?></label>
                    <div class="form-check mt-2">
                        <input type="checkbox" class="form-check-input" id="HideAge" name="HideAge" value="1" <?= $bHideAge ? 'checked' : '' ?>>
                    </div>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="familyId"><?= gettext('Family') ?>:</label>
                    <select name="Family" id="familyId" class="form-select">
                        <option value="0" selected><?= gettext('Unassigned') ?></option>
                        <option value="-1"><?= gettext('Create a new family (using last name)') ?></option>
                        <option value="" disabled>-----------------------</option>
                        <?php foreach ($families as $familyOption) {
                            $fam_ID = $familyOption->getId();
                            echo '<option value="' . $fam_ID . '"';
                            if ($iFamily === $fam_ID || $queryParamFamilyId === $fam_ID) {
                                echo ' selected';
                            }
                            echo '>' . InputUtils::escapeHTML($familyOption->getName()) . '&nbsp;' . InputUtils::escapeHTML(MiscUtils::formatAddressLine($familyOption->getAddress1(), $familyOption->getCity(), $familyOption->getState()));
                        } ?>
                    </select>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="FamilyRole"><?= gettext('Family Role') ?>:</label>
                    <select name="FamilyRole" id="FamilyRole" class="form-select">
                        <option value="0">-</option>
                        <option value="" disabled>-----------------------</option>
                        <?php foreach ($familyRoles as $role) {
                            echo '<option value="' . $role->getOptionId() . '"';
                            if ((int) $iFamilyRole === $role->getOptionId()) {
                                echo ' selected';
                            }
                            echo '>' . InputUtils::escapeHTML($role->getOptionName()) . '&nbsp;';
                        } ?>
                    </select>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="Grade"><?= gettext('Grade') ?>:</label>
                    <select name="Grade" id="Grade" class="form-select">
                        <option value="">-</option>
                        <?php foreach (GradeService::names() as $gradeId => $gradeName) { ?>
                            <option value="<?= (int) $gradeId ?>" <?= $iGrade === $gradeId ? ' selected' : '' ?>><?= InputUtils::escapeHTML($gradeName) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- Group Assignment -->
    <?php if (($isNewPerson || $isGroupAssignmentRetry) && $canManageGroups) { ?>
        <div class="card clearfix">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title">
                    <?= gettext('Group Assignment') ?>
                </h3>
            </div>

            <div class="card-body">
                <div class="mb-3">
                    <label for="groupIds">
                        <?= gettext('Groups') ?>:
                    </label>

                    <select
                        name="GroupIds[]"
                        id="groupIds"
                        class="form-select"
                        multiple>
                        <?php foreach ($availableGroups as $group) { ?>
                            <?php $groupId = (int) $group->getId(); ?>

                            <option
                                value="<?= $groupId ?>"
                                <?= in_array(
                                    $groupId,
                                    $selectedGroupIds,
                                    true
                                ) ? 'selected' : '' ?>>
                                <?= InputUtils::escapeHTML($group->getName()) ?>
                            </option>
                        <?php } ?>
                    </select>

                    <div class="form-text">
                        <?= gettext(
                            'Select one or more groups for this person.'
                        ) ?>
                    </div>
                </div>
            </div>
        </div>
    <?php } ?>

    <!-- Card 2: Address -->
    <?php
    // A family member uses the family's address. One who kept their own address from before
    // joining is mailed there, so staff always see it to correct or clear it; bHidePersonAddress
    // covers only people without a family.
    $bOwnAddressInFamily = $iFamily !== 0 && trim((string) $sAddress1) !== '';
    // A saved record keeps a blank state or country blank; only a new person starts on the defaults.
    $sDefaultState = $isNewPerson ? SystemConfig::getValue('sDefaultState') : '';
    $sDefaultCountry = $isNewPerson ? SystemConfig::getValue('sDefaultCountry') : '';
    if ($bOwnAddressInFamily || ($iFamily === 0 && !SystemConfig::getBooleanValue('bHidePersonAddress'))) { ?>
        <div class="card clearfix" id="person-editor-address-card">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Address') ?></h3>
            </div>
            <div class="card-body">
                <?php if ($bOwnAddressInFamily) { ?>
                    <p class="text-secondary" data-cy="own-address-in-family"><?= gettext("This person has their own address, which is used instead of the family's mailing address. Clear Address 1 and save to clear all own address fields and use the family's.") ?></p>
                <?php } ?>
                <div class="row">
                    <div class="mb-3 col-12 col-md-6">
                        <label for="Address1">
                            <?= $bFamilyAddress1 ? '<span class="text-danger">' : '' ?>
                            <?= gettext('Address') ?> 1:
                            <?= $bFamilyAddress1 ? '</span>' : '' ?>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                            <input type="text" name="Address1" id="Address1"
                                value="<?= InputUtils::escapeAttribute(stripslashes($sAddress1)) ?>"
                                maxlength="250" class="form-control">
                        </div>
                    </div>
                    <div class="mb-3 col-12 col-md-6">
                        <label for="Address2">
                            <?= $bFamilyAddress2 ? '<span class="text-danger">' : '' ?>
                            <?= gettext('Address') ?> 2:
                            <?= $bFamilyAddress2 ? '</span>' : '' ?>
                        </label>
                        <input type="text" name="Address2" id="Address2"
                            value="<?= InputUtils::escapeAttribute(stripslashes($sAddress2)) ?>"
                            maxlength="250" class="form-control">
                    </div>
                </div>
                <div class="row">
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="City">
                            <?= $bFamilyCity ? '<span class="text-danger">' : '' ?>
                            <?= gettext('City') ?>:
                            <?= $bFamilyCity ? '</span>' : '' ?>
                        </label>
                        <input type="text" name="City" id="City"
                            value="<?= InputUtils::escapeAttribute(stripslashes($sCity)) ?>"
                            class="form-control">
                    </div>
                    <div id="stateOptionDiv" class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="State">
                            <?= $bFamilyState ? '<span class="text-danger">' : '' ?>
                            <?= gettext('State') ?>:
                            <?= $bFamilyState ? '</span>' : '' ?>
                        </label>
                        <select id="State" name="State" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($sState) ?>" data-system-default="<?= InputUtils::escapeAttribute($sDefaultState) ?>">
                        </select>
                    </div>
                    <div id="stateInputDiv" class="mb-3 col-12 col-sm-6 col-md-3 d-none">
                        <label for="StateTextbox"><?= gettext('State (Other)') ?>:</label>
                        <input type="text" name="StateTextbox" id="StateTextbox"
                            value="<?= InputUtils::escapeAttribute(stripslashes($sState)) ?>"
                            maxlength="30" class="form-control">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-2">
                        <label for="Zip">
                            <?= $bFamilyZip ? '<span class="text-danger">' : '' ?>
                            <?= gettext('ZIP Code') ?>:
                            <?= $bFamilyZip ? '</span>' : '' ?>
                        </label>
                        <input type="text" name="Zip" id="Zip" class="form-control<?= SystemConfig::getBooleanValue('bForceUppercaseZip') ? ' text-uppercase' : '' ?>"
                            value="<?= InputUtils::escapeAttribute(stripslashes($sZip)) ?>"
                            maxlength="10">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="Country">
                            <?= $bFamilyCountry ? '<span class="text-danger">' : '' ?>
                            <?= gettext('Country') ?>:
                            <?= $bFamilyCountry ? '</span>' : '' ?>
                        </label>
                        <select id="Country" name="Country" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($sCountry) ?>" data-system-default="<?= InputUtils::escapeAttribute($sDefaultCountry) ?>">
                        </select>
                    </div>
                </div>
            </div>
        </div>
    <?php } else { // Hidden fields when address is hidden
        $sHiddenCity = $isNewPerson ? '' : $sCity;
        $sHiddenState = $isNewPerson ? '' : $sState;
        $sHiddenZip = $isNewPerson ? '' : $sZip;
        $sHiddenCountry = $isNewPerson ? '' : $sCountry;
    ?>
        <input type="hidden" name="Address1" value="<?= InputUtils::escapeAttribute(stripslashes($sAddress1)) ?>">
        <input type="hidden" name="Address2" value="<?= InputUtils::escapeAttribute(stripslashes($sAddress2)) ?>">
        <input type="hidden" name="City" value="<?= InputUtils::escapeAttribute(stripslashes($sHiddenCity)) ?>">
        <input type="hidden" name="State" value="<?= InputUtils::escapeAttribute(stripslashes($sHiddenState)) ?>">
        <input type="hidden" name="StateTextbox" value="<?= InputUtils::escapeAttribute(stripslashes($sHiddenState)) ?>">
        <input type="hidden" name="Zip" value="<?= InputUtils::escapeAttribute(stripslashes($sHiddenZip)) ?>">
        <input type="hidden" name="Country" value="<?= InputUtils::escapeAttribute(stripslashes($sHiddenCountry)) ?>">
    <?php } ?>

    <!-- Card 3: Contact Information -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Contact Information') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <!-- Phones Column -->
                <div class="col-12 col-md-6">
                    <div class="mb-3">
                        <label for="HomePhone">
                            <?php
                            if ($bFamilyHomePhone) {
                                echo '<span class="text-danger">' . gettext('Home Phone') . ':</span>';
                            } else {
                                echo gettext('Home Phone') . ':';
                            }
                            ?>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-house"></i></span>
                            <input type="tel" name="HomePhone" id="HomePhone"
                                value="<?= InputUtils::escapeAttribute(stripslashes($sHomePhone)) ?>"
                                maxlength="30" class="form-control"
                                data-phone-mask='{"mask":"<?= InputUtils::escapeAttribute(SystemConfig::getValue('sPhoneFormat')) ?>"}'>
                            <span class="input-group-text gap-2">
                                <input class="form-check-input mt-0" type="checkbox" id="NoFormat_HomePhone" name="NoFormat_HomePhone" value="1" <?= $bNoFormat_HomePhone ? 'checked' : '' ?>>
                                <label class="form-check-label" for="NoFormat_HomePhone"><?= gettext('No format') ?></label>
                            </span>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="CellPhone">
                            <?php
                            if ($bFamilyCellPhone) {
                                echo '<span class="text-danger">' . gettext('Mobile Phone') . ':</span>';
                            } else {
                                echo gettext('Mobile Phone') . ':';
                            }
                            ?>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-mobile-screen"></i></span>
                            <input type="tel" name="CellPhone" id="CellPhone"
                                value="<?= InputUtils::escapeAttribute(stripslashes($sCellPhone)) ?>"
                                maxlength="30" class="form-control"
                                data-phone-mask='{"mask":"<?= InputUtils::escapeAttribute(SystemConfig::getValue('sPhoneFormatCell')) ?>"}'>
                            <span class="input-group-text gap-2">
                                <input class="form-check-input mt-0" type="checkbox" id="NoFormat_CellPhone" name="NoFormat_CellPhone" value="1" <?= $bNoFormat_CellPhone ? 'checked' : '' ?>>
                                <label class="form-check-label" for="NoFormat_CellPhone"><?= gettext('No format') ?></label>
                            </span>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="WorkPhone">
                            <?php
                            if ($bFamilyWorkPhone) {
                                echo '<span class="text-danger">' . gettext('Work Phone') . ':</span>';
                            } else {
                                echo gettext('Work Phone') . ':';
                            }
                            ?>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-building"></i></span>
                            <input type="tel" name="WorkPhone" id="WorkPhone"
                                value="<?= InputUtils::escapeAttribute(stripslashes($sWorkPhone)) ?>"
                                maxlength="30" class="form-control"
                                data-phone-mask='{"mask":"<?= InputUtils::escapeAttribute(SystemConfig::getValue('sPhoneFormatWithExt')) ?>"}'>
                            <span class="input-group-text gap-2">
                                <input class="form-check-input mt-0" type="checkbox" id="NoFormat_WorkPhone" name="NoFormat_WorkPhone" value="1" <?= $bNoFormat_WorkPhone ? 'checked' : '' ?>>
                                <label class="form-check-label" for="NoFormat_WorkPhone"><?= gettext('No format') ?></label>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Emails Column -->
                <div class="col-12 col-md-6">
                    <div class="mb-3">
                        <label for="Email"><?= gettext('Email') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-at"></i></span>
                            <input type="email" name="Email" id="Email"
                                value="<?= InputUtils::escapeAttribute(stripslashes($sEmail)) ?>"
                                maxlength="100" class="form-control" <?= $bEmailLocked ? ' readonly aria-describedby="EmailHint"' : ($sEmailHint !== '' ? ' aria-describedby="EmailHint"' : '') ?>>
                        </div>
                        <?php if ($sEmailHint !== '') { ?>
                            <div class="form-text" id="EmailHint"><?= InputUtils::escapeHTML($sEmailHint) ?></div>
                        <?php } ?>
                        <?php if ($sEmailError) { ?>
                            <span class="text-danger small"><?= $sEmailError ?></span>
                        <?php } ?>
                    </div>
                    <div class="mb-3">
                        <label for="WorkEmail"><?= gettext('Work / Other Email') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-briefcase"></i></span>
                            <input type="email" name="WorkEmail" id="WorkEmail"
                                value="<?= InputUtils::escapeAttribute($sWorkEmail) ?>"
                                maxlength="100" class="form-control">
                        </div>
                        <?php if ($sWorkEmailError) { ?>
                            <span class="text-danger small"><?= $sWorkEmailError ?></span>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Card 4: Social Media -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Social Media') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="Facebook">Facebook:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-brands fa-facebook"></i></span>
                        <input type="text" name="Facebook" id="Facebook"
                            value="<?= InputUtils::escapeAttribute($sFacebook) ?>"
                            maxlength="50" class="form-control">
                    </div>
                    <?php if ($sFacebookError) { ?>
                        <span class="text-danger small"><?= $sFacebookError ?></span>
                    <?php } ?>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="Twitter">X:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-brands fa-x-twitter"></i></span>
                        <input type="text" name="Twitter" id="Twitter"
                            value="<?= InputUtils::escapeAttribute($sTwitter) ?>"
                            maxlength="50" class="form-control">
                    </div>
                    <?php if ($sTwitterError) { ?>
                        <span class="text-danger small"><?= $sTwitterError ?></span>
                    <?php } ?>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="LinkedIn">LinkedIn:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-brands fa-linkedin"></i></span>
                        <input type="text" name="LinkedIn" id="LinkedIn"
                            value="<?= InputUtils::escapeAttribute($sLinkedIn) ?>"
                            maxlength="50" class="form-control">
                    </div>
                    <?php if ($sLinkedInError) { ?>
                        <span class="text-danger small"><?= $sLinkedInError ?></span>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Card 5: Church Membership -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Church Membership') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="Classification"><?= gettext('Classification') ?>:</label>
                    <select id="Classification" name="Classification" class="form-select">
                        <option value="0">-</option>
                        <option value="" disabled>-----------------------</option>
                        <?php foreach ($classifications as $classification) {
                            echo '<option value="' . $classification->getOptionId() . '"';
                            if ((int) $iClassification === $classification->getOptionId()) {
                                echo ' selected';
                            }
                            echo '>' . InputUtils::escapeHTML($classification->getOptionName()) . '&nbsp;';
                        }
                        ?>
                    </select>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="MembershipDate"><?= gettext('Membership Date') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-calendar"></i></span>
                        <input type="text" name="MembershipDate" id="MembershipDate" class="form-control date-picker"
                            value="<?= htmlspecialchars(DateTimeUtils::formatForDatePicker($dMembershipDate), ENT_QUOTES, 'UTF-8') ?>" maxlength="10"
                            placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerFormat()) ?>">
                    </div>
                    <?php if ($sMembershipDateError) { ?>
                        <span class="text-danger small"><?= $sMembershipDateError ?></span>
                    <?php } ?>
                </div>
                <?php if (!SystemConfig::getBooleanValue('bHideFriendDate')) { ?>
                    <div class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="FriendDate"><?= gettext('Friend Date') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-handshake"></i></span>
                            <input type="text" name="FriendDate" id="FriendDate" class="form-control date-picker"
                                value="<?= htmlspecialchars(DateTimeUtils::formatForDatePicker($dFriendDate), ENT_QUOTES, 'UTF-8') ?>" maxlength="10"
                                placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerFormat()) ?>">
                        </div>
                        <?php if ($sFriendDateError) { ?>
                            <span class="text-danger small"><?= $sFriendDateError ?></span>
                        <?php } ?>
                    </div>
                <?php } ?>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label class="form-label d-block"><?= gettext('Deceased') ?></label>
                    <div class="form-check mt-2">
                        <input type="checkbox" class="form-check-input" id="IsDeceased" name="IsDeceased"
                            value="1" <?= $bIsDeceased ? 'checked' : '' ?>>
                        <label class="form-check-label" for="IsDeceased"><?= gettext('This person is deceased.') ?></label>
                    </div>
                    <div class="input-group mt-2" id="DeceasedDateGroup" <?= $bIsDeceased ? '' : 'style="display:none"' ?>>
                        <span class="input-group-text"><i class="fa-solid fa-cross"></i></span>
                        <input type="text" name="DateDeceased" id="DateDeceased" class="form-control date-picker"
                            value="<?= htmlspecialchars(DateTimeUtils::formatForDatePicker($dDateDeceased), ENT_QUOTES, 'UTF-8') ?>" maxlength="10"
                            placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerFormat()) ?>">
                    </div>
                    <?php if ($sDateDeceasedError) { ?>
                        <span class="text-danger small"><?= $sDateDeceasedError ?></span>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>
    <?php if ($numCustomFields > 0) { ?>
        <div class="card clearfix">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Custom Fields') ?></h3>
            </div>
            <div class="card-body">
                <?php
                $customPhoneFields = [];
                foreach ($customFields as $customField) {
                    $custom_Field = $customField->getId();
                    $custom_Name = $customField->getName();
                    $type_ID = $customField->getTypeId();
                    $custom_Special = $customField->getSpecial();
                    if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
                        echo '<div class="row"><div class="mb-3 col-12 col-md-6"><label for="' . InputUtils::escapeAttribute($custom_Field) . '">' . InputUtils::escapeHTML($custom_Name) . '</label>';

                        if (array_key_exists($custom_Field, $aCustomData)) {
                            $currentFieldData = trim($aCustomData[$custom_Field]);
                        } else {
                            $currentFieldData = '';
                        }

                        if ($type_ID == 11) {
                            $custom_Special = null;
                            $customPhoneFields[] = ['checkboxName' => $custom_Field . 'noformat', 'inputName' => $custom_Field];
                        }

                        CustomFieldUtils::renderForm($type_ID, $custom_Field, $currentFieldData, $custom_Special, !isset($_POST['PersonSubmit']));
                        if (isset($aCustomErrors[$custom_Field]) && !empty($aCustomErrors[$custom_Field])) {
                            echo '<span class="text-danger small">' . $aCustomErrors[$custom_Field] . '</span>';
                        }
                        echo '</div></div>';
                    }
                }
                ?>
            </div>
        </div>
    <?php } ?>
    <!-- External ID -->
    <div class="card clearfix mt-3" id="external-id-card">
        <div class="card-body">
            <div class="row">
                <div class="col-12 col-sm-6 col-md-4">
                    <label for="ExternalID"><?= gettext('External ID') ?>:</label>
                    <input type="text" name="ExternalID" id="ExternalID" class="form-control"
                        value="<?= InputUtils::escapeAttribute($sExternalId) ?>" maxlength="<?= Person::EXTERNAL_ID_MAX_LENGTH ?>">
                    <?php if ($sExternalIdError !== '') { ?>
                        <span class="text-danger small" id="ExternalIDError"><?= InputUtils::escapeHTML($sExternalIdError) ?></span>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Form submit buttons -->
    <div class="d-flex gap-2 mt-4">
        <!-- Primary action: Save (green) -->
        <button type="submit" name="PersonSubmit" class="btn btn-success flex-grow-1">
            <i class="fa-solid fa-check me-2"></i><?= gettext('Save') ?>
        </button>
        <!-- Secondary action: Save and Add (blue) -->
        <?php if (AuthenticationManager::getCurrentUser()->isAddRecordsEnabled()) { ?>
            <button type="submit" name="PersonSubmitAndAdd" class="btn btn-info flex-grow-1">
                <i class="fa-solid fa-user-plus me-2"></i><?= gettext('Save and Add') ?>
            </button>
        <?php } ?>
        <!-- Tertiary action: Cancel (gray) -->
        <?php if ($iPersonID > 0) { ?>
            <a href="<?= Person::getViewURIForId($iPersonID) ?>" class="btn btn-secondary">
                <i class="fa-solid fa-xmark me-2"></i><?= gettext('Cancel') ?>
            </a>
        <?php } else { ?>
            <a href="people/list" class="btn btn-secondary">
                <i class="fa-solid fa-xmark me-2"></i><?= gettext('Cancel') ?>
            </a>
        <?php } ?>
    </div>
</form>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    $(function() {
        // Initialize phone mask toggles FIRST, before applying masks globally
        // This ensures phone fields with"No format" checked don't get masked
        var phoneFields = [{
                checkboxName: 'NoFormat_HomePhone',
                inputName: 'HomePhone'
            },
            {
                checkboxName: 'NoFormat_WorkPhone',
                inputName: 'WorkPhone'
            },
            {
                checkboxName: 'NoFormat_CellPhone',
                inputName: 'CellPhone'
            }
        ];

        <?php if (!empty($customPhoneFields)) { ?>
            phoneFields = phoneFields.concat(<?= InputUtils::jsonEncodeForScript($customPhoneFields) ?>);
        <?php } ?>
        window.CRM.formUtils.initializePhoneMaskToggles(phoneFields);

        // Apply inputmask to non-phone fields (fields with data-mask but no"No format" checkbox)
        $("[data-mask]").inputmask();

        var famEl = document.getElementById("familyId");
        if (famEl && !famEl.tomselect) new TomSelect(famEl);
    });
</script>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/dropdown-manager.min.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/js/PersonEditor.js') ?>"></script>

<?php
require_once __DIR__ . '/Include/Footer.php';
