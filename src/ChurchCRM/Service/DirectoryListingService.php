<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Exceptions\DirectoryChoiceConflictException;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\TimelineEvent;
use ChurchCRM\model\ChurchCRM\TimelineEventQuery;
use ChurchCRM\Portal\Permissions\Rules\FamilyAdultRule;
use ChurchCRM\Utils\DateTimeUtils;
use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Who the church directories list, and which of their details show. Every directory, printed or
 * in the Member Portal, passes the people it would show through listed(), so a person's own
 * directory choice holds in all of them and no directory setting can override it.
 *
 * Children follow their adults: when every adult of a family asked to be left out, so are its
 * children. A family's photo and anniversary show only while none of its living members asked to
 * be left out (sharesFamilyItems()).
 *
 * A listed person chooses detail by detail what shows: their cell and work phones, emails,
 * birthday, and their own address and home phone where those differ from the family's
 * (personShows(), addressShows(), homePhoneShows()). The family's addresses and home phone are the
 * head of household's to hide (familyShows()); its wedding date is hidden when a living head of
 * household or spouse hides it (weddingShows()).
 *
 * A home phone or address a person stores that is a copy of a value their family hides stays
 * hidden when it stops being the family's: when the person leaves the family, the families merge or
 * the family's value changes, the person's own hide is set (keepCopiesHidden(),
 * keepMemberCopiesHidden()). A family or person row that is gone shows nothing: a person whose
 * family row is gone shows no address or home phone, and its children, photo, anniversary and
 * wedding date stay hidden.
 *
 * A choice is changed with choose(), by the person or by staff on their behalf; each change
 * leaves a `directory` note on the person naming the new state. A request carries only what its
 * form changed, so a form opened before somebody else's change does not undo it.
 *
 * @phpstan-type Choice array{listed: bool, show: array<string, bool>}
 */
final class DirectoryListingService
{
    public const string NOTE_TYPE = 'directory';

    /** The person's own details a directory shows unless hidden, with the column that stores the hiding. */
    public const array PERSON_FIELDS = [
        'address' => 'DirectoryHideAddress',
        'homePhone' => 'DirectoryHideHomePhone',
        'cellPhone' => 'DirectoryHideCellPhone',
        'workPhone' => 'DirectoryHideWorkPhone',
        'email' => 'DirectoryHideEmail',
        'workEmail' => 'DirectoryHideWorkEmail',
        'birthday' => 'DirectoryHideBirthday',
        'wedding' => 'DirectoryHideWedding',
    ];

    /** The family's details, hidden by its head of household, with their `family_fam` column. */
    public const array FAMILY_FIELDS = [
        'familyAddress' => 'DirectoryHideAddress',
        'familyHomePhone' => 'DirectoryHideHomePhone',
    ];

    /** The address columns that decide whether two addresses are the same. */
    private const array ADDRESS_COLUMNS = ['Address1', 'Address2', 'City', 'State', 'Zip'];

    /** The family's second (mailing) address columns, in ADDRESS_COLUMNS order. */
    private const array SECOND_ADDRESS_COLUMNS = ['SecondAddress1', 'SecondAddress2', 'SecondCity', 'SecondState', 'SecondZip'];

    /** Each detail as a directory note stores it, in English; Note translates it for the reader. */
    private const array NOTE_WORDS = [
        'familyAddress' => 'family addresses',
        'familyHomePhone' => 'family home phone',
        'address' => 'address',
        'homePhone' => 'home phone',
        'cellPhone' => 'cell phone',
        'workPhone' => 'work phone',
        'email' => 'email',
        'workEmail' => 'work email',
        'birthday' => 'birthday',
        'wedding' => 'wedding date',
    ];

    /** The sentences of the directory events that leave the person not listed. */
    private const array NOT_LISTED_SENTENCES = [TimelineEvent::DIRECTORY_NOT_LISTED, TimelineEvent::DIRECTORY_NOT_LISTED_HIDES, TimelineEvent::DIRECTORY_PORTAL_NOT_LISTED, TimelineEvent::DIRECTORY_PORTAL_NOT_LISTED_HIDES];

    /** The order the forms list the details in. */
    public const array FIELD_ORDER = ['familyAddress', 'familyHomePhone', 'address', 'homePhone', 'cellPhone', 'workPhone', 'email', 'workEmail', 'birthday', 'wedding'];

    /** @var array<int, array{optOut: bool, hide: array<string, bool>}> person id => that person's directory choice */
    private array $choices = [];

    /** @var array<int, array{hideWedding: bool, anyOptOut: bool, adults: int, adultsOptedOut: int, enteredBy: ?int}> family id => what its living members chose together */
    private array $households = [];

    /** @var array<int, array{address: bool, homePhone: bool, exists: bool}> family id => what its head of household hides */
    private array $familyHides = [];

    /**
     * The people a directory may show, in the order given.
     *
     * @param Person[] $people
     *
     * @return list<Person>
     */
    public function listed(array $people): array
    {
        $this->load($people);
        $familyIds = array_map(static fn (Person $person): int => (int) $person->getFamId(), $people);
        $this->loadHouseholds($familyIds);
        $this->loadFamilies($familyIds);

        return $this->withRecordPolicy(array_values(array_filter(
            $people,
            fn (Person $person): bool => !$this->choices[(int) $person->getId()]['optOut'] && !$this->followsAdultsOut($person)
        )));
    }

    /** Whether a listed person's cell phone, work phone, email, work email or birthday may show. */
    public function personShows(Person $person, string $field): bool
    {
        $this->load([$person]);

        return !$this->choices[(int) $person->getId()]['hide'][$field];
    }

    /** Whether the family's addresses (`address`) or home phone (`homePhone`) may show: its head of household decides. */
    public function familyShows(int $familyId, string $field): bool
    {
        $this->loadFamilies([$familyId]);

        return !($this->familyHides[$familyId][$field] ?? false);
    }

    /**
     * Whether the address a person entry prints may show: their own when it differs from the
     * family's, else the family's.
     */
    public function addressShows(Person $person): bool
    {
        if ($this->familyIsGone($person)) {
            return false;
        }
        if (self::ownAddress($person) !== '') {
            return $this->personShows($person, 'address');
        }
        // A stored copy of either family address shows only while both the family and the person allow it.
        $familyAllows = (int) $person->getFamId() === 0 || $this->familyShows((int) $person->getFamId(), 'address');

        return $familyAllows && (!$person->hasOwnAddress() || $this->personShows($person, 'address'));
    }

    /**
     * The address a person entry prints, or '' when it may not show. Their own address takes the
     * family's parts where its own are empty, but only while the family's address may show: a
     * hidden family address lends nothing to it.
     */
    public function addressOf(Person $person, string $separator = "\n"): string
    {
        if (!$this->addressShows($person)) {
            return '';
        }
        $familyId = (int) $person->getFamId();
        if (self::ownAddress($person) === '' || $familyId === 0 || $this->familyShows($familyId, 'address')) {
            return $person->getResolvedAddress($separator);
        }

        return Family::formatAddressBlock([
            'Address1' => (string) $person->getAddress1(),
            'Address2' => (string) $person->getAddress2(),
            'City' => (string) $person->getCity(),
            'State' => (string) $person->getState(),
            'Zip' => (string) $person->getZip(),
            'Country' => (string) $person->getCountry(),
        ], $separator);
    }

    /**
     * Whether the person's home phone may show: their own when its digits differ from the family's,
     * else the family's.
     */
    public function homePhoneShows(Person $person): bool
    {
        if ($this->familyIsGone($person)) {
            return false;
        }
        if (self::ownHomePhone($person) !== '') {
            return $this->personShows($person, 'homePhone');
        }
        // A stored copy of the family's number shows only while both the family and the person allow it.
        $familyAllows = (int) $person->getFamId() === 0 || $this->familyShows((int) $person->getFamId(), 'homePhone');

        return $familyAllows && (trim((string) $person->getHomePhone()) === '' || $this->personShows($person, 'homePhone'));
    }

    /** Whether the family's wedding date may show: hidden when a living head of household or spouse hides it. */
    public function weddingShows(int $familyId): bool
    {
        $this->loadHouseholds([$familyId]);

        return !$this->familyRowIsGone($familyId) && !($this->households[$familyId]['hideWedding'] ?? false);
    }

    /** Whether the family photo and anniversary may show: only while no living member asked to be left out. */
    public function sharesFamilyItems(int $familyId): bool
    {
        $this->loadHouseholds([$familyId]);

        return !$this->familyRowIsGone($familyId) && !($this->households[$familyId]['anyOptOut'] ?? false);
    }

    /**
     * A child, or anyone else not an adult, of a family whose adults all asked to be left out.
     * Adults are counted the way `FamilyAdultRule::isAdult()` counts them: someone proposed for
     * the family who still waits for staff approval is not one of its adults. A family whose row is
     * gone counts as one whose adults all asked to be left out.
     */
    private function followsAdultsOut(Person $person): bool
    {
        $household = $this->households[(int) $person->getFamId()] ?? null;
        $allAdultsOut = $household !== null && $household['adults'] > 0 && $household['adultsOptedOut'] >= $household['adults'];
        if (!$allAdultsOut && !$this->familyIsGone($person)) {
            return false;
        }

        return !FamilyAdultRule::isApprovedAdultBy((int) $person->getFmrId(), (int) $person->getBirthYear(), (int) $person->getBirthMonth(), (int) $person->getBirthDay(), (bool) $person->getNeedsReview(), $household['enteredBy'] ?? null);
    }

    /** The person's own home phone when its digits differ from the family's, else ''. */
    public static function ownHomePhone(Person $person): string
    {
        $own = trim((string) $person->getHomePhone());
        $family = $person->getFamily();
        if ($own === '' || ($family instanceof Family && self::samePhone($own, (string) $family->getHomePhone()))) {
            return '';
        }

        return $own;
    }

    /** The person's own address on one line when it differs from the family's, else ''. */
    public static function ownAddress(Person $person): string
    {
        if (!$person->hasOwnAddress()) {
            return '';
        }
        $family = $person->getFamily();
        if ($family instanceof Family && self::isFamilyAddress(self::contactRow($person), self::contactRow($family))) {
            return '';
        }

        return Family::formatAddressBlock([
            'Address1' => (string) $person->getAddress1(),
            'Address2' => (string) $person->getAddress2(),
            'City' => (string) $person->getCity(),
            'State' => (string) $person->getState(),
            'Zip' => (string) $person->getZip(),
            'Country' => (string) $person->getCountry(),
        ], ', ');
    }

    /** Whether two phone values are the same: the same digits however they are written, in any script, or the same words when there are no digits. A blank value never matches. */
    public static function samePhone(string $one, string $other): bool
    {
        $digits = self::digits($one);
        if ($digits !== '') {
            return $digits === self::digits($other);
        }
        $words = self::comparable($one);

        return $words !== '' && $words === self::comparable($other);
    }

    /** A phone value's digits, each as its ASCII digit whatever script it is written in (Arabic-Indic, full-width and so on). */
    private static function digits(string $value): string
    {
        $value = self::normalized($value);
        if (preg_match_all('/\p{Nd}/u', $value, $matches) === false) {
            return (string) preg_replace('/\D/', '', $value);
        }
        $digit = static function (string $char): string {
            $number = class_exists(\IntlChar::class) ? \IntlChar::charDigitValue($char) : null;

            return is_int($number) && $number >= 0 ? (string) $number : $char;
        };

        return implode('', array_map($digit, $matches[0]));
    }

    /** Text as two copies of one value compare: the same characters however composed, any run of spacing (non-breaking included) as one space, letter case ignored. */
    private static function comparable(string $value): string
    {
        // Full case folding: "Straße" and "STRASSE", or a final sigma and a capital one, are one spelling.
        $folded = self::normalized(mb_convert_case(self::normalized($value), MB_CASE_FOLD));

        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $folded));
    }

    /** The value in Unicode compatibility composition (NFKC): an accent typed as its own mark and the accented letter become one, full-width forms become plain. */
    private static function normalized(string $value): string
    {
        $normalized = class_exists(\Normalizer::class) ? \Normalizer::normalize($value, \Normalizer::FORM_KC) : false;

        return is_string($normalized) ? $normalized : $value;
    }

    /**
     * Which of a person's home phone and address are copies of a family's value that the family
     * hides: the same digits, or the same street, city, state and zip as either family address however
     * spaced or cased, the way ownHomePhone() and ownAddress() tell a family value from the person's own.
     *
     * @param array<string, mixed> $person HomePhone and the address columns
     * @param array<string, mixed> $family the same, with the second address columns, DirectoryHideHomePhone and DirectoryHideAddress
     *
     * @return array{homePhone: bool, address: bool}
     */
    public static function hiddenFamilyCopies(array $person, array $family): array
    {
        $phone = trim((string) ($person['HomePhone'] ?? ''));

        return [
            'homePhone' => (bool) ($family['DirectoryHideHomePhone'] ?? false) && $phone !== '' && self::samePhone($phone, (string) ($family['HomePhone'] ?? '')),
            'address' => (bool) ($family['DirectoryHideAddress'] ?? false) && trim((string) ($person['Address1'] ?? '')) !== ''
                && self::isFamilyAddress($person, $family),
        ];
    }

    /**
     * The home phone and address a person holds now, or the home phone and both addresses a family
     * holds now, unsaved changes included, as hiddenFamilyCopies() reads them.
     *
     * @return array<string, mixed>
     */
    public static function contactRow(Person|Family $subject): array
    {
        $row = ['HomePhone' => $subject->getHomePhone()];
        foreach ($subject instanceof Family ? [...self::ADDRESS_COLUMNS, ...self::SECOND_ADDRESS_COLUMNS] : self::ADDRESS_COLUMNS as $column) {
            $row[$column] = $subject->getByName($column);
        }

        return $row;
    }

    /**
     * The family's stored home phone, both addresses and directory hides, read past the instance pool,
     * or null when the family row is gone.
     *
     * @return array<string, mixed>|null
     */
    public static function storedFamilyRow(int $familyId, ?ConnectionInterface $con = null): ?array
    {
        if ($familyId <= 0) {
            return null;
        }
        $row = FamilyQuery::create()
            ->filterById($familyId)
            ->select(['HomePhone', ...self::ADDRESS_COLUMNS, ...self::SECOND_ADDRESS_COLUMNS, ...array_values(self::FAMILY_FIELDS)])
            ->findOne($con);

        return is_array($row) ? $row : null;
    }

    /**
     * Before a saved person leaves the family stored on their row: a home phone or address of theirs
     * that is a copy of a value that family hides gets the person's own hide, since outside the
     * family it would count as their own. Hides only; never shows.
     */
    public static function keepCopiesHidden(Person $person, ?ConnectionInterface $con = null): void
    {
        $copies = self::storedFamilyCopies($person, self::storedPersonRow($person, $con), $con);
        if ($copies['homePhone']) {
            $person->setDirectoryHideHomePhone(true);
        }
        if ($copies['address']) {
            $person->setDirectoryHideAddress(true);
        }
    }

    /**
     * What a new family that takes the person's home phone and address must hide so they stay as
     * hidden as they are now: what the saved person hides, and copies of what their stored family hides.
     *
     * @return array{homePhone: bool, address: bool}
     */
    public static function hiddenNow(Person $person, ?ConnectionInterface $con = null): array
    {
        $stored = self::storedPersonRow($person, $con);
        $copies = self::storedFamilyCopies($person, $stored, $con);

        return [
            'homePhone' => $copies['homePhone'] || (bool) ($stored['DirectoryHideHomePhone'] ?? false),
            'address' => $copies['address'] || (bool) ($stored['DirectoryHideAddress'] ?? false),
        ];
    }

    /** @return array<string, mixed>|null the saved person's family and hides, or null for a person not saved */
    private static function storedPersonRow(Person $person, ?ConnectionInterface $con): ?array
    {
        if ($person->isNew()) {
            return null;
        }
        $row = PersonQuery::create()
            ->filterById((int) $person->getId())
            ->select(['FamId', 'DirectoryHideHomePhone', 'DirectoryHideAddress'])
            ->findOne($con);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed>|null $stored
     *
     * @return array{homePhone: bool, address: bool}
     */
    private static function storedFamilyCopies(Person $person, ?array $stored, ?ConnectionInterface $con): array
    {
        $family = $stored === null ? null : self::storedFamilyRow((int) $stored['FamId'], $con);

        return $family === null ? ['homePhone' => false, 'address' => false] : self::hiddenFamilyCopies(self::contactRow($person), $family);
    }

    /**
     * Before a family's stored home phone or address stops being what its members' copies hold
     * (the family's value changes, or the members move to another family whose value differs):
     * each member's copy of a value the family hides gets the member's own hide.
     *
     * @param array<string, mixed>      $family    the family's stored row, from storedFamilyRow()
     * @param array<string, mixed>|null $nextValue the home phone and both addresses the members' family holds next
     */
    public static function keepMemberCopiesHidden(int $familyId, array $family, ?array $nextValue, ?ConnectionInterface $con = null): void
    {
        $members = PersonQuery::create()
            ->filterByFamId($familyId)
            ->select(['Id', 'HomePhone', ...self::ADDRESS_COLUMNS])
            ->find($con);
        $hide = ['DirectoryHideHomePhone' => [], 'DirectoryHideAddress' => []];
        foreach ($members as $member) {
            $copies = self::hiddenFamilyCopies($member, $family);
            $stillFamily = $nextValue === null ? ['homePhone' => false, 'address' => false] : [
                'homePhone' => self::samePhone((string) $member['HomePhone'], (string) ($nextValue['HomePhone'] ?? '')),
                'address' => self::isFamilyAddress($member, $nextValue),
            ];
            if ($copies['homePhone'] && !$stillFamily['homePhone']) {
                $hide['DirectoryHideHomePhone'][] = (int) $member['Id'];
            }
            if ($copies['address'] && !$stillFamily['address']) {
                $hide['DirectoryHideAddress'][] = (int) $member['Id'];
            }
        }
        foreach ($hide as $column => $ids) {
            if ($ids !== []) {
                PersonQuery::create()->filterById($ids, Criteria::IN)->update([$column => true], $con);
            }
        }
    }

    /**
     * Whether a person's address is one of the family's two addresses.
     *
     * @param array<string, mixed> $person
     * @param array<string, mixed> $family
     */
    private static function isFamilyAddress(array $person, array $family): bool
    {
        $key = self::addressKey($person);
        $second = array_combine(self::ADDRESS_COLUMNS, array_map(static fn (string $column): mixed => $family[$column] ?? null, self::SECOND_ADDRESS_COLUMNS));

        return $key !== '' && ($key === self::addressKey($family) || $key === self::addressKey($second));
    }

    /** @param array<string, mixed> $row */
    private static function addressKey(array $row): string
    {
        $parts = array_map(static fn (string $column): string => (string) ($row[$column] ?? ''), self::ADDRESS_COLUMNS);

        return self::comparable(implode(' ', $parts));
    }

    /** A person whose row names a family that no longer exists: whatever they hold may be its hidden values. */
    private function familyIsGone(Person $person): bool
    {
        return $this->familyRowIsGone((int) $person->getFamId());
    }

    /** Whether a family id names a row that no longer exists. */
    private function familyRowIsGone(int $familyId): bool
    {
        if ($familyId <= 0) {
            return false;
        }
        $this->loadFamilies([$familyId]);

        return !$this->familyHides[$familyId]['exists'];
    }

    /** Whether the person is a head of household, who decides whether the family's addresses and home phone show. */
    public static function isHead(Person $person): bool
    {
        return (int) $person->getFamId() > 0 && FamilyAdultRule::isHeadRole((int) $person->getFmrId());
    }

    /** Whether the person is a head of household or spouse, who decides whether the family's wedding date shows. */
    public static function weddingApplies(Person $person): bool
    {
        return (int) $person->getFamId() > 0 && FamilyAdultRule::isAdult($person);
    }

    /**
     * The details the person may hide: their own always, the wedding date as a head of household
     * or spouse, the family's addresses and home phone as its head.
     *
     * @return list<string>
     */
    public static function fieldsFor(Person $person): array
    {
        $fields = array_keys(self::PERSON_FIELDS);
        if (!self::weddingApplies($person)) {
            $fields = array_values(array_diff($fields, ['wedding']));
        }
        if (self::isHead($person)) {
            $fields = [...array_keys(self::FAMILY_FIELDS), ...$fields];
        }

        return array_values(array_intersect(self::FIELD_ORDER, $fields));
    }

    /**
     * The person's current choice, for the details they may hide.
     *
     * @return Choice
     */
    public static function choiceOf(Person $person): array
    {
        $family = $person->getFamily();
        $show = [];
        foreach (self::fieldsFor($person) as $field) {
            $show[$field] = isset(self::FAMILY_FIELDS[$field])
                ? !$family->getByName(self::FAMILY_FIELDS[$field])
                : !$person->getByName(self::PERSON_FIELDS[$field]);
        }

        return ['listed' => !$person->getDirectoryOptOut(), 'show' => $show];
    }

    /**
     * The value each detail holds now, for the details the person may hide that have one: what a
     * form shows next to its checkbox. A detail with no value has no checkbox; its stored setting
     * stays, so a value added later starts as the person left it.
     *
     * @return array<string, string>
     */
    public static function valuesOf(Person $person): array
    {
        $family = $person->getFamily();
        $wedding = $family?->getWeddingdate();
        $familyAddresses = $family instanceof Family ? array_filter([
            Family::formatAddressBlock($family->getPrimaryAddressParts(), ', '),
            $family->hasSecondAddress() ? Family::formatAddressBlock($family->getSecondaryAddressParts(), ', ') : '',
        ], static fn (string $address): bool => trim($address, ', ') !== '') : [];
        $values = [
            'familyAddress' => implode('; ', $familyAddresses),
            'familyHomePhone' => trim((string) $family?->getHomePhone()),
            'address' => self::ownAddress($person),
            'homePhone' => self::ownHomePhone($person),
            'cellPhone' => trim((string) $person->getCellPhone()),
            'workPhone' => trim((string) $person->getWorkPhone()),
            'email' => trim((string) $person->getEmail()),
            'workEmail' => trim((string) $person->getWorkEmail()),
            'birthday' => (string) ($person->getFormattedBirthDate() ?: ''),
            'wedding' => $wedding instanceof DateTimeInterface && (int) $wedding->format('Y') > 0 ? $wedding->format((string) SystemConfig::getValue('sDateFormatLong')) : '',
        ];

        return array_filter(
            array_intersect_key($values, array_flip(self::fieldsFor($person))),
            static fn (string $value): bool => trim($value) !== ''
        );
    }

    /**
     * The choice as the directory forms and APIs show it: the choice, the current values and the summary.
     *
     * @param Choice|null $choice the person's saved choice when null
     *
     * @return array{listed: bool, show: array<string, bool>, values: array<string, string>, summary: string}
     */
    public static function present(Person $person, ?array $choice = null): array
    {
        $choice ??= self::choiceOf($person);

        return $choice + ['values' => self::valuesOf($person), 'summary' => self::describe($choice)];
    }

    /**
     * The choice as the staff dialog shows it: present(), with the date the person chose for themselves
     * not to be listed (ISO and as the church writes dates), or '' when selfOptOutDate() has none.
     *
     * @param Choice|null $choice the person's saved choice when null
     *
     * @return array{listed: bool, show: array<string, bool>, values: array<string, string>, summary: string, selfOptOutDate: string, selfOptOutDateText: string}
     */
    public static function presentForStaff(Person $person, ?array $choice = null): array
    {
        $selfOptOut = self::selfOptOutDate($person);

        return self::present($person, $choice) + [
            'selfOptOutDate' => $selfOptOut?->format('Y-m-d') ?? '',
            'selfOptOutDateText' => DateTimeUtils::formatDate($selfOptOut),
        ];
    }

    /**
     * Save a new choice and note it on the person, entered by `$enteredBy`; `$viaPortal` when the
     * person made it in the Member Portal. The note stores the choice in English (noteSentence()),
     * and the timeline shows it in the reader's language.
     *
     * The choice is read, checked and written under row locks on the person and their family, so the
     * request merges into the choice as stored, not as it was when the person was loaded. The note
     * and the answer describe that written choice; the choice, the family's part of it and the note
     * are saved together or not at all. Nothing is saved or noted when the choice is unchanged, so a
     * request that changes nothing answers with the current choice, after the same checks.
     *
     * @param array<string, mixed> $input optionally `listed` (bool), `show` (one bool per detail of
     *                                    fieldsFor()) and `familyId` (int); whatever is left out keeps
     *                                    its current setting. `familyId` names the family whose details
     *                                    the form showed, and must come with the family's addresses,
     *                                    home phone or wedding date.
     *
     * @throws InvalidArgumentException         when the input is malformed, or names a detail the person may not hide
     * @throws DirectoryChoiceConflictException when the family's details or wedding date were sent for a family the
     *                                          person is no longer in, or no longer may decide for
     *
     * @return array{choice: Choice, changed: bool}
     */
    public static function choose(Person $person, array $input, int $enteredBy, bool $viaPortal = false): array
    {
        $show = self::validated($input);
        // The family's addresses, home phone and wedding date belong to the household the form showed.
        $householdFields = array_intersect_key($show, self::FAMILY_FIELDS + ['wedding' => true]);
        if ($householdFields !== [] && !array_key_exists('familyId', $input)) {
            throw new InvalidArgumentException(gettext('Send familyId, the family whose addresses, home phone or wedding date the form showed.'));
        }

        $personId = (int) $person->getId();
        // Read before the transaction opens, so its reads start after the locks below.
        $familyId = (int) PersonQuery::create()->filterById($personId)->select('FamId')->findOne();
        $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            // The family row first, then the person: the order merges and deletions lock in. The
            // locking reads return the stored flags, whatever the objects loaded before them hold.
            $familyRow = $familyId > 0
                ? FamilyQuery::create()->filterById($familyId)->select(['Id', ...array_values(self::FAMILY_FIELDS)])->lockForUpdate()->findOne($connection)
                : null;
            $personRow = PersonQuery::create()->filterById($personId)->select(['Id', 'FamId', 'DirectoryOptOut', ...array_values(self::PERSON_FIELDS)])->lockForUpdate()->findOne($connection);
            if ($personRow === null || (int) $personRow['FamId'] !== $familyId) {
                throw new DirectoryChoiceConflictException(gettext("This person's family changed while the choice was being saved. Reload the page and choose again."), DirectoryChoiceConflictException::CHANGED);
            }
            // The rest of the person and family as stored (the instance pool may hold older copies).
            $person->reload(false, $connection);
            self::storedFlags($person, $personRow, ['DirectoryOptOut', ...array_values(self::PERSON_FIELDS)]);
            $family = $person->getFamily($connection);
            if ($family instanceof Family && $familyRow !== null) {
                $family->reload(false, $connection);
                self::storedFlags($family, $familyRow, array_values(self::FAMILY_FIELDS));
            }

            if ($householdFields !== [] && $input['familyId'] !== $familyId) {
                throw new DirectoryChoiceConflictException(gettext('This person is no longer in the family the form showed. Reload the page and choose again.'), DirectoryChoiceConflictException::MOVED);
            }
            if (array_intersect_key($show, self::FAMILY_FIELDS) !== [] && !self::isHead($person)) {
                throw new DirectoryChoiceConflictException(gettext("Only the head of household can hide the family's addresses and home phone, and this person is not its head now. Reload the page and choose again."), DirectoryChoiceConflictException::NOT_HEAD);
            }
            if (array_key_exists('wedding', $show) && !self::weddingApplies($person)) {
                throw new DirectoryChoiceConflictException(gettext('Only a head of household or spouse can hide the wedding date, and this person is not one in this family now. Reload the page and choose again.'), DirectoryChoiceConflictException::NOT_PARTNER);
            }

            $current = self::choiceOf($person);
            $choice = ['listed' => $input['listed'] ?? $current['listed'], 'show' => array_merge($current['show'], $show)];
            if ($choice === $current) {
                $connection->commit();

                return ['choice' => $current, 'changed' => false];
            }

            $person->setDirectoryOptOut(!$choice['listed']);
            foreach ($choice['show'] as $field => $shows) {
                if (isset(self::FAMILY_FIELDS[$field])) {
                    $family->setByName(self::FAMILY_FIELDS[$field], !$shows);
                } else {
                    $person->setByName(self::PERSON_FIELDS[$field], !$shows);
                }
            }
            $person->setDateLastEdited(new DateTime());
            $person->setEditedBy($enteredBy);
            $person->saveWithoutUpdateNote($connection);
            if ($family instanceof Family && $family->isModified()) {
                $family->saveWithoutUpdateNote($connection);
            }

            // The event is the record of the change: without it the choice is not saved either.
            $hidden = array_values(array_intersect_key(self::NOTE_WORDS, array_filter($choice['show'], static fn (bool $shows): bool => !$shows)));
            $sentence = self::noteSentence($viaPortal, $choice['listed'], $hidden !== []);
            TimelineService::recordSystem(
                self::NOTE_TYPE,
                $enteredBy,
                $sentence,
                $hidden === [] ? [] : [$hidden],
                personId: $personId,
                con: $connection,
            );
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return ['choice' => $choice, 'changed' => true];
    }

    /**
     * Puts the directory flags read under the lock on the reloaded object. reload() empties its
     * lazy-loaded columns without loading them again, so they would read as unset; set here and
     * marked unmodified, they read as stored and a later setter saves only a real change.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     */
    private static function storedFlags(Person|Family $subject, array $row, array $columns): void
    {
        foreach ($columns as $column) {
            $subject->setByName($column, (bool) $row[$column]);
        }
        $subject->resetModified();
    }

    /**
     * The `show` settings of a request, after checking its shape.
     *
     * @param array<string, mixed> $input
     *
     * @throws InvalidArgumentException when the input is malformed
     *
     * @return array<string, bool>
     */
    public static function validated(array $input): array
    {
        $unknown = array_diff(array_keys($input), ['listed', 'show', 'familyId']);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(gettext('Unknown directory setting: %s'), implode(', ', $unknown)));
        }
        if (array_key_exists('listed', $input) && !is_bool($input['listed'])) {
            throw new InvalidArgumentException(gettext('Send listed as true or false.'));
        }
        if (array_key_exists('familyId', $input) && !is_int($input['familyId'])) {
            throw new InvalidArgumentException(gettext('Send familyId as a number.'));
        }
        $show = $input['show'] ?? [];
        if (!is_array($show) || ($show !== [] && array_is_list($show))) {
            throw new InvalidArgumentException(gettext('Send show as an object of directory details.'));
        }
        $unknown = array_diff(array_keys($show), self::FIELD_ORDER);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(gettext('Unknown directory setting: %s'), implode(', ', $unknown)));
        }
        if (array_any($show, static fn (mixed $value): bool => !is_bool($value))) {
            throw new InvalidArgumentException(gettext('Send each show setting as true or false.'));
        }

        return $show;
    }

    /**
     * The choice in words, e.g. "Listed", "Not listed" or "Listed; hides cell phone, birthday".
     *
     * @param Choice $choice
     */
    public static function describe(array $choice): string
    {
        $state = $choice['listed'] ? gettext('Listed') : gettext('Not listed');
        // The labels are the catalog's canonical terms, lowercased to sit mid-sentence
        // ("Listed; hides cell phone, birthday") and to match the words a directory
        // note stores, so the rendered English is unchanged.
        $labels = [
            'familyAddress' => mb_strtolower(gettext("Family's Addresses")),
            'familyHomePhone' => mb_strtolower(gettext('Family Home Phone')),
            'address' => mb_strtolower(gettext('Address')),
            'homePhone' => mb_strtolower(gettext('Home Phone')),
            'cellPhone' => mb_strtolower(gettext('Cell Phone')),
            'workPhone' => mb_strtolower(gettext('Work Phone')),
            'email' => mb_strtolower(gettext('Email')),
            'workEmail' => mb_strtolower(gettext('Work Email')),
            'birthday' => mb_strtolower(gettext('Birthday')),
            'wedding' => mb_strtolower(gettext('Wedding Date')),
        ];
        $hidden = array_values(array_intersect_key($labels, array_filter($choice['show'], static fn (bool $shows): bool => !$shows)));

        return $hidden === [] ? $state : sprintf(gettext('%s; hides %s'), $state, implode(', ', $hidden));
    }

    /** The English sentence a directory event stores for a choice. */
    private static function noteSentence(bool $viaPortal, bool $listed, bool $hides): string
    {
        return match ([$viaPortal, $listed, $hides]) {
            [false, true, false] => TimelineEvent::DIRECTORY_LISTED,
            [false, false, false] => TimelineEvent::DIRECTORY_NOT_LISTED,
            [false, true, true] => TimelineEvent::DIRECTORY_LISTED_HIDES,
            [false, false, true] => TimelineEvent::DIRECTORY_NOT_LISTED_HIDES,
            [true, true, false] => TimelineEvent::DIRECTORY_PORTAL_LISTED,
            [true, false, false] => TimelineEvent::DIRECTORY_PORTAL_NOT_LISTED,
            [true, true, true] => TimelineEvent::DIRECTORY_PORTAL_LISTED_HIDES,
            [true, false, true] => TimelineEvent::DIRECTORY_PORTAL_NOT_LISTED_HIDES,
        };
    }

    /**
     * When the person chose for themselves not to be listed, or null when they are listed or
     * somebody else took them out. The `directory` events since they were last listed all say "Not
     * listed"; the first of them took them out, and later ones changed only details.
     */
    public static function selfOptOutDate(Person $person): ?DateTimeInterface
    {
        if (self::choiceOf($person)['listed']) {
            return null;
        }
        $events = TimelineEventQuery::create()
            ->filterByPerId((int) $person->getId())
            ->filterByType(self::NOTE_TYPE)
            ->orderByOccurredAt(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->find();
        $optOut = null;
        foreach ($events as $event) {
            if (!in_array(self::storedSentence($event), self::NOT_LISTED_SENTENCES, true)) {
                break;
            }
            $optOut = $event;
        }
        if ($optOut === null || (int) $optOut->getActorId() !== (int) $person->getId()) {
            return null;
        }

        return $optOut->getOccurredAt();
    }

    /** The English sentence a `directory` event stores, or null for text that is not one. */
    private static function storedSentence(TimelineEvent $event): ?string
    {
        $stored = json_decode((string) $event->getText(), true);

        return is_array($stored) && is_string($stored['sentence'] ?? null) ? $stored['sentence'] : null;
    }

    /** How many living people asked to be left out of the directories. */
    public static function optedOutCount(): int
    {
        return PersonQuery::create()
            ->filterByDirectoryOptOut(true)
            ->filterByDateDeceased(null, Criteria::ISNULL)
            ->count();
    }

    /**
     * #10656's protected-household record policy applies here once it lands, for every directory.
     *
     * @param list<Person> $people
     *
     * @return list<Person>
     */
    private function withRecordPolicy(array $people): array
    {
        return $people;
    }

    /**
     * The directory columns are lazy-loaded, so they are read for the whole batch in one query.
     *
     * @param Person[] $people
     */
    private function load(array $people): void
    {
        $missing = [];
        foreach ($people as $person) {
            if (!isset($this->choices[(int) $person->getId()])) {
                $missing[] = (int) $person->getId();
            }
        }

        foreach (array_chunk($missing, 1000) as $chunk) {
            // A row gone since the people were read shows nothing.
            foreach ($chunk as $personId) {
                $this->choices[$personId] = ['optOut' => true, 'hide' => array_map(static fn (): bool => true, self::PERSON_FIELDS)];
            }
            $rows = PersonQuery::create()
                ->filterById($chunk, Criteria::IN)
                ->select(['Id', 'DirectoryOptOut', ...array_values(self::PERSON_FIELDS)])
                ->find();
            foreach ($rows as $row) {
                $this->choices[(int) $row['Id']] = [
                    'optOut' => (bool) $row['DirectoryOptOut'],
                    'hide' => array_map(static fn (string $column): bool => (bool) $row[$column], self::PERSON_FIELDS),
                ];
            }
        }
    }

    /**
     * What each family's head of household hides, for every family not yet read.
     *
     * @param int[] $familyIds
     */
    private function loadFamilies(array $familyIds): void
    {
        $missing = array_values(array_diff(array_unique(array_filter($familyIds)), array_keys($this->familyHides)));
        foreach (array_chunk($missing, 1000) as $chunk) {
            foreach ($chunk as $familyId) {
                $this->familyHides[$familyId] = ['address' => true, 'homePhone' => true, 'exists' => false];
            }
            $rows = FamilyQuery::create()
                ->filterById($chunk, Criteria::IN)
                ->select(['Id', 'DirectoryHideAddress', 'DirectoryHideHomePhone'])
                ->find();
            foreach ($rows as $row) {
                $this->familyHides[(int) $row['Id']] = ['address' => (bool) $row['DirectoryHideAddress'], 'homePhone' => (bool) $row['DirectoryHideHomePhone'], 'exists' => true];
            }
        }
    }

    /**
     * What each family's living members chose together, listed or not, for every family not yet read.
     *
     * @param int[] $familyIds
     */
    private function loadHouseholds(array $familyIds): void
    {
        $missing = array_values(array_diff(array_unique(array_filter($familyIds)), array_keys($this->households)));
        foreach (array_chunk($missing, 1000) as $chunk) {
            foreach ($chunk as $familyId) {
                $this->households[$familyId] = ['hideWedding' => false, 'anyOptOut' => false, 'adults' => 0, 'adultsOptedOut' => 0, 'enteredBy' => null];
            }
            $rows = PersonQuery::create()
                ->filterByFamId($chunk, Criteria::IN)
                ->filterByDateDeceased(null, Criteria::ISNULL)
                ->joinFamily(null, Criteria::LEFT_JOIN)
                ->withColumn('Family.EnteredBy', 'FamilyEnteredBy')
                ->select(['FamId', 'FmrId', 'BirthYear', 'BirthMonth', 'BirthDay', 'NeedsReview', 'DirectoryOptOut', 'DirectoryHideWedding', 'FamilyEnteredBy'])
                ->find();
            foreach ($rows as $row) {
                $household = &$this->households[(int) $row['FamId']];
                $household['enteredBy'] = $row['FamilyEnteredBy'] === null ? null : (int) $row['FamilyEnteredBy'];
                $optOut = (bool) $row['DirectoryOptOut'];
                $household['anyOptOut'] = $household['anyOptOut'] || $optOut;
                if (FamilyAdultRule::isApprovedAdultBy((int) $row['FmrId'], (int) $row['BirthYear'], (int) $row['BirthMonth'], (int) $row['BirthDay'], (bool) $row['NeedsReview'], $household['enteredBy'])) {
                    $household['adults']++;
                    $household['adultsOptedOut'] += $optOut ? 1 : 0;
                    $household['hideWedding'] = $household['hideWedding'] || (bool) $row['DirectoryHideWedding'];
                }
                unset($household);
            }
        }
    }
}
