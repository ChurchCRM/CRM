<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Exceptions\DirectoryChoiceConflictException;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Portal\Permissions\Rules\FamilyAdultRule;
use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use Propel\Runtime\ActiveQuery\Criteria;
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
 * A choice is changed with choose(), by the person or by staff on their behalf; each change
 * leaves a `directory` note on the person naming the new state. A request carries only what its
 * form changed, so a form opened before somebody else's change does not undo it.
 *
 * @phpstan-type Choice array{listed: bool, show: array<string, bool>}
 */
final class DirectoryListingService
{
    public const NOTE_TYPE = 'directory';

    /** The person's own details a directory shows unless hidden, with the column that stores the hiding. */
    public const PERSON_FIELDS = [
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
    public const FAMILY_FIELDS = [
        'familyAddress' => 'DirectoryHideAddress',
        'familyHomePhone' => 'DirectoryHideHomePhone',
    ];

    /** The order the forms list the details in. */
    public const FIELD_ORDER = ['familyAddress', 'familyHomePhone', 'address', 'homePhone', 'cellPhone', 'workPhone', 'email', 'workEmail', 'birthday', 'wedding'];

    /** @var array<int, array{optOut: bool, hide: array<string, bool>}> person id => that person's directory choice */
    private array $choices = [];

    /** @var array<int, array{hideWedding: bool, anyOptOut: bool, adults: int, adultsOptedOut: int}> family id => what its living members chose together */
    private array $households = [];

    /** @var array<int, array{address: bool, homePhone: bool}> family id => what its head of household hides */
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
        if (self::ownAddress($person) !== '') {
            return $this->personShows($person, 'address');
        }

        return (int) $person->getFamId() === 0 || $this->familyShows((int) $person->getFamId(), 'address');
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
        if (self::ownHomePhone($person) !== '') {
            return $this->personShows($person, 'homePhone');
        }

        return (int) $person->getFamId() === 0 || $this->familyShows((int) $person->getFamId(), 'homePhone');
    }

    /** Whether the family's wedding date may show: hidden when a living head of household or spouse hides it. */
    public function weddingShows(int $familyId): bool
    {
        $this->loadHouseholds([$familyId]);

        return !($this->households[$familyId]['hideWedding'] ?? false);
    }

    /** Whether the family photo and anniversary may show: only while no living member asked to be left out. */
    public function sharesFamilyItems(int $familyId): bool
    {
        $this->loadHouseholds([$familyId]);

        return !($this->households[$familyId]['anyOptOut'] ?? false);
    }

    /** A child, or anyone else not an adult, of a family whose adults all asked to be left out. */
    private function followsAdultsOut(Person $person): bool
    {
        $household = $this->households[(int) $person->getFamId()] ?? null;
        if ($household === null || $household['adults'] === 0 || $household['adultsOptedOut'] < $household['adults']) {
            return false;
        }

        return !FamilyAdultRule::isAdultBy((int) $person->getFmrId(), (int) $person->getBirthYear(), (int) $person->getBirthMonth(), (int) $person->getBirthDay());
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
        $parts = static fn (Person|Family $subject): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim(implode(' ', [
            $subject->getAddress1(), $subject->getAddress2(), $subject->getCity(), $subject->getState(), $subject->getZip(),
        ]))));
        if ($family instanceof Family && $parts($person) === $parts($family)) {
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

    /** Whether two phone numbers have the same digits, however they are written. */
    public static function samePhone(string $one, string $other): bool
    {
        return preg_replace('/\D/', '', $one) === preg_replace('/\D/', '', $other);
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
     * Save a new choice and note it on the person, entered by `$enteredBy`. `$noteFormat` is a
     * sprintf format whose `%s` receives describe() of the new choice. The choice, the family's
     * part of it and the note are saved together or not at all. Nothing is saved or noted when the
     * choice is unchanged, so a request that changes nothing answers with the current choice.
     *
     * @param array<string, mixed> $input optionally `listed` (bool), `show` (one bool per detail of
     *                                    fieldsFor()) and `familyId` (int); whatever is left out keeps
     *                                    its current setting. `familyId` names the family whose details
     *                                    the form showed, and must come with the family's details.
     *
     * @throws InvalidArgumentException         when the input is malformed, or names a detail the person may not hide
     * @throws DirectoryChoiceConflictException when the family's details were sent for a family the person no longer heads
     *
     * @return array{choice: Choice, changed: bool}
     */
    public static function choose(Person $person, array $input, int $enteredBy, string $noteFormat): array
    {
        $show = self::validated($input);
        $allowed = self::fieldsFor($person);
        if (array_key_exists('wedding', $show) && !in_array('wedding', $allowed, true)) {
            throw new InvalidArgumentException(gettext('Only a head of household or spouse can hide the wedding date.'));
        }
        $familyId = null;
        if (array_intersect_key($show, self::FAMILY_FIELDS) !== []) {
            // The form showed one family's details; they must not land on another family.
            if (!array_key_exists('familyId', $input)) {
                throw new InvalidArgumentException(gettext('Send familyId, the family whose addresses and home phone the form showed.'));
            }
            if ($input['familyId'] !== (int) $person->getFamId()) {
                throw new DirectoryChoiceConflictException(gettext('This person is no longer in the family the form showed. Reload the page and choose again.'));
            }
            if (!self::isHead($person)) {
                throw new DirectoryChoiceConflictException(gettext("Only the head of household can hide the family's addresses and home phone, and this person is not its head now. Reload the page and choose again."));
            }
            $familyId = $input['familyId'];
        }

        $current = self::choiceOf($person);
        $choice = ['listed' => $input['listed'] ?? $current['listed'], 'show' => array_merge($current['show'], $show)];
        if ($choice === $current) {
            return ['choice' => $current, 'changed' => false];
        }

        $person->setDirectoryOptOut(!$choice['listed']);
        $family = $person->getFamily();
        foreach ($choice['show'] as $field => $shows) {
            if (isset(self::FAMILY_FIELDS[$field])) {
                $family->setByName(self::FAMILY_FIELDS[$field], !$shows);
            } else {
                $person->setByName(self::PERSON_FIELDS[$field], !$shows);
            }
        }
        $person->setDateLastEdited(new DateTime());
        $person->setEditedBy($enteredBy);

        // The note is the record of the change: without it the choice is not saved either.
        $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            if ($familyId !== null) {
                // Head and family as committed now, under a row lock, not as they were when the person was read.
                $row = PersonQuery::create()->filterById($person->getId())->select(['FamId', 'FmrId'])->lockForUpdate()->findOne($connection);
                if ($row === null || (int) $row['FamId'] !== $familyId || !FamilyAdultRule::isHeadRole((int) $row['FmrId'])) {
                    throw new DirectoryChoiceConflictException(gettext("Only the head of household can hide the family's addresses and home phone, and this person is not its head now. Reload the page and choose again."));
                }
            }
            $person->saveWithoutUpdateNote($connection);
            if ($family instanceof Family && $family->isModified()) {
                $family->saveWithoutUpdateNote($connection);
            }

            $note = new Note();
            $note->setPerId((int) $person->getId());
            $note->setType(self::NOTE_TYPE);
            $note->setEntered($enteredBy);
            $note->setText(sprintf($noteFormat, self::describe($choice)));
            $note->save($connection);
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return ['choice' => $choice, 'changed' => true];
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
        $labels = [
            'familyAddress' => gettext('family addresses'),
            'familyHomePhone' => gettext('family home phone'),
            'address' => gettext('address'),
            'homePhone' => gettext('home phone'),
            'cellPhone' => gettext('cell phone'),
            'workPhone' => gettext('work phone'),
            'email' => gettext('email'),
            'workEmail' => gettext('work email'),
            'birthday' => gettext('birthday'),
            'wedding' => gettext('wedding date'),
        ];
        $hidden = array_values(array_intersect_key($labels, array_filter($choice['show'], static fn (bool $shows): bool => !$shows)));

        return $hidden === [] ? $state : sprintf(gettext('%s; hides %s'), $state, implode(', ', $hidden));
    }

    /**
     * When the person last chose for themselves not to be listed, or null when they are listed
     * or the last change was made by somebody else.
     */
    public static function selfOptOutDate(Person $person): ?DateTimeInterface
    {
        if (self::choiceOf($person)['listed']) {
            return null;
        }
        $note = NoteQuery::create()
            ->filterByPerId((int) $person->getId())
            ->filterByType(self::NOTE_TYPE)
            ->orderByDateEntered(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->findOne();
        if ($note === null || (int) $note->getEnteredBy() !== (int) $person->getId()) {
            return null;
        }

        return $note->getDateEntered();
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
                $this->familyHides[$familyId] = ['address' => false, 'homePhone' => false];
            }
            $rows = FamilyQuery::create()
                ->filterById($chunk, Criteria::IN)
                ->select(['Id', 'DirectoryHideAddress', 'DirectoryHideHomePhone'])
                ->find();
            foreach ($rows as $row) {
                $this->familyHides[(int) $row['Id']] = ['address' => (bool) $row['DirectoryHideAddress'], 'homePhone' => (bool) $row['DirectoryHideHomePhone']];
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
                $this->households[$familyId] = ['hideWedding' => false, 'anyOptOut' => false, 'adults' => 0, 'adultsOptedOut' => 0];
            }
            $rows = PersonQuery::create()
                ->filterByFamId($chunk, Criteria::IN)
                ->filterByDateDeceased(null, Criteria::ISNULL)
                ->select(['FamId', 'FmrId', 'BirthYear', 'BirthMonth', 'BirthDay', 'DirectoryOptOut', 'DirectoryHideWedding'])
                ->find();
            foreach ($rows as $row) {
                $household = &$this->households[(int) $row['FamId']];
                $optOut = (bool) $row['DirectoryOptOut'];
                $household['anyOptOut'] = $household['anyOptOut'] || $optOut;
                if (FamilyAdultRule::isAdultBy((int) $row['FmrId'], (int) $row['BirthYear'], (int) $row['BirthMonth'], (int) $row['BirthDay'])) {
                    $household['adults']++;
                    $household['adultsOptedOut'] += $optOut ? 1 : 0;
                    $household['hideWedding'] = $household['hideWedding'] || (bool) $row['DirectoryHideWedding'];
                }
                unset($household);
            }
        }
    }
}
