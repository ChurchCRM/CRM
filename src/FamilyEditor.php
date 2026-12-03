<?php

require_once __DIR__ . '/Include/Config.php';
require_once __DIR__ . '/Include/PageInit.php';

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\data\Countries;
use ChurchCRM\data\States;
use ChurchCRM\dto\Classification;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\RecordProperty;
use ChurchCRM\Service\FamilyStatusService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\FamilyService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\view\PageHeader;
use ChurchCRM\Utils\AddressDefaults;
use ChurchCRM\Service\CustomFieldService;

$sPageTitle = gettext('Family Editor');
$sPageSubtitle = gettext('Create and edit family information and relationships');

$iFamilyID = -1;
$family = null;

// Get the FamilyID from the querystring
if (array_key_exists('FamilyID', $_GET)) {
    $iFamilyID = InputUtils::legacyFilterInput($_GET['FamilyID'], 'int');
}

// Security: User must have Add or Edit Records permission to use this form in those manners
// Clean error handling: (such as somebody typing an incorrect URL ?PersonID= manually)
if ($iFamilyID > 0) {
    if (!AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()) {
        RedirectUtils::securityRedirect('EditRecords');
    }

    $family = FamilyQuery::create()->findOneById($iFamilyID);
    if ($family === null) {
        DashboardLandingService::redirect();
    }
} elseif (!AuthenticationManager::getCurrentUser()->isAddRecordsEnabled()) {
    RedirectUtils::securityRedirect('AddRecords');
}

$customFields = FamilyCustomMasterQuery::create()->orderByOrder()->find();
$numCustomFields = count($customFields);

$customFieldService = new CustomFieldService();

$bErrorFlag = false;
$sNameError = '';
$sWeddingDateError = '';
$sSecondAddressError = '';
$sExternalIdError = '';

$sName = '';
$sExternalId = '';

$UpdateBirthYear = 0;

$aFirstNameError = [];
$aBirthDateError = [];
$aperFlags = [];

//Is this the second pass?
if (isset($_POST['FamilySubmit']) || isset($_POST['FamilySubmitAndAdd'])) {
    if (!CSRFUtils::verifyRequest($_POST)) {
        http_response_code(403);
        exit;
    }
    //Assign everything locally
    $sName = InputUtils::sanitizeText($_POST['Name']);
    $sExternalId = InputUtils::sanitizeText($_POST['ExternalID'] ?? '');
    // Strip commas out of address fields because they are problematic when
    // exporting addresses to CSV file
    $sAddress1 = str_replace(',', '', InputUtils::sanitizeText($_POST['Address1']));
    $sAddress2 = str_replace(',', '', InputUtils::sanitizeText($_POST['Address2']));
    $sCity = InputUtils::sanitizeText($_POST['City']);
    $sZip = InputUtils::sanitizeText($_POST['Zip']);

    if (SystemConfig::getBooleanValue('bForceUppercaseZip')) {
        $sZip = strtoupper($sZip);
    }

    $sCountry = InputUtils::sanitizeText($_POST['Country']);
    $iFamilyMemberRows = filter_var($_POST['FamCount'] ?? null, FILTER_VALIDATE_INT);
    if ($iFamilyMemberRows === false || $iFamilyMemberRows < 0 || $iFamilyMemberRows > 500) {
        http_response_code(400);
        exit;
    }

    $members = [];
    if ($iFamilyID > 0) {
        $personIds = [];
        for ($row = 1; $row <= $iFamilyMemberRows; $row++) {
            $personIds[] = (int) ($_POST['PersonID' . $row] ?? 0);
        }
        try {
            $members = (new FamilyService())->getMembersForUpdate((int) $iFamilyID, $personIds);
        } catch (InvalidArgumentException) {
            http_response_code(400);
            exit;
        }
    }

    $sState = InputUtils::sanitizeText($_POST[$_POST['stateType'] === 'dropDown' ? 'State' : 'StateTextbox']);

    // Optional second address (#9743). Same handling as the primary address:
    // commas stripped from the street lines (they break the CSV export) and the
    // zip uppercased when the installation asks for it.
    $sSecondAddress1 = str_replace(',', '', InputUtils::sanitizeText($_POST['SecondAddress1'] ?? ''));
    $sSecondAddress2 = str_replace(',', '', InputUtils::sanitizeText($_POST['SecondAddress2'] ?? ''));
    $sSecondCity = InputUtils::sanitizeText($_POST['SecondCity'] ?? '');
    $sSecondZip = InputUtils::sanitizeText($_POST['SecondZip'] ?? '');

    if (SystemConfig::getBooleanValue('bForceUppercaseZip')) {
        $sSecondZip = strtoupper($sSecondZip);
    }

    $sSecondCountry = InputUtils::sanitizeText($_POST['SecondCountry'] ?? '');
    $sSecondState = InputUtils::sanitizeText(
        ($_POST['secondStateType'] ?? '') === 'dropDown'
            ? ($_POST['SecondState'] ?? '')
            : ($_POST['SecondStateTextbox'] ?? '')
    );
    $bSecondIsMailing = isset($_POST['SecondIsMailing']);

    // The second Country/State widgets are plain <select> elements with no blank
    // option, so they always post a value. Treat a block with neither a street
    // line nor a city as "no second address" and store it empty, rather than
    // stamping every family with the first country in the list.
    if (strlen(trim($sSecondAddress1)) < 1 && strlen(trim($sSecondCity)) < 1) {
        $sSecondAddress2 = '';
        $sSecondState = '';
        $sSecondZip = '';
        $sSecondCountry = '';
    }

    $sHomePhone = InputUtils::sanitizeText($_POST['HomePhone']);
    $bSendNewsLetter = isset($_POST['SendNewsLetter']);

    $nLatitude = 0.0;
    $nLongitude = 0.0;
    if (array_key_exists('Latitude', $_POST)) {
        $nLatitude = InputUtils::legacyFilterInput($_POST['Latitude'], 'float');
    }
    if (array_key_exists('Longitude', $_POST)) {
        $nLongitude = InputUtils::legacyFilterInput($_POST['Longitude'], 'float');
    }

    if (!is_numeric($nLatitude)) {
        $nLatitude = null;
    }

    if (!is_numeric($nLongitude)) {
        $nLongitude = null;
    }

    $nEnvelope = (int) ($family?->getEnvelope() ?? 0);
    if (array_key_exists('Envelope', $_POST)) {
        $nEnvelope = (int) InputUtils::filterInt($_POST['Envelope']);
    }

    $iPropertyID = 0;
    if (array_key_exists('PropertyID', $_POST)) {
        $iPropertyID = InputUtils::legacyFilterInput($_POST['PropertyID'], 'int');
    }
    $dWeddingDate = InputUtils::sanitizeText($_POST['WeddingDate'] ?? '');

    $bNoFormat_HomePhone = isset($_POST['NoFormat_HomePhone']);

    //Loop through the Family Member 'quick entry' form fields
    for ($iCount = 1; $iCount <= $iFamilyMemberRows; $iCount++) {
        // Assign everything to arrays
        $aFirstNames[$iCount] = InputUtils::sanitizeText($_POST["FirstName$iCount"]);
        $aMiddleNames[$iCount] = InputUtils::sanitizeText($_POST["MiddleName$iCount"]);
        $aLastNames[$iCount] = InputUtils::sanitizeText($_POST["LastName$iCount"]);
        $aSuffix[$iCount] = InputUtils::sanitizeText($_POST["Suffix$iCount"]);
        $aRoles[$iCount] = InputUtils::legacyFilterInput($_POST["Role$iCount"], 'int');
        $aGenders[$iCount] = InputUtils::legacyFilterInput($_POST["Gender$iCount"], 'int');
        $aBirthDays[$iCount] = InputUtils::legacyFilterInput($_POST["BirthDay$iCount"], 'int');
        $aBirthMonths[$iCount] = InputUtils::legacyFilterInput($_POST["BirthMonth$iCount"], 'int');
        $aBirthYears[$iCount] = InputUtils::legacyFilterInput($_POST["BirthYear$iCount"], 'int');
        $aClassification[$iCount] = InputUtils::legacyFilterInput($_POST["Classification$iCount"], 'int');
        $aGrades[$iCount] = GradeService::resolve($_POST["Grade$iCount"] ?? null);
        $aPersonIDs[$iCount] = InputUtils::legacyFilterInput($_POST["PersonID$iCount"], 'int');
        $aUpdateBirthYear[$iCount] = InputUtils::legacyFilterInput($_POST['UpdateBirthYear'], 'int');

        // Make sure first names were entered if editing existing family
        if ($iFamilyID > 0) {
            if (strlen($aFirstNames[$iCount]) === 0) {
                $aFirstNameError[$iCount] = gettext('First name must be entered');
                $bErrorFlag = true;
            }
        }

        // Validate any family member birthdays
        if ($aBirthMonths[$iCount] > 0 xor $aBirthDays[$iCount] > 0) {
            $aBirthDateError[$iCount] = gettext('Invalid Birth Date: Missing birth month or day.');
            $bErrorFlag = true;
        } elseif (strlen($aBirthYears[$iCount]) > 0 && $aBirthMonths[$iCount] === 0 && $aBirthDays[$iCount] === 0) {
            $aBirthDateError[$iCount] = gettext('Invalid Birth Date: Missing birth month and day.');
            $bErrorFlag = true;
        } elseif (strlen($aFirstNames[$iCount]) > 0 && strlen($aBirthYears[$iCount]) > 0) {
            if ($aBirthYears[$iCount] < 0) {
                $aBirthDateError[$iCount] = gettext('Invalid Year');
                $bErrorFlag = true;
            } elseif ($aBirthMonths[$iCount] > 0 && $aBirthDays[$iCount] > 0) {
                if (!checkdate($aBirthMonths[$iCount], $aBirthDays[$iCount], $aBirthYears[$iCount])) {
                    $aBirthDateError[$iCount] = gettext('Invalid Birth Date.');
                    $bErrorFlag = true;
                }
            }
        }
    }

    //Did they enter a name?
    if (strlen($sName) < 1) {
        $sNameError = gettext('You must enter a name');
        $bErrorFlag = true;
    }

    // External Family ID is stored as text so "007" and "0" are kept as typed.
    if (!Family::externalIdFits($sExternalId)) {
        $sExternalIdError = sprintf(
            gettext('External Family ID can be at most %d characters. This one has %d.'),
            Family::EXTERNAL_ID_MAX_LENGTH,
            mb_strlen($sExternalId, 'UTF-8')
        );
        $bErrorFlag = true;
    }

    // The "this is the mailing address" flag needs an address to send mail to (#9743).
    if ($bSecondIsMailing && strlen(trim($sSecondAddress1)) < 1 && strlen(trim($sSecondCity)) < 1) {
        $sSecondAddressError = '<span class="text-danger">'
            . gettext('Enter a second address before marking it as the mailing address') . '</span>';
        $bErrorFlag = true;
    }

    // Validate Wedding Date if one was entered
    $dateString = DateTimeUtils::parseAndValidate($dWeddingDate, 'past');
    if (strlen($dWeddingDate) > 0 && $dateString === false) {
        $sWeddingDateError = '<span class="text-danger">'
            . gettext('Not a valid Wedding Date') . '</span>';
        $bErrorFlag = true;
    } else {
        $dWeddingDate = $dateString;
    }

    // Validate all the custom fields
    $aCustomData = [];
    foreach ($customFields as $customField) {
        $fieldId = $customField->getField();
        if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
            $currentFieldData = CustomFieldUtils::cleanInput($_POST[$fieldId] ?? '');

            $bErrorFlag |= !CustomFieldUtils::validate($customField->getTypeId(), $currentFieldData, $fieldId, $aCustomErrors);

            $aCustomData[$fieldId] = $currentFieldData;
        }
    }

    //If no errors, then let's update...
    if (!$bErrorFlag) {
        //Write the base SQL depending on the Action
        $bSendNewsLetterString = $bSendNewsLetter ? 'TRUE' : 'FALSE';

        $family = new Family();
        if ($iFamilyID >= 1) {
            $family = FamilyQuery::create()->findPk($iFamilyID);
            $family
                ->setDateLastEdited(date('YmdHis'))
                ->setEditedBy(AuthenticationManager::getCurrentUser()->getId());
        } else {
            $family
                ->setDateEntered(date('YmdHis'))
                ->setEnteredBy(AuthenticationManager::getCurrentUser()->getId());
        }
        $family
            ->setName($sName)
            ->setAddress1($sAddress1)
            ->setAddress2($sAddress2)
            ->setCity($sCity)
            ->setState(States::keepStoredIfSame($sCountry, $family->getState(), $sState))
            ->setZip($sZip)
            ->setCountry(Countries::keepStoredIfSame($family->getCountry(), $sCountry))
            ->setSecondAddress1($sSecondAddress1)
            ->setSecondAddress2($sSecondAddress2)
            ->setSecondCity($sSecondCity)
            ->setSecondState(States::keepStoredIfSame($sSecondCountry, $family->getSecondState(), $sSecondState))
            ->setSecondZip($sSecondZip)
            ->setSecondCountry(Countries::keepStoredIfSame($family->getSecondCountry(), $sSecondCountry))
            ->setSecondIsMailing($bSecondIsMailing)
            ->setHomePhone($sHomePhone)
            ->setSendNewsletter($bSendNewsLetterString)
            ->setEnvelope(AuthenticationManager::getCurrentUser()->isFinanceEnabled() ? $nEnvelope : ($family->getEnvelope() ?? 0))
            ->setWeddingdate($dWeddingDate)
            ->setLatitude($nLatitude)
            ->setLongitude($nLongitude)
            ->setExternalId($sExternalId !== '' ? $sExternalId : null);

        // Capture address-changed flag BEFORE save() clears isColumnModified() flags
        $addressChanged = $family->isColumnModified(FamilyTableMap::COL_FAM_ADDRESS1)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_ADDRESS2)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_CITY)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_STATE)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_ZIP)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_COUNTRY);

        $family->save();
        $family->reload();

        // Auto-geocode family if address was modified (use pre-save flag — isColumnModified is cleared after save)
        if ($addressChanged && empty($family->getLatitude())) {
            $familyService = new FamilyService();
            $familyService->autoGeocodeFamily($family);
        }

        //If the user added a new record, we need to key back to the route to the FamilyView page
        if ($iFamilyID < 1) {
            $iFamilyID = $family->getId();
            $customFieldService->ensureFamilyRow($iFamilyID);

            // Add property if assigned
            if ($iPropertyID) {
                (new RecordProperty())
                    ->setPropertyId((int) $iPropertyID)
                    ->setRecordId((int) $iFamilyID)
                    ->setPropertyValue('')
                    ->save();
            }

            //Run through the family member arrays...
            for ($iCount = 1; $iCount <= $iFamilyMemberRows; $iCount++) {
                if (strlen($aFirstNames[$iCount]) > 0) {
                    if (strlen($aBirthYears[$iCount]) < 4) {
                        $aBirthYears[$iCount] = 'NULL';
                    }

                    //If no last name is entered for a member, use the family name.
                    $sLastNameToEnter = strlen($aLastNames[$iCount]) && $aLastNames[$iCount] != $sName
                        ? $aLastNames[$iCount]
                        : $sName;

                    $person = new Person();
                    $person
                        ->setFirstName($aFirstNames[$iCount])
                        ->setMiddleName($aMiddleNames[$iCount])
                        ->setLastName($sLastNameToEnter)
                        ->setSuffix($aSuffix[$iCount])
                        ->setFamId($iFamilyID)
                        ->setFmrId($aRoles[$iCount])
                        ->setDateEntered(date('YmdHis'))
                        ->setEnteredBy(AuthenticationManager::getCurrentUser()->getId())
                        ->setGender($aGenders[$iCount])
                        ->setBirthDay($aBirthDays[$iCount])
                        ->setBirthMonth($aBirthMonths[$iCount])
                        ->setBirthYear($aBirthYears[$iCount])
                        ->setClsId($aClassification[$iCount])
                        ->setGradeId($aGrades[$iCount]);
                    $person->save();
                    $person->reload();
                    $personCustom = new PersonCustom();
                    $personCustom->setPerId($person->getId());
                    $personCustom->save();
                }
            }
            $family = FamilyQuery::create()->findPk($iFamilyID);
            $family->updateLanLng();
        } else {
            $familyStatus = new FamilyStatusService();
            $changedMembers = [];
            for ($iCount = 1; $iCount <= $iFamilyMemberRows; $iCount++) {
                if (strlen($aFirstNames[$iCount]) > 0) {
                    if (strlen($aBirthYears[$iCount]) < 4) {
                        $aBirthYears[$iCount] = 'NULL';
                    }

                    //If no last name is entered for a member, use the family name.
                    $sLastNameToEnter = strlen($aLastNames[$iCount]) && $aLastNames[$iCount] != $sName
                        ? $aLastNames[$iCount]
                        : $sName;
                    $person = $members[(int) $aPersonIDs[$iCount]];
                    $wasActiveMember = $familyStatus->isActiveMember($person);
                    $person
                        ->setFirstName($aFirstNames[$iCount])
                        ->setMiddleName($aMiddleNames[$iCount])
                        ->setLastName($aLastNames[$iCount])
                        ->setSuffix($aSuffix[$iCount])
                        ->setGender($aGenders[$iCount])
                        ->setFmrId($aRoles[$iCount])
                        ->setBirthMonth($aBirthMonths[$iCount])
                        ->setBirthDay($aBirthDays[$iCount])
                        ->setClsId($aClassification[$iCount])
                        ->setGradeId($aGrades[$iCount])
                        ->setDateLastEdited(date('YmdHis'))
                        ->setEditedBy(AuthenticationManager::getCurrentUser()->getId());
                    if ($aUpdateBirthYear[$iCount] & 1) {
                        $person->setBirthYear($aBirthYears[$iCount]);
                    }
                    $person->save();
                    $changedMembers[] = [$person, $wasActiveMember];
                }
            }

            // Reactivations first, so a swap of who is active leaves the family active.
            usort($changedMembers, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            $familyMessages = [];
            foreach ($changedMembers as [$member, $wasActiveMember]) {
                $familyMessages[] = $familyStatus->followMember($member, $wasActiveMember, AuthenticationManager::getCurrentUser()->getId());
            }
            $familyMessages = array_unique(array_filter($familyMessages));
            if ($familyMessages !== []) {
                FlashService::set(InputUtils::escapeHTML(implode(' ', $familyMessages)), 'warning');
            }

            $family = FamilyQuery::create()->findPk($iFamilyID);
            $family->updateLanLng();
        }

        // Update the custom family fields.
        if ($numCustomFields > 0) {
            try {
                $customFieldService->saveFamilyValues((int) $iFamilyID, $aCustomData);
            } catch (InvalidArgumentException $e) {
                FlashService::set(InputUtils::escapeHTML($e->getMessage()), 'danger');
                RedirectUtils::redirect($iFamilyID > 0 ? 'FamilyEditor.php?FamilyID=' . $iFamilyID : 'FamilyEditor.php');
            }
        }

        //Which submit button did they press?
        if (isset($_POST['FamilySubmit'])) {
            //Send to the view of this person
            RedirectUtils::redirect("people/family/$iFamilyID");
        } else {
            //Reload to editor to add another record
            RedirectUtils::redirect('FamilyEditor.php');
        }
    }
} else {
    //FirstPass
    //Are we editing or adding?
    if ($family) {
        //Editing....
        //Get the information on this family
        $iFamilyID = $family->getId();
        $fam_Envelope = $family->getEnvelope() ?? '';
        $sName = $family->getName();
        $sExternalId = $family->getExternalId() ?? '';
        $sAddress1 = $family->getAddress1();
        $sAddress2 = $family->getAddress2();
        $sCity = $family->getCity();
        $sState = $family->getState();
        $sZip = $family->getZip();
        $sCountry = $family->getCountry();
        $sSecondAddress1 = $family->getSecondAddress1();
        $sSecondAddress2 = $family->getSecondAddress2();
        $sSecondCity = $family->getSecondCity();
        $sSecondState = $family->getSecondState();
        $sSecondZip = $family->getSecondZip();
        $sSecondCountry = $family->getSecondCountry();
        $bSecondIsMailing = (bool) $family->getSecondIsMailing();
        $sHomePhone = $family->getHomePhone();
        $bSendNewsLetter = $family->getSendNewsletter() === 'TRUE';
        $dWeddingDate = $family->getWeddingdate(DateTimeUtils::datePickerFormat());
        $nLatitude = $family->getLatitude();
        $nLongitude = $family->getLongitude();

        // No display formatting — keep stored value as-is

        // Set"No format" checkbox based on whether field has data
        // If field has data: checkbox checked, no mask
        // If field is empty: checkbox unchecked, mask applied
        $bNoFormat_HomePhone = !empty($sHomePhone);

        $aCustomData = $customFieldService->getFamilyValues((int) $iFamilyID);

        $aCustomErrors = [];

        if ($numCustomFields > 0) {
            foreach ($customFields as $customField) {
                $aCustomErrors[$customField->getField()] = false;
            }
        }

        $iCount = 0;
        $iFamilyMemberRows = 0;
        $members = PersonQuery::create()->filterByFamId((int) $iFamilyID)->orderByFmrId()->find();
        foreach ($members as $member) {
            $iCount++;
            $iFamilyMemberRows++;
            $birthYear = $member->getBirthYear();
            $aFirstNames[$iCount] = $member->getFirstName();
            $aMiddleNames[$iCount] = $member->getMiddleName();
            $aLastNames[$iCount] = $member->getLastName();
            $aSuffix[$iCount] = $member->getSuffix();
            $aGenders[$iCount] = (int) $member->getGender();
            $aRoles[$iCount] = (int) $member->getFmrId();
            $aBirthMonths[$iCount] = (int) $member->getBirthMonth();
            $aBirthDays[$iCount] = (int) $member->getBirthDay();
            $aBirthYears[$iCount] = $birthYear !== null && (int) $birthYear > 0 ? (int) $birthYear : '';
            $aClassification[$iCount] = (int) $member->getClsId();
            $aGrades[$iCount] = GradeService::resolve($member->getGradeId());
            $aPersonIDs[$iCount] = (int) $member->getId();
            $aPerFlag[$iCount] = $member->getFlags();
        }
    } else {
        //Adding....
        //Set defaults
        $sCity = AddressDefaults::city();
        $sCountry = AddressDefaults::country();
        $sState = AddressDefaults::state();
        $sZip = AddressDefaults::zip();
        $iClassification = '0';
        $iFamilyMemberRows = 4;

        $iFamilyID = -1;
        $sName = '';
        $sAddress1 = '';
        $sAddress2 = '';
        // A new family's second address starts completely empty — unlike the primary
        // address it is NOT seeded from sDefaultCity/State/Zip. (The Country select
        // still falls back to sDefaultCountry because it has no blank option; the
        // POST handler above discards the whole block when no address was typed.)
        $sSecondAddress1 = '';
        $sSecondAddress2 = '';
        $sSecondCity = '';
        $sSecondState = '';
        $sSecondZip = '';
        $sSecondCountry = '';
        $bSecondIsMailing = false;
        $sHomePhone = '';
        $bNoFormat_HomePhone = isset($_POST['NoFormat_HomePhone']);
        $sWorkPhone = '';
        $bNoFormat_WorkPhone = isset($_POST['NoFormat_WorkPhone']);
        $sCellPhone = '';
        $bNoFormat_CellPhone = isset($_POST['NoFormat_CellPhone']);
        $bSendNewsLetter = 'TRUE';
        $dWeddingDate = '';
        $nLatitude = 0.0;
        $nLongitude = 0.0;

        //Loop through the Family Member 'quick entry' form fields
        $iDefaultHeadRole = (int) SystemConfig::getValue('sDirRoleHead');
        for ($iCount = 1; $iCount <= $iFamilyMemberRows; $iCount++) {
            // Assign everything to arrays
            $aFirstNames[$iCount] = '';
            $aMiddleNames[$iCount] = '';
            $aLastNames[$iCount] = '';
            $aSuffix[$iCount] = '';
            // First member defaults to Head of Household
            $aRoles[$iCount] = ($iCount === 1) ? $iDefaultHeadRole : 0;
            $aGenders[$iCount] = '';
            $aBirthDays[$iCount] = 0;
            $aBirthMonths[$iCount] = 0;
            $aBirthYears[$iCount] = '';
            $aClassification[$iCount] = 0;
            $aGrades[$iCount] = null;
            $aPersonIDs[$iCount] = 0;
            $aUpdateBirthYear[$iCount] = 0;
        }

        $aCustomData = [];
        $aCustomErrors = [];
        foreach ($customFields as $customField) {
            $aCustomData[$customField->getField()] = '';
            $aCustomErrors[$customField->getField()] = false;
        }
    }
}

$aBreadcrumbs = PageHeader::breadcrumbs([
    [gettext('People'), '/people/dashboard'],
    [gettext('Families'), '/people/family'],
    [($iFamilyID > 0) ? gettext('Edit Family') : gettext('New Family')],
]);
$sSecondAddress1Attr = InputUtils::escapeAttribute($sSecondAddress1 ?? '');
$sSecondAddress2Attr = InputUtils::escapeAttribute($sSecondAddress2 ?? '');
$sSecondCityAttr = InputUtils::escapeAttribute($sSecondCity ?? '');
$sSecondStateAttr = InputUtils::escapeAttribute($sSecondState ?? '');
$sSecondZipAttr = InputUtils::escapeAttribute($sSecondZip ?? '');
$sSecondCountryAttr = InputUtils::escapeAttribute(Countries::toISO($sSecondCountry));
$sCountry = Countries::toISO($sCountry);

require_once __DIR__ . '/Include/Header.php';
?>
<form method="post" action="FamilyEditor.php?FamilyID=<?php echo InputUtils::escapeAttribute($iFamilyID) ?>" id="familyEditor">
                    <?= CSRFUtils::getTokenInputField() ?>
    <input type="hidden" name="iFamilyID" value="<?= $iFamilyID ?>">
    <input type="hidden" name="FamCount" value="<?= $iFamilyMemberRows ?>">
    <input type="hidden" id="stateType" name="stateType" value="">
    <input type="hidden" id="secondStateType" name="secondStateType" value="">

    <?php if ($bErrorFlag) { ?>
    <div class="alert alert-danger alert-dismissable" role="alert">
        <i class="fa-solid fa-ban me-2"></i>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        <?= gettext('Invalid fields or selections. Changes not saved! Please correct and try again!') ?>
    </div>
    <?php } ?>

    <!-- Card 1: Family Info -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Family Info') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <label for="FamilyName"><?= gettext('Family Name') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-people-roof"></i></span>
                        <input type="text" name="Name" id="FamilyName" value="<?= InputUtils::escapeAttribute($sName) ?>" maxlength="48" class="form-control">
                    </div>
                    <?php if ($sNameError) { ?>
                        <span class="text-danger small"><?= $sNameError ?></span>
                    <?php } ?>
                </div>
                <?php if (!SystemConfig::getBooleanValue('bHideWeddingDate')) { /* Wedding Date can be hidden - General Settings */
                    if (empty($dWeddingDate)) {
                        $dWeddingDate = '';
                    } ?>
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="WeddingDate"><?= gettext('Wedding Date') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-heart"></i></span>
                        <input type="text" class="form-control date-picker" name="WeddingDate" id="WeddingDate" value="<?= DateTimeUtils::formatForDatePicker($dWeddingDate) ?>" maxlength="12" placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerJsFormat()) ?>">
                    </div>
                    <?php if ($sWeddingDateError) { ?>
                    <span class="text-danger small"><?= $sWeddingDateError ?></span>
                    <?php } ?>
                </div>
                <?php } /* Wedding date can be hidden - General Settings */ ?>
            </div>
        </div>
    </div>

    <!-- Card 2: Location & Contact Information -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Location & Contact Information') ?></h3>
        </div>
        <div class="card-body">
            <!-- Location Section -->
            <div class="row">
                <div class="col-12">
                    <h5 class="text-body-secondary mb-3"><?= gettext('Address') ?></h5>
                </div>
            </div>
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <label for="Address1"><?= gettext('Address') ?> 1:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                        <input type="text" id="Address1" name="Address1" value="<?= InputUtils::escapeAttribute($sAddress1) ?>" maxlength="250" class="form-control">
                    </div>
                </div>
                <div class="mb-3 col-12 col-md-6">
                    <label for="Address2"><?= gettext('Address') ?> 2:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                        <input type="text" id="Address2" name="Address2" value="<?= InputUtils::escapeAttribute($sAddress2) ?>" maxlength="250" class="form-control">
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="City"><?= gettext('City') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-city"></i></span>
                        <input type="text" id="City" name="City" value="<?= InputUtils::escapeAttribute($sCity) ?>" maxlength="50" class="form-control">
                    </div>
                </div>
                <div id="stateOptionDiv" class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="State"><?= gettext('State') ?>:</label>
                    <select id="State" name="State" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($sState) ?>" data-system-default="<?= SystemConfig::getValueForAttr('sDefaultState') ?>">
                    </select>
                </div>
                <div id="stateInputDiv" class="mb-3 col-12 col-sm-6 col-md-3 d-none">
                    <label for="StateTextbox"><?= gettext('State') ?>:</label>
                    <input id="StateTextbox" type="text" class="form-control" name="StateTextbox" value="<?= InputUtils::escapeAttribute($sState) ?>" maxlength="30">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="Zip"><?= gettext('Zip') ?>:</label>
                    <input type="text" id="Zip" name="Zip" class="form-control<?= SystemConfig::getBooleanValue('bForceUppercaseZip') ? ' text-uppercase' : '' ?>" <?php
                    echo 'value="' . InputUtils::escapeAttribute($sZip) . '" '; ?> maxlength="10">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="Country"><?= gettext('Country') ?>:</label>
                    <select id="Country" name="Country" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($sCountry) ?>" data-system-default="<?= SystemConfig::getValueForAttr('sDefaultCountry') ?>">
                    </select>
                </div>
            </div>
            <?php if (!SystemConfig::getBooleanValue('bHideLatLon')) { /* Lat/Lon can be hidden - General Settings */
                if (!$bHaveXML) { // No point entering if values will just be overwritten
                    ?>
                    <div class="row">
                        <div class="mb-3 col-12 col-sm-6 col-md-3">
                            <label for="Latitude"><?= gettext('Latitude') ?>:</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fa-solid fa-globe"></i></span>
                                <input type="text" class="form-control" id="Latitude" name="Latitude" value="<?= $nLatitude && $nLatitude !== 0 ? $nLatitude : '' ?>" maxlength="50">
                            </div>
                        </div>
                        <div class="mb-3 col-12 col-sm-6 col-md-3">
                            <label for="Longitude"><?= gettext('Longitude') ?>:</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fa-solid fa-globe"></i></span>
                                <input type="text" class="form-control" id="Longitude" name="Longitude" value="<?= $nLongitude && $nLongitude !== 0 ? $nLongitude : '' ?>" maxlength="50">
                            </div>
                        </div>
                    </div>
                    <?php
                }
            } /* Lat/Lon can be hidden - General Settings */ ?>

            <!-- Second Address Section (#9743) -->
            <?php
            $bSecondAddressExpanded = $bSecondIsMailing
                || strlen(trim((string) $sSecondAddress1)) > 0
                || strlen(trim((string) $sSecondAddress2)) > 0
                || strlen(trim((string) $sSecondCity)) > 0
                || strlen(trim((string) $sSecondZip)) > 0
                || $sSecondAddressError !== '';
            ?>
            <div class="row mt-4">
                <div class="col-12">
                    <button class="btn btn-link p-0 text-decoration-none text-body-secondary fw-bold" type="button"
                            id="secondAddressToggle" data-bs-toggle="collapse" data-bs-target="#secondAddressSection"
                            aria-expanded="<?= $bSecondAddressExpanded ? 'true' : 'false' ?>" aria-controls="secondAddressSection">
                        <i class="fa-solid fa-chevron-down me-1"></i><?= gettext('Second Address') ?>
                        <span class="text-body-secondary fw-normal ms-1">(<?= gettext('optional') ?>)</span>
                    </button>
                    <?php if ($sSecondAddressError) { ?>
                    <div class="small mt-1" id="SecondAddressError"><?= $sSecondAddressError ?></div>
                    <?php } ?>
                </div>
            </div>
            <div class="collapse<?= $bSecondAddressExpanded ? ' show' : '' ?>" id="secondAddressSection">
                <div class="row mt-3">
                    <div class="mb-3 col-12 col-md-6">
                        <label for="SecondAddress1"><?= gettext('Address') ?> 1:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                            <input type="text" id="SecondAddress1" name="SecondAddress1" value="<?= $sSecondAddress1Attr ?>" maxlength="250" class="form-control">
                        </div>
                    </div>
                    <div class="mb-3 col-12 col-md-6">
                        <label for="SecondAddress2"><?= gettext('Address') ?> 2:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                            <input type="text" id="SecondAddress2" name="SecondAddress2" value="<?= $sSecondAddress2Attr ?>" maxlength="250" class="form-control">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="SecondCity"><?= gettext('City') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-city"></i></span>
                            <input type="text" id="SecondCity" name="SecondCity" value="<?= $sSecondCityAttr ?>" maxlength="50" class="form-control">
                        </div>
                    </div>
                    <div id="secondStateOptionDiv" class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="SecondState"><?= gettext('State') ?>:</label>
                        <select id="SecondState" name="SecondState" class="form-select" data-user-selected="<?= $sSecondStateAttr ?>" data-system-default="">
                        </select>
                    </div>
                    <div id="secondStateInputDiv" class="mb-3 col-12 col-sm-6 col-md-3 d-none">
                        <label for="SecondStateTextbox"><?= gettext('State') ?>:</label>
                        <input id="SecondStateTextbox" type="text" class="form-control" name="SecondStateTextbox" value="<?= $sSecondStateAttr ?>" maxlength="30">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-2">
                        <label for="SecondZip"><?= gettext('Zip') ?>:</label>
                        <input type="text" id="SecondZip" name="SecondZip" class="form-control<?= SystemConfig::getBooleanValue('bForceUppercaseZip') ? ' text-uppercase' : '' ?>" <?php
                        echo 'value="' . $sSecondZipAttr . '" '; ?> maxlength="10">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="SecondCountry"><?= gettext('Country') ?>:</label>
                        <select id="SecondCountry" name="SecondCountry" class="form-select" data-user-selected="<?= $sSecondCountryAttr ?>" data-system-default="<?= SystemConfig::getValueForAttr('sDefaultCountry') ?>">
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div class="mb-3 col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="SecondIsMailing" name="SecondIsMailing" value="1" <?= $bSecondIsMailing ? 'checked' : '' ?>>
                            <label class="form-check-label" for="SecondIsMailing"><?= gettext('This is the mailing address') ?></label>
                        </div>
                        <div class="form-text"><?= gettext('Mail goes to the second address; the primary address stays the physical location used for maps and directions.') ?></div>
                    </div>
                </div>
            </div>

            <!-- Contact Information Section -->
            <div class="row mt-4">
                <div class="col-12">
                    <h5 class="text-body-secondary mb-3"><?= gettext('Contact') ?></h5>
                </div>
            </div>
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <label for="HomePhone"><?= gettext('Home Phone') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-house"></i></span>
                        <input type="text" id="HomePhone" name="HomePhone" value="<?= InputUtils::escapeAttribute($sHomePhone) ?>" maxlength="30" class="form-control" data-phone-mask='{"mask":"<?= SystemConfig::getValueForAttr('sPhoneFormat') ?>"}'>
                        <span class="input-group-text gap-2">
                            <input class="form-check-input mt-0" type="checkbox" id="NoFormat_HomePhone" name="NoFormat_HomePhone" value="1" <?= $bNoFormat_HomePhone ? 'checked' : '' ?>>
                            <label class="form-check-label" for="NoFormat_HomePhone"><?= gettext('No format') ?></label>
                        </span>
                    </div>
                </div>
            </div>
            <?php if (!SystemConfig::getBooleanValue('bHideFamilyNewsletter')) { /* Newsletter can be hidden - General Settings */ ?>
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="SendNewsLetter" name="SendNewsLetter" value="1" <?= $bSendNewsLetter ? 'checked' : '' ?>>
                        <label class="form-check-label" for="SendNewsLetter"><?= gettext('Send Newsletter') ?></label>
                    </div>
                </div>
            </div>
            <?php } ?>
        </div>
    </div>
    <?php if (SystemConfig::getBooleanValue('bUseDonationEnvelopes')) { /* Donation envelopes can be hidden - General Settings */ ?>
        <div class="card clearfix">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Envelope Info') ?></h3>
            <div class="card-body">
                <div class="row">
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="Envelope"><?= gettext('Envelope Number') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-envelope-open-text"></i></span>
                            <input type="text" id="Envelope" name="Envelope" class="form-control" value="<?= $fam_Envelope ?? '' ?>" maxlength="50">
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
    if ($numCustomFields > 0) {
        ?>
        <div class="card clearfix">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Custom Fields') ?></h3>
            </div>
            <div class="card-body">
                <?php 
                $customPhoneFields = [];
                foreach ($customFields as $customField) {
                    $fieldId = $customField->getField();
                    if ($customFieldService->canView((int) $customField->getFieldSecurity())) {
                        ?>
                        <div class="row">
                            <div class="mb-3 col-12 col-md-6">
                                <label for="<?= InputUtils::escapeAttribute($fieldId) ?>"><?= InputUtils::escapeHTML($customField->getName()) ?></label>
                        <?php $currentFieldData = trim($aCustomData[$fieldId] ?? '');

                        CustomFieldUtils::renderForm($customField->getTypeId(), $fieldId, $currentFieldData, $customField->getCustomSpecial(), !isset($_POST['FamilySubmit']));
                        if (!empty($aCustomErrors[$fieldId])) {
                            echo '<span class="text-danger small">' . $aCustomErrors[$fieldId] . '</span>';
                        }
                        echo '</div></div>';
                    }
                } ?>
            </div>
        </div>
    <?php
    } ?>
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Family Members') ?></h3>
        </div>
        <div class="card-body">

            <?php if ($iFamilyMemberRows > 0) {
                ?>

                                <?php if ($iFamilyID < 0) { ?>
                                <div class="alert alert-info mb-3">
                                    <i class="fa-solid fa-circle-info"></i> <?= gettext('You may create family members now or add them later. All entries will become new person records.') ?>
                                </div>
                                <?php } ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr class="text-center">
                                                <th><?= gettext('First') ?></th>
                                                <th><?= gettext('Middle') ?></th>
                                                <th><?= gettext('Last') ?></th>
                                                <th><?= gettext('Suffix') ?></th>
                                                <th><?= gettext('Gender') ?></th>
                                                <th><?= gettext('Role') ?></th>
                                                <th><?= gettext('Birth Month') ?></th>
                                                <th><?= gettext('Birth Day') ?></th>
                                                <th><?= gettext('Birth Year') ?></th>
                                                <th><?= gettext('Classification') ?></th>
                                                <th><?= gettext('Grade') ?></th>
                                            </tr>
                                        </thead>
                                        <tbody id="familyMembersTbody">
                                        <?php

                                        //Get family roles using Propel ORM
                                        $familyRoles = ListOptionQuery::create()
                                            ->filterById(2)
                                            ->orderByOptionSequence()
                                            ->find();
                                        $numFamilyRoles = $familyRoles->count();
                                        $c = 1;
                                        foreach ($familyRoles as $role) {
                                            $aFamilyRoleNames[$c] = $role->getOptionName();
                                            $aFamilyRoleIDs[$c] = $role->getOptionId();
                                            $c++;
                                        }

                                        for ($iCount = 1; $iCount <= $iFamilyMemberRows; $iCount++) {
                                            ?>
                                            <tr>
                                                <td>
                                                    <input type="hidden" name="PersonID<?= $iCount ?>" value="<?= $aPersonIDs[$iCount] ?>">
                                                    <input name="FirstName<?= $iCount ?>" type="text" value="<?= InputUtils::escapeAttribute($aFirstNames[$iCount]) ?>" class="form-control form-control-sm">
                                                    <?php if (array_key_exists($iCount, $aFirstNameError)) { ?>
                                                    <span class="text-danger small"><?= $aFirstNameError[$iCount] ?></span>
                                                    <?php } ?>
                                                </td>
                                                <td>
                                                    <input name="MiddleName<?= $iCount ?>" type="text" value="<?= InputUtils::escapeAttribute($aMiddleNames[$iCount]) ?>" class="form-control form-control-sm">
                                                </td>
                                                <td>
                                                    <input name="LastName<?= $iCount ?>" type="text" value="<?= InputUtils::escapeAttribute($aLastNames[$iCount]) ?>" class="form-control form-control-sm">
                                                </td>
                                                <td>
                                                    <input name="Suffix<?= $iCount ?>" type="text" value="<?= InputUtils::escapeAttribute($aSuffix[$iCount]) ?>" class="form-control form-control-sm" maxlength="50">
                                                </td>
                                                <td>
                                                    <select name="Gender<?= $iCount ?>" class="form-select form-select-sm">
                                                        <option value="0" <?= $aGenders[$iCount] === 0 ? 'selected' : '' ?>><?= gettext('Select Gender') ?></option>
                                                        <option value="1" <?= $aGenders[$iCount] === 1 ? 'selected' : '' ?>><?= gettext('Male') ?></option>
                                                        <option value="2" <?= $aGenders[$iCount] === 2 ? 'selected' : '' ?>><?= gettext('Female') ?></option>
                                                    </select>
                                                </td>
                                                <td>
                                                    <select name="Role<?= $iCount ?>" class="form-select form-select-sm">
                                                        <option value="0" <?= $aRoles[$iCount] === 0 ? 'selected' : '' ?>><?= gettext('Select Role') ?></option>
                                                        <?php
                                                        //Build the role select box
                                                        for ($c = 1; $c <= $numFamilyRoles; $c++) {
                                                            echo '<option value="' . $aFamilyRoleIDs[$c] . '"';
                                                            if ($aRoles[$iCount] === $aFamilyRoleIDs[$c]) {
                                                                echo ' selected';
                                                            }
                                                            echo '>' . InputUtils::escapeHTML($aFamilyRoleNames[$c]) . '</option>';
                                                        } ?>
                                                    </select>
                                                </td>
                                                <td>
                                                    <select name="BirthMonth<?= $iCount ?>" class="form-select form-select-sm">
                                                        <option value="0" <?= $aBirthMonths[$iCount] === 0 ? 'selected' : '' ?>><?= gettext('Unknown') ?></option>
                                                        <option value="01" <?= $aBirthMonths[$iCount] === 1 ? 'selected' : '' ?>><?= gettext('January') ?></option>
                                                        <option value="02" <?= $aBirthMonths[$iCount] === 2 ? 'selected' : '' ?>><?= gettext('February') ?></option>
                                                        <option value="03" <?= $aBirthMonths[$iCount] === 3 ? 'selected' : '' ?>><?= gettext('March') ?></option>
                                                        <option value="04" <?= $aBirthMonths[$iCount] === 4 ? 'selected' : '' ?>><?= gettext('April') ?></option>
                                                        <option value="05" <?= $aBirthMonths[$iCount] === 5 ? 'selected' : '' ?>><?= gettext('May') ?></option>
                                                        <option value="06" <?= $aBirthMonths[$iCount] === 6 ? 'selected' : '' ?>><?= gettext('June') ?></option>
                                                        <option value="07" <?= $aBirthMonths[$iCount] === 7 ? 'selected' : '' ?>><?= gettext('July') ?></option>
                                                        <option value="08" <?= $aBirthMonths[$iCount] === 8 ? 'selected' : '' ?>><?= gettext('August') ?></option>
                                                        <option value="09" <?= $aBirthMonths[$iCount] === 9 ? 'selected' : '' ?>><?= gettext('September') ?></option>
                                                        <option value="10" <?= $aBirthMonths[$iCount] === 10 ? 'selected' : '' ?>><?= gettext('October') ?></option>
                                                        <option value="11" <?= $aBirthMonths[$iCount] === 11 ? 'selected' : '' ?>><?= gettext('November') ?></option>
                                                        <option value="12" <?= $aBirthMonths[$iCount] === 12 ? 'selected' : '' ?>><?= gettext('December') ?></option>
                                                    </select>
                                                </td>
                                                <td>
                                                    <select name="BirthDay<?= $iCount ?>" class="form-select form-select-sm">
                                                        <option value="0"><?= gettext('Unk') ?></option>
                                                        <?php for ($x = 1; $x < 32; $x++) {
                                                            $sDay = $x < 10 ? "0$x" : $x;
                                                            ?>
                                                            <option value="<?= $sDay ?>" <?= $aBirthDays[$iCount] === $x ? 'selected' : '' ?>><?= $x ?></option>
                                                        <?php } ?>
                                                    </select>
                                                </td>
                                                <td>
                                                    <?php if (!array_key_exists($iCount, $aperFlags) || !$aperFlags[$iCount]) {
                                                        $UpdateBirthYear = 1; ?>
                                                        <input name="BirthYear<?= $iCount ?>" type="text" value="<?= $aBirthYears[$iCount] ?>" class="form-control form-control-sm" maxlength="4">
                                                        <?php if (array_key_exists($iCount, $aBirthDateError)) { ?>
                                                        <span class="text-danger small"><?= $aBirthDateError[$iCount] ?></span>
                                                        <?php }
                                                    } else {
                                                        $UpdateBirthYear = 0;
                                                    } ?>
                                                </td>
                                                <td>
                                                    <select name="Classification<?= $iCount ?>" class="form-select form-select-sm">
                                                        <option value="0" <?= $aClassification[$iCount] === 0 ? 'selected' : '' ?>><?= gettext('Unassigned') ?></option>
                                                        <option value="" disabled>-----------------------</option>
                                                        <?php
                                                        foreach (Classification::getAll() as $classification) {
                                                            echo '<option value="' . $classification->getOptionId() . '"';
                                                            if ((int) $aClassification[$iCount] === $classification->getOptionId()) {
                                                                echo ' selected';
                                                            }
                                                            echo '>' . InputUtils::escapeHTML($classification->getOptionName()) . '</option>';
                                                        }
                                                        ?>
                                                    </select>
                                                </td>
                                                <td>
                                                    <select name="Grade<?= $iCount ?>" class="form-select form-select-sm">
                                                        <option value=""><?= gettext('Unassigned') ?></option>
                                                        <?php foreach (GradeService::names() as $gradeId => $gradeName) { ?>
                                                            <option value="<?= (int) $gradeId ?>"<?= ($aGrades[$iCount] ?? null) === $gradeId ? ' selected' : '' ?>><?= InputUtils::escapeHTML($gradeName) ?></option>
                                                        <?php } ?>
                                                    </select>
                                                </td>
                                            </tr>
                                        <?php } ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php if ($iFamilyID < 0) { ?>
                                <div class="mt-3">
                                    <button type="button" class="btn btn-outline-primary btn-sm" id="addFamilyMemberRow">
                                        <i class="fa-solid fa-plus"></i><?= gettext('Add Another Family Member') ?>
                                    </button>
                                </div>
                                <?php } ?>
                            <?php } ?>
                        </div>
                    </div>

                    <!-- External ID -->
                    <div class="card clearfix mt-3" id="external-id-card">
                        <div class="card-body">
                            <div class="row">
                                <div class="col-12 col-sm-6 col-md-4">
                                    <label for="ExternalID"><?= gettext('External ID') ?>:</label>
                                    <input type="text" name="ExternalID" id="ExternalID" class="form-control"
                                        value="<?= InputUtils::escapeAttribute($sExternalId) ?>" maxlength="<?= Family::EXTERNAL_ID_MAX_LENGTH ?>">
                                    <?php if ($sExternalIdError) { ?>
                                        <span class="text-danger small" id="ExternalIDError"><?= $sExternalIdError ?></span>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <input type="hidden" Name="UpdateBirthYear" value="<?= $UpdateBirthYear ?>">

                    <!-- Form submit buttons -->
                    <div class="d-flex gap-2 mt-4">
                        <!-- Primary action: Save (green) -->
                        <button type="submit" name="FamilySubmit" class="btn btn-success flex-grow-1">
                            <i class="fa-solid fa-check me-2"></i><?= gettext('Save') ?>
                        </button>
                        <!-- Secondary action: Save and Add (blue) -->
                        <?php if (AuthenticationManager::getCurrentUser()->isAddRecordsEnabled()) { ?>
                        <button type="submit" name="FamilySubmitAndAdd" class="btn btn-info flex-grow-1">
                            <i class="fa-solid fa-people-roof me-2"></i><?= gettext('Save and Add New Family') ?>
                        </button>
                        <?php } ?>
                        <!-- Tertiary action: Cancel (gray) -->
                        <?php if ($iFamilyID > 0) { ?>
                        <a href="<?= SystemURLs::getRootPath() ?>/people/family/<?= $iFamilyID ?>" class="btn btn-secondary">
                            <i class="fa-solid fa-xmark me-2"></i><?= gettext('Cancel') ?>
                        </a>
                        <?php } else { ?>
                        <a href="<?= SystemURLs::getRootPath() ?>/people/family" class="btn btn-secondary">
                            <i class="fa-solid fa-xmark me-2"></i><?= gettext('Cancel') ?>
                        </a>
                        <?php } ?>
                    </div>
                </form>

<?php if ($iFamilyID < 0) {
    // Get family roles for JavaScript using Propel ORM
    $familyRolesForJS = ListOptionQuery::create()
        ->filterById(2)
        ->orderByOptionSequence()
        ->find();
    $familyRolesJS = [];
    foreach ($familyRolesForJS as $role) {
        $familyRolesJS[] = ['id' => $role->getOptionId(), 'name' => $role->getOptionName()];
    }

    // Get classifications for JavaScript using Propel ORM
    $classificationsForJS = ListOptionQuery::create()
        ->filterById(1)
        ->orderByOptionSequence()
        ->find();
    $classificationsJS = [];
    foreach ($classificationsForJS as $classification) {
        $classificationsJS[] = ['id' => $classification->getOptionId(), 'name' => $classification->getOptionName()];
    }
?>
<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    window.CRM.familyRoles = <?= InputUtils::jsonEncodeForScript($familyRolesJS) ?>;
    window.CRM.classifications = <?= InputUtils::jsonEncodeForScript($classificationsJS) ?>;
    window.CRM.grades = <?= InputUtils::jsonEncodeForScript(array_map(fn ($id, $name) => ['id' => $id, 'name' => $name], array_keys(GradeService::names()), GradeService::names())) ?>;
    window.CRM.customPhoneFields = <?= InputUtils::jsonEncodeForScript($customPhoneFields ?? []) ?>;
    window.CRM.initialFamilyMemberCount = <?= $iFamilyMemberRows ?>;
    window.CRM.i18n = {
        selectGender: <?= InputUtils::jsonEncodeForScript(gettext('Select Gender')) ?>,
        male: <?= InputUtils::jsonEncodeForScript(gettext('Male')) ?>,
        female: <?= InputUtils::jsonEncodeForScript(gettext('Female')) ?>,
        selectRole: <?= InputUtils::jsonEncodeForScript(gettext('Select Role')) ?>,
        unknown: <?= InputUtils::jsonEncodeForScript(gettext('Unknown')) ?>,
        unassigned: <?= InputUtils::jsonEncodeForScript(gettext('Unassigned')) ?>,
        months: [
            <?= InputUtils::jsonEncodeForScript(gettext('January')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('February')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('March')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('April')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('May')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('June')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('July')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('August')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('September')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('October')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('November')) ?>,
            <?= InputUtils::jsonEncodeForScript(gettext('December')) ?>
        ]
    };
</script>
<?php } ?>
<script src="<?= SystemURLs::assetVersioned('/skin/js/DropdownManager.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/js/FamilyEditor.js') ?>"></script>
<?php
require_once __DIR__ . '/Include/Footer.php';
