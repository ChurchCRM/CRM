<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordProperty;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\Portal\Auth\EmailChangeChannel;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\Service\AttendanceImportService;
use ChurchCRM\Service\EnvelopeService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Service\GroupImportService;
use ChurchCRM\Service\GroupRosterImportService;
use ChurchCRM\Service\ImportBatchService;
use ChurchCRM\Service\ImportPersonMatcher;
use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Service\PeopleGroupImportService;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CsvDelimiter;
use ChurchCRM\Utils\CsvEncoding;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Volunteer\VolunteerException;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SurnameUtils;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use League\Csv\Reader;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Routing\RouteCollectorProxy;
use ChurchCRM\Utils\AddressDefaults;

// Prefixes used to encode extension-data mappings in the column-mapping payload
const CSV_PERSON_CUSTOM_PREFIX = 'pcustom_';
const CSV_FAMILY_CUSTOM_PREFIX = 'fcustom_';
const CSV_PERSON_PROP_PREFIX   = 'pprop_';
const CSV_FAMILY_PROP_PREFIX   = 'fprop_';

// Stable English category tags appended to CSV column headers for extension
// fields, e.g. "Highest Degree Received (Person Custom)". Intentionally NOT
// translated — the suffix has to parse consistently across locales so a
// template downloaded in one language still auto-maps in another.
const CSV_GROUP_TAGS = [
    'Person Custom'   => 'Person Custom',
    'Family Custom'   => 'Family Custom',
    'Person Property' => 'Person Property',
    'Family Property' => 'Family Property',
];

// Built-in Person/Family column labels, as gettext() literals so extraction finds them. Keys must match CSV_FIELD_ALIASES.
function csvCoreFieldLabels(): array
{
    return [
        'FamilyID'         => gettext('Family ID'),
        'ExternalFamilyID' => gettext('External Family ID'),
        'Title'            => gettext('Title'),
        'FirstName'        => gettext('First Name'),
        'MiddleName'       => gettext('Middle Name'),
        'LastName'         => gettext('Last Name'),
        'Suffix'           => gettext('Suffix'),
        'Gender'           => gettext('Gender'),
        'Envelope'         => gettext('Envelope'),
        'ExternalPersonID' => gettext('External Person ID'),
        'Address1'         => gettext('Address 1'),
        'Address2'         => gettext('Address 2'),
        'City'             => gettext('City'),
        'State'            => gettext('State'),
        'Zip'              => gettext('Zip'),
        'Country'          => gettext('Country'),
        'SecondAddress1'   => gettext('Second Address 1'),
        'SecondAddress2'   => gettext('Second Address 2'),
        'SecondCity'       => gettext('Second City'),
        'SecondState'      => gettext('Second State'),
        'SecondZip'        => gettext('Second Zip'),
        'SecondCountry'    => gettext('Second Country'),
        'MailingAddress'   => gettext('Mailing Address'),
        'HomePhone'        => gettext('Home Phone'),
        'WorkPhone'        => gettext('Work Phone'),
        'MobilePhone'      => gettext('Mobile Phone'),
        'Email'            => gettext('Email'),
        'WorkEmail'        => gettext('Work Email'),
        'BirthDate'        => gettext('Birth Date'),
        'BirthYear'        => gettext('Birth Year'),
        'BirthMonth'       => gettext('Birth Month'),
        'BirthDay'         => gettext('Birth Day'),
        'MembershipDate'   => gettext('Membership Date'),
        'WeddingDate'      => gettext('Wedding Date'),
        'Classification'   => gettext('Classification'),
        'FamilyRole'       => gettext('Family Role'),
        'Grade'            => gettext('Grade'),
        'Group'            => gettext('Group'),
        'GroupRole'        => gettext('Group Role'),
    ];
}

// Maps ChurchCRM field names to known CSV header aliases (all lowercase)
const CSV_FIELD_ALIASES = [
    'FamilyID'       => ['familyid', 'family_id', 'family id', 'fid'],
    'ExternalFamilyID' => ['externalfamilyid', 'external_family_id', 'external family id'],
    'Title'          => ['title', 'prefix', 'salutation'],
    'FirstName'      => ['firstname', 'first_name', 'first name', 'fname', 'first', 'given_name', 'given name'],
    'MiddleName'     => ['middlename', 'middle_name', 'middle name', 'mname', 'middle'],
    'LastName'       => ['lastname', 'last_name', 'last name', 'lname', 'last', 'surname', 'family_name', 'family name'],
    'Suffix'         => ['suffix'],
    'Gender'         => ['gender', 'sex'],
    'Envelope'       => ['envelope', 'envelope_number', 'envelope number'],
    'ExternalPersonID' => ['externalpersonid', 'external_person_id', 'external person id', 'externalid', 'external_id', 'external id'],
    'Address1'       => ['address1', 'address_1', 'address', 'street', 'street_address'],
    'Address2'       => ['address2', 'address_2'],
    'City'           => ['city', 'town'],
    'State'          => ['state', 'province', 'region'],
    'Zip'            => ['zip', 'zipcode', 'zip_code', 'postal', 'postal_code', 'postcode'],
    'Country'        => ['country'],
    'SecondAddress1' => ['secondaddress1', 'second_address_1', 'second address 1', 'secondaddress', 'mailingaddress1', 'mailing_address_1', 'mailing address 1'],
    'SecondAddress2' => ['secondaddress2', 'second_address_2', 'second address 2', 'mailingaddress2', 'mailing_address_2', 'mailing address 2'],
    'SecondCity'     => ['secondcity', 'second_city', 'second city', 'mailingcity', 'mailing_city', 'mailing city'],
    'SecondState'    => ['secondstate', 'second_state', 'second state', 'mailingstate', 'mailing_state', 'mailing state'],
    'SecondZip'      => ['secondzip', 'second_zip', 'second zip', 'mailingzip', 'mailing_zip', 'mailing zip', 'mailing_postal_code'],
    'SecondCountry'  => ['secondcountry', 'second_country', 'second country', 'mailingcountry', 'mailing_country', 'mailing country'],
    'MailingAddress' => ['mailingaddress', 'mailing_address', 'mailing address', 'is_mailing', 'ismailing', 'is mailing'],
    'HomePhone'      => ['homephone', 'home_phone', 'home phone', 'phone', 'telephone'],
    'WorkPhone'      => ['workphone', 'work_phone', 'work phone', 'office_phone', 'office phone'],
    'MobilePhone'    => ['mobilephone', 'mobile_phone', 'mobile phone', 'cellphone', 'cell_phone', 'cell phone', 'mobile', 'cell'],
    'Email'          => ['email', 'e-mail', 'email_address', 'email address'],
    'WorkEmail'      => ['workemail', 'work_email', 'work email', 'business_email', 'business email'],
    'BirthDate'      => ['birthdate', 'birth_date', 'birth date', 'birthday', 'dob', 'date_of_birth', 'date of birth'],
    'BirthYear'      => ['birthyear', 'birth_year', 'birth year', 'yearofbirth', 'year_of_birth', 'year of birth', 'byear'],
    'BirthMonth'     => ['birthmonth', 'birth_month', 'birth month', 'monthofbirth', 'month_of_birth', 'month of birth', 'bmonth'],
    'BirthDay'       => ['birthdayofmonth', 'birth_day', 'birth day', 'dayofbirth', 'day_of_birth', 'day of birth', 'bday'],
    'MembershipDate' => ['membershipdate', 'membership_date', 'membership date', 'joined', 'join_date', 'join date'],
    'WeddingDate'    => ['weddingdate', 'wedding_date', 'wedding date', 'anniversary'],
    'Classification' => ['classification', 'class', 'member_type', 'member type', 'membertype', 'membership_type', 'membership type'],
    'FamilyRole'     => ['familyrole', 'family_role', 'family role', 'role', 'household_role', 'household role'],
    'Grade'          => ['grade', 'grade level', 'grade_level', 'gradelevel', 'school grade', 'school_grade'],
    'Group'          => ['group', 'groups', 'group name'],
    'GroupRole'      => ['grouprole', 'group role', 'group_role'],
];

// Headers that name the person ID column itself; the generic and External Person ID
// headers live in ATTENDANCE_ID_HEADERS.
const ATTENDANCE_PERSON_ID_HEADERS = ['person_id', 'person id', 'personid', 'per_id'];

const ATTENDANCE_ID_HEADERS = ['id', 'member_id', 'member id', 'memberid', 'person_id', 'person id', 'personid', 'per_id', ...CSV_FIELD_ALIASES['ExternalPersonID']];

function autoMapHeader(string $header, array $extensionFields, array $headers): ?string
{
    $trimmed    = trim($header);
    $normalized = strtolower($trimmed);
    // A custom field or property already using one of these names keeps its column.
    $extensionFirst = ['ExternalPersonID', 'ExternalFamilyID', 'Group', 'GroupRole'];
    // Priority 1: exact case-sensitive match on the canonical machine key.
    // This ensures the template round-trips cleanly: a downloaded "BirthDay"
    // header maps back to 'BirthDay', not to the 'birthday' alias of 'BirthDate'.
    // Case-sensitivity is intentional — a mixed-case header like "Birthday" does
    // NOT match "BirthDay" here and falls through to the alias lookup, where the
    // 'birthday' entry in BirthDate's alias list correctly routes it to BirthDate.
    foreach (array_keys(CSV_FIELD_ALIASES) as $field) {
        if (!in_array($field, $extensionFirst, true) && $field === $trimmed) {
            return $field;
        }
    }
    // Priority 2: alias lookup for human-readable variants.
    foreach (CSV_FIELD_ALIASES as $field => $aliases) {
        if (!in_array($field, $extensionFirst, true) && in_array($normalized, $aliases, true)) {
            return $field;
        }
    }
    // Extension fields: match on (a) the bare display name ("Notes") and
    // (b) the category-suffixed form emitted by the downloaded template
    // ("Notes (Family Property)"). The suffixed form disambiguates when a
    // name collides across categories — the bare-name branch below picks
    // the first match, which is acceptable as long as the template suffix
    // is preserved on the way back in.
    foreach ($extensionFields as $field) {
        $label = strtolower(trim($field['label']));
        if ($label === $normalized) {
            // The template gives the existing extension field a qualified column of its own.
            if (in_array($trimmed, $extensionFirst, true) && in_array(csvColumnHeaderFor($field), $headers, true)) {
                continue;
            }
            return $field['key'];
        }
        if (!empty($field['groupTag'])) {
            $suffixed = strtolower($field['label'] . ' (' . $field['groupTag'] . ')');
            if ($suffixed === $normalized) {
                return $field['key'];
            }
        }
    }
    // Preserve existing custom field and property mappings for bare headers.
    foreach ($extensionFirst as $field) {
        if (in_array($normalized, CSV_FIELD_ALIASES[$field], true)) {
            return $field;
        }
    }
    return null;
}

/**
 * Delete this session's earlier uploads for an import mode, and any import
 * file left in the temp folder for over a day. The files hold member details.
 */
function discardCsvImports(string $mode): void
{
    foreach ($_SESSION['csv_import_tokens'] ?? [] as $token => $upload) {
        if (($upload['mode'] ?? '') === $mode) {
            @unlink(sys_get_temp_dir() . '/churchcrm-csv-' . $token . '.csv');
            unset($_SESSION['csv_import_tokens'][$token], $_SESSION['csv_group_previews'][$token]);
        }
    }
    foreach (glob(sys_get_temp_dir() . '/churchcrm-csv-*.csv') ?: [] as $path) {
        if (filemtime($path) < time() - 86400) {
            @unlink($path);
        }
    }
}

/**
 * Build the full list of mappable target fields: core Person/Family columns,
 * custom person/family fields, and person/family properties — each tagged
 * with a human-readable label and a group for <optgroup> rendering.
 *
 * @return array<int, array{key: string, label: string, group: string}>
 */
function buildCsvImportFieldCatalog(): array
{
    $fields = [];

    foreach (csvCoreFieldLabels() as $key => $label) {
        $fields[] = ['key' => $key, 'label' => $label, 'group' => gettext('Person / Family'), 'groupTag' => ''];
    }

    foreach (PersonCustomMasterQuery::create()->orderByOrder()->find() as $cf) {
        // PersonCustomMaster::getId() already returns the raw column name
        // ("c3") — do NOT prepend another 'c'. The writer validates /^c\d+$/
        // on the suffix and looks up the type map by the same string.
        $fields[] = [
            'key'      => CSV_PERSON_CUSTOM_PREFIX . $cf->getId(),
            'label'    => $cf->getName(),
            'group'    => gettext('Person Custom'),
            'groupTag' => CSV_GROUP_TAGS['Person Custom'],
        ];
    }

    foreach (FamilyCustomMasterQuery::create()->orderByOrder()->find() as $cf) {
        $fields[] = [
            'key'      => CSV_FAMILY_CUSTOM_PREFIX . $cf->getField(),
            'label'    => $cf->getName(),
            'group'    => gettext('Family Custom'),
            'groupTag' => CSV_GROUP_TAGS['Family Custom'],
        ];
    }

    foreach (PropertyQuery::create()->filterByProClass('p')->filterByProActive(true)->orderByProName()->find() as $prop) {
        $fields[] = [
            'key'      => CSV_PERSON_PROP_PREFIX . $prop->getProId(),
            'label'    => $prop->getProName(),
            'group'    => gettext('Person Property'),
            'groupTag' => CSV_GROUP_TAGS['Person Property'],
        ];
    }

    foreach (PropertyQuery::create()->filterByProClass('f')->filterByProActive(true)->orderByProName()->find() as $prop) {
        $fields[] = [
            'key'      => CSV_FAMILY_PROP_PREFIX . $prop->getProId(),
            'label'    => $prop->getProName(),
            'group'    => gettext('Family Property'),
            'groupTag' => CSV_GROUP_TAGS['Family Property'],
        ];
    }

    return $fields;
}

/**
 * Build the CSV column header for a catalog entry. Core columns emit the
 * stable machine key ("FamilyID", "FirstName") so a template downloaded in
 * one locale still auto-maps cleanly in another — localizing the header
 * would break round-tripping across locales. Extension columns use the
 * user's own label plus a category suffix so the source is visible in
 * Excel and headers stay unique across the four extension buckets (a
 * person property and a family property that happen to share a name won't
 * collide).
 *
 * @param array<string, mixed> $field
 */
function csvColumnHeaderFor(array $field): string
{
    if (empty($field['groupTag'])) {
        return $field['key'];
    }
    return $field['label'] . ' (' . $field['groupTag'] . ')';
}

/**
 * Upsert into person_custom/family_custom using parameterized SQL. Column names
 * are data-driven (c1, c2, ...) so we can't use Propel setters; we validate each
 * column matches /^c\d+$/ and only accept columns present in $typeMap before
 * including them in the SQL.
 *
 * Uses `INSERT ... ON DUPLICATE KEY UPDATE` (not REPLACE INTO) so that unmapped
 * custom columns are preserved on re-import — REPLACE would delete+reinsert the
 * row and reset every other c<N> column to its default.
 *
 * @param array<string, string> $values  column name (e.g. "c1") => raw CSV value
 * @param array<string, int>    $typeMap column name => custom field type_ID
 */
function writeCustomFields(ConnectionInterface $con, string $table, string $pkColumn, int $recordId, array $values, array $typeMap): void
{
    if ($values === []) {
        return;
    }
    $safeColumns = [];
    $params      = [];
    foreach ($values as $col => $raw) {
        if (!preg_match('/^c\d+$/', $col) || !isset($typeMap[$col])) {
            continue;
        }
        $safeColumns[] = $col;
        $params[]      = formatCustomFieldValue($typeMap[$col], (string) $raw);
    }
    if ($safeColumns === []) {
        return;
    }
    $columnList   = '`' . $pkColumn . '`, ' . implode(', ', array_map(fn ($c): string => '`' . $c . '`', $safeColumns));
    $placeholders = '?' . str_repeat(', ?', count($safeColumns));
    $updateClause = implode(', ', array_map(fn ($c): string => '`' . $c . '` = VALUES(`' . $c . '`)', $safeColumns));
    $sql = sprintf(
        'INSERT INTO `%s` (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
        $table,
        $columnList,
        $placeholders,
        $updateClause,
    );
    $stmt = $con->prepare($sql);
    $stmt->execute(array_merge([$recordId], $params));
}

/**
 * Assign properties to a person or family via the RecordProperty Propel model.
 * Uses the caller's transaction connection so property rows participate in the
 * same transaction as the person/family writes in /csv/execute.
 *
 * Semantics match the interactive property-assignment routes:
 *
 * - Prompt-less properties (pro_Prompt empty): presence-by-boolean. A value
 *   of yes/true/1/y/t assigns the property with an empty value; no/false/0/
 *   blank/anything else is treated as "do not assign" (and is a no-op even
 *   if an existing assignment is present — the CSV importer never unassigns).
 * - Prompted properties (pro_Prompt set): the CSV value is sanitized with
 *   InputUtils::sanitizeText() and only assigned when non-empty.
 *
 * @param array<int, string>       $assignments property_pro.pro_ID => raw CSV value
 * @param array<int, string|null>  $promptMap   property_pro.pro_ID => pro_Prompt text (null/empty means promptless)
 */
function writeProperties(ConnectionInterface $con, int $recordId, array $assignments, array $promptMap, int $batchId): void
{
    foreach ($assignments as $proId => $raw) {
        $prompt = $promptMap[$proId] ?? '';
        $raw    = trim((string) $raw);

        if ($prompt === '' || $prompt === null) {
            // Promptless: boolean presence
            $lower = strtolower($raw);
            $truthy = in_array($lower, ['yes', 'y', 'true', 't', '1'], true);
            if (!$truthy) {
                continue;
            }
            $valueToStore = '';
        } else {
            // Prompted: sanitized text, skip blanks
            if ($raw === '') {
                continue;
            }
            $valueToStore = InputUtils::sanitizeText($raw);
        }

        if (!PropertyService::lockActive($proId, $con)) {
            continue;
        }

        $existing = RecordPropertyQuery::create()
            ->filterByPropertyId($proId)
            ->filterByRecordId($recordId)
            ->findOne($con);
        if ($existing !== null) {
            $existing->setPropertyValue($valueToStore);
            $existing->save($con);
            continue;
        }
        $rp = new RecordProperty();
        $rp->setPropertyId($proId);
        $rp->setRecordId($recordId);
        $rp->setPropertyValue($valueToStore);
        $rp->setImportBatchId($batchId);
        $rp->save($con);
    }
}

/**
 * Person::postInsert and Family::postInsert automatically write a timeline note
 * of type 'create' with text "Created" whenever a new record is saved. Rewrite
 * that note's text to "Imported from CSV" so the timeline makes the provenance
 * of imported records explicit, without duplicating the note.
 */
function markCreateNoteAsImported(ConnectionInterface $con, ?int $personId = null, ?int $familyId = null): void
{
    $query = NoteQuery::create()->filterByType('create');
    if ($personId !== null) {
        $query->filterByPerId($personId);
    }
    if ($familyId !== null) {
        $query->filterByFamId($familyId);
    }
    $note = $query->orderByDateEntered('DESC')->findOne($con);
    if ($note === null) {
        return;
    }
    $note->setText(Note::IMPORTED_FROM_CSV);
    $note->save($con);
}

/**
 * Format a raw CSV value for writing into a `person_custom` / `family_custom`
 * column based on the custom field's type_ID. Returns `null` to clear the value.
 */
function formatCustomFieldValue(int $typeId, string $raw)
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }

    switch ($typeId) {
        case 1: // True / False ENUM('false','true')
            $lower = strtolower($raw);
            return match ($lower) {
                'true', 'yes', 'y', '1', 't' => 'true',
                'false', 'no', 'n', '0', 'f' => 'false',
                default                      => null,
            };
        case 2: // DATE — SQL DATE column requires a full year. Partial dates
            // (bare "7/4") are dropped rather than silently assigned the
            // current year, which is what strtotime() used to do.
            return DateTimeUtils::parseFullDate($raw);
        case 6: // YEAR
            return ctype_digit($raw) && strlen($raw) === 4 ? $raw : null;
        case 7: // ENUM('winter','spring','summer','fall')
            $lower = strtolower($raw);
            return in_array($lower, ['winter', 'spring', 'summer', 'fall'], true) ? $lower : null;
        case 8: // INT
        case 9: // MEDIUMINT (person-from-group FK)
        case 12: // TINYINT (custom list option FK)
            $int = filter_var($raw, FILTER_VALIDATE_INT);
            return $int === false ? null : (string) $int;
        case 10: // DECIMAL money
            $clean = str_replace([',', '$'], '', $raw);
            return is_numeric($clean) ? $clean : null;
        case 3: // VARCHAR(50)
        case 4: // VARCHAR(100)
        case 5: // TEXT
        case 11: // Phone VARCHAR(30)
        default:
            return $raw;
    }
}

function csvUploadError(?UploadedFileInterface $upload): ?string
{
    if ($upload === null) {
        return gettext('No file uploaded');
    }
    if ($upload->getError() !== UPLOAD_ERR_OK) {
        return gettext('File upload error');
    }
    if (!str_ends_with(strtolower((string) $upload->getClientFilename()), '.csv')) {
        return gettext('Only .csv files are accepted');
    }

    return null;
}

/**
 * The values of the ID column and the namespace its header names, or null when no
 * header names one. An explicit External Person ID or person ID header constrains
 * the lookup to that namespace, so a numeric value from one can never resolve as
 * the other; a generic ID header allows either.
 *
 * @return array{namespace: string, ids: string[]}|null
 */
function readAttendanceCsvIds(string $contents): ?array
{
    $csv = Reader::fromString($contents);
    $csv->setDelimiter(CsvDelimiter::detect($contents));
    $csv->setHeaderOffset(0);

    foreach ($csv->getHeader() as $header) {
        $normalized = strtolower(trim($header));
        if (!in_array($normalized, ATTENDANCE_ID_HEADERS, true)) {
            continue;
        }
        $namespace = match (true) {
            in_array($normalized, CSV_FIELD_ALIASES['ExternalPersonID'], true) => AttendanceImportService::ID_NAMESPACE_EXTERNAL,
            in_array($normalized, ATTENDANCE_PERSON_ID_HEADERS, true) => AttendanceImportService::ID_NAMESPACE_PERSON,
            default => AttendanceImportService::ID_NAMESPACE_GENERIC,
        };
        $ids = [];
        foreach ($csv->getRecords() as $record) {
            $ids[] = mb_scrub((string) ($record[$header] ?? ''));
        }

        return ['namespace' => $namespace, 'ids' => $ids];
    }

    return null;
}

/**
 * Values the people import could not use (#13187). Each entry names the CSV
 * row, the person on it, the field and the value as the file gave it.
 */
final class CsvUnusedValues
{
    /** @var list<array{line: int, name: string, field: string, value: string, problem: string}> */
    public array $items = [];
    public int $total = 0;

    public int $line = 0;
    public string $name = '';

    public function add(string $field, string $value, string $problem): void
    {
        $this->total++;
        if (count($this->items) >= CSV_UNUSED_VALUES_STORED) {
            return;
        }
        $this->items[] = ['line' => $this->line, 'name' => $this->name, 'field' => $field, 'value' => mb_strimwidth($value, 0, 120, '…'), 'problem' => $problem];
    }

    /** An envelope number is a whole number that fits the column; anything else is not imported. */
    public function checkEnvelope(string $field, mixed $raw, int $max): void
    {
        $raw = trim((string) $raw);
        if ($raw !== '' && csvEnvelopeNumber($raw, $max) === null) {
            $this->add($field, $raw, gettext('Not a valid envelope number, so it was not imported'));
        }
    }
}

/** The stored envelope number, or null when the value is not a whole number that fits the column. */
function csvEnvelopeNumber(mixed $raw, int $max): ?int
{
    $raw = trim((string) $raw);
    if (!preg_match('/^\d+(?:\.0+)?$/', $raw)) {
        return null;
    }
    $intPart = strstr($raw, '.', true);
    $digits = ltrim($intPart === false ? $raw : $intPart, '0');
    if (strlen($digits) > 10) {
        return null;
    }
    $num = $digits === '' ? 0 : (int) $digits;
    return $num <= $max ? $num : null;
}

function csvMailingFlag(string $value): ?bool
{
    return match (strtolower(trim($value))) {
        '1', 'true', 'yes', 'y', 't' => true,
        '0', 'false', 'no', 'n', 'f' => false,
        default => null,
    };
}

function csvRepeatsFamilyValue(Family $family, string $field, string $value): bool
{
    return match ($field) {
        'WeddingDate' => $family->getWeddingdate('Y-m-d') !== null
            && $family->getWeddingdate('Y-m-d') === DateTimeUtils::parseFullDate($value),
        'MailingAddress' => $family->isSecondAddressMailing() === csvMailingFlag($value),
        default => trim((string) $family->{'get' . $field}()) === $value,
    };
}

/**
 * Runs an envelope guard inside the import transaction. A conflict leaves the
 * rest of the row imported and records the CSV value as unused.
 */
function csvEnvelopeRejected(CsvUnusedValues $unused, string $raw, string $problem, callable $guard): bool
{
    try {
        $guard();

        return false;
    } catch (\InvalidArgumentException) {
        $unused->add(csvCoreFieldLabels()['Envelope'], $raw, $problem);

        return true;
    }
}

// import_batch.report is a TEXT column (64 KB), so only this many unused values are kept with the batch.
const CSV_UNUSED_VALUES_STORED = 200;

/**
 * @param array<string, mixed> $body
 */
function csvGroupType(array $body): ?int
{
    $type = $body['groupType'] ?? '';
    if ($type === '') {
        return null;
    }
    if (!is_scalar($type) || !ctype_digit((string) $type)) {
        throw new DomainException(gettext('Select a valid group type.'));
    }
    return (int) $type;
}

function csvGroupPreviewKey(array $mapping, ?int $groupType, array $plan): string
{
    ksort($mapping);
    return hash('sha256', serialize([$mapping, $groupType, $plan]));
}

function csvRosterFieldCatalog(): array
{
    $group = gettext('Group Roster');
    return [
        ['key' => 'Group', 'label' => gettext('Group'), 'group' => $group],
        ['key' => 'Person', 'label' => gettext('Name or ID in File'), 'group' => $group],
        ['key' => 'FirstName', 'label' => gettext('First Name'), 'group' => $group],
        ['key' => 'LastName', 'label' => gettext('Last Name'), 'group' => $group],
        ['key' => 'GroupRole', 'label' => gettext('Group Role'), 'group' => $group],
    ];
}

function autoMapRosterHeader(string $header): ?string
{
    $name = mb_strtolower(trim($header));
    if (in_array($name, CSV_FIELD_ALIASES['Group'], true)) {
        return 'Group';
    }
    if (in_array($name, CSV_FIELD_ALIASES['FirstName'], true)) {
        return 'FirstName';
    }
    if (in_array($name, CSV_FIELD_ALIASES['LastName'], true)) {
        return 'LastName';
    }
    if (in_array($name, ['person', 'person name', 'name', 'full name', 'person match value', ...CSV_FIELD_ALIASES['ExternalPersonID']], true)) {
        return 'Person';
    }
    return $name === 'role' || in_array($name, CSV_FIELD_ALIASES['GroupRole'], true) ? 'GroupRole' : null;
}

/**
 * Yield present mapped cells in mapping order. An empty cell overrides an
 * earlier value for the same field, while a missing cell leaves it in place.
 *
 * @param array<string, string|null> $row
 * @param array<string, string> $mapping CSV header => CRM field key
 * @return iterable<string, array{field: string, value: string}>
 */
function csvMappedCells(array $row, array $mapping): iterable
{
    foreach ($mapping as $header => $field) {
        if (!empty($field) && isset($row[$header])) {
            yield (string) $header => ['field' => $field, 'value' => trim($row[$header])];
        }
    }
}

/**
 * @param array{header: list<mixed>, rows: array<int, list<string>>} $stored
 * @param array<string, string> $mapping
 * @return array{header: list<mixed>, rows: array<int, list<string>>, financeColumns?: list<int>}
 */
function csvSkippedRowsForReport(array $stored, array $mapping): array
{
    $stored['financeColumns'] = ImportBatchService::financeColumnIndexes($stored['header'], $mapping);
    if (!AuthenticationManager::getCurrentUser()->isFinanceEnabled()) {
        return ImportBatchService::withoutFinanceColumns($stored);
    }

    return $stored;
}

/** @return list<string> one cell per header, in header order */
function csvRecordCells(array $header, array $row): array
{
    $cells = [];
    foreach ($header as $column) {
        $value = $row[$column] ?? '';
        $cells[] = is_scalar($value) ? (string) $value : '';
    }

    return $cells;
}

/**
 * @param list<int> $lines spreadsheet row numbers
 * @return array{header: list<string>, rows: array<int, list<string>>}|null
 */
function csvRowsByLine(Reader $csv, array $lines): ?array
{
    $wanted = [];
    foreach ($lines as $line) {
        $line = (int) $line;
        if ($line > 0) {
            $wanted[$line] = true;
        }
    }
    if ($wanted === []) {
        return null;
    }
    $header = $csv->getHeader();
    $rows = [];
    foreach ($csv->getRecords() as $offset => $row) {
        $line = $offset + 1;
        if (isset($wanted[$line])) {
            $rows[$line] = csvRecordCells($header, $row);
        }
    }

    return $rows === [] ? null : ['header' => array_values($header), 'rows' => $rows];
}

/** @return array<string, mixed> */
function csvStoredReport(?string $encoded): array
{
    if ($encoded === null || $encoded === '') {
        return [];
    }
    $report = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);

    return is_array($report) ? $report : [];
}

/**
 * @param array<string, mixed> $stored
 * @param array<string, int|list<int>> $fallback
 * @return array<string, int|list<int>>
 */
function csvStoredSkipReasons(array $stored, array $fallback): array
{
    $skipped = is_array($stored['skipped'] ?? null) ? $stored['skipped'] : [];
    $reasons = [];
    foreach ($fallback as $reason => $lines) {
        $reasons[$reason] = $skipped[$reason] ?? $lines;
    }

    return $reasons;
}

/** @return list<array{reason: string, label: string, count: int, rows: list<int>}> */
function csvSkipDetails(array $reasons): array
{
    $details = [];
    foreach (ImportBatchService::explain($reasons) as $reason => $item) {
        $details[] = ['reason' => $reason] + $item;
    }

    return $details;
}

function csvDuplicateReview(Reader $csv, array $mapping, ImportPersonMatcher $people): array
{
    $mapping = array_filter($mapping, static fn (string $field): bool => in_array($field, [
        'FirstName', 'LastName', 'ExternalPersonID', 'Email', 'WorkEmail', 'HomePhone', 'WorkPhone', 'MobilePhone', 'FamilyID',
    ], true));
    $duplicates = [];
    foreach ($csv->getRecords() as $offset => $row) {
        $data = [];
        foreach (csvMappedCells($row, $mapping) as ['field' => $field, 'value' => $value]) {
            $data[$field] = InputUtils::sanitizeText($value);
        }
        // A row with a blank name cell only stands for the saved person it names by ID, so it cannot be kept separate.
        $nameFromSaved = empty($data['FirstName']) || empty($data['LastName']);
        if ($people->lacksName($data)) {
            continue;
        }
        $data = $people->withSavedName($data);
        $matches = $people->duplicateCandidates($data);
        if ($matches === []) {
            continue;
        }
        $externalId = $data['ExternalPersonID'] ?? '';
        $exact = $externalId !== '' && $people->byExternalId($externalId) !== null;
        $candidates = [];
        foreach ($matches as $id => $evidence) {
            $candidates[] = ['id' => $id, 'name' => $people->nameFor($id), 'evidence' => $evidence['value'], 'matchedOn' => $evidence['kind']];
        }
        $duplicates[$offset + 1] = [
            'line' => $offset + 1,
            'name' => trim($data['FirstName'] . ' ' . $data['LastName']),
            'exact' => $exact,
            'nameFromSaved' => $nameFromSaved,
            'csvFamilyId' => $data['FamilyID'] ?? '',
            'candidates' => $candidates,
        ];
    }
    return $duplicates;
}

function csvDuplicateDecisions(array $duplicates, mixed $decisions): array
{
    if (!is_array($decisions) || count($decisions) !== count($duplicates)) {
        throw new DomainException(gettext('Review the possible duplicates before importing.'));
    }
    $matches = [];
    foreach ($duplicates as $line => $duplicate) {
        $choice = $decisions[$line] ?? null;
        if ($choice === 'both' && empty($duplicate['nameFromSaved'])) {
            $matches[$line] = null;
            continue;
        }
        if (!is_int($choice) || !in_array($choice, array_column($duplicate['candidates'], 'id'), true)) {
            throw new DomainException(gettext('Review the possible duplicates before importing.'));
        }
        $matches[$line] = $choice;
    }
    return $matches;
}

function csvRepeatedNameDecisions(array $repeatedNames, mixed $decisions): array
{
    if (!is_array($decisions)) {
        throw new DomainException(gettext('Invalid import request'));
    }
    $resolved = [];
    foreach ($repeatedNames as $entry) {
        $line = $entry['line'];
        $choice = $decisions[$line] ?? 'separate';
        if ($choice !== 'separate' && $choice !== 'same') {
            throw new DomainException(gettext('Invalid import request'));
        }
        $resolved[$line] = $choice === 'same' ? -$entry['firstLine'] : null;
    }
    return $resolved;
}

/**
 * @param array<int|string, string> $externalIds
 */
function csvHasFamilyId(string $familyId, array $externalIds): bool
{
    // A mapped External Family ID can identify the household using source ID "0".
    return !empty($familyId) || ($familyId === '0' && isset($externalIds[0]));
}

/**
 * Check external IDs before writing and collect the first External Family ID
 * supplied for each source Family ID.
 *
 * @param iterable<int, array<string, string|null>> $records rows keyed by their file offset
 * @param array<string, string> $mapping CSV header => CRM field key
 * @return array{rowErrors: list<array{row: int, column: string, field: string, message: string}>, externalIds: array<int|string, string>}
 */
function scanCsvExternalIds(iterable $records, array $mapping): array
{
    if (!in_array('ExternalPersonID', $mapping, true) && !in_array('ExternalFamilyID', $mapping, true)) {
        return ['rowErrors' => [], 'externalIds' => []];
    }

    $mapping = array_filter(
        $mapping,
        static fn (string $field): bool => in_array($field, ['FirstName', 'LastName', 'ExternalPersonID', 'FamilyID', 'ExternalFamilyID'], true)
    );
    $personErrors = [];
    $familyErrors = [];
    $externalIds = [];
    foreach ($records as $offset => $row) {
        $data = [];
        $columnFor = [];
        foreach (csvMappedCells($row, $mapping) as $header => ['field' => $field, 'value' => $value]) {
            $data[$field] = InputUtils::sanitizeText($value);
            $columnFor[$field] = $header;
        }
        if (empty($data['FirstName']) || empty($data['LastName'])) {
            continue;
        }

        $sourceRow = $offset + 1;
        $externalPersonId = $data['ExternalPersonID'] ?? '';
        if (!Person::externalIdFits($externalPersonId)) {
            $personErrors[] = [
                'row'     => $sourceRow,
                'column'  => $columnFor['ExternalPersonID'],
                'field'   => 'ExternalPersonID',
                'message' => sprintf(
                    gettext('Row %d, column "%s" (External Person ID): %d characters, the limit is %d.'),
                    $sourceRow,
                    $columnFor['ExternalPersonID'],
                    mb_strlen($externalPersonId, 'UTF-8'),
                    Person::EXTERNAL_ID_MAX_LENGTH
                ),
            ];
        }

        $externalFamilyId = $data['ExternalFamilyID'] ?? '';
        if (!Family::externalIdFits($externalFamilyId)) {
            $familyErrors[] = [
                'row'     => $sourceRow,
                'column'  => $columnFor['ExternalFamilyID'],
                'field'   => 'ExternalFamilyID',
                'message' => sprintf(
                    gettext('Row %d, column "%s" (External Family ID): %d characters, the limit is %d.'),
                    $sourceRow,
                    $columnFor['ExternalFamilyID'],
                    mb_strlen($externalFamilyId, 'UTF-8'),
                    Family::EXTERNAL_ID_MAX_LENGTH
                ),
            ];
            continue;
        }
        $familyId = $data['FamilyID'] ?? '';
        if ($familyId !== '' && $externalFamilyId !== '') {
            $externalIds[$familyId] ??= $externalFamilyId;
        }
    }

    return ['rowErrors' => array_merge($personErrors, $familyErrors), 'externalIds' => $externalIds];
}

/**
 * The one active family holding an External Family ID, or null when none or several do.
 */
function findFamilyByExternalId(ConnectionInterface $con, string $externalId): ?Family
{
    $families = FamilyQuery::create()
        ->filterByExternalId($externalId, Criteria::EQUAL)
        ->where('CAST(Family.ExternalId AS BINARY) = ?', $externalId)
        ->filterByDateDeactivated(null, Criteria::ISNULL)
        ->limit(2)
        ->find($con);

    return $families->count() === 1 ? $families->getFirst() : null;
}

$app->group('/api/import', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/admin/api/import/csv/families",
     *     summary="Download a CSV import template for families (Admin role required)",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="CSV file attachment"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->get('/csv/families', function (Request $request, Response $response, array $_args): Response {
        // Generate the template live from the current catalog. Core columns
        // keep their plain label ("First Name"); extension columns get a
        // "(Person Custom)" / "(Family Property)" suffix so the source is
        // visible in Excel and a person-custom named "Notes" doesn't clash
        // with a family-property named "Notes" in the final header row. The
        // importer strips the suffix when auto-mapping (see autoMapHeader).
        $catalog = buildCsvImportFieldCatalog();
        $headers = [];
        $seen    = []; // case-insensitive duplicate guard — worst-case safety net
        foreach ($catalog as $field) {
            $header = csvColumnHeaderFor($field);
            $key    = strtolower($header);
            $suffix = 2;
            while (isset($seen[$key])) {
                $header = csvColumnHeaderFor($field) . ' (' . $suffix . ')';
                $key    = strtolower($header);
                $suffix++;
            }
            $seen[$key] = true;
            $headers[]  = $header;
        }

        // Header row only: example people in the file were imported by accident
        // when staff appended their own rows (#13431). The import page shows
        // an example instead.
        $exporter = new CsvExporter();
        $exporter->insertHeaders($headers);

        $response = $response->withHeader('Content-Type', 'text/csv');
        $response = $response->withHeader('Content-Disposition', 'attachment; filename="csv-families-template.csv"');
        $response->getBody()->write($exporter->getContent());

        return $response;
    });
    /**
     * @OA\Post(
     *     path="/admin/api/import/csv/attendance",
     *     summary="Check people in to an event from a CSV of IDs (Admin role required)",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(
     *         @OA\MediaType(mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="eventId", type="integer"),
     *                 @OA\Property(property="csvFile", type="string", format="binary")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Counts of checked-in, already checked-in and unmatched IDs",
     *         @OA\JsonContent(
     *             @OA\Property(property="checkedIn", type="integer"),
     *             @OA\Property(property="alreadyCheckedIn", type="integer"),
     *             @OA\Property(property="notFound", type="integer"),
     *             @OA\Property(property="unmatchedIds", type="array", @OA\Items(type="string"))
     *         )
     *     ),
     *     @OA\Response(response=400, description="Invalid file or no ID column"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required, or the CSRF token is missing"),
     *     @OA\Response(response=404, description="Event not found"),
     *     @OA\Response(response=409, description="Event is inactive")
     * )
     */
    $group->post('/csv/attendance', function (Request $request, Response $response, array $_args): Response {
        $body = (array) $request->getParsedBody();
        $event = EventQuery::create()->findPk(InputUtils::filterInt($body['eventId'] ?? 0));
        if ($event === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Event not found'), [], 404, null, $request);
        }
        if ((int) $event->getInActive() === 1) {
            return SlimUtils::renderErrorJSON($response, gettext('Cannot check in to an inactive event. Activate the event first.'), [], 409, null, $request);
        }

        $upload = $request->getUploadedFiles()['csvFile'] ?? null;
        $uploadError = csvUploadError($upload);
        if ($uploadError !== null) {
            return SlimUtils::renderErrorJSON($response, $uploadError, [], 400, null, $request);
        }

        try {
            $attendanceIds = readAttendanceCsvIds((string) $upload->getStream());
        } catch (\League\Csv\Exception $e) {
            return SlimUtils::renderErrorJSON(
                $response,
                gettext('Could not parse the CSV file. Check that it is a valid comma-separated file with a header row.'),
                ['details' => $e->getMessage()],
                400,
                null,
                $request,
            );
        }
        if ($attendanceIds === null) {
            return SlimUtils::renderErrorJSON(
                $response,
                sprintf(gettext('The CSV file needs an ID column. Name its header one of: %s'), implode(', ', ATTENDANCE_ID_HEADERS)),
                [],
                400,
                null,
                $request,
            );
        }

        return SlimUtils::renderJSON($response, (new AttendanceImportService())->checkIn($event, $attendanceIds['ids'], $attendanceIds['namespace']));
    })->add(new CSRFMiddleware());


    $uploadCsv = function (Request $request, Response $response, array $args): Response {
        $mode = $args['mode'];
        $source = ImportSourceProfiles::resolve(((array) $request->getParsedBody())['source'] ?? null);
        $uploadedFiles = $request->getUploadedFiles();

        $tooLarge = static fn (): Response => SlimUtils::renderErrorJSON($response, sprintf(gettext('File size exceeds the server limit of %s'), SystemService::getMaxUploadFileSize()), [], 413, null, $request);

        if (empty($uploadedFiles['csvFile'])) {
            return SlimUtils::isBodyDiscardedForSize($request)
                ? $tooLarge()
                : SlimUtils::renderErrorJSON($response, gettext('No file uploaded'), [], 400, null, $request);
        }

        $upload = $uploadedFiles['csvFile'];

        if (in_array($upload->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return $tooLarge();
        }
        if ($upload->getError() !== UPLOAD_ERR_OK) {
            return SlimUtils::renderErrorJSON($response, gettext('File upload error'), [], 400, null, $request);
        }

        if (!str_ends_with(strtolower((string) $upload->getClientFilename()), '.csv')) {
            return SlimUtils::renderErrorJSON($response, gettext('Only .csv files are accepted'), [], 400, null, $request);
        }

        discardCsvImports($mode);
        $token = bin2hex(random_bytes(16));
        $tmpPath = sys_get_temp_dir() . '/churchcrm-csv-' . $token . '.csv';
        // tempnam creates a private file for the uploaded contact and roster data.
        $stagingPath = tempnam(sys_get_temp_dir(), 'churchcrm-import-');
        if ($stagingPath === false) {
            return SlimUtils::renderErrorJSON($response, gettext('File upload error'), [], 500, null, $request);
        }
        try {
            $stream = $upload->getStream()->detach();
            if (!is_resource($stream)) {
                return SlimUtils::renderErrorJSON($response, gettext('File upload error'), [], 500, null, $request);
            }
            try {
                $written = file_put_contents($stagingPath, $stream);
            } finally {
                fclose($stream);
            }
            if ($written === false || $written !== $upload->getSize()) {
                return SlimUtils::renderErrorJSON($response, gettext('File upload error'), [], 500, null, $request);
            }
            CsvEncoding::assertUtf8($stagingPath);
            if (!rename($stagingPath, $tmpPath)) {
                return SlimUtils::renderErrorJSON($response, gettext('File upload error'), [], 500, null, $request);
            }
        } catch (\InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, null, $request);
        } finally {
            if (is_file($stagingPath)) {
                unlink($stagingPath);
            }
        }
        $_SESSION['csv_import_tokens'][$token] = ['mode' => $mode, 'filename' => $upload->getClientFilename()];

        // Parse headers and grab first data row as sample. League\Csv throws
        // SyntaxError when the header row has duplicate column names (common
        // when a user manually adds columns to the template). Catch it and
        // return a clean 400 instead of a raw 500.
        try {
            $csv = CsvDelimiter::reader($tmpPath);
            $csv->setHeaderOffset(0);
            $headers = $csv->getHeader();

            // First row as before, plus up to three non-blank values per column
            // so similar columns can be told apart (#13435). The scan stops at
            // 200 rows so a large file does not slow the upload.
            $sample = null;
            $samples = array_fill_keys($headers, []);
            $missing = count($headers);
            foreach ($csv->getRecords() as $offset => $record) {
                $sample ??= $record;
                foreach ($headers as $header) {
                    $value = trim((string) ($record[$header] ?? ''));
                    if ($value !== '' && count($samples[$header]) < 3) {
                        $samples[$header][] = $value;
                        if (count($samples[$header]) === 3) {
                            $missing--;
                        }
                    }
                }
                if ($missing === 0 || $offset >= 200) {
                    break;
                }
            }
        } catch (\League\Csv\SyntaxError $e) {
            @unlink($tmpPath);
            unset($_SESSION['csv_import_tokens'][$token]);
            return SlimUtils::renderErrorJSON(
                $response,
                gettext('Your CSV has duplicate column names. Rename the duplicate columns (e.g. add "(2)" to the second one) and upload again.'),
                [],
                400,
                $e,
                $request,
            );
        } catch (\League\Csv\Exception $e) {
            @unlink($tmpPath);
            unset($_SESSION['csv_import_tokens'][$token]);
            return SlimUtils::renderErrorJSON(
                $response,
                gettext('Could not parse the CSV file. Check that it is a valid comma-separated file with a header row.'),
                [],
                400,
                $e,
                $request,
            );
        }

        $fieldCatalog = $mode === 'roster' ? csvRosterFieldCatalog() : buildCsvImportFieldCatalog();

        // Use custom/property entries (everything past the core columns) as auto-map fallback
        $extensionFields = array_slice($fieldCatalog, count(csvCoreFieldLabels()));

        $mappings = [];
        $usedRosterFields = [];
        foreach ($headers as $header) {
            if ($mode === 'roster') {
                $field = autoMapRosterHeader($header);
                if ($field !== null && isset($usedRosterFields[$field])) {
                    $field = null;
                }
                if ($field !== null) {
                    $usedRosterFields[$field] = true;
                }
                $mappings[$header] = $field;
            } else {
                $mappings[$header] = match (true) {
                    $source === ImportSourceProfiles::GENERIC => autoMapHeader($header, $extensionFields, $headers),
                    default => null,
                };
            }
        }
        if ($mode === 'csv') {
            $aliases = ImportSourceProfiles::peopleAliases($source);
            $suggestions = ImportSourceProfiles::suggestColumns($headers, $aliases);
            foreach ($suggestions as $field => $index) {
                $header = $headers[$index];
                if ($mappings[$header] === null && !in_array($field, $mappings, true)) {
                    $mappings[$header] = $field;
                }
            }
            if ($source !== ImportSourceProfiles::GENERIC) {
                $ignoredHeaders = array_map(mb_strtolower(...), ImportSourceProfiles::peopleIgnoredHeaders($source));
                foreach ($headers as $header) {
                    if ($mappings[$header] !== null || in_array(mb_strtolower(trim($header)), $ignoredHeaders, true)) {
                        continue;
                    }
                    $field = autoMapHeader($header, $extensionFields, $headers);
                    if ($field !== null && !isset($suggestions[$field])) {
                        $mappings[$header] = $field;
                    }
                }
            }
            // Spaced street headers match last, so custom fields, other columns and
            // spreadsheet profile suggestions keep precedence.
            foreach ($headers as $header) {
                $field = ['address 1' => 'Address1', 'address 2' => 'Address2'][strtolower(trim($header))] ?? null;
                if ($field !== null && $mappings[$header] === null && !in_array($field, $mappings, true)) {
                    $mappings[$header] = $field;
                }
            }
        }

        return SlimUtils::renderJSON($response, [
            'url'      => '',
            'token'    => $token,
            'headers'  => $headers,
            'mappings' => $mappings,
            'fields'   => $fieldCatalog,
            'sample'   => $sample,
            'samples'  => $samples,
            'groupTypes' => GroupImportService::groupTypes(),
        ]);
    };

    /**
     * @OA\Post(
     *     path="/admin/api/import/csv/upload",
     *     summary="Upload a CSV file and return headers with auto-detected field mappings",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(
     *         @OA\MediaType(mediaType="multipart/form-data",
     *             @OA\Schema(@OA\Property(property="csvFile", type="string", format="binary"))
     *         )
     *     ),
     *     @OA\Response(response=200, description="Headers and auto-mapped suggestions returned"),
     *     @OA\Response(response=400, description="Invalid file"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/csv/upload', $uploadCsv)->setArgument('mode', 'csv');

    /**
     * @OA\Post(
     *     path="/admin/api/import/roster/upload",
     *     summary="Upload a group roster and suggest column mappings",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\MediaType(mediaType="multipart/form-data",
     *         @OA\Schema(required={"csvFile"}, @OA\Property(property="csvFile", type="string", format="binary"))
     *     )),
     *     @OA\Response(response=200, description="Upload token, headers, sample, field mappings and group types"),
     *     @OA\Response(response=400, description="Invalid file"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/roster/upload', $uploadCsv)->setArgument('mode', 'roster');

    $discard = function (Request $request, Response $response, array $args): Response {
        discardCsvImports($args['mode']);

        return SlimUtils::renderSuccessJSON($response);
    };

    /**
     * @OA\Post(
     *     path="/admin/api/import/csv/discard",
     *     summary="Delete this session's uploaded people file when the import is started over",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Uploaded file deleted"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/csv/discard', $discard)->setArgument('mode', 'csv');

    /**
     * @OA\Post(
     *     path="/admin/api/import/roster/discard",
     *     summary="Delete this session's uploaded roster file when the import is started over",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Uploaded file deleted"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/roster/discard', $discard)->setArgument('mode', 'roster');

    /**
     * @OA\Post(
     *     path="/admin/api/import/csv/preview-groups",
     *     summary="Preview possible duplicates and groups in a people import",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object", required={"token","mapping"},
     *         @OA\Property(property="token", type="string", description="Session upload token"),
     *         @OA\Property(property="mapping", type="object", example={"FirstName":"FirstName","LastName":"LastName","Class":"Group"}),
     *         @OA\Property(property="groupType", type="integer", description="Required when the CSV references new groups")
     *     )),
     *     @OA\Response(response=200, description="Possible duplicate people, new groups, unresolved rows, group matches, new people whose name already exists, and rows whose group role the group does not have (unknownRoles)"),
     *     @OA\Response(response=400, description="Invalid upload token, mapping or group type"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/csv/preview-groups', function (Request $request, Response $response): Response {
        $body = (array) $request->getParsedBody();
        $token = $body['token'] ?? '';
        $mapping = (array) ($body['mapping'] ?? []);
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token) || ($_SESSION['csv_import_tokens'][$token]['mode'] ?? '') !== 'csv' ||
            !is_file(sys_get_temp_dir() . '/churchcrm-csv-' . $token . '.csv')) {
            return SlimUtils::renderErrorJSON($response, gettext('Upload session expired. Please upload the file again.'), [], 400, null, $request);
        }
        if ($mapping === [] || array_filter($mapping, static fn ($field): bool => !is_string($field))) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid import request'), [], 400, null, $request);
        }
        if (array_diff(['FirstName', 'LastName'], $mapping) !== []) {
            return SlimUtils::renderErrorJSON($response, gettext('Map a column to First Name and a column to Last Name. Rows without both names cannot be imported.'), [], 400, null, $request);
        }

        try {
            $withGroups = in_array('Group', $mapping, true);
            $type = $withGroups ? csvGroupType($body) : null;
            $csv = CsvDelimiter::reader(sys_get_temp_dir() . '/churchcrm-csv-' . $token . '.csv')->setHeaderOffset(0);
            $con = Propel::getReadConnection(PersonTableMap::DATABASE_NAME);
            $duplicates = csvDuplicateReview($csv, $mapping, new ImportPersonMatcher($con, withContacts: true));
            $contactReview = array_filter($duplicates, static fn (array $row): bool => !$row['exact']);
            $plan = $withGroups ? (new PeopleGroupImportService($con, new GroupImportService($con, $type)))
                ->plan($csv, $mapping, $contactReview) : [];
            $_SESSION['csv_group_previews'][$token] = csvGroupPreviewKey($mapping, $type, [$plan, $duplicates]);
            $preview = array_intersect_key($plan, array_flip(['newGroups', 'unresolved', 'reusedPeople', 'ambiguousPeople', 'newNamesakes', 'repeatedNames', 'blockedTeachers', 'unknownRoles']));
            if ($duplicates !== []) {
                $preview['duplicates'] = array_values($duplicates);
            }
            return SlimUtils::renderJSON($response, $preview);
        } catch (DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, null, $request);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Import failed. Please try again.'), [], 500, $e, $request);
        }
    });

    $processRoster = function (Request $request, Response $response, array $args): Response {
        $body = (array) $request->getParsedBody();
        $token = $body['token'] ?? '';
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token) || ($_SESSION['csv_import_tokens'][$token]['mode'] ?? '') !== 'roster') {
            return SlimUtils::renderErrorJSON($response, gettext('Upload session expired. Please upload the file again.'), [], 400, null, $request);
        }
        $tmpPath = sys_get_temp_dir() . '/churchcrm-csv-' . $token . '.csv';
        if (!is_file($tmpPath)) {
            return SlimUtils::renderErrorJSON($response, gettext('Upload session expired. Please upload the file again.'), [], 400, null, $request);
        }

        $execute = $args['action'] === 'execute';
        $mapping = (array) ($body['mapping'] ?? []);
        $resolutions = (array) ($body['resolutions'] ?? []);
        $con = $execute ? Propel::getWriteConnection(PersonTableMap::DATABASE_NAME) : Propel::getReadConnection(PersonTableMap::DATABASE_NAME);
        $locked = false;
        $transaction = false;
        try {
            $type = csvGroupType($body);
            if ($execute) {
                GroupImportService::lock($con);
                $locked = true;
                $con->beginTransaction();
                $transaction = true;
            }

            $csv = CsvDelimiter::reader($tmpPath)->setHeaderOffset(0);
            $roster = new GroupRosterImportService($con, $type);
            $plan = $roster->plan($csv, $mapping, $resolutions);
            $previewKey = csvGroupPreviewKey($mapping, $type, $plan);
            if (!$execute) {
                if ($plan['unmatched'] === [] || ($body['reviewUnmatched'] ?? false) === true) {
                    $_SESSION['csv_group_previews'][$token] = $previewKey;
                }
                return SlimUtils::renderJSON($response, $roster->preview($plan));
            }

            if (($_SESSION['csv_group_previews'][$token] ?? '') !== $previewKey) {
                throw new DomainException(gettext('Review the group import preview before importing.'));
            }
            $batchId = ImportBatchService::start($_SESSION['csv_import_tokens'][$token]['filename'], $con);
            $summary = $roster->execute($plan, $batchId);
            $unmatchedLines = array_map(intval(...), $summary['unmatchedPeopleRows']);
            $unresolvedLines = array_values(array_unique(array_map(intval(...), $plan['unresolved'] ?? [])));
            $teacherLines = array_values(array_unique(array_map(intval(...), array_column($summary['blockedTeachers'] ?? [], 'line'))));
            sort($unresolvedLines);
            sort($teacherLines);
            $skipped = GroupImportService::skipReasons($summary);
            $skipped['unresolvedGroup'] = $unresolvedLines;
            $skipped['teacher'] = $teacherLines;
            $skipped['unmatchedPerson'] = $unmatchedLines;
            $report = [
                'rows' => count($csv),
                'expected' => ['groups' => $summary['groupsCreated'], 'memberships' => $summary['membershipsAdded']],
                'skipped' => $skipped,
            ];
            // A roster matches people who are already saved, so importing a skipped row again does not add a person.
            $skippedStore = csvRowsByLine($csv, array_merge($unmatchedLines, $unresolvedLines, $teacherLines));
            if ($skippedStore !== null) {
                $skippedRows = csvSkippedRowsForReport($skippedStore, $mapping);
                if ($skippedRows['header'] !== []) {
                    $report['skippedRows'] = $skippedRows;
                }
            }
            $storedReport = csvStoredReport(ImportBatchService::finish($batchId, $con, $report));
            $con->commit();
            unset($_SESSION['csv_import_tokens'][$token], $_SESSION['csv_group_previews'][$token]);
            @unlink($tmpPath);
            TelemetryService::captureImportCompleted('roster');
            return SlimUtils::renderJSON($response, [
                'batchId' => $batchId,
                'skippedReasons' => csvSkipDetails(csvStoredSkipReasons($storedReport, [
                    'unmatchedPerson' => $unmatchedLines,
                    'unresolvedGroup' => $unresolvedLines,
                    'teacher' => $teacherLines,
                ])),
                'skippedCsv' => ImportBatchService::skippedCsv($storedReport, AuthenticationManager::getCurrentUser()->isFinanceEnabled()) !== null,
            ] + $summary);
        } catch (DomainException | VolunteerException $e) {
            if ($transaction) {
                $con->rollBack();
            }
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, null, $request);
        } catch (\Throwable $e) {
            if ($transaction) {
                $con->rollBack();
            }
            return SlimUtils::renderErrorJSON($response, gettext('Import failed. Please try again.'), [], 500, $e, $request);
        } finally {
            if ($locked) {
                GroupImportService::unlock($con);
            }
        }
    };

    /**
     * @OA\Post(
     *     path="/admin/api/import/roster/preview",
     *     summary="Resolve people and preview additions and duplicate skips per group",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object", required={"token","mapping"},
     *         @OA\Property(property="token", type="string", description="Session upload token"),
     *         @OA\Property(property="mapping", type="object", example={"Small Group":"Group","Member Number":"Person","Position":"GroupRole"}),
     *         @OA\Property(property="groupType", type="integer", description="Required when the CSV references new groups"),
     *         @OA\Property(property="resolutions", type="object", description="Person IDs selected for unmatched CSV row numbers"),
     *         @OA\Property(property="reviewUnmatched", type="boolean", description="Confirm that remaining unmatched rows can be skipped")
     *     )),
     *     @OA\Response(response=200, description="Per-group counts, new groups, unresolved group rows, unmatched people, skipped Teacher rows (blockedTeachers) and rows whose group role the group does not have (unknownRoles)"),
     *     @OA\Response(response=400, description="Invalid upload token, mapping, group type or selected person"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/roster/preview', $processRoster)->setArgument('action', 'preview');

    /**
     * @OA\Post(
     *     path="/admin/api/import/roster/execute",
     *     summary="Commit an unchanged, reviewed group roster import",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object", required={"token","mapping"},
     *         @OA\Property(property="token", type="string", description="Session upload token associated with the reviewed preview"),
     *         @OA\Property(property="mapping", type="object", example={"Small Group":"Group","Member Number":"Person"}),
     *         @OA\Property(property="groupType", type="integer", description="Group type from the reviewed preview"),
     *         @OA\Property(property="resolutions", type="object", description="Person IDs selected for unmatched CSV row numbers")
     *     )),
     *     @OA\Response(response=200, description="Group and membership totals, unmatched person row numbers, skipped Teacher rows (blockedTeachers) and batchId, the import batch whose verification page is /admin/import/batches/{batchId}"),
     *     @OA\Response(response=400, description="Invalid upload, mapping, type or selected person, or the preview is missing or stale"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/roster/execute', $processRoster)->setArgument('action', 'execute');
    /**
     * @OA\Post(
     *     path="/admin/api/import/csv/execute",
     *     summary="Execute a CSV import using a previously uploaded file and column mapping",
     *     tags={"Import"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Import totals and batchId, the import batch whose verification page is /admin/import/batches/{batchId}"),
     *     @OA\Response(response=400, description="Invalid token or mapping"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Admin role required")
     * )
     */
    $group->post('/csv/execute', function (Request $request, Response $response, array $_args): Response {
        $body = (array) $request->getParsedBody();
        $token = $body['token'] ?? '';
        $mapping = (array) ($body['mapping'] ?? []);

        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token) || $mapping === [] ||
            array_filter($mapping, static fn ($field): bool => !is_string($field))) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid import request'), [], 400, null, $request);
        }
        if (array_diff(['FirstName', 'LastName'], $mapping) !== []) {
            return SlimUtils::renderErrorJSON($response, gettext('Map a column to First Name and a column to Last Name. Rows without both names cannot be imported.'), [], 400, null, $request);
        }

        if (($_SESSION['csv_import_tokens'][$token]['mode'] ?? '') !== 'csv') {
            return SlimUtils::renderErrorJSON($response, gettext('Upload session expired. Please upload the file again.'), [], 400, null, $request);
        }
        $tmpPath = sys_get_temp_dir() . '/churchcrm-csv-' . $token . '.csv';
        if (!file_exists($tmpPath)) {
            return SlimUtils::renderErrorJSON($response, gettext('Upload session expired. Please upload the file again.'), [], 400, null, $request);
        }

        $csv = CsvDelimiter::reader($tmpPath);
        $csv->setHeaderOffset(0);

        // Reject the whole file before writing anything, so a bad row never
        // leaves a partial import behind.
        $scan = scanCsvExternalIds($csv->getRecords(), $mapping);
        $rowErrors = $scan['rowErrors'];
        if ($rowErrors !== []) {
            @unlink($tmpPath);

            return SlimUtils::renderErrorJSON(
                $response,
                gettext('Nothing was imported. Correct these rows in your file and upload it again.')
                    . ' ' . implode(' ', array_column($rowErrors, 'message')),
                ['rowErrors' => $rowErrors],
                400,
                null,
                $request,
            );
        }

        $con = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $withGroups = in_array('Group', $mapping, true);
        $locked = false;
        $transaction = false;
        $groupSummary = [];
        $resolvedPeople = [];
        $writtenPersonIds = [];
        $reusedExternalIds = [];

        $imported = 0;
        $updated = 0;
        $updatedPeopleIds = [];
        $skipRows = array_fill_keys(['noName', 'ambiguousPerson', 'usedExisting', 'existingPerson', 'unavailablePerson'], []);
        $skippedCsvRows = [];
        $skippedReasons = [];
        $createdFamilyIds = [];
        $claimedFamilyIds = [];
        $unused = new CsvUnusedValues();

        // List IDs are stable schema constants: 1 = Classifications, 2 = Family Roles
        $classificationListId = 1;
        $familyRoleListId     = 2;

        // Build classification name → ID lookup
        $classificationMap = [];
        foreach (ListOptionQuery::create()->filterById($classificationListId)->find() as $cls) {
            $classificationMap[strtolower($cls->getOptionName())] = $cls->getOptionId();
        }

        $gradeMap = [];
        foreach (GradeService::names() as $gradeId => $gradeName) {
            $gradeMap[mb_strtolower($gradeName)] = $gradeId;
        }

        // Build family role name → ID lookup
        $familyRoleMap = [];
        foreach (ListOptionQuery::create()->filterById($familyRoleListId)->find() as $role) {
            $familyRoleMap[strtolower($role->getOptionName())] = $role->getOptionId();
        }

        $personCustomNames = [];
        // Load custom-field type_ID maps once so we can cast values on write.
        // Keys are the raw column names in `person_custom` / `family_custom` (e.g. "c1", "c2").
        $personCustomTypes = [];
        foreach (PersonCustomMasterQuery::create()->find() as $cf) {
            // getId() already returns the raw column name ("c3") — do NOT
            // prepend 'c'. The writer's isset($personCustomTypes[$col])
            // check must match on "c3", not "cc3".
            $personCustomTypes[$cf->getId()] = (int) $cf->getTypeId();
            $personCustomNames[$cf->getId()] = (string) $cf->getName();
        }
        $familyCustomTypes = [];
        $familyCustomNames = [];
        foreach (FamilyCustomMasterQuery::create()->find() as $cf) {
            $familyCustomTypes[$cf->getField()] = (int) $cf->getTypeId();
            $familyCustomNames[$cf->getField()] = (string) $cf->getName();
        }

        // Build allow-lists of property IDs per class (so a spoofed mapping
        // payload can't assign a family property to a person and vice versa),
        // keyed by pro_ID with pro_Prompt as the value. The prompt text drives
        // whether a property is treated as boolean (no prompt) or free-text
        // (prompted) on write. See writeProperties().
        $personPropPrompts = [];
        foreach (PropertyQuery::create()->filterByProClass('p')->filterByProActive(true)->find() as $prop) {
            $personPropPrompts[(int) $prop->getProId()] = (string) $prop->getProPrompt();
        }
        $familyPropPrompts = [];
        $familyPropNames = [];
        foreach (PropertyQuery::create()->filterByProClass('f')->filterByProActive(true)->find() as $prop) {
            $familyPropPrompts[(int) $prop->getProId()] = (string) $prop->getProPrompt();
            $familyPropNames[(int) $prop->getProId()] = $prop->getProName();
        }

        // Fallback default country from system settings — matches the interactive
        // person and family editors so rows whose
        // CSV omits a Country aren't silently stored blank and rendered as the
        // first country in the dropdown (Afghanistan). See issue #4347.
        $defaultCountry = AddressDefaults::country();
        $emailPolicy = new SignInEmailPolicy();

        try {
            $type = $withGroups ? csvGroupType($body) : null;
            // Serialize preview validation and writes across CSV imports.
            GroupImportService::lock($con);
            $locked = true;
            $con->beginTransaction();
            $transaction = true;
            $writesEnvelopes = EnvelopeService::importLocksEnvelopeSettings(
                AuthenticationManager::getCurrentUser()->isFinanceEnabled(),
                in_array('Envelope', $mapping, true),
            );
            if ($writesEnvelopes) {
                EnvelopeService::lockEnvelopeSettings($con);
            }

            $people = new ImportPersonMatcher($con, withContacts: true);
            $duplicates = csvDuplicateReview($csv, $mapping, $people);
            $contactReview = array_filter($duplicates, static fn (array $row): bool => !$row['exact']);
            $plan = [];
            if ($withGroups) {
                $groups = new GroupImportService($con, $type);
                $plan = (new PeopleGroupImportService($con, $groups))->plan($csv, $mapping, $contactReview);
                $groupSummary = GroupImportService::summary($plan);
            }
            if (($withGroups || $duplicates !== [] || isset($_SESSION['csv_group_previews'][$token])) &&
                ($_SESSION['csv_group_previews'][$token] ?? '') !== csvGroupPreviewKey($mapping, $type, [$plan, $duplicates])) {
                throw new DomainException($duplicates !== []
                    ? gettext('Review the possible duplicates before importing.')
                    : gettext('Review the group import preview before importing.'));
            }
            $decisions = csvDuplicateDecisions($duplicates, $body['duplicateDecisions'] ?? []);
            $repeatedDecisions = csvRepeatedNameDecisions($plan['repeatedNames'] ?? [], $body['repeatedNameDecisions'] ?? []);

            $peopleBySourceFamily = [];
            foreach ($duplicates as $line => $duplicate) {
                $familyId = $duplicate['csvFamilyId'];
                if ($decisions[$line] !== null && csvHasFamilyId($familyId, $scan['externalIds'])) {
                    $peopleBySourceFamily['id:' . $familyId][] = $decisions[$line];
                }
            }
            // Resolve reused families before writing rows so row order cannot split a household.
            $familyCache = ImportPersonMatcher::familiesForReusedPeople($peopleBySourceFamily, $con);
            foreach ($familyCache as $family) {
                $claimedFamilyIds[$family->getId()] = true;
            }
            $batchId = ImportBatchService::start($_SESSION['csv_import_tokens'][$token]['filename'], $con);
            $header = $csv->getHeader();
            $recordSkip = static function (string $reason, int $line, array $row) use (&$skipRows, &$skippedCsvRows, $header): void {
                $skipRows[$reason][] = $line;
                $skippedCsvRows[$line] = csvRecordCells($header, $row);
            };

            foreach ($csv->getRecords() as $offset => $row) {
                // Partition the mapping into core / person-custom / family-custom / properties
                $data           = [];
                $personCustoms  = [];
                $familyCustoms  = [];
                $personProps    = [];
                $familyProps    = [];
                foreach (csvMappedCells($row, $mapping) as ['field' => $crmField, 'value' => $value]) {
                    if (str_starts_with($crmField, CSV_PERSON_CUSTOM_PREFIX)) {
                        $col = substr($crmField, strlen(CSV_PERSON_CUSTOM_PREFIX));
                        if (preg_match('/^c\d+$/', $col) && isset($personCustomTypes[$col])) {
                            $personCustoms[$col] = $value;
                        }
                    } elseif (str_starts_with($crmField, CSV_FAMILY_CUSTOM_PREFIX)) {
                        $col = substr($crmField, strlen(CSV_FAMILY_CUSTOM_PREFIX));
                        if (preg_match('/^c\d+$/', $col) && isset($familyCustomTypes[$col])) {
                            $familyCustoms[$col] = $value;
                        }
                    } elseif (str_starts_with($crmField, CSV_PERSON_PROP_PREFIX)) {
                        $proId = (int) substr($crmField, strlen(CSV_PERSON_PROP_PREFIX));
                        if ($proId > 0 && array_key_exists($proId, $personPropPrompts)) {
                            $personProps[$proId] = $value;
                        }
                    } elseif (str_starts_with($crmField, CSV_FAMILY_PROP_PREFIX)) {
                        $proId = (int) substr($crmField, strlen(CSV_FAMILY_PROP_PREFIX));
                        if ($proId > 0 && array_key_exists($proId, $familyPropPrompts)) {
                            $familyProps[$proId] = $value;
                        }
                    } else {
                        // Core person/family fields are not prompted and were stored raw
                        // before this fix. Sanitize at import to strip HTML/script tags so
                        // that sinks which render names, addresses, etc. without escaping
                        // cannot be exploited via a crafted CSV (GHSA-9fgc-76p2-8mxh).
                        $data[$crmField] = InputUtils::sanitizeText($value);
                    }
                }

                $line = $offset + 1;
                // A saved person lets the row through without a name cell; the name setters below get what the CSV supplied.
                if ($people->lacksName($data)) {
                    $recordSkip('noName', $line, $row);
                    continue;
                }

                $unused->line = $line;
                $rowName = $people->withSavedName($data);
                $unused->name = trim(($rowName['FirstName'] ?? '') . ' ' . ($rowName['LastName'] ?? ''));
                $familyEnvelopeRejected = false;
                $placements = $withGroups ? ($plan['rows'][$line] ?? []) : [];
                $externalId = $data['ExternalPersonID'] ?? '';
                $personId = $externalId !== ''
                    ? ($people->byExternalId($externalId) ?? $reusedExternalIds[$externalId] ?? null)
                    : ($plan['personMatches'][$line] ?? null);
                if (array_key_exists($line, $decisions)) {
                    $personId = $decisions[$line];
                    if ($personId === null && $externalId !== '' && $people->byExternalId($externalId) !== null) {
                        // The record already holding the ID keeps its unique import identity.
                        $externalId = '';
                    }
                } elseif (array_key_exists($line, $repeatedDecisions)) {
                    $personId = $repeatedDecisions[$line];
                }
                if ($personId === 0) {
                    $recordSkip('ambiguousPerson', $line, $row);
                    continue;
                }
                if ($personId !== null && $personId < 0) {
                    $personId = $resolvedPeople[-$personId];
                }
                // A person takes one row per file, so a repeated ID never overwrites the earlier row.
                if ($personId !== null && (isset($contactReview[$line]) || $externalId === '' || isset($reusedExternalIds[$externalId]) || isset($writtenPersonIds[$personId]))) {
                    $resolvedPeople[$line] = $personId;
                    if (isset($contactReview[$line]) && $externalId !== '') {
                        // Later rows with this ID are the same person, not a new one.
                        $reusedExternalIds[$externalId] ??= $personId;
                    }
                    foreach ($placements as $key) {
                        if (!isset($plan['blocked'][$line][$key])) {
                            $groups->add($plan['groups'][$key], $personId, $data['GroupRole'] ?? '', $groupSummary, $batchId);
                        }
                    }
                    $recordSkip(isset($decisions[$line]) ? 'usedExisting' : 'existingPerson', $line, $row);
                    continue;
                }
                $person = $personId === null ? new Person() : PersonQuery::create()
                    ->filterById($personId)
                    ->lockForUpdate()
                    ->findOne($con);
                if ($person === null || $person->isDeceased()) {
                    $recordSkip('unavailablePerson', $line, $row);
                    continue;
                }
                $isNew = $person->isNew();
                $oldEmail = $isNew ? null : (string) $person->getEmail();
                $before = $isNew ? null : ImportBatchService::personState((int) $person->getId(), array_keys($personProps), $con);

                // The row's own Country, before the default fills a blank one in.
                $rowCountry = trim((string) ($data['Country'] ?? ''));
                if ($isNew && empty($data['Country']) && $defaultCountry !== '') {
                    $data['Country'] = $defaultCountry;
                }

                // Resolve or create Family
                $csvFamilyId = $data['FamilyID'] ?? '';
                $externalFamilyId = $data['ExternalFamilyID'] ?? '';
                $hasCsvFamilyId = csvHasFamilyId($csvFamilyId, $scan['externalIds']);
                if ($hasCsvFamilyId) {
                    $externalFamilyId = $scan['externalIds'][$csvFamilyId] ?? '';
                    $familyKey = 'id:' . $csvFamilyId;
                } else {
                    // A new person with no family key gets a family of their own, so finance can attach their gifts later.
                    $familyKey = $externalFamilyId !== '' ? 'external:' . $externalFamilyId : 'row:' . $line;
                }
                $family = null;
                $createdFamilyOnRow = false;

                if ($isNew && $familyKey !== null) {
                    if (!isset($familyCache[$familyKey]) && $externalFamilyId !== '') {
                        $match = findFamilyByExternalId($con, $externalFamilyId);
                        // A family takes one Family ID per file, so two households sharing a number never merge.
                        if ($match !== null && (!$hasCsvFamilyId || !isset($claimedFamilyIds[$match->getId()]))) {
                            $familyCache[$familyKey] = $match;
                        }
                    }
                    if (isset($familyCache[$familyKey])) {
                        $family = $familyCache[$familyKey];
                    } else {
                        $family = new Family();
                        $family->setName(SurnameUtils::familyName((string) ($data['LastName'] ?? '')) ?: gettext('Unknown'));
                        if (!empty($data['Address1'])) $family->setAddress1($data['Address1']);
                        if (!empty($data['Address2'])) $family->setAddress2($data['Address2']);
                        if (!empty($data['City']))     $family->setCity($data['City']);
                        if (!empty($data['State']))    $family->setState($data['State']);
                        if (!empty($data['Zip']))      $family->setZip($data['Zip']);
                        if (!empty($data['Country']))  $family->setCountry($data['Country']);
                        // Optional second address (#9743). Family-level only — the
                        // person branch below deliberately does not read these keys.
                        if (!empty($data['SecondAddress1'])) $family->setSecondAddress1($data['SecondAddress1']);
                        if (!empty($data['SecondAddress2'])) $family->setSecondAddress2($data['SecondAddress2']);
                        if (!empty($data['SecondCity']))     $family->setSecondCity($data['SecondCity']);
                        if (!empty($data['SecondState']))    $family->setSecondState($data['SecondState']);
                        if (!empty($data['SecondZip']))      $family->setSecondZip($data['SecondZip']);
                        if (!empty($data['SecondCountry']))  $family->setSecondCountry($data['SecondCountry']);
                        // Family::preSave() clears the flag when no second address
                        // was supplied, so a stray "Yes" can never orphan it.
                        // Only recognised Yes/No values set the flag; anything else (e.g. a
                        // street address in a column headed "Mailing Address") is ignored.
                        if (!empty($data['MailingAddress'])) {
                            $isMailing = csvMailingFlag($data['MailingAddress']);
                            if ($isMailing !== null) {
                                $family->setSecondIsMailing($isMailing);
                            } else {
                                $unused->add(csvCoreFieldLabels()['MailingAddress'], (string) $data['MailingAddress'], gettext('Not a Yes or No value'));
                            }
                        }
                        if (!empty($data['HomePhone'])) $family->setHomePhone($data['HomePhone']);
                        if (!empty($data['Envelope'])) {
                            if (!$writesEnvelopes) {
                                $familyEnvelopeRejected = true;
                            } else {
                                $familyEnvelope = csvEnvelopeNumber($data['Envelope'], EnvelopeService::MAX_ENVELOPE);
                                if ($familyEnvelope !== null) {
                                    $rejected = EnvelopeService::personEnvelopesEnabled()
                                        && $familyEnvelope > 0
                                        && csvEnvelopeRejected(
                                            $unused,
                                            (string) $data['Envelope'],
                                            gettext('Already assigned to a person, so it was not imported'),
                                            fn () => EnvelopeService::guardFamily(0, $familyEnvelope, $con),
                                        );
                                    if ($rejected) {
                                        $familyEnvelopeRejected = true;
                                    } else {
                                        $family->setEnvelope($familyEnvelope);
                                    }
                                }
                            }
                        }
                        if (!empty($data['WeddingDate'])) {
                            // WeddingDate is a SQL DATE column — partial dates are not storable.
                            $wedding = DateTimeUtils::parseFullDate((string) $data['WeddingDate']);
                            if ($wedding !== null) {
                                $family->setWeddingdate($wedding);
                            } else {
                                $unused->add(csvCoreFieldLabels()['WeddingDate'], (string) $data['WeddingDate'], gettext('Not a readable date'));
                            }
                        }
                        // A string, so "0" and leading zeros survive.
                        if ($externalFamilyId !== '') $family->setExternalId($externalFamilyId);
                        $family->setDateEntered(date('YmdHis'));
                        $family->setEnteredBy(AuthenticationManager::getCurrentUser()->getId());
                        $family->setImportBatchId($batchId)->save($con);
                        $familyCache[$familyKey] = $family;
                        $createdFamilyIds[$family->getId()] = true;
                        $createdFamilyOnRow = true;

                        // Note provenance is a best-effort side effect — don't fail the import if the rewrite hits an edge case.
                        try {
                            markCreateNoteAsImported($con, familyId: $family->getId());
                        } catch (\Throwable $e) {
                            LoggerUtils::getAppLogger()->warning('CSV import: failed to mark family create-note as imported', [
                                'familyId' => $family->getId(),
                                'error'    => $e->getMessage(),
                            ]);
                        }
                    }

                    if ($hasCsvFamilyId) {
                        $claimedFamilyIds[$family->getId()] = true;
                    }

                    // Later members may supply custom values for a family created by this import.
                    if (isset($createdFamilyIds[$family->getId()])) {
                        foreach ($familyCustoms as $col => $raw) {
                            if (trim((string) $raw) !== '' && formatCustomFieldValue($familyCustomTypes[$col], (string) $raw) === null) {
                                $unused->add($familyCustomNames[$col] ?? $col, (string) $raw, gettext('Not a valid value for this custom field'));
                            }
                        }
                        writeCustomFields($con, 'family_custom', 'fam_ID', $family->getId(), $familyCustoms, $familyCustomTypes);
                        writeProperties($con, $family->getId(), $familyProps, $familyPropPrompts, $batchId);
                    }
                }

                $familyCreatedByImport = $family !== null && isset($createdFamilyIds[$family->getId()]);
                if (!$createdFamilyOnRow) {
                    // Exports may repeat household values on every member's row.
                    $problem = gettext('This value is only imported on the row that creates the family');
                    foreach (['SecondAddress1', 'SecondAddress2', 'SecondCity', 'SecondState', 'SecondZip', 'SecondCountry', 'MailingAddress', 'WeddingDate'] as $field) {
                        $value = $data[$field] ?? '';
                        if ($value !== '' && !($familyCreatedByImport && csvRepeatsFamilyValue($family, $field, $value))) {
                            $unused->add(csvCoreFieldLabels()[$field], $value, $problem);
                        }
                    }
                }
                if (!$familyCreatedByImport) {
                    $problem = gettext('This value is only imported for families created by this import');
                    foreach ($familyCustoms as $col => $raw) {
                        if ($raw !== '') {
                            $unused->add($familyCustomNames[$col], $raw, $problem);
                        }
                    }
                    foreach ($familyProps as $proId => $raw) {
                        if ($raw !== '') {
                            $unused->add($familyPropNames[$proId], $raw, $problem);
                        }
                    }
                }

                if (!empty($data['Title']))      $person->setTitle($data['Title']);
                if (!empty($data['FirstName']))  $person->setFirstName($data['FirstName']);
                if (!empty($data['MiddleName'])) $person->setMiddleName($data['MiddleName']);
                if (!empty($data['LastName']))   $person->setLastName($data['LastName']);
                if (!empty($data['Suffix']))     $person->setSuffix($data['Suffix']);
                // A member's own address and home phone override the family's, so a member
                // keeps a copy only when the row gives a different one; otherwise a later
                // change to the family address would not reach them (#13421).
                $sharesFamilyAddress = $family !== null && array_reduce(
                    ['Address1', 'Address2', 'City', 'State', 'Zip', 'Country'],
                    static fn (bool $same, string $field): bool => $same
                        && in_array($field === 'Country' ? $rowCountry : trim((string) ($data[$field] ?? '')), ['', trim((string) $family->{'get' . $field}())], true),
                    true
                );
                if (!$sharesFamilyAddress) {
                    if (!empty($data['Address1']))   $person->setAddress1($data['Address1']);
                    if (!empty($data['Address2']))   $person->setAddress2($data['Address2']);
                    if (!empty($data['City']))       $person->setCity($data['City']);
                    if (!empty($data['State']))      $person->setState($data['State']);
                    if (!empty($data['Zip']))        $person->setZip($data['Zip']);
                    if (!empty($data['Country']))    $person->setCountry($data['Country']);
                }
                if (!empty($data['HomePhone']) && trim((string) $data['HomePhone']) !== trim((string) $family?->getHomePhone())) {
                    $person->setHomePhone($data['HomePhone']);
                }
                if (!empty($data['WorkPhone']))  $person->setWorkPhone($data['WorkPhone']);
                if (!empty($data['MobilePhone'])) $person->setCellPhone($data['MobilePhone']);
                if (!empty($data['Email'])) {
                    $emailRefusal = $emailPolicy->changeRefusal($person, $data['Email'], AuthenticationManager::getCurrentUser());
                    if ($emailRefusal === null) {
                        $person->setEmail($data['Email']);
                    } else {
                        $unused->add(gettext('Email'), $data['Email'], $emailRefusal);
                    }
                }
                if (!empty($data['WorkEmail']))  $person->setWorkEmail($data['WorkEmail']);
                if (!empty($data['Envelope'])) {
                    // A new household keeps this legacy column on the family. Copying it onto the person makes one number match both.
                    // The person column now holds the same range as the family column.
                    $newHousehold = $family !== null && isset($createdFamilyIds[$family->getId()]);
                    $envelope = csvEnvelopeNumber($data['Envelope'], EnvelopeService::MAX_ENVELOPE);
                    $rawEnvelope = (string) $data['Envelope'];
                    if (!$writesEnvelopes) {
                        $unused->add(csvCoreFieldLabels()['Envelope'], $rawEnvelope, gettext('Finance permission required'));
                    } else {
                        $unused->checkEnvelope(csvCoreFieldLabels()['Envelope'], $data['Envelope'], EnvelopeService::MAX_ENVELOPE);
                        if ($newHousehold && !$familyEnvelopeRejected && $envelope !== null && $envelope > 0) {
                            $familyNumber = (int) $family->getEnvelope();
                            if ($familyNumber === 0) {
                                $rejected = EnvelopeService::personEnvelopesEnabled()
                                    && csvEnvelopeRejected(
                                        $unused,
                                        $rawEnvelope,
                                        gettext('Already assigned to a person, so it was not imported'),
                                        fn () => EnvelopeService::guardFamily((int) $family->getId(), $envelope, $con),
                                    );
                                if (!$rejected) {
                                    $family->setEnvelope($envelope);
                                    $family->save($con);
                                }
                            } elseif ($envelope !== $familyNumber) {
                                if (!EnvelopeService::personEnvelopesEnabled()) {
                                    $unused->add(
                                        csvCoreFieldLabels()['Envelope'],
                                        $rawEnvelope,
                                        gettext('This household already has a different envelope number, so it was not imported'),
                                    );
                                } else {
                                    $personId = $isNew ? 0 : (int) $person->getId();
                                    $rejected = csvEnvelopeRejected(
                                        $unused,
                                        $rawEnvelope,
                                        gettext('Already assigned to a family or another person, so it was not imported'),
                                        fn () => EnvelopeService::guardPerson($personId, $envelope, $con),
                                    );
                                    if (!$rejected) {
                                        $person->setEnvelope($envelope);
                                    }
                                }
                            }
                        } elseif (!$newHousehold && $envelope !== null && ($isNew || $envelope !== 0)) {
                            $personId = $isNew ? 0 : (int) $person->getId();
                            $rejected = EnvelopeService::personEnvelopesEnabled()
                                && $envelope > 0
                                && csvEnvelopeRejected(
                                    $unused,
                                    $rawEnvelope,
                                    gettext('Already assigned to a family or another person, so it was not imported'),
                                    fn () => EnvelopeService::guardPerson($personId, $envelope, $con),
                                );
                            if (!$rejected) {
                                $person->setEnvelope($envelope);
                            }
                        }
                    }
                }
                // A string, so "0" and leading zeros survive.
                if ($externalId !== '') $person->setExternalId($externalId);

                // Gender: Male=1, Female=2, unknown=0
                if (!empty($data['Gender'])) {
                    $gender = match (strtolower($data['Gender'])) {
                        'male', 'm', 'man', 'boy'     => 1,
                        'female', 'f', 'woman', 'girl' => 2,
                        default                        => 0,
                    };
                    if ($isNew || $gender !== 0) {
                        $person->setGender($gender);
                    }
                    if ($gender === 0) {
                        $unused->add(csvCoreFieldLabels()['Gender'], (string) $data['Gender'], gettext('Not a recognized gender'));
                    }
                }

                // Birth date — see DateTimeUtils::parsePartialDate() for accepted formats.
                // Year may be null for month-day-only inputs; BirthYear is nullable on Person.
                // A bare 4-digit year (e.g. "2020") returns month=0/day=0/year=YYYY — we
                // write BirthYear alone even when month and day are absent.
                if (!empty($data['BirthDate'])) {
                    $parsed = DateTimeUtils::parsePartialDate((string) $data['BirthDate']);
                    if ($parsed === null) {
                        $unused->add(csvCoreFieldLabels()['BirthDate'], (string) $data['BirthDate'], gettext('Not a readable date'));
                    }
                    if ($parsed !== null) {
                        if ($parsed['month'] > 0 && $parsed['day'] > 0) {
                            $person->setBirthMonth($parsed['month']);
                            $person->setBirthDay($parsed['day']);
                        }
                        if (isset($parsed['year']) && $parsed['year'] !== null) {
                            $person->setBirthYear($parsed['year']);
                        }
                    }
                }
                // Separate BirthYear / BirthMonth / BirthDay columns override the combined
                // BirthDate when present in the CSV. Each column is individually optional.
                if (isset($data['BirthYear']) && $data['BirthYear'] !== '') {
                    if (ctype_digit($data['BirthYear']) && strlen($data['BirthYear']) === 4) {
                        $person->setBirthYear((int) $data['BirthYear']);
                    } else {
                        $unused->add(csvCoreFieldLabels()['BirthYear'], (string) $data['BirthYear'], gettext('Not a four-digit year'));
                    }
                }
                if (isset($data['BirthMonth']) && $data['BirthMonth'] !== '') {
                    $bm = (int) $data['BirthMonth'];
                    if (ctype_digit($data['BirthMonth']) && $bm >= 1 && $bm <= 12) {
                        $person->setBirthMonth($bm);
                    } else {
                        $unused->add(csvCoreFieldLabels()['BirthMonth'], (string) $data['BirthMonth'], gettext('Not a month from 1 to 12'));
                    }
                }
                if (isset($data['BirthDay']) && $data['BirthDay'] !== '') {
                    $bd = (int) $data['BirthDay'];
                    if (ctype_digit($data['BirthDay']) && $bd >= 1 && $bd <= 31) {
                        // Cross-validate against the effective BirthMonth (set from
                        // the combined BirthDate or the standalone BirthMonth column
                        // above) when both are known. This matches checkdate() validation
                        // in the BirthDate path and prevents impossible dates like
                        // BirthMonth=2 / BirthDay=30 slipping through.
                        $effectiveBirthMonth = $person->getBirthMonth() ?? 0;
                        if ($effectiveBirthMonth <= 0 || checkdate($effectiveBirthMonth, $bd, 2000)) {
                            $person->setBirthDay($bd);
                        } else {
                            $unused->add(csvCoreFieldLabels()['BirthDay'], (string) $data['BirthDay'], gettext('Not a valid day for the birth month'));
                        }
                    } else {
                        $unused->add(csvCoreFieldLabels()['BirthDay'], (string) $data['BirthDay'], gettext('Not a day from 1 to 31'));
                    }
                }

                if (!empty($data['MembershipDate'])) {
                    // MembershipDate is a SQL DATE column — partial dates are not storable.
                    $member = DateTimeUtils::parseFullDate((string) $data['MembershipDate']);
                    if ($member !== null) {
                        $person->setMembershipDate($member);
                    } else {
                        $unused->add(csvCoreFieldLabels()['MembershipDate'], (string) $data['MembershipDate'], gettext('Not a readable date'));
                    }
                }

                // Classification: resolve name → ID (valid for any person, with or without family)
                if (!empty($data['Classification'])) {
                    $clsKey = strtolower($data['Classification']);
                    if (isset($classificationMap[$clsKey])) {
                        $person->setClsId($classificationMap[$clsKey]);
                    } else {
                        $unused->add(csvCoreFieldLabels()['Classification'], (string) $data['Classification'], gettext('No classification with this name'));
                    }
                }

                if (!empty($data['Grade'])) {
                    $gradeId = $gradeMap[mb_strtolower(trim($data['Grade']))] ?? null;
                    if ($isNew || $gradeId !== null) {
                        $person->setGradeId($gradeId);
                    }
                    if ($gradeId === null) {
                        $unused->add(csvCoreFieldLabels()['Grade'], (string) $data['Grade'], gettext('No grade with this name'));
                    }
                }

                if ($family !== null) {
                    $person->setFamId($family->getId());
                }

                if (!empty($data['FamilyRole'])) {
                    $roleKey = strtolower($data['FamilyRole']);
                    if ($person->getFamId() === null) {
                        $unused->add(csvCoreFieldLabels()['FamilyRole'], (string) $data['FamilyRole'], gettext('The person is not in a family'));
                    } elseif (isset($familyRoleMap[$roleKey])) {
                        $person->setFmrId($familyRoleMap[$roleKey]);
                    } else {
                        $unused->add(csvCoreFieldLabels()['FamilyRole'], (string) $data['FamilyRole'], gettext('No family role with this name'));
                    }
                }

                $actor = AuthenticationManager::getCurrentUser();
                if ($isNew) {
                    $person->setDateEntered(date('YmdHis'));
                    $person->setEnteredBy($actor->getId());
                    $person->setImportBatchId($batchId)->save($con);
                } elseif ($person->isModified()) {
                    $person->setDateLastEdited(new DateTime());
                    $person->setEditedBy($actor->getId());
                    $person->save($con);
                }
                $writtenPersonIds[$person->getId()] = true;
                if ($withGroups) {
                    $resolvedPeople[$line] = $person->getId();
                }
                foreach ($placements as $key) {
                    if (!isset($plan['blocked'][$line][$key])) {
                        $groups->add($plan['groups'][$key], $person->getId(), $data['GroupRole'] ?? '', $groupSummary, $batchId);
                    }
                }
                $emailPolicy->recordChange($person, $oldEmail, EmailChangeChannel::IMPORT, $actor);

                foreach ($personCustoms as $col => $raw) {
                    if (trim((string) $raw) !== '' && isset($personCustomTypes[$col]) && formatCustomFieldValue($personCustomTypes[$col], (string) $raw) === null) {
                        $unused->add($personCustomNames[$col] ?? $col, (string) $raw, gettext('Not a valid value for this custom field'));
                    }
                }
                if (!$isNew) {
                    // A blank or unreadable cell keeps the saved value.
                    $personCustoms = array_filter(
                        $personCustoms,
                        static fn (string $raw, string $col): bool => formatCustomFieldValue($personCustomTypes[$col], $raw) !== null,
                        ARRAY_FILTER_USE_BOTH,
                    );
                }
                writeCustomFields($con, 'person_custom', 'per_ID', $person->getId(), $personCustoms, $personCustomTypes);
                writeProperties($con, $person->getId(), $personProps, $personPropPrompts, $batchId);
                if (!$isNew) {
                    ImportBatchService::recordUpdate($batchId, (int) $person->getId(), $before, array_keys($personProps), $con);
                    $updated++;
                    if (count($updatedPeopleIds) < 100) {
                        $updatedPeopleIds[] = $person->getId();
                    }
                    continue;
                }

                $people->remember($person->getId(), $externalId, $person->getFirstName() . ' ' . $person->getLastName());
                try {
                    markCreateNoteAsImported($con, personId: $person->getId());
                } catch (\Throwable $e) {
                    LoggerUtils::getAppLogger()->warning('CSV import: failed to mark person create-note as imported', [
                        'personId' => $person->getId(),
                        'error'    => $e->getMessage(),
                    ]);
                }

                $imported++;
            }

            $keptSeparate = count(array_filter($decisions, static fn (?int $id): bool => $id === null));
            $downloadable = [];
            foreach ($skipRows as $lines) {
                foreach ($lines as $line) {
                    $downloadable[(int) $line] = true;
                }
            }
            $groupSkips = [];
            if ($withGroups) {
                $groupSkips = GroupImportService::skipReasons($groupSummary);
                $groupSkips['unresolvedGroup'] = ImportBatchService::listedSkipLines($plan['unresolved'] ?? [], $downloadable);
                $groupSkips['teacher'] = ImportBatchService::listedSkipLines(array_column($groupSummary['blockedTeachers'] ?? [], 'line'), $downloadable);
            }
            $report = [
                'rows' => count($csv),
                'expected' => ['people' => $imported, 'families' => count($createdFamilyIds)] + ($withGroups ? [
                    'groups' => $groupSummary['groupsCreated'],
                    'memberships' => $groupSummary['membershipsAdded'],
                ] : []),
                'skipped' => $skipRows + $groupSkips,
                'notes' => ['updated' => $updated, 'keptSeparate' => $keptSeparate],
                'updatedPeople' => $updatedPeopleIds,
                'unusedValues' => $unused->items,
                'unusedValuesTotal' => $unused->total,
            ];
            if ($skippedCsvRows !== []) {
                $skippedRows = csvSkippedRowsForReport(['header' => array_values($header), 'rows' => $skippedCsvRows], $mapping);
                if ($skippedRows['header'] !== []) {
                    $report['skippedRows'] = $skippedRows;
                }
            }
            $storedReport = csvStoredReport(ImportBatchService::finish($batchId, $con, $report));
            $skippedReasons = csvSkipDetails(csvStoredSkipReasons($storedReport, $skipRows));
            $skippedCsv = ImportBatchService::skippedCsv($storedReport, AuthenticationManager::getCurrentUser()->isFinanceEnabled()) !== null;
            $con->commit();
            unset($_SESSION['csv_import_tokens'][$token], $_SESSION['csv_group_previews'][$token]);
            @unlink($tmpPath);
            TelemetryService::captureImportCompleted('people');
        } catch (DomainException $e) {
            if ($transaction) {
                $con->rollBack();
            }
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, null, $request);
        } catch (\Throwable $e) {
            if ($transaction) {
                $con->rollBack();
            }
            $reference = bin2hex(random_bytes(4));

            return SlimUtils::renderErrorJSON(
                $response,
                sprintf(gettext('Nothing was imported because of an unexpected error. Try again. If it keeps failing, find reference %s in the ChurchCRM log, or quote it when you ask for help.'), $reference),
                ['reference' => $reference],
                500,
                $e,
                $request
            );
        } finally {
            if ($locked) {
                GroupImportService::unlock($con);
            }
        }

        return SlimUtils::renderJSON($response, [
            'batchId'  => $batchId,
            'imported' => $imported,
            'updated'  => $updated,
            'skipped'  => array_sum(array_map('count', $skipRows)),
            'skippedReasons' => $skippedReasons,
            'skippedCsv' => $skippedCsv,
            'families' => count($createdFamilyIds),
            'unusedValues' => $unused->items,
            'unusedValuesTotal' => $unused->total,
        ] + $groupSummary + ($duplicates === [] ? [] : [
            'duplicatesFound' => count($duplicates),
            'duplicatesUsedExisting' => count(array_filter($decisions, static fn (?int $id): bool => $id !== null)),
            'duplicatesKeptBoth' => $keptSeparate,
        ]));
    });
})->add(new CSRFMiddleware())->add(AdminRoleAuthMiddleware::class);
