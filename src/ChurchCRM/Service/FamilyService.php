<?php

namespace ChurchCRM\Service;

use ChurchCRM\data\Countries;
use ChurchCRM\data\States;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Map\ConfigTableMap;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Utils\AfterResponse;
use ChurchCRM\Utils\GeoUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SurnameUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

class FamilyService
{
    /**
     * Maximum number of families to geocode in a single call to geocodeAllMissingFamilies().
     * Keeps the request within a reasonable wall-clock time (~1 req/sec throttle).
     */
    public const MAX_GEOCODE_PER_RUN = 50;

    /**
     * Maximum number of per-family failure details to include in the
     * geocodeAllMissingFamilies() response. Prevents unbounded response payloads
     * when many families cannot be geocoded.
     */
    public const MAX_FAILURE_DETAILS = 20;

    /**
     * @param int[] $personIds
     * @return array<int, Person>
     */
    public function getMembersForUpdate(int $familyId, array $personIds): array
    {
        $members = [];
        foreach (PersonQuery::create()->filterByFamId($familyId)->find() as $member) {
            $members[(int) $member->getId()] = $member;
        }

        $selected = [];
        foreach ($personIds as $personId) {
            if (!isset($members[$personId]) || isset($selected[$personId])) {
                throw new \InvalidArgumentException('Invalid family member');
            }
            $selected[$personId] = $members[$personId];
        }

        return $selected;
    }

    private $logger;

    public function __construct()
    {
        $this->logger = LoggerUtils::getAppLogger();
    }

    // -------------------------------------------------------------------------
    // Coordinate helpers
    // -------------------------------------------------------------------------

    /**
     * Build a base query selecting active families that are missing coordinates
     * and have a geocodeable street address.
     *
     * "Missing coordinates" means latitude IS NULL or equals 0.
     * Families without an Address1 are excluded because they cannot be geocoded.
     */
    private function buildMissingCoordinatesQuery(): FamilyQuery
    {
        $query = FamilyQuery::create()
            ->filterByDateDeactivated(null)
            ->filterByAddress1(null, Criteria::ISNOTNULL)
            ->where("TRIM(Family.Address1) != ''");

        // latitude IS NULL OR latitude = 0
        $query->condition('lat_null', 'Family.Latitude IS NULL');
        $query->condition('lat_zero', 'Family.Latitude = ?', 0.0);
        $query->combine(['lat_null', 'lat_zero'], 'or', 'lat_missing');
        $query->where(['lat_missing']);

        return $query;
    }

    /**
     * Get count of active families that are missing usable coordinate data.
     */
    public function getMissingCoordinatesCount(): int
    {
        return $this->buildMissingCoordinatesQuery()->count() + $this->buildMissingPersonCoordinatesQuery()->count();
    }

    /**
     * Active people with their own street address and no usable coordinates.
     */
    private function buildMissingPersonCoordinatesQuery(): PersonQuery
    {
        return PersonQuery::create()
            ->filterByDateDeactivated(null)
            ->filterByAddress1(null, Criteria::ISNOTNULL)
            ->where("TRIM(Person.Address1) != ''")
            ->condition('lat_null', 'Person.Latitude IS NULL')
            ->condition('lat_zero', 'Person.Latitude = ?', 0.0)
            ->where(['lat_null', 'lat_zero'], Criteria::LOGICAL_OR);
    }

    /**
     * Addresses still without coordinates, split by whether geocoding was ever tried:
     * `not_found` answered with no match, `untried` was never asked.
     *
     * @return array{not_found: int, untried: int}
     */
    public function getGeocodeStatusCounts(): array
    {
        $notFound = $this->buildMissingCoordinatesQuery()->filterByGeocodeTriedAt(null, Criteria::ISNOTNULL)->count()
            + $this->buildMissingPersonCoordinatesQuery()->filterByGeocodeTriedAt(null, Criteria::ISNOTNULL)->count();

        return ['not_found' => $notFound, 'untried' => $this->getMissingCoordinatesCount() - $notFound];
    }

    /**
     * Geocode a single family and return a structured result with a machine-
     * readable reason on failure.
     *
     * Reason codes:
     *   null                 — success (or skipped because address is empty)
     *   'incomplete_address' — Address1 is present but city, state, and ZIP are
     *                          all absent; Nominatim cannot resolve a street alone
     *   'no_result'          — Nominatim returned no usable coordinates (address
     *                          exists but could not be matched, or API was unreachable)
     *   'unavailable'        — no geocoding provider could answer (timeout, rate limit,
     *                          5xx, geocoding turned off), or the record changed during
     *                          the lookup; the family stays retryable
     *   'error'              — an unexpected exception was thrown
     *
     * A definitive answer (coordinates, no match, incomplete address) is stored on the record, so a
     * miss is remembered; 'unavailable' and 'error' store nothing and stay retryable.
     *
     * @return array{success: bool, reason: string|null}
     */
    private function geocodeWithReason(Family|Person $family): array
    {
        $street = trim($family->getAddress1() ?? '');

        // Empty street — skip geocoding (not a failure; address filter upstream
        // should prevent this, but guard defensively for direct callers).
        if (empty($street)) {
            $this->logger->debug('geocodeWithReason: skipping empty address for family ' . $family->getId());
            return ['success' => true, 'reason' => null];
        }

        if (trim(SystemConfig::getValue(GeocoderChain::CONFIG_KEY)) === '') {
            return ['success' => false, 'reason' => 'unavailable'];
        }

        // Incomplete address: street present but no city, state, or ZIP at all.
        // Nominatim structured queries require at least one of those to succeed.
        $city  = trim($family->getCity() ?? '');
        $state = trim($family->getState() ?? '');
        $zip   = trim($family->getZip() ?? '');
        if ($city === '' && $state === '' && $zip === '') {
            $this->logger->warning(
                'geocodeWithReason: incomplete address (no city/state/zip)',
                ['familyId' => $family->getId()]
            );
            $stored = $family->storeGeocodeIfUnchanged(null);
            return ['success' => false, 'reason' => $stored ? 'incomplete_address' : 'unavailable'];
        }

        try {
            $country = $family->getCountry();

            $this->logger->debug('geocodeWithReason: geocoding family ' . $family->getId());

            $outcome = GeoUtils::lookup($street, $city, $state, $zip, $country);
            if ($outcome->isUnavailable()) {
                $this->logger->warning(
                    'geocodeWithReason: geocoding unavailable',
                    ['familyId' => $family->getId()]
                );
                return ['success' => false, 'reason' => 'unavailable'];
            }

            $coords = $outcome->result?->toLatLong() ?? ['Latitude' => 0.0, 'Longitude' => 0.0];
            $lat    = (float) $coords['Latitude'];
            $lng    = (float) $coords['Longitude'];

            if ($lat === 0.0 && $lng === 0.0) {
                $this->logger->warning(
                    'geocodeWithReason: no result from any geocoding provider',
                    ['familyId' => $family->getId()]
                );
                $stored = $family->storeGeocodeIfUnchanged(null);
                return ['success' => false, 'reason' => $stored ? 'no_result' : 'unavailable'];
            }

            if (!$family->storeGeocodeIfUnchanged(['Latitude' => $lat, 'Longitude' => $lng])) {
                $this->logger->info('geocodeWithReason: address changed during the lookup, answer dropped for family ' . $family->getId());
                return ['success' => false, 'reason' => 'unavailable'];
            }
            (new AddressSuggestionService())->record($family, $outcome->result);

            $this->logger->info(
                'geocodeWithReason: geocoded family ' . $family->getId() . ' -> ' . $lat . ', ' . $lng
            );
            return ['success' => true, 'reason' => null];
        } catch (\Throwable $e) {
            $this->logger->warning(
                'geocodeWithReason: exception',
                ['familyId' => $family->getId(), 'exception' => $e]
            );
            return ['success' => false, 'reason' => 'error'];
        }
    }

    /**
     * Geocode up to MAX_GEOCODE_PER_RUN families that are missing coordinates,
     * throttled to approximately one Nominatim API request per second to comply
     * with the fair-use policy.
     *
     * The response includes a `failures` array (capped at MAX_FAILURE_DETAILS)
     * with per-family detail for families that could not be geocoded, and a
     * `failuresTruncated` flag when `failed > count(failures)`.
     *
     * @return array{
     *   total: int,
     *   geocoded: int,
     *   failed: int,
     *   skip: int,
     *   processed: int,
     *   remaining: int,
     *   remainingNotFound: int,
     *   failures: list<array{id:int,name:string,address:string,editUrl:string,reason:string}>,
     *   failuresTruncated: bool,
     *   addressSuggestions: int
     * }
     */
    public function geocodeAllMissingFamilies(int $skip = 0): array
    {
        $skip = max(0, $skip);
        // Count the total BEFORE fetching the batch so `remaining` stays accurate
        // even when the batch is limited by MAX_GEOCODE_PER_RUN.
        $familyTotal = $this->buildMissingCoordinatesQuery()->count();
        $total       = $familyTotal + $this->buildMissingPersonCoordinatesQuery()->count();

        // Fetch only the rows we will process, not all missing rows into PHP memory.
        // The order is fixed (families by ID, then people by ID) and the caller passes back how
        // many records failed in its earlier batches as $skip, so an address Nominatim cannot
        // resolve is not re-queried at the front of every batch — that stalled installs with
        // more than one batch of unresolvable addresses (#9846).
        $batch = [];
        if ($skip < $familyTotal) {
            $batch = $this->buildMissingCoordinatesQuery()
                ->orderById()
                ->offset($skip)
                ->limit(self::MAX_GEOCODE_PER_RUN)
                ->find()
                ->getArrayCopy();
        }
        $room = self::MAX_GEOCODE_PER_RUN - count($batch);
        if ($room > 0) {
            $batch = array_merge($batch, $this->buildMissingPersonCoordinatesQuery()
                ->orderById()
                ->offset(max(0, $skip - $familyTotal))
                ->limit($room)
                ->find()
                ->getArrayCopy());
        }

        $geocoded = 0;
        $failed   = 0;
        $failures = [];
        $count    = count($batch);

        $this->logger->info('geocodeAllMissingFamilies: starting batch', [
            'total'     => $total,
            'skip'      => $skip,
            'batchSize' => $count,
        ]);

        foreach ($batch as $index => $family) {
            $result = $this->geocodeWithReason($family);
            $isPerson = $family instanceof Person;

            if ($result['success']) {
                $geocoded++;
            } else {
                $failed++;
                // Collect failure detail, capped at MAX_FAILURE_DETAILS
                if (count($failures) < self::MAX_FAILURE_DETAILS) {
                    $failures[] = [
                        'id'      => (int) $family->getId(),
                        'type'    => $isPerson ? 'person' : 'family',
                        'name'    => $isPerson ? $family->getFullName() : (string) $family->getName(),
                        'address' => (string) $family->getAddress(),
                        'editUrl' => $isPerson
                            ? SystemURLs::getRootPath() . '/people/person/' . (int) $family->getId() . '/edit'
                            : SystemURLs::getRootPath() . '/people/family/' . (int) $family->getId() . '/edit',
                        'reason'  => (string) $result['reason'],
                    ];
                }
            }

            // Throttle: sleep 1 second between iterations that actually called
            // Nominatim. Skip the delay for 'incomplete_address' which exits
            // before any network request is made.
            if ($index < $count - 1 && $result['reason'] !== 'incomplete_address') {
                sleep(1);
            }
        }

        // Remaining = families that still need geocoding after this run:
        // those not included in this batch (overflow) PLUS those that failed
        // during the batch (no geocoding provider returned a result for them).
        $remaining = max(0, $total - $geocoded);

        $this->logger->info('geocodeAllMissingFamilies: batch complete', [
            'geocoded'  => $geocoded,
            'failed'    => $failed,
            'remaining' => $remaining,
        ]);

        return [
            'total'             => $total,
            'skip'              => $skip,
            'processed'         => $count,
            'geocoded'          => $geocoded,
            'failed'            => $failed,
            'remaining'         => $remaining,
            'remainingNotFound' => $this->getGeocodeStatusCounts()['not_found'],
            'failures'          => $failures,
            'failuresTruncated' => $failed > count($failures),
            'addressSuggestions' => count((new AddressSuggestionService())->pending()),
        ];
    }

    // -------------------------------------------------------------------------
    // Family CRUD helpers
    // -------------------------------------------------------------------------

    /**
     * Create a new Family from cart-form input fields.
     *
     * Trims all string fields and assigns them to the model. WeddingDate is
     * validated with DateTimeImmutable before being set — malformed input is
     * silently ignored (fixes B9 from #9229).
     *
     * Geocoding is intentionally NOT performed here. Callers should invoke
     * autoGeocodeFamily() after committing any enclosing database transaction
     * to avoid holding the DB connection open during a network call.
     *
     * The model's postInsert hook fires FAMILY_CREATED events automatically.
     *
     * @param array<string, mixed>     $fields Associative array of POST field names => values
     * @param int                      $userId ID of the user performing the action
     * @param ConnectionInterface|null $con    Optional Propel connection (participate in caller transaction)
     * @return Family                          The newly persisted Family
     */
    public function createFamilyFromCartInput(array $fields, int $userId, ?ConnectionInterface $con = null): Family
    {
        $family = new Family();
        // Sanitize all string inputs the way every other family writer does:
        // markup is stripped (whitespace-only values become empty) before
        // anything is persisted to the database.
        $family->setName(InputUtils::sanitizeText($fields['FamilyName'] ?? ''));

        $address1 = InputUtils::sanitizeText($fields['Address1'] ?? '');
        if ($address1 !== '') { $family->setAddress1($address1); }

        $address2 = InputUtils::sanitizeText($fields['Address2'] ?? '');
        if ($address2 !== '') { $family->setAddress2($address2); }

        $city = InputUtils::sanitizeText($fields['City'] ?? '');
        if ($city !== '') { $family->setCity($city); }

        $zip = InputUtils::sanitizeText($fields['Zip'] ?? '');
        if ($zip !== '') { $family->setZip($zip); }

        $country = InputUtils::sanitizeText($fields['Country'] ?? '');
        if ($country !== '') { $family->setCountry($country); }

        // State: prefer select value, fall back to free-text box
        $state = InputUtils::sanitizeText(!empty($fields['State']) ? $fields['State'] : ($fields['StateTextbox'] ?? ''));
        if ($state !== '') { $family->setState($state); }

        $homePhone = InputUtils::sanitizeText($fields['HomePhone'] ?? '');
        if ($homePhone !== '') { $family->setHomePhone($homePhone); }

        // Validate WeddingDate before setting — malformed input would otherwise throw at ORM (fixes B9)
        if (!empty($fields['WeddingDate'])) {
            $wd = \DateTimeImmutable::createFromFormat('Y-m-d', $fields['WeddingDate']);
            if ($wd !== false) {
                $family->setWeddingDate($wd->format('Y-m-d'));
            }
        }

        $family->setDateEntered(date('YmdHis'));
        $family->setEnteredBy($userId);
        $family->save($con);

        return $family;
    }

    /**
     * Make a person who belongs to no family the only member of a new family. The family takes
     * the person's last name, address and home phone, and those fields move off the person; what
     * the person hid of them the family hides.
     *
     * @throws \InvalidArgumentException when the person already belongs to a family
     */
    public function convertPersonToFamily(Person $person, int $userId): Family
    {
        $connection = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            // Lock the person row and read fam_ID from it, so two conversions of the same person
            // can't both pass the check and leave an extra, empty family behind.
            $famId = PersonQuery::create()
                ->filterById($person->getId())
                ->lockForUpdate()
                ->select(['FamId'])
                ->findOne($connection);
            if ((int) $famId !== 0) {
                throw new \InvalidArgumentException(gettext('Already in a family'));
            }
            $person->reload(false, $connection);
            $hidden = DirectoryListingService::hiddenNow($person, $connection);

            $family = new Family();
            $family
                ->setDirectoryHideAddress($hidden['address'])
                ->setDirectoryHideHomePhone($hidden['homePhone'])
                ->setName(SurnameUtils::familyName((string) $person->getLastName()))
                ->setAddress1($person->getAddress1())
                ->setAddress2($person->getAddress2())
                ->setCity($person->getCity())
                ->setState($person->getState())
                ->setZip($person->getZip())
                ->setCountry($person->getCountry())
                ->setHomePhone($person->getHomePhone())
                ->setDateEntered(new \DateTimeImmutable())
                ->setEnteredBy($userId);
            $family->save($connection);

            $person
                ->setFamId($family->getId())
                ->setAddress1(null)
                ->setAddress2(null)
                ->setCity(null)
                ->setState(null)
                ->setZip(null)
                ->setCountry(null)
                ->setHomePhone(null)
                ->setDateLastEdited(new \DateTimeImmutable())
                ->setEditedBy($userId);
            $person->save($connection);

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Person converted to a family', ['personId' => $person->getId(), 'familyId' => $family->getId()]);

        return $family;
    }

    /**
     * Auto-geocode a family's address if it has changed.
     *
     * Called after family address is saved. Attempts to geocode via Nominatim API
     * using structured address components for better accuracy.
     * Failures are logged but do not break the transaction.
     *
     * @param Family $family The family to geocode
     * @return bool True if geocoding succeeded or wasn't needed, false if API failed
     */
    public function autoGeocodeFamily(Family $family): bool
    {
        return $this->geocodeWithReason($family)['success'];
    }

    /**
     * Geocode a person's own address after it was saved. A person without a street address is skipped.
     *
     * @return bool True if geocoding succeeded or wasn't needed, false if it found nothing or could not run
     */
    public function autoGeocodePerson(Person $person): bool
    {
        return $this->geocodeWithReason($person)['success'];
    }

    /**
     * Problems that stop a family record from being saved. Family fields are keyed by form field;
     * member problems sit under 'members', keyed by row number.
     *
     * @param array<string, mixed>             $fields  the record as {@see saveRecord()} takes it
     * @param array<int, array<string, mixed>> $members the member rows as {@see saveRecord()} takes them
     * @return array<string, mixed>
     */
    public function validateRecord(bool $isNew, array $fields, array $members): array
    {
        $errors = [];

        foreach ($members as $row => $member) {
            if (!$isNew && $member['firstName'] === '') {
                $errors['members'][$row]['firstName'] = gettext('First name must be entered');
            }

            $month = (int) $member['birthMonth'];
            $day = (int) $member['birthDay'];
            $year = $member['birthYear'];
            if ($month > 0 xor $day > 0) {
                $errors['members'][$row]['birthDate'] = gettext('Invalid Birth Date: Missing birth month or day.');
            } elseif ($year !== null && $month === 0 && $day === 0) {
                $errors['members'][$row]['birthDate'] = gettext('Invalid Birth Date: Missing birth month and day.');
            } elseif ($member['firstName'] !== '' && $year !== null) {
                if ($year < 0) {
                    $errors['members'][$row]['birthDate'] = gettext('Invalid Year');
                } elseif ($month > 0 && $day > 0 && !checkdate($month, $day, $year)) {
                    $errors['members'][$row]['birthDate'] = gettext('Invalid Birth Date.');
                }
            }
        }

        if ($fields['name'] === '') {
            $errors['name'] = gettext('You must enter a name');
        }

        if (!Family::externalIdFits($fields['externalId'])) {
            $errors['externalId'] = sprintf(
                gettext('External ID can be at most %d characters. This one has %d.'),
                Family::EXTERNAL_ID_MAX_LENGTH,
                mb_strlen($fields['externalId'], 'UTF-8')
            );
        }

        // The mailing flag needs a second address to send mail to.
        if ($fields['secondIsMailing'] && trim($fields['secondAddress1']) === '' && trim($fields['secondCity']) === '') {
            $errors['secondAddress'] = gettext('Enter a second address before marking it as the mailing address');
        }

        return $errors;
    }

    /**
     * Saves a family record checked by {@see validateRecord()}. On a new family every member row
     * with a first name becomes a new person; on an existing one each such row updates the
     * member it names. Returns the saved family and the notice, if any, about its active status
     * following its members.
     *
     * @param array<string, mixed>             $fields       name, externalId, address1, address2, city, state, zip,
     *                                                       country, secondAddress1, secondAddress2, secondCity,
     *                                                       secondState, secondZip, secondCountry, secondIsMailing,
     *                                                       homePhone, sendNewsletter, envelope, weddingDate (ISO or null),
     *                                                       latitude, longitude
     * @param array<int, array<string, mixed>> $members      personId (0 on a new family), firstName, middleName,
     *                                                       lastName, suffix, gender, roleId, birthMonth, birthDay,
     *                                                       birthYear (?int), classificationId, gradeId
     * @param array<string, string>            $customValues field id (c1, c2, ...) => cleaned value
     * @param array<int, Person>               $existing     the family's members, by person id, from {@see getMembersForUpdate()}
     * @return array{family: Family, familyMessage: ?string}
     */
    public function saveRecord(?Family $family, array $fields, array $members, array $customValues, User $editor, array $existing = []): array
    {
        $isNew = $family === null || $family->isNew();
        if ($isNew) {
            $family = (new Family())
                ->setDateEntered(date('YmdHis'))
                ->setEnteredBy($editor->getId());
        } else {
            $family
                ->setDateLastEdited(date('YmdHis'))
                ->setEditedBy($editor->getId());
        }

        $previousEnvelope = $isNew ? 0 : (int) ($family->getEnvelope() ?? 0);
        $family
            ->setName($fields['name'])
            ->setAddress1($fields['address1'])
            ->setAddress2($fields['address2'])
            ->setCity($fields['city'])
            ->setState(States::keepStoredIfSame($fields['country'], $family->getState(), $fields['state']))
            ->setZip($fields['zip'])
            ->setCountry(Countries::keepStoredIfSame($family->getCountry(), $fields['country']))
            ->setSecondAddress1($fields['secondAddress1'])
            ->setSecondAddress2($fields['secondAddress2'])
            ->setSecondCity($fields['secondCity'])
            ->setSecondState(States::keepStoredIfSame($fields['secondCountry'], $family->getSecondState(), $fields['secondState']))
            ->setSecondZip($fields['secondZip'])
            ->setSecondCountry(Countries::keepStoredIfSame($family->getSecondCountry(), $fields['secondCountry']))
            ->setSecondIsMailing($fields['secondIsMailing'])
            ->setHomePhone($fields['homePhone'])
            ->setFacebook($fields['facebook'] ?? null)
            ->setTelegram($fields['telegram'] ?? null)
            ->setMax($fields['max'] ?? null)
            ->setVk($fields['vk'] ?? null)
            ->setSendNewsletter($fields['sendNewsletter'] ? 'TRUE' : 'FALSE')
            ->setEnvelope(EnvelopeService::familyEnvelopeForEditor(
                $editor->isFinanceEnabled(),
                (int) $fields['envelope'],
                $isNew ? 0 : (int) ($family->getEnvelope() ?? 0),
            ))
            ->setWeddingdate($fields['weddingDate'])
            ->setExternalId($fields['externalId'] !== '' ? $fields['externalId'] : null);
        if (empty($fields['keepCoordinates'])) {
            $family->setLatitude($fields['latitude'])->setLongitude($fields['longitude']);
        }

        $envelope = (int) $family->getEnvelope();
        $lockEnvelope = $editor->isFinanceEnabled()
            && EnvelopeService::personEnvelopesEnabled()
            && $envelope > 0
            && $envelope !== $previousEnvelope;
        // save() clears the modified-column flags, so read them first.
        $addressChanged = $family->isColumnModified(FamilyTableMap::COL_FAM_ADDRESS1)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_ADDRESS2)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_CITY)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_STATE)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_ZIP)
            || $family->isColumnModified(FamilyTableMap::COL_FAM_COUNTRY);
        if ($lockEnvelope) {
            $connection = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
            $turnedOff = Propel::disableInstancePooling();
            $connection->beginTransaction();
            try {
                EnvelopeService::lockEnvelopeSettings($connection);
                if (EnvelopeService::personEnvelopesEnabled()) {
                    EnvelopeService::guardFamily($isNew ? 0 : (int) $family->getId(), $envelope, $connection);
                }
                $family->save($connection);
                $connection->commit();
                $family->reload(false, $connection);
            } catch (\Throwable $e) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
                throw $e;
            } finally {
                if ($turnedOff) {
                    Propel::enableInstancePooling();
                }
            }
        } elseif ($editor->isFinanceEnabled() && $envelope !== $previousEnvelope) {
            $connection = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
            $turnedOff = Propel::disableInstancePooling();
            $connection->beginTransaction();
            try {
                EnvelopeService::lockEnvelopeSettings($connection);
                if (EnvelopeService::personEnvelopesEnabled() && $envelope > 0) {
                    EnvelopeService::guardFamily($isNew ? 0 : (int) $family->getId(), $envelope, $connection);
                }
                $family->save($connection);
                $connection->commit();
                $family->reload(false, $connection);
            } catch (\Throwable $e) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
                throw $e;
            } finally {
                if ($turnedOff) {
                    Propel::enableInstancePooling();
                }
            }
        } else {
            $family->save();
            $family->reload();
        }

        $familyId = (int) $family->getId();
        $customFieldService = new CustomFieldService();
        $familyMessage = null;

        if ($isNew) {
            $customFieldService->ensureFamilyRow($familyId);

            foreach ($members as $member) {
                if ($member['firstName'] === '') {
                    continue;
                }
                $lastName = $member['lastName'] !== '' ? $member['lastName'] : $fields['name'];
                $person = (new Person())
                    ->setFirstName($member['firstName'])
                    ->setMiddleName($member['middleName'])
                    ->setLastName($lastName)
                    ->setSuffix($member['suffix'])
                    ->setFamId($familyId)
                    ->setFmrId((int) $member['roleId'])
                    ->setDateEntered(date('YmdHis'))
                    ->setEnteredBy($editor->getId())
                    ->setGender((int) $member['gender'])
                    ->setBirthDay((int) $member['birthDay'])
                    ->setBirthMonth((int) $member['birthMonth'])
                    ->setBirthYear(self::fourDigitYear($member['birthYear']))
                    ->setClsId((int) $member['classificationId'])
                    ->setGradeId($member['gradeId'])
                    ->setIsGuardian(!empty($member['isGuardian']));
                $person->save();
                $person->reload();
                (new PersonCustom())->setPerId($person->getId())->save();
            }
        } else {
            $familyStatus = new FamilyStatusService();
            $changedMembers = [];
            foreach ($members as $member) {
                if ($member['firstName'] === '') {
                    continue;
                }
                $person = $existing[(int) $member['personId']];
                $wasActiveMember = $familyStatus->isActiveMember($person);
                $isGuardian = !empty($member['isGuardian']);
                $isGuardianOriginal = array_key_exists('isGuardianOriginal', $member) && $member['isGuardianOriginal'] !== null
                    ? (bool) $member['isGuardianOriginal']
                    : (bool) $person->getIsGuardian();
                $guardianChanged = $isGuardian !== $isGuardianOriginal;
                $person
                    ->setFirstName($member['firstName'])
                    ->setMiddleName($member['middleName'])
                    ->setLastName($member['lastName'])
                    ->setSuffix($member['suffix'])
                    ->setGender((int) $member['gender'])
                    ->setFmrId((int) $member['roleId'])
                    ->setBirthMonth((int) $member['birthMonth'])
                    ->setBirthDay((int) $member['birthDay'])
                    ->setBirthYear(self::fourDigitYear($member['birthYear']))
                    ->setClsId((int) $member['classificationId'])
                    ->setGradeId($member['gradeId'])
                    ->setDateLastEdited(date('YmdHis'))
                    ->setEditedBy($editor->getId());
                $person->save();
                if ($guardianChanged) {
                    $guardianCon = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
                    $guardianCon->beginTransaction();
                    try {
                        PersonDeletionService::lockFamily($familyId, $guardianCon);
                        $locked = PersonQuery::create()
                            ->filterById($person->getId())
                            ->lockForUpdate()
                            ->select(['Id', 'FamId'])
                            ->findOne($guardianCon);
                        if ($locked !== null && (int) $locked['FamId'] === $familyId) {
                            PersonQuery::create()
                                ->filterById($person->getId())
                                ->filterByFamId($familyId)
                                ->update(['IsGuardian' => $isGuardian], $guardianCon);
                            $person->setIsGuardian($isGuardian);
                        }
                        $guardianCon->commit();
                    } catch (\Throwable $e) {
                        if ($guardianCon->inTransaction()) {
                            $guardianCon->rollBack();
                        }
                        throw $e;
                    }
                }
                $changedMembers[] = [$person, $wasActiveMember];
            }

            // Reactivations first, so a swap of who is active leaves the family active.
            usort($changedMembers, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            $messages = [];
            foreach ($changedMembers as [$member, $wasActiveMember]) {
                $messages[] = $familyStatus->followMember($member, $wasActiveMember, (int) $editor->getId());
            }
            $messages = array_unique(array_filter($messages));
            $familyMessage = $messages === [] ? null : implode(' ', $messages);
        }

        $family = FamilyQuery::create()->findPk($familyId);

        // Geocoding asks a live service and can take seconds, so the save does
        // not wait for it: the lookup runs after the response is sent (#14031).
        // The family map's bulk geocode fills in anything it misses.
        AfterResponse::defer(static function () use ($familyId, $addressChanged): void {
            // An administrator may have changed the geocoding service since this request loaded its settings.
            ConfigTableMap::clearInstancePool();
            SystemConfig::init(ConfigQuery::create()->find());
            $deferredFamily = FamilyQuery::create()->findPk($familyId);
            if ($deferredFamily === null) {
                return;
            }
            if ($addressChanged && empty($deferredFamily->getLatitude())) {
                (new FamilyService())->autoGeocodeFamily($deferredFamily);
            }
            $deferredFamily->updateLanLng();
        });

        // No visible family custom fields means no values and nothing to lock or write, as before.
        if ($customValues !== []) {
            $customFieldService->saveFamilyValues($familyId, $customValues);
        }

        return ['family' => $family, 'familyMessage' => $familyMessage];
    }

    private static function fourDigitYear(?int $year): ?int
    {
        return $year !== null && $year >= 1000 && $year <= 9999 ? $year : null;
    }
}
