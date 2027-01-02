<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\model\ChurchCRM\Calendar;
use ChurchCRM\model\ChurchCRM\CalendarQuery;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\DonatedItem;
use ChurchCRM\model\ChurchCRM\DonationFund;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventAttend;
use ChurchCRM\model\ChurchCRM\EventType;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordProperty;
use ChurchCRM\model\ChurchCRM\TimelineEvent;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\FundRaiser;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\Exceptions\ImportantDateRefusedException;
use ChurchCRM\model\ChurchCRM\ImportantDateTypeQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOption;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Multibuy;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\PaddleNum;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2r;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\VolunteerAssignment;
use ChurchCRM\model\ChurchCRM\VolunteerAssignmentQuery;
use ChurchCRM\model\ChurchCRM\VolunteerMinistry;
use ChurchCRM\model\ChurchCRM\VolunteerMinistryQuery;
use ChurchCRM\model\ChurchCRM\VolunteerNotification;
use ChurchCRM\model\ChurchCRM\VolunteerNotificationQuery;
use ChurchCRM\model\ChurchCRM\VolunteerOccurrence;
use ChurchCRM\model\ChurchCRM\VolunteerOccurrenceQuery;
use ChurchCRM\model\ChurchCRM\VolunteerPosition;
use ChurchCRM\model\ChurchCRM\VolunteerPositionQuery;
use ChurchCRM\model\ChurchCRM\VolunteerRequirementQuery;
use ChurchCRM\model\ChurchCRM\VolunteerResponse;
use ChurchCRM\model\ChurchCRM\VolunteerSchedule;
use ChurchCRM\model\ChurchCRM\VolunteerScheduleQuery;
use ChurchCRM\model\ChurchCRM\VolunteerScope;
use ChurchCRM\model\ChurchCRM\VolunteerTeam;
use ChurchCRM\model\ChurchCRM\Map\DonationFundTableMap;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Map\FundRaiserTableMap;
use ChurchCRM\model\ChurchCRM\Map\GroupTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Map\VolunteerMinistryTableMap;
use ChurchCRM\Portal\Auth\DemoMemberSignIn;
use ChurchCRM\Portal\PortalCalendarService;
use ChurchCRM\Portal\PortalDirectoryService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Volunteer\Service\VolunteerAssignmentService;
use ChurchCRM\Volunteer\Service\VolunteerEventService;
use ChurchCRM\Volunteer\Service\VolunteerMinistryService;
use ChurchCRM\Volunteer\Service\VolunteerNotificationService;
use ChurchCRM\Volunteer\Service\VolunteerQualificationService;
use ChurchCRM\Volunteer\VolunteerException;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Utils\FileSystemUtils;
use DateTime;
use DateTimeImmutable;
use Exception;
use Generator;
use JsonException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Random\Engine\Mt19937;
use Random\Randomizer;

class DemoDataService
{
    private const string DATA_PATH = __DIR__ . '/../../admin/demo';

    private const string IMPORTANT_DATES_STATE = 'sDemoImportantDatesState';

    private const int GROUP_ROSTER_SEED = 12121;

    private const int PORTRAIT_REFERENCE_YEAR = 2026;
    private const int OPERATING_FUND_ID = 1;

    private const array DEMO_TOGGLES = ['bEnabledSundaySchool', 'bEnabledFinance', 'bEnabledEvents', 'bEnabledFundraiser', 'bPortalShowVolunteer'];

    private const string DEMO_NOTIFICATION_REASON = 'demo data import';

    private const int EVENT_SEASON_WEEKS = 12;

    private const string DIRECTORY_CLASSIFICATION = 'Demo Directory Member';

    /** A demo account shown as locked stays locked until an administrator unlocks it. */
    private const DEMO_LOCKOUT_SECONDS = 10 * 365 * 24 * 60 * 60;

    private array $importResult = [
        'success' => false,
        'imported' => [
            'groups' => 0,
            'families' => 0,
            'people' => 0,
            'notes' => 0,
            'events' => 0,
            'event_types' => 0,
            'event_audience' => 0,
            'event_attendance' => 0,
            'funds' => 0,
            'fundraisers' => 0,
            'pledges' => 0,
            'deposits' => 0,
            'payments' => 0,
            'calendars' => 0,
            'ministries' => 0,
            'teams' => 0,
            'positions' => 0,
            'schedules' => 0,
            'occurrences' => 0,
            'assignments' => 0,
            'important_dates' => 0,
            'users' => 0,
        ],
        'warnings' => [],
        'errors' => [],
        'givingFailed' => false,
        'startTime' => null,
        'endTime' => null
    ];

    private array $familyMap = [];
    private array $personMap = [];
    /** @var array<string, Family|Person> fixture external ID to the resolved record */
    private array $congregationRecords = [];
    private array $groupMap = [];
    private array $groupNameToId = [];
    /** @var array<string,int> person email (lowercase) → person DB id */
    private array $personEmailToId = [];
    private $logger;

    public function __construct()
    {
        $this->logger = LoggerUtils::getAppLogger();
    }

    public function importDemoData(bool $force = false, string $profile = ''): array
    {
        $this->importResult['startTime'] = microtime(true);

        try {
            $this->logger->info('Demo data import started');

            $reloadingDemo = InstallSetupService::isDemoDataLoaded();

            // Demo sign-in is public, and its setup replaces the portal audiences:
            // neither may happen to an install that already holds people.
            $isFreshInstall = PersonQuery::create()->count() === 1;

            // Load demo system configuration (if present) before importing data
            $this->importSystemConfig($reloadingDemo);
            $canada = $profile === DemoCanadaService::PROFILE ? new DemoCanadaService() : null;
            $canada?->configure();
            $dateFixtures = $this->loadJsonFile('important-dates.json');
            $connection = Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);
            $connection->transaction(function () use ($reloadingDemo, $isFreshInstall, $dateFixtures, $connection): void {
                if (!$reloadingDemo && !ConfigQuery::create()->filterByName(self::IMPORTANT_DATES_STATE)->lockForUpdate()->exists($connection)) {
                    if ($isFreshInstall) {
                        $keys = array_unique(array_column(array_merge($dateFixtures['families'] ?? [], $dateFixtures['people'] ?? []), 'type'));
                        // Activate fixture presets once, even if the congregation import needs a retry.
                        ImportantDateTypeQuery::create()->filterByKey($keys)->filterByActive(false)->update(['Active' => true], $connection);
                    }
                    SystemConfig::setValue(self::IMPORTANT_DATES_STATE, '[]', true);
                }
                SystemConfig::setValue('sInstallDataProfile', 'demo');
            });

            VolunteerEventService::addOtherEventType();

            $today = new DateTimeImmutable('today');
            $emailMap = $this->importCongregation($today, $reloadingDemo, $isFreshInstall);
            $this->personEmailToId = $emailMap;
            $this->importProperties();

            $this->importImportantDates($dateFixtures, $connection);
            $this->importGroups($emailMap, $today);
            $calendars = $this->importCalendars();
            $connection->transaction(fn () => $this->importEvents($calendars, $connection));
            $this->importVolunteers($emailMap);
            // Accounts with staff access are only added where every person is demo data.
            if ($isFreshInstall) {
                $this->importUsers($emailMap, $today);
            }
            $this->importFinancial();
            if ($canada !== null && !$this->importResult['givingFailed']) {
                try {
                    $canadaResult = $canada->importDonors($today);
                    foreach ($canadaResult['warnings'] as $warning) {
                        $this->addWarning($warning);
                    }
                    unset($canadaResult['warnings']);
                    $this->importResult['imported'] = array_replace($this->importResult['imported'], $canadaResult);
                } catch (Exception $e) {
                    $this->addWarning("Canada dataset import failed: {$e->getMessage()}");
                }
            }
            $this->spreadDashboardActivity();
            $this->shortenDashboardTables();
            DemoMemberSignIn::seed($isFreshInstall ? $this->personMap : []);

            $this->importResult['success'] = true;
            $this->importResult['endTime'] = microtime(true);
            $duration = $this->importResult['endTime'] - $this->importResult['startTime'];

            $this->logger->info('Demo data import completed successfully', [
                'duration' => $duration,
                'imported' => $this->importResult['imported'],
                'warnings' => count($this->importResult['warnings']),
                'errors' => count($this->importResult['errors'])
            ]);

            // Log detailed warnings and errors for debugging
            if (!empty($this->importResult['warnings'])) {
                foreach ($this->importResult['warnings'] as $warning) {
                    $this->logger->warning('Demo import warning', ['message' => $warning]);
                }
            }
            if (!empty($this->importResult['errors'])) {
                foreach ($this->importResult['errors'] as $error) {
                    $this->logger->error('Demo import error', ['message' => $error]);
                }
            }

            return $this->importResult;

        } catch (Exception $e) {
            $this->importResult['success'] = false;
            $this->importResult['errors'][] = $e->getMessage();
            $this->importResult['endTime'] = microtime(true);

            $this->logger->error('Demo data import failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return $this->importResult;
        }
    }

    /**
     * Load `config.json` from the demo data path and write values into SystemConfig.
     * Every module in DEMO_TOGGLES is switched on so an evaluator sees the whole product.
     * Demo mode also turns on usage statistics (config.json);
     * the import dialog says so, and Start Fresh resets it with every other setting.
     */
    private function importSystemConfig(bool $reloadingDemo): void
    {
        $logger = LoggerUtils::getAppLogger();
        $filePath = self::DATA_PATH . '/config.json';

        if (!file_exists($filePath)) {
            return;
        }

        try {
            $json = json_decode(file_get_contents($filePath), true, 512);
        } catch (JsonException $e) {
            $this->addWarning('Demo config.json parse failed', ['error' => $e->getMessage()]);
            $logger->error('Demo config.json parse failed', ['error' => $e->getMessage(), 'file' => $filePath]);
            return;
        }

        if (!is_array($json)) {
            $this->addWarning('Demo config.json is empty or invalid format', ['file' => $filePath]);
            $logger->warning('Demo config.json is empty or invalid format', ['file' => $filePath]);
            return;
        }

        foreach ($json as $key => $value) {
            // The toggles in DEMO_TOGGLES are switched on below. A reload keeps the administrator's choice
            // on member sign-in, which also opens the public demo sign-in.
            if (in_array($key, self::DEMO_TOGGLES, true) || ($reloadingDemo && $key === 'bMemberSignIn')) {
                continue;
            }

            try {
                if ($key === 'bUseDonationEnvelopes' || $key === 'bPersonEnvelopeNumbers') {
                    $this->applyDemoEnvelopeSetting($key, $value);
                } else {
                    SystemConfig::setValue($key, $value);
                }
            } catch (Exception $e) {
                $this->addWarning("Failed to set SystemConfig '{$key}' from demo config: {$e->getMessage()}", ['key' => $key, 'error' => $e->getMessage()]);
                $logger->warning('Failed to set SystemConfig from demo config', ['key' => $key, 'error' => $e->getMessage()]);
            }
        }

        foreach (self::DEMO_TOGGLES as $toggle) {
            try {
                SystemConfig::setValue($toggle, '1');
            } catch (Exception $e) {
                $this->addWarning("Failed to enable {$toggle}", ['error' => $e->getMessage()]);
                $logger->warning('Failed to enable a demo feature', ['toggle' => $toggle, 'error' => $e->getMessage()]);
            }
        }

        $logger->info('Demo system config import complete', ['file' => $filePath]);
    }

    private function applyDemoEnvelopeSetting(string $key, mixed $value): void
    {
        $con = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $con->transaction(function () use ($key, $value, $con): void {
            EnvelopeService::lockEnvelopeSettings($con);
            $activating = EnvelopeService::activatingPersonEnvelopes($key, $value);
            $conflicts = $activating ? EnvelopeService::sharedGiverConflicts() : null;
            if (!EnvelopeService::demoMayApplyEnvelopeSetting($activating, $conflicts)) {
                $this->addWarning('Demo settings left donation envelopes off because stored envelope numbers conflict');

                return;
            }
            SystemConfig::setValue($key, $value);
        });
    }

    /**
     * Import the named demo fixtures and generated households.
     * Return an email-to-ID map for the demo slices that link to specific people.
     */
    private function importCongregation(DateTimeImmutable $today, bool $reloadingDemo, bool $isFreshInstall): array
    {
        $logger = LoggerUtils::getAppLogger();
        $emailMap = [];

        $filePath = self::DATA_PATH . '/people.json';
        try {
            $json = json_decode(file_get_contents($filePath), true, 512);
        } catch (JsonException $e) {
            $msg = 'Invalid demo JSON: ' . $e->getMessage();
            $this->addWarning($msg, ['exception' => $e->getMessage()]);
            $logger->error('Demo import JSON parse failed', ['error' => $msg]);
            return $emailMap;
        }

        if (!$json) {
            $msg = 'Invalid demo JSON';
            $this->addWarning($msg);
            $logger->error('Demo import JSON empty', ['error' => $msg]);
            return $emailMap;
        }

        $families = array_merge(
            $json['families'] ?? $json['data'] ?? [],
            DemoCongregation::families(self::DATA_PATH . '/kansas-city-addresses.csv')
        );
        $existingFamilies = [];
        $existingPeople = [];
        $existingIndividuals = [];
        $existingFamiliesByExternalId = [];
        $existingPeopleByExternalId = [];
        if ($reloadingDemo) {
            // Reuse matching records so later demo slices keep the original family and person IDs.
            foreach (FamilyQuery::create()->orderById(Criteria::DESC)->find() as $family) {
                $externalId = $family->getExternalId();
                if ($externalId !== null && $externalId !== '') {
                    $existingFamiliesByExternalId[$externalId] = $family;
                }
                $existingFamilies[self::congregationKey(
                    $family->getName(), $family->getAddress1(), $family->getAddress2(), $family->getCity(), $family->getState(), $family->getZip()
                )] = $family;
            }
            foreach (PersonQuery::create()->orderById(Criteria::DESC)->find() as $person) {
                $externalId = $person->getExternalId();
                if ($externalId !== null && $externalId !== '') {
                    $existingPeopleByExternalId[$externalId] = $person;
                }
                if ($person->getFamId() > 0) {
                    $existingPeople[$person->getFamId()][self::congregationKey(
                        $person->getFirstName(), $person->getLastName(), (string)$person->getFmrId()
                    )] = $person;
                } elseif ($person->getEmail()) {
                    $existingIndividuals[strtolower($person->getEmail())] = $person;
                }
            }
        }
        $logger->info('Starting families import', ['total_families' => count($families)]);

        // Build classification name to ID map
        $classificationMap = [];
        $classifications = ListOptionQuery::create()->filterById(1)->orderByOptionSequence()->find();
        foreach ($classifications as $cls) {
            $classificationMap[$cls->getOptionName()] = $cls->getOptionId();
        }
        $directoryId = null;
        if ($isFreshInstall) {
            $directoryId = $classificationMap[self::DIRECTORY_CLASSIFICATION] ?? null;
            if ($directoryId === null) {
                $directoryId = max([0, ...array_values($classificationMap)]) + 1;
                (new ListOption())
                    ->setId(1)
                    ->setOptionId($directoryId)
                    ->setOptionName(self::DIRECTORY_CLASSIFICATION)
                    ->setOptionSequence($classifications->count() + 1)
                    ->save();
            }
            PortalDirectoryService::save(['listed' => [$directoryId], 'viewers' => [$directoryId]]);
            SystemConfig::setValue('sMemberSignInClassifications', (string) $directoryId);
        }

        $familyIndex = 0;
        $personIndex = 0;
        $schoolYearStart = $this->demoSchoolYearStart($today);
        
        foreach ($families as $famData) {
            try {
                $addr = $famData['address'] ?? [];
                $key = self::congregationKey(
                    $famData['name'] ?? null, $addr['line1'] ?? null, $addr['line2'] ?? null,
                    $addr['city'] ?? null, $addr['state'] ?? null, $addr['zip'] ?? null
                );
                $family = $existingFamiliesByExternalId[$famData['externalId'] ?? ''] ?? $existingFamilies[$key] ?? null;
                $newFamily = $family === null;
                if ($newFamily) {
                    $family = $this->importDemoFamily($famData, $today, $familyIndex === 0);
                } else {
                    $this->backfillDemoExternalId($family, $famData['externalId'] ?? null);
                }
                $this->familyMap[$family->getId()] = $family;
                if (!empty($famData['externalId'])) {
                    $this->congregationRecords[$famData['externalId']] = $family;
                }
                $familySelfRegistered = !empty($famData['selfRegistered']);
                $familyNeedsReview = $familySelfRegistered && ($famData['needsReview'] ?? true);

                // members
                $members = $famData['members'] ?? [];
                if ($members !== []) {
                    $this->importDemoPortrait($family, self::familyPortrait($family, $members));
                }
                foreach ($members as $m) {
                    $firstPerson = $personIndex++ === 0;
                    $key = self::congregationKey($m['firstName'] ?? null, $m['lastName'] ?? null, (string)($m['familyRole'] ?? 0));
                    $existingPerson = $existingPeopleByExternalId[$m['externalId'] ?? ''] ?? $existingPeople[$family->getId()][$key] ?? null;
                    try {
                        if ($existingPerson !== null) {
                            $this->backfillDemoExternalId($existingPerson, $m['externalId'] ?? null);
                            if (!empty($m['isGuardian']) && !$existingPerson->getIsGuardian()) {
                                $existingPerson->setIsGuardian(true);
                                $existingPerson->save();
                            }
                            $this->personMap[$existingPerson->getId()] = $existingPerson;
                            if (!empty($m['externalId'])) {
                                $this->congregationRecords[$m['externalId']] = $existingPerson;
                            }
                            continue;
                        }
                        $person = new Person();
                        $person->setExternalId($m['externalId'] ?? null);
                        $person->setFamId($family->getId());
                        $person->setFirstName($m['firstName'] ?? null);
                        $person->setLastName($m['lastName'] ?? null);
                        $person->setMiddleName($m['middleName'] ?? null);
                        
                        // Override first person's birthday to today, otherwise use JSON data
                        if ($firstPerson) {
                            $person->setBirthYear((int)$today->format('Y'));
                            $person->setBirthMonth((int)$today->format('m'));
                            $person->setBirthDay((int)$today->format('d'));
                        } elseif (!empty($m['birthYear']) && !empty($m['birthMonth']) && !empty($m['birthDay'])) {
                            $person->setBirthYear((int)$m['birthYear']);
                            $person->setBirthMonth((int)$m['birthMonth']);
                            $person->setBirthDay((int)$m['birthDay']);
                        }
                        
                        if (!empty($m['gender'])) {
                            $person->setGender(strtolower($m['gender']) === 'male' ? 1 : (strtolower($m['gender']) === 'female' ? 2 : 0));
                        }
                        if ($directoryId !== null && ($famData['portalDirectory'] ?? false) && ($m['classification'] ?? null) === 'Member') {
                            $person->setClsId($directoryId);
                        } elseif (!empty($m['classification']) && isset($classificationMap[$m['classification']])) {
                            $person->setClsId($classificationMap[$m['classification']]);
                        }
                        if (!empty($m['familyRole'])) {
                            $person->setFmrId((int)$m['familyRole']);
                        }
                        $person->setEmail($m['email'] ?? null);
                        $person->setHomePhone($m['phone'] ?? null);
                        $person->setCellPhone($m['cellPhone'] ?? null);
                        $person->setMembershipDate($m['membershipDate'] ?? null);
                        $wantedEnvelope = ($m['envelope'] ?? null) === null ? null : (int) $m['envelope'];
                        if (!empty($m['hideAge'])) {
                            $person->setFlags(1); // Per Person::hideAge(): flag value 1 = hide age
                        }
                        $person->setIsGuardian(!empty($m['isGuardian']));
                        if (!empty($m['createdAt'])) {
                            try { $person->setDateEntered(new DateTime($m['createdAt'])); } catch (Exception) {}
                        }
                        if ($familySelfRegistered) {
                            $person->setEnteredBy(Person::SELF_REGISTER);
                            $person->setNeedsReview($familyNeedsReview);
                        }
                        $this->applyDemoPersonStatus($person, $m, $today);
                        $this->applyDemoGrade($person, $schoolYearStart);
                        $this->saveDemoPerson($person, $wantedEnvelope);
                        $this->personMap[$person->getId()] = $person;
                        if (!empty($m['externalId'])) {
                            $this->congregationRecords[$m['externalId']] = $person;
                        }
                        $this->importResult['imported']['people']++;

                        $this->importDemoPortrait($person, self::personPortrait($m));

                        // person notes
                        $pnotes = $m['notes'] ?? [];
                        foreach ($pnotes as $pn) {
                            try {
                                $note = new Note();
                                $note->setPerId($person->getId());
                                $note->setType($pn['type'] ?? null);
                                $note->setText($pn['text'] ?? null);
                                if (!empty($pn['date'])) {
                                    try { $note->setDateEntered(new DateTime($pn['date'])); } catch (Exception) {}
                                }
                                $note->setPrivate(!empty($pn['private']) ? 1 : 0);
                                $note->save();
                                $this->importResult['imported']['notes']++;
                            } catch (Exception $e) {
                                $msg = "Person note import failed: {$e->getMessage()}";
                                $this->addWarning($msg, ['exception' => $e->getMessage()]);
                            }
                        }
                    } catch (Exception $e) {
                        $msg = "Member import failed: {$e->getMessage()}";
                        $this->addWarning($msg, ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
                    }
                }

                // family notes
                $fnotes = $newFamily ? ($famData['notes'] ?? []) : [];
                foreach ($fnotes as $fn) {
                    try {
                        $note = new Note();
                        $note->setFamId($family->getId());
                        $note->setType($fn['type'] ?? null);
                        $note->setText($fn['text'] ?? null);
                        if (!empty($fn['date'])) {
                            try { $note->setDateEntered(new DateTime($fn['date'])); } catch (Exception) {}
                        }
                        $note->setPrivate(!empty($fn['private']) ? 1 : 0);
                        $note->save();
                        $this->importResult['imported']['notes']++;
                    } catch (Exception $e) {
                        $msg = "Family note import failed: {$e->getMessage()}";
                        $this->addWarning($msg, ['exception' => $e->getMessage()]);
                    }
                }

                $logger->info('Family imported', [
                    'family_name' => $family->getName(),
                    'family_id' => $family->getId()
                ]);
                
                $familyIndex++;

            } catch (Exception $e) {
                $familyName = $famData['name'] ?? 'unknown';
                $errorMsg = $e->getMessage();
                // Capture underlying database error if available
                if ($e->getPrevious() !== null) {
                    $errorMsg .= " | DB Error: {$e->getPrevious()->getMessage()}";
                }
                $this->addWarning("Family '{$familyName}' import failed: {$errorMsg}", [
                    'family_name' => $familyName,
                    'error' => $errorMsg,
                    'exception_class' => $e::class,
                    'trace' => $e->getTraceAsString()
                ]);
            }
        }
        
        // Process individuals (people without families)
        $individuals = $json['individuals'] ?? [];
        $logger->info('Starting individuals import', ['total_individuals' => count($individuals)]);
        foreach ($individuals as $m) {
            $existingPerson = $existingPeopleByExternalId[$m['externalId'] ?? ''] ?? $existingIndividuals[strtolower($m['email'] ?? '')] ?? null;
            try {
                if ($existingPerson !== null) {
                    $this->backfillDemoExternalId($existingPerson, $m['externalId'] ?? null);
                    $this->personMap[$existingPerson->getId()] = $existingPerson;
                    continue;
                }
                $person = new Person();
                $person->setExternalId($m['externalId'] ?? null);
                $person->setFirstName($m['firstName'] ?? null);
                $person->setLastName($m['lastName'] ?? null);
                $person->setMiddleName($m['middleName'] ?? null);
                if (!empty($m['birthYear']) && !empty($m['birthMonth']) && !empty($m['birthDay'])) {
                    $person->setBirthYear((int)$m['birthYear']);
                    $person->setBirthMonth((int)$m['birthMonth']);
                    $person->setBirthDay((int)$m['birthDay']);
                }
                if (!empty($m['gender'])) {
                    $person->setGender(strtolower($m['gender']) === 'male' ? 1 : (strtolower($m['gender']) === 'female' ? 2 : 0));
                }
                if (!empty($m['classification']) && isset($classificationMap[$m['classification']])) {
                    $person->setClsId($classificationMap[$m['classification']]);
                }
                if (!empty($m['familyRole'])) {
                    $person->setFmrId((int)$m['familyRole']);
                }
                $person->setEmail($m['email'] ?? null);
                $person->setHomePhone($m['phone'] ?? null);
                if (!empty($m['hideAge'])) {
                    $person->setFlags(1); // Per Person::hideAge(): flag value 1 = hide age
                }
                if (!empty($m['createdAt'])) {
                    try { $person->setDateEntered(new DateTime($m['createdAt'])); } catch (Exception) {}
                }
                if (!empty($m['selfRegistered'])) {
                    $person->setEnteredBy(Person::SELF_REGISTER);
                    $person->setNeedsReview($m['needsReview'] ?? true);
                }
                $this->applyDemoPersonStatus($person, $m, $today);
                $this->applyDemoGrade($person, $schoolYearStart);
                $person->save();
                $this->personMap[$person->getId()] = $person;
                $this->importResult['imported']['people']++;
                $this->importDemoPortrait($person, self::personPortrait($m));

                $pnotes = $m['notes'] ?? [];
                foreach ($pnotes as $pn) {
                    try {
                        $note = new Note();
                        $note->setPerId($person->getId());
                        $note->setType($pn['type'] ?? null);
                        $note->setText($pn['text'] ?? null);
                        if (!empty($pn['date'])) {
                            try { $note->setDateEntered(new DateTime($pn['date'])); } catch (Exception) {}
                        }
                        $note->setPrivate(!empty($pn['private']) ? 1 : 0);
                        $note->save();
                        $this->importResult['imported']['notes']++;
                    } catch (Exception $e) {
                        $this->addWarning("Individual note import failed: {$e->getMessage()}", ['exception' => $e->getMessage()]);
                    }
                }

                $logger->info('Individual imported', [
                    'name' => $person->getFirstName() . ' ' . $person->getLastName(),
                    'person_id' => $person->getId()
                ]);
            } catch (Exception $e) {
                $name = ($m['firstName'] ?? '') . ' ' . ($m['lastName'] ?? '');
                $this->addWarning("Individual '{$name}' import failed: {$e->getMessage()}", [
                    'name' => $name,
                    'error' => $e->getMessage()
                ]);
            }
        }

        // Build email -> personId map from imported people
        foreach ($this->personMap as $pid => $personObj) {
            try {
                $email = strtolower(trim($personObj->getEmail() ?? ''));
                if ($email !== '') {
                    $emailMap[$email] = (int)$pid;
                }
            } catch (Exception) {
                // ignore
            }
        }
        
        return $emailMap;
    }

    /**
     * Assign the starter properties to demo records. A property the church
     * removed, renamed or duplicated by name is skipped.
     */
    private function importProperties(): void
    {
        foreach ($this->loadJsonFile('properties.json') ?? [] as $row) {
            $record = $this->congregationRecords[$row['externalId']] ?? null;
            $property = $record === null ? null : self::uniqueProperty(
                PropertyQuery::create()
                    ->filterByProClass($record instanceof Family ? PropertyService::CLASS_FAMILY : PropertyService::CLASS_PERSON)
                    ->filterByProName($row['property'])
                    ->find()
                    ->getArrayCopy(),
            );
            if ($property === null || RecordPropertyQuery::create()->filterByPropertyId($property->getProId())->filterByRecordId($record->getId())->count() > 0) {
                continue;
            }

            (new RecordProperty())
                ->setPropertyId($property->getProId())
                ->setRecordId($record->getId())
                ->setPropertyValue($row['value'])
                ->save();
        }
    }

    /**
     * A starter property is identified by class and name. When the church has
     * two properties sharing that name, the match is ambiguous and none is used.
     *
     * @template T
     * @param list<T> $matches
     * @return T|null
     */
    public static function uniqueProperty(array $matches)
    {
        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function congregationKey(?string ...$parts): string
    {
        return implode("\x1f", array_map(static fn (?string $part): string => strtolower(trim($part ?? '')), $parts));
    }

    private function backfillDemoExternalId(Family|Person $record, ?string $externalId): void
    {
        if ($externalId !== null && (string)$record->getExternalId() === '') {
            $record->setExternalId($externalId);
            $record->save();
        }
    }

    /**
     * @param list<int|string|null> $memberEnvelopes
     */
    private function saveDemoFamily(Family $family, int $wantedEnvelope, array $memberEnvelopes): void
    {
        if ($wantedEnvelope <= 0) {
            $family->setEnvelope($wantedEnvelope);
            $family->save();

            return;
        }

        $con = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $con->transaction(function () use ($family, $wantedEnvelope, $memberEnvelopes, $con): void {
            $assigned = $wantedEnvelope;
            EnvelopeService::lockEnvelopeSettings($con);
            if (EnvelopeService::personEnvelopesEnabled()) {
                $held = $memberEnvelopes;
                foreach (PersonQuery::create()->select('Envelope')->lockForUpdate()->find($con) as $number) {
                    $held[] = $number;
                }
                $assigned = EnvelopeService::demoFamilyEnvelope($wantedEnvelope, $held, true);
                if ($assigned > 0) {
                    $conflict = false;
                    try {
                        EnvelopeService::guardFamily(0, $assigned, $con);
                    } catch (\InvalidArgumentException) {
                        $conflict = true;
                    }
                    $assigned = EnvelopeService::demoFamilyEnvelopeAfterConflict($assigned, $conflict);
                }
            }
            $family->setEnvelope($assigned);
            $family->save($con);
        });
    }

    private function saveDemoPerson(Person $person, ?int $wantedEnvelope): void
    {
        if ($wantedEnvelope === null || $wantedEnvelope <= 0) {
            $person->setEnvelope($wantedEnvelope);
            $person->save();

            return;
        }

        $con = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $con->transaction(function () use ($person, $wantedEnvelope, $con): void {
            $assigned = $wantedEnvelope;
            EnvelopeService::lockEnvelopeSettings($con);
            if (EnvelopeService::personEnvelopesEnabled()) {
                $conflict = false;
                try {
                    EnvelopeService::guardPerson(0, $wantedEnvelope, $con);
                } catch (\InvalidArgumentException) {
                    $conflict = true;
                }
                $assigned = EnvelopeService::demoPersonEnvelopeAfterConflict($wantedEnvelope, $conflict);
            }
            $person->setEnvelope($assigned);
            $person->save($con);
        });
    }

    /**
     * @param array<string, mixed> $famData
     */
    private function importDemoFamily(array $famData, DateTimeImmutable $today, bool $firstFamily): Family
    {
        $family = new Family();
        $family->setExternalId($famData['externalId'] ?? null);
        if (!empty($famData['name'])) {
            $family->setName($famData['name']);
        }
        $addr = $famData['address'] ?? [];
        $family->setAddress1($addr['line1'] ?? null);
        $family->setAddress2($addr['line2'] ?? null);
        $family->setCity($addr['city'] ?? null);
        $family->setState($addr['state'] ?? null);
        $family->setZip($addr['zip'] ?? null);
        $family->setCountry($addr['country'] ?? null);

        $second = $famData['secondAddress'] ?? [];
        if (!empty($second['line1'])) {
            $family->setSecondAddress1($second['line1']);
            $family->setSecondAddress2($second['line2'] ?? null);
            $family->setSecondCity($second['city'] ?? null);
            $family->setSecondState($second['state'] ?? null);
            $family->setSecondZip($second['zip'] ?? null);
            $family->setSecondCountry($second['country'] ?? null);
            $family->setSecondIsMailing(!empty($second['isMailing']));
        }

        // If demo JSON provides lat/lng, use them to set family's location
        if (isset($addr['latitude']) || isset($addr['lat']) || isset($addr['longitude']) || isset($addr['lng'])) {
            $lat = $addr['latitude'] ?? $addr['lat'] ?? null;
            $lon = $addr['longitude'] ?? $addr['lng'] ?? null;
            if ($lat !== null && $lon !== null) {
                // normalize to float when possible
                $nLat = is_numeric($lat) ? (float)$lat : null;
                $nLon = is_numeric($lon) ? (float)$lon : null;
                if ($nLat !== null && $nLon !== null) {
                    try {
                        $family->setLatitude($nLat);
                        $family->setLongitude($nLon);
                    } catch (Exception $e) {
                        $this->addWarning("Failed to set lat/lng for family '{$famData['name']}'", ['error' => $e->getMessage(), 'lat' => $lat, 'lon' => $lon]);
                    }
                } else {
                    $this->addWarning("Invalid lat/lng values for family '{$famData['name']}'", ['lat' => $lat, 'lon' => $lon]);
                }
            }
        }

        $contact = $famData['contact'] ?? [];
        $phone = $contact['phone'] ?? [];
        $family->setHomePhone($phone['home'] ?? null);
        $memberEnvelopes = [];
        foreach ($famData['members'] ?? [] as $member) {
            $memberEnvelopes[] = $member['envelope'] ?? null;
        }

        // Override first family's wedding date to today, otherwise use JSON data
        if ($firstFamily) {
            $family->setWeddingDate($today);
        } elseif (!empty($famData['weddingDate'])) {
            try {
                $family->setWeddingDate(new DateTime($famData['weddingDate']));
            } catch (Exception $e) {
                $familyName = $famData['name'] ?? 'unknown';
                $msg = "Invalid wedding date for family '{$familyName}': {$e->getMessage()}";
                $this->addWarning($msg);
                $this->logger->warning('Family wedding date parse failed', [
                    'family_name' => $familyName,
                    'weddingDate' => $famData['weddingDate'] ?? null,
                    'error' => $e->getMessage()
                ]);
            }
        }

        if (!empty($famData['createdAt'])) {
            try {
                $family->setDateEntered(new DateTime($famData['createdAt']));
            } catch (Exception $e) {
                $familyName = $famData['name'] ?? 'unknown';
                $msg = "Invalid createdAt for family '{$familyName}': {$e->getMessage()}";
                $this->addWarning($msg);
                $this->logger->warning('Family createdAt parse failed', [
                    'family_name' => $familyName,
                    'createdAt' => $famData['createdAt'] ?? null,
                    'error' => $e->getMessage()
                ]);
            }
        }

        $family->setSendNewsletter((isset($famData['sendNewsletter']) && $famData['sendNewsletter']) ? 'TRUE' : 'FALSE');
        $familySelfRegistered = !empty($famData['selfRegistered']);
        if ($familySelfRegistered) {
            $family->setEnteredBy(Person::SELF_REGISTER);
            $family->setNeedsReview($famData['needsReview'] ?? true);
        }
        if (($famData['active'] ?? true) === false) {
            $family->setDateDeactivated($today);
        }
        $this->saveDemoFamily($family, (int) ($famData['envelope'] ?? 0), $memberEnvelopes);

        $this->importResult['imported']['families']++;


        return $family;
    }

    /**
     * Spreads dates around today so every People dashboard range (7 days to 6 months) has
     * new and edited records, birthdays, anniversaries, notes and pending self-registrations.
     */
    private function spreadDashboardActivity(): void
    {
        $day = static fn (int $offset): DateTimeImmutable => (new DateTimeImmutable('today'))->modify(sprintf('%+d days', $offset));
        $stamp = static fn (DateTimeImmutable $d): string => $d->format('Y-m-d') . ' ' . sprintf('%02d:%02d:00', 8 + ($d->format('j') % 9), ($d->format('n') * 7) % 60);

        $families = FamilyQuery::create()->filterByDateDeactivated(null)->orderById()->find()->getPrimaryKeys(false);
        foreach ([1, 2, 4, 6, 9, 13, 19, 26, 40, 70] as $i => $ago) {
            if (isset($families[$i])) {
                FamilyQuery::create()->filterById($families[$i])->update([
                    'DateEntered' => $stamp($day(-$ago)),
                    'DateLastEdited' => $stamp($day(-max(0, $ago - 1 - $i % 3))),
                ]);
            }
        }
        foreach (array_slice($families, 0, 3) as $familyId) {
            FamilyQuery::create()->filterById($familyId)->update(['EnteredBy' => Person::SELF_REGISTER, 'NeedsReview' => true]);
        }
        foreach ([-4, -1, 2, 5, 9, 15, 24, 38, 55, 80] as $i => $offset) {
            if (isset($families[$i + 3])) {
                $date = $day($offset)->modify('-' . (3 + $i) . ' years');
                FamilyQuery::create()->filterById($families[$i + 3])->update(['Weddingdate' => $date->format('Y-m-d')]);
            }
        }

        $people = PersonQuery::create()->filterByDateDeactivated(null)->orderById()->find()->getPrimaryKeys(false);
        foreach ([1, 3, 5, 8, 12, 16, 22, 29, 45, 75] as $i => $ago) {
            if (isset($people[$i * 2])) {
                PersonQuery::create()->filterById($people[$i * 2])->update([
                    'DateEntered' => $stamp($day(-$ago)),
                    'DateLastEdited' => $stamp($day(-max(0, $ago - 1 - $i % 3))),
                ]);
            }
        }
        foreach ([-5, -2, 1, 3, 6, 10, 13, 20, 27, 35, 50, 75, 100, 140] as $i => $offset) {
            if (isset($people[$i * 3 + 1])) {
                $date = $day($offset);
                PersonQuery::create()->filterById($people[$i * 3 + 1])->update([
                    'BirthMonth' => (int) $date->format('n'),
                    'BirthDay' => (int) $date->format('j'),
                ]);
            }
        }

        $notes = NoteQuery::create()->filterByType('note')->orderById()->find()->getPrimaryKeys(false);
        foreach ([0, 1, 2, 4, 6, 9, 13, 18, 25, 40, 60, 85] as $i => $ago) {
            if (isset($notes[$i])) {
                NoteQuery::create()->filterById($notes[$i])->update(['DateEntered' => $stamp($day(-$ago))]);
            }
        }
    }

    /**
     * Short dashboard cards for whoever loads the demo. A rows-per-page choice they made stays.
     */
    private function shortenDashboardTables(): void
    {
        $user = AuthenticationManager::getCurrentUser();
        if ($user->getSettingValue('ui.table.size') === '') {
            $user->setSetting('ui.table.size', '5');
        }
    }

    private function demoSchoolYearStart(DateTimeImmutable $today): DateTimeImmutable
    {
        $year = (int) $today->format('Y');
        if ((int) $today->format('n') < 9) {
            $year--;
        }

        return $today->setDate($year, 9, 1);
    }

    private function demoAgeOn(Person $person, DateTimeImmutable $date): ?int
    {
        $birthDate = $person->getBirthYear() ? $person->getBirthDate() : null;

        return $birthDate !== null && $birthDate <= $date ? $birthDate->diff($date)->y : null;
    }

    private function applyDemoGrade(Person $person, DateTimeImmutable $schoolYearStart): void
    {
        $level = $this->demoAgeOn($person, $schoolYearStart);
        if (GradeService::isValid($level)) {
            $person->setGradeId($level);
        }
    }

    /**
     * @param array<string, mixed> $m
     */
    private function applyDemoPersonStatus(Person $person, array $m, DateTimeImmutable $today): void
    {
        if (($m['active'] ?? true) === false) {
            $person->setDateDeactivated($today);
        }
        if (!empty($m['dateDeceased'])) {
            try {
                $person->setDateDeceased(new DateTime($m['dateDeceased']));
            } catch (Exception $e) {
                $this->addWarning("Invalid dateDeceased for person '{$person->getFirstName()} {$person->getLastName()}': {$e->getMessage()}");
                LoggerUtils::getAppLogger()->warning('Person dateDeceased parse failed', [
                    'dateDeceased' => $m['dateDeceased'],
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function importGroups(array $emailMap, DateTimeImmutable $today): void
    {
        $groups = $this->loadJsonFile('groups.json');
        if (!$groups) {
            $this->logger->warning('Groups import skipped: groups.json missing or invalid', ['file' => 'groups.json']);
            return;
        }

        foreach ($this->buildDemoGroupRosters($groups, $emailMap, $today) as [$group, $members]) {
            $this->saveDemoGroup($group, $members);
        }
    }

    private function buildDemoGroupRosters(array $groups, array $emailMap, DateTimeImmutable $today): array
    {
        $externalIdMap = [];
        foreach ($this->personMap as $id => $person) {
            $externalId = $person->getExternalId();
            if ($externalId !== null && $externalId !== '') {
                $externalIdMap[$externalId] = $id;
            }
        }

        $random = new Randomizer(new Mt19937(self::GROUP_ROSTER_SEED));
        $schoolYearStart = $this->demoSchoolYearStart($today);
        $people = [];
        foreach ($random->shuffleArray(array_keys($this->personMap)) as $personId) {
            $person = $this->personMap[$personId];
            if ($person->isActive() && !$person->isDeceased()) {
                $people[$personId] = [
                    'age' => $this->demoAgeOn($person, $today),
                    'schoolAge' => $this->demoAgeOn($person, $schoolYearStart),
                    'gender' => $person->getGender(),
                ];
            }
        }

        $rosters = [];
        $assigned = [];
        foreach ($groups as $groupData) {
            $members = [];
            foreach ($groupData['rosters'] as $role => $rule) {
                $eligible = array_filter(array_diff_key($people, $members), static function (array $person) use ($rule): bool {
                    $age = isset($rule['schoolAge']) ? $person['schoolAge'] : $person['age'];
                    [$min, $max] = $rule['schoolAge'] ?? $rule['age'];

                    return $age !== null && $age >= $min && $age <= $max
                        && (!isset($rule['gender']) || $person['gender'] === $rule['gender']);
                });
                $preferredIds = [];
                foreach ($rule['preferred'] ?? [] as $reference) {
                    $personId = $externalIdMap[$reference] ?? $emailMap[strtolower(trim($reference))] ?? null;
                    if ($personId === null) {
                        $this->addWarning("Unmatched preferred roster reference '{$reference}' for '{$groupData['name']}' ({$role})");
                        continue;
                    }
                    $preferredIds[$personId] = true;
                }
                $preferred = array_intersect_key($eligible, $preferredIds);
                $eligibleIds = [...array_keys($preferred), ...$random->shuffleArray(array_keys(array_diff_key($eligible, $preferred)))];
                foreach (array_slice($eligibleIds, 0, $rule['limit'] ?? null) as $personId) {
                    $members[$personId] = $role;
                }
            }
            $rosters[] = [$groupData, $members];
            $assigned += $members;
        }

        $adults = array_keys(array_filter($people, static fn (array $person): bool => $person['age'] !== null
            && $person['age'] >= 19 && $person['age'] < 65));
        $homeGroups = array_fill(0, (int) ceil(count($adults) / 12), []);
        foreach ($adults as $index => $personId) {
            $homeGroups[$index % count($homeGroups)][$personId] = 'Member';
        }
        foreach ($homeGroups as $index => $members) {
            $hosts = array_filter($members, fn (int $id): bool => $this->personMap[$id]->getFamId() > 0, ARRAY_FILTER_USE_KEY);
            $leaderId = array_key_first($hosts ?: $members);
            $members[$leaderId] = 'Leader';
            $rosters[] = [[
                'name' => 'Home Group ' . ($index + 1),
                'groupType' => 3,
                'description' => 'A weekly Bible study and fellowship hosted by a church household.',
            ], $members];
            $assigned += $members;
        }

        // Include households with young children and people without a recorded birth date.
        $fellowship = array_diff_key($this->personMap, $assigned);
        $familyIds = [];
        foreach ($fellowship as $person) {
            if ($person->getFamId() > 0) {
                $familyIds[$person->getFamId()] = true;
            }
        }
        foreach ($this->personMap as $id => $person) {
            if (isset($familyIds[$person->getFamId()])) {
                $fellowship[$id] = $person;
            }
        }
        if ($fellowship !== []) {
            $rosters[] = [[
                'name' => 'Family Fellowship',
                'groupType' => 1,
                'description' => 'All-ages gatherings for church households.',
            ], array_fill_keys(array_keys($fellowship), 'Member')];
        }

        return $rosters;
    }

    /**
     * @param array<int, string> $members Person ID to role name.
     * @param array<string, mixed> $data
     */
    private function saveDemoGroup(array $data, array $members): void
    {
        $connection = Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $group = new Group();
            $group->setName($data['name']);
            $group->setDescription($data['description']);
            $group->setActive($data['active'] ?? true);
            if ($data['isSundaySchool'] ?? false) {
                $group->makeSundaySchool();
            } else {
                $group->setType($data['groupType']);
            }
            $group->save($connection);

            $roleIds = [];
            foreach (ListOptionQuery::create()->findById($group->getRoleListId(), $connection) as $role) {
                $roleIds[$role->getOptionName()] = $role->getOptionId();
            }
            foreach (array_unique($members) as $roleName) {
                if (!isset($roleIds[$roleName])) {
                    $roleId = max($roleIds) + 1;
                    $role = new ListOption();
                    $role->setId($group->getRoleListId());
                    $role->setOptionId($roleId);
                    $role->setOptionName($roleName);
                    $role->setOptionSequence($roleId);
                    $role->save($connection);
                    $roleIds[$roleName] = $roleId;
                }
            }
            foreach ($members as $personId => $roleName) {
                $membership = new Person2group2roleP2g2r();
                $membership->setPersonId($personId);
                $membership->setGroupId($group->getId());
                $membership->setRoleId($roleIds[$roleName]);
                $membership->save($connection);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->groupMap[$group->getId()] = $group;
        $this->groupNameToId[$group->getName()] = $group->getId();
        $this->importResult['imported']['groups']++;
    }

    private function importNotes(): void
    {
        $data = $this->loadJsonFile('note_nte.json');
        if (!$data) return;

        foreach ($data as $noteData) {
            try {
                $jsonPersonId = isset($noteData['nte_per_ID']) ? (int) $noteData['nte_per_ID'] : 0;
                $jsonFamilyId = isset($noteData['nte_fam_ID']) ? (int) $noteData['nte_fam_ID'] : 0;

                // Determine target (person or family)
                $targetIsPerson = $jsonPersonId > 0;
                $targetIsFamily = !$targetIsPerson && $jsonFamilyId > 0;

                if (!$targetIsPerson && !$targetIsFamily) {
                    $this->importResult['warnings'][] = "Note: missing person or family reference, skipping";
                    continue;
                }

                // Validate existence in maps
                if ($targetIsPerson && !isset($this->personMap[$jsonPersonId])) {
                    $this->importResult['warnings'][] = "Note: Person {$jsonPersonId} not found, skipping";
                    continue;
                }

                if ($targetIsFamily && !isset($this->familyMap[$jsonFamilyId])) {
                    $this->importResult['warnings'][] = "Note: Family {$jsonFamilyId} not found, skipping";
                    continue;
                }

                // Validate note type (include common types used in demo data)
                $validTypes = ['prayer', 'service', 'counsel', 'contact', 'create', 'visit', 'counseling', 'member', 'edit', 'verify'];
                if (!empty($noteData['nte_Type']) && !in_array($noteData['nte_Type'], $validTypes)) {
                    $this->importResult['warnings'][] = "Note: Invalid type '{$noteData['nte_Type']}', skipping";
                    continue;
                }

                $noteType = (string) ($noteData['nte_Type'] ?? '');
                if ($noteType !== '' && in_array($noteType, TimelineEvent::AUDIT_TYPES, true)) {
                    $occurredAt = !empty($noteData['nte_DateEntered']) ? new DateTime($noteData['nte_DateEntered']) : null;
                    TimelineService::record(
                        $noteType,
                        !empty($noteData['nte_EnteredBy']) ? (int) $noteData['nte_EnteredBy'] : 0,
                        (string) ($noteData['nte_Text'] ?? ''),
                        personId: $targetIsPerson ? (int) $this->personMap[$jsonPersonId]->getId() : null,
                        familyId: $targetIsFamily ? (int) $this->familyMap[$jsonFamilyId]->getId() : null,
                        occurredAt: $occurredAt,
                    );
                    $this->importResult['imported']['notes']++;
                    continue;
                }

                $note = new Note();

                // Do NOT set the primary key (nte_id) from the JSON to avoid PK collisions on non-empty note tables.

                // Attach to person or family using the DB id from the objects we created/located earlier
                if ($targetIsPerson) {
                    $personObj = $this->personMap[$jsonPersonId];
                    $note->setPerId((int) $personObj->getId());
                } else {
                    $familyObj = $this->familyMap[$jsonFamilyId];
                    $note->setFamId((int) $familyObj->getId());
                }

                // Text and type
                $note->setText($noteData['nte_Text'] ?? '');
                if (!empty($noteData['nte_Type'])) {
                    $note->setType($noteData['nte_Type']);
                }

                // Date entered (optional)
                if (!empty($noteData['nte_DateEntered'])) {
                    $note->setDateEntered(new DateTime($noteData['nte_DateEntered']));
                }

                // EnteredBy / EditedBy (optional)
                if (!empty($noteData['nte_EnteredBy'])) {
                    $note->setEnteredBy((int) $noteData['nte_EnteredBy']);
                }
                if (!empty($noteData['nte_EditedBy'])) {
                    $note->setEditedBy((int) $noteData['nte_EditedBy']);
                }

                $note->save();

                $this->importResult['imported']['notes']++;
            } catch (Exception $e) {
                $this->importResult['warnings'][] = "Note import error: {$e->getMessage()}";
            }
        }
    }

    /**
     * Record and log a warning for the importer
     */
    private function addWarning(string $message, array $context = []): void
    {
        $this->importResult['warnings'][] = $message;
        $this->logger->warning('Demo import warning', ['message' => $message] + $context);
    }

    /**
     * Import calendars.csv, reusing a church calendar of the same name, and share the rows marked `portal`.
     *
     * @return array<string, Calendar> calendars.csv id → calendar
     */
    private function importCalendars(): array
    {
        $filepath = self::DATA_PATH . '/calendars.csv';
        $handle = file_exists($filepath) ? fopen($filepath, 'r') : false;
        if ($handle === false) {
            $this->addWarning('Calendar import skipped: could not open calendars.csv');

            return [];
        }

        $header = fgetcsv($handle, escape: '\\') ?: [];

        $calendars = [];
        $shared = [];
        while (($row = fgetcsv($handle, escape: '\\')) !== false) {
            if (count($row) !== count($header)) {
                continue;
            }
            $data = array_combine($header, $row);

            try {
                $calendar = CalendarQuery::create()
                    ->filterByMinistryId(null, Criteria::ISNULL)
                    ->findOneByName($data['name']);
                if ($calendar === null) {
                    $calendar = new Calendar();
                    $calendar->setName($data['name']);
                    $calendar->setBackgroundColor($data['background_color']);
                    $calendar->setForegroundColor($data['foreground_color']);
                    $calendar->save();
                    $this->importResult['imported']['calendars']++;
                }
                $calendars[$data['id']] = $calendar;
                if ($data['portal'] === 'true') {
                    $shared[] = ['type' => PortalCalendarService::TYPE_CALENDAR, 'id' => (int) $calendar->getId()];
                }
            } catch (Exception $e) {
                $this->addWarning("Calendar import failed for '{$data['name']}': {$e->getMessage()}");
            }
        }
        fclose($handle);

        if ($shared !== []) {
            PortalCalendarService::setVisible($shared);
        }

        return $calendars;
    }

    /**
     * Import demo events from events.csv.
     *
     * Each occurrence becomes an Event record. The `category` column is mapped
     * to an EventType — reusing existing types by name or creating new ones.
     * The `calendars` column pins it to calendars.csv rows by their `id`.
     *
     * @param array<string, Calendar> $calendars calendars.csv id → calendar
     */
    private function importEvents(array $calendars, ConnectionInterface $connection): void
    {
        $filepath = self::DATA_PATH . '/events.csv';
        if (!file_exists($filepath)) {
            $this->addWarning('Event import skipped: events.csv not found');

            return;
        }

        $handle = fopen($filepath, 'r');
        if ($handle === false) {
            $this->addWarning('Event import skipped: could not open events.csv');

            return;
        }

        $header = fgetcsv($handle, escape: '');
        if ($header === false) {
            fclose($handle);
            $this->addWarning('Event import skipped: empty events.csv');

            return;
        }

        $attendanceBatchId = null;

        // Category → EventType ID cache (reuse existing types by name)
        $typeMap = [];
        $existingTypes = EventTypeQuery::create()->find();
        foreach ($existingTypes as $et) {
            $typeMap[$et->getName()] = (int) $et->getId();
        }

        $now = DateTimeUtils::getToday();
        $today = (clone $now)->setTime(0, 0);

        foreach ($this->demoEventOccurrences($handle, $header) as $data) {
            try {
                // Resolve or create event type from category
                $category = trim($data['category'] ?? '');
                $typeId = 0;
                if ($category !== '') {
                    if (!isset($typeMap[$category])) {
                        $eventType = new EventType();
                        $eventType->setName($category);
                        $eventType->setDefStartTime('09:00:00');
                        $eventType->save();
                        $typeMap[$category] = (int) $eventType->getId();
                        $this->importResult['imported']['event_types']++;
                    }
                    $typeId = $typeMap[$category];
                }

                // Compute start and end datetimes.
                // Prefer relative columns (start_offset_days + start_time + duration_minutes)
                // when start_offset_days is present and numeric; fall back to absolute start/end.
                $offsetStr = trim($data['start_offset_days'] ?? '');
                if ($offsetStr !== '' && is_numeric($offsetStr)) {
                    $offsetDays  = (int) $offsetStr;
                    $startTime   = trim($data['start_time'] ?? '') ?: '09:00:00';
                    $durationMin = max(0, (int) ($data['duration_minutes'] ?? 0));

                    $start = (clone $today)->modify(sprintf('%+d days', $offsetDays));
                    $weekday = ucfirst(strtolower(trim($data['weekday'] ?? '')));
                    if (in_array($weekday, ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], true)) {
                        $start->modify('-1 day')->modify('next ' . $weekday);
                    }
                    // Parse HH:MM:SS (or HH:MM) start time
                    $timeParts = array_pad(explode(':', $startTime), 3, '0');
                    $start->setTime((int) $timeParts[0], (int) $timeParts[1], (int) $timeParts[2]);

                    $end = clone $start;
                    if ($durationMin > 0) {
                        $end->modify("+{$durationMin} minutes");
                    }
                } else {
                    // Absolute date fallback for backwards-compatible CSV rows
                    $startStr = $data['start'] ?? '';
                    $endStr   = $data['end'] ?? '';
                    $start = new DateTime($startStr, $now->getTimezone());
                    $end   = new DateTime($endStr, $now->getTimezone());
                }

                $linkGroupNames  = array_values(array_unique(array_filter(
                    array_map(trim(...), explode(';', $data['link_groups'] ?? '')),
                    fn (string $s): bool => $s !== ''
                )));
                $event = new Event();
                $event->setType($typeId);
                $event->setTitle($data['title'] ?? '');
                $event->setDesc($data['description'] ?? '');
                $event->setText($data['event_text'] ?? '');
                $event->setStart($start->format('Y-m-d H:i:s'));
                $event->setEnd($end->format('Y-m-d H:i:s'));
                $event->setInActive(($data['inactive'] ?? 'false') === 'true' ? 1 : 0);
                $event->setURL($data['external_url'] ?? '');
                foreach (array_filter(array_map(trim(...), explode(';', $data['calendars'] ?? ''))) as $calendarKey) {
                    if (isset($calendars[$calendarKey])) {
                        $event->addCalendar($calendars[$calendarKey]);
                    } else {
                        $this->addWarning("Event '{$event->getTitle()}': calendar '{$calendarKey}' not found — skipping");
                    }
                }
                $this->linkEventGroups($event, $linkGroupNames);
                $event->save();

                if ($end < $now && (float) ($data['attended_fraction'] ?? 0) > 0) {
                    $attendanceBatchId ??= ImportBatchService::start(basename($filepath), $connection);
                    $this->seedEventAttendance($event, $data, $attendanceBatchId);
                }

                $this->importResult['imported']['events']++;
            } catch (Exception $e) {
                $this->addWarning("Event import failed for '{$data['title']}': {$e->getMessage()}");
            }
        }

        fclose($handle);
        if ($attendanceBatchId !== null) {
            ImportBatchService::finish($attendanceBatchId, $connection);
        }
        $this->logger->info('Demo events import complete', [
            'events'           => $this->importResult['imported']['events'],
            'event_types'      => $this->importResult['imported']['event_types'],
            'event_audience'   => $this->importResult['imported']['event_audience'],
            'event_attendance' => $this->importResult['imported']['event_attendance'],
        ]);
    }

    /**
     * @param resource $handle
     * @param string[] $header
     * @return Generator<array<string, string>>
     */
    private function demoEventOccurrences($handle, array $header): Generator
    {
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if (count($row) !== count($header)) {
                continue;
            }

            $data = array_combine($header, $row);
            if (($data['weekly'] ?? '') !== 'true') {
                yield $data;
                continue;
            }

            // Weekday alignment moves forward at most six days. These bounds keep both seasons off today.
            for ($week = -self::EVENT_SEASON_WEEKS; $week < 0; $week++) {
                yield array_replace($data, ['start_offset_days' => (string) ($week * 7)]);
            }
            for ($week = 0; $week < self::EVENT_SEASON_WEEKS; $week++) {
                yield array_replace($data, ['start_offset_days' => (string) (1 + $week * 7), 'attended_fraction' => '0']);
            }
        }
    }

    /**
     * Link an event to demo groups via the event_audience cross-ref table.
     *
     * For each group name, looks up the group in the in-memory map built by
     * importGroups(). Emits a warning (not an error) and skips gracefully when
     * a group was not imported.
     *
     * @param string[] $groupNames Trimmed group name strings from the CSV
     */
    private function linkEventGroups(Event $event, array $groupNames): void
    {
        foreach ($groupNames as $gname) {
            $gname = trim($gname);
            if ($gname === '') {
                continue;
            }

            $gid = $this->groupNameToId[$gname] ?? null;
            if ($gid === null) {
                $this->addWarning(
                    "Event '{$event->getTitle()}': linked group '{$gname}' not found — skipping (import it)"
                );
                continue;
            }

            /** @var Group|null $group */
            $group = $this->groupMap[$gid] ?? GroupQuery::create()->findPk($gid);
            if ($group === null) {
                $this->addWarning(
                    "Event '{$event->getTitle()}': group '{$gname}' (id:{$gid}) could not be loaded — skipping"
                );
                continue;
            }

            $event->addGroup($group);
            $this->importResult['imported']['event_audience']++;
        }
    }

    /**
     * @param array<string, string> $data Demo event occurrence
     */
    private function seedEventAttendance(Event $event, array $data, int $batchId): void
    {
        $people = $this->personMap;
        if (($data['attendance_scope'] ?? '') !== 'congregation') {
            $groupIds = $event->getGroups()->getPrimaryKeys(false);
            if ($groupIds === []) {
                return;
            }
            $memberIds = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($groupIds, Criteria::IN)
                ->select('PersonId')
                ->distinct()
                ->find()
                ->toArray();
            $people = array_intersect_key($people, array_flip($memberIds));
        }

        $personIds = array_keys(array_filter($people, static fn (Person $person): bool => $person->isActive() && !$person->isDeceased()));
        if ($personIds === []) {
            return;
        }

        $series = $data['id'] ?? $event->getTitle();
        $weeklyRandom = new Randomizer(new Mt19937(crc32($series . ':' . ($data['start_offset_days'] ?? ''))));
        $fraction = (float) $data['attended_fraction'];
        if (($data['weekly'] ?? '') === 'true') {
            $fraction += $weeklyRandom->getInt(-12, 12) / 100;
        }
        $checkInCount = (int) round(max(0, min(1, $fraction)) * count($personIds));

        // Keep a core of regulars and rotate the rest of the check-ins each week.
        $seriesRandom = new Randomizer(new Mt19937(crc32($series)));
        $roster = $seriesRandom->shuffleArray($personIds);
        $regularCount = intdiv($checkInCount, 2);
        $attendees = array_merge(
            array_slice($roster, 0, $regularCount),
            array_slice($weeklyRandom->shuffleArray(array_slice($roster, $regularCount)), 0, $checkInCount - $regularCount)
        );

        foreach ($attendees as $personId) {
            try {
                $attendance = new EventAttend();
                $attendance->setEventId($event->getId());
                $attendance->setPersonId($personId);
                $attendance->setCheckinDate($event->getStart('Y-m-d H:i:s'));
                $attendance->setImportBatchId($batchId)->save();
                $this->importResult['imported']['event_attendance']++;
            } catch (Exception $e) {
                $this->addWarning(
                    "Attendance for person {$personId} on event '{$event->getTitle()}' could not be saved: {$e->getMessage()}"
                );
            }
        }
    }

    /**
     * Volunteer v2 sample data from volunteers.json, built through the volunteer services as the
     * importing administrator in one transaction. An existing ministry is left as it is.
     */
    private function importVolunteers(array $emailMap): void
    {
        $data = $this->loadJsonFile('volunteers.json');
        if ($data === null) {
            $this->addWarning('Volunteer import skipped: volunteers.json missing or invalid');

            return;
        }

        $ministries = new VolunteerMinistryService();
        $qualifications = new VolunteerQualificationService($ministries->getAuthorizationService(), $ministries);
        $assignments = new VolunteerAssignmentService($ministries->getAuthorizationService(), $ministries, $qualifications);
        $countsBefore = $this->importResult['imported'];
        $lastNotificationId = (int) VolunteerNotificationQuery::create()->select('Id')->orderById(Criteria::DESC)->findOne();

        $connection = Propel::getWriteConnection(VolunteerMinistryTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $actor = AuthenticationManager::getCurrentUser();
            $occurrenceIds = [];
            foreach ($data['ministries'] ?? [] as $ministryData) {
                if (VolunteerMinistryQuery::create()->filterByName($ministryData['name'])->exists()) {
                    continue;
                }
                $occurrenceIds = [
                    ...$occurrenceIds,
                    ...$this->importMinistry($ministryData, $emailMap, $actor, $ministries, $qualifications, $assignments),
                ];
            }
            $this->silenceVolunteerNotifications($lastNotificationId, $occurrenceIds, $assignments);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->importResult['imported'] = $countsBefore;
            $this->addWarning("Volunteer demo data was not imported: {$e->getMessage()}", ['exception' => $e::class]);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return int[] the ids of the occurrences its schedules generated
     */
    private function importMinistry(
        array $data,
        array $emailMap,
        User $actor,
        VolunteerMinistryService $ministries,
        VolunteerQualificationService $qualifications,
        VolunteerAssignmentService $assignments
    ): array {
        $ministry = $ministries->createMinistry($data['name'], $data['description'] ?? null, $actor, !empty($data['sundaySchool']));
        $ministryId = (int) $ministry->getId();
        $this->importResult['imported']['ministries']++;

        if (!empty($data['helpWanted'])) {
            $ministries->updateMinistry($ministry, ['helpWanted' => true, 'helpWantedText' => $data['helpWantedText'] ?? null], $actor);
        }
        foreach ($data['coordinators'] ?? [] as $email) {
            $this->grantVolunteerScope($ministries, $ministryId, $this->volunteerPersonId($emailMap, $email), VolunteerScope::TYPE_MINISTRY, $ministryId, $actor);
        }
        foreach ($data['pool'] ?? [] as $email) {
            $ministries->addPoolMember($ministryId, $this->volunteerPersonId($emailMap, $email), $actor);
        }

        $occurrenceIds = [];
        $firstTeam = $ministries->listTeams($ministryId)[0];
        foreach ($data['teams'] ?? [] as $index => $teamData) {
            $classLink = isset($teamData['class']) ? [
                'classGroupId' => $this->groupNameToId[$teamData['class']] ?? throw new \RuntimeException("Class '{$teamData['class']}' was not imported"),
                'importPositionName' => $teamData['teacherPosition'],
            ] : [];
            $team = $index === 0
                ? $ministries->updateTeam($firstTeam, ['name' => $teamData['name'], 'description' => $teamData['description'] ?? null] + $classLink, $actor)
                : $ministries->createTeam($ministry, $teamData['name'], $teamData['description'] ?? null, $actor, $classLink);
            $this->importResult['imported']['teams']++;

            foreach ($teamData['leaders'] ?? [] as $email) {
                $this->grantVolunteerScope($ministries, $ministryId, $this->volunteerPersonId($emailMap, $email), VolunteerScope::TYPE_TEAM, (int) $team->getId(), $actor);
            }
            foreach ($teamData['positions'] ?? [] as $order => $positionData) {
                $position = $ministries->createPosition($ministry, $team, $positionData['name'], $positionData['description'] ?? null, $order + 1, $actor, !empty($positionData['recruiting']));
                foreach ($positionData['qualified'] ?? [] as $email) {
                    $qualifications->grantQualification($this->volunteerPersonId($emailMap, $email), $position, $actor);
                }
            }

            $positions = [];
            foreach (VolunteerPositionQuery::create()->filterByTeamId((int) $team->getId())->find() as $position) {
                $positions[$position->getName()] = $position;
            }
            $this->importResult['imported']['positions'] += count($positions);

            foreach ($teamData['schedules'] ?? [] as $scheduleData) {
                $occurrenceIds = [
                    ...$occurrenceIds,
                    ...$this->importSchedule($scheduleData, $ministry, $team, $positions, $emailMap, $actor, $assignments),
                ];
            }
        }

        return $occurrenceIds;
    }

    /**
     * A schedule saved the way the schedule dialog saves one, then its planned assignments
     * (`occurrence` counts from 1).
     *
     * @param array<string, VolunteerPosition> $positions the team's positions by name
     *
     * @param array<string, mixed> $data
     * @return int[] the ids of its occurrences
     */
    private function importSchedule(
        array $data,
        VolunteerMinistry $ministry,
        VolunteerTeam $team,
        array $positions,
        array $emailMap,
        User $actor,
        VolunteerAssignmentService $assignments
    ): array {
        $today = DateTimeUtils::getStartOfToday();
        $historyStart = (clone $today)->modify('-28 days');
        $history = $data['history'] ?? [];
        $needs = [];
        foreach ($data['needs'] as $need) {
            $defaults = array_map(fn (array $default): array => [
                'personId' => $this->volunteerPersonId($emailMap, $default['email']),
                'accepted' => !empty($default['accepted']),
            ], $need['defaults'] ?? []);
            $needs[] = [
                'positionId' => (int) $positions[$need['position']]->getId(),
                'minCount' => (int) $need['min'],
                'maxCount' => $need['max'] ?? null,
            ] + ($defaults === [] ? [] : ['defaults' => $defaults]);
        }

        $follows = isset($data['class'])
            ? ['linkMode' => VolunteerSchedule::LINK_MODE_CLASS, 'groupId' => $this->groupNameToId[$data['class']]]
            : [
                'linkMode' => VolunteerSchedule::LINK_MODE_EVENT_TYPE,
                'eventTypeId' => (int) EventTypeQuery::create()->findOneByName($data['eventType'])?->getId(),
                'titleFilter' => $data['title'],
            ];

        $result = $assignments->createScheduleWithOccurrences($ministry, $follows + [
            'name' => $data['name'],
            'teamId' => (int) $team->getId(),
            'windowStart' => ($history === [] ? $today : $historyStart)->format('Y-m-d'),
            'startOffsetMinutes' => (int) ($data['startOffsetMinutes'] ?? 0),
            'endOffsetMinutes' => (int) ($data['endOffsetMinutes'] ?? 0),
            'requirements' => $needs,
        ], $actor);
        $this->importResult['imported']['schedules']++;
        $this->importResult['imported']['occurrences'] += (int) ($result['generated']['created'] ?? 0);
        $this->importResult['imported']['assignments'] += (int) ($result['generated']['assigned'] ?? 0);

        $occurrences = VolunteerOccurrenceQuery::create()
            ->filterByScheduleId((int) $result['schedule']->getId())
            ->orderByOccurrenceDate()
            ->find()
            ->getData();

        foreach ($data['assignments'] ?? [] as $plan) {
            $occurrence = $occurrences[(int) $plan['occurrence'] - 1] ?? null;
            if ($occurrence === null) {
                $this->addWarning("Schedule '{$data['name']}' of {$team->getName()} has no occurrence {$plan['occurrence']}; assignment skipped");
                continue;
            }

            $occurrenceEnd = $assignments->getScheduleService()->resolveOccurrenceWindow($occurrence)['end'] ?? null;
            if ($occurrenceEnd !== null && $occurrenceEnd < DateTimeUtils::getToday()) {
                $this->addWarning("Schedule '{$data['name']}' of {$team->getName()} has no upcoming occurrence {$plan['occurrence']}; assignment skipped");
                continue;
            }

            $assignment = $assignments->assign(
                $occurrence,
                $positions[$plan['position']],
                $this->volunteerPersonId($emailMap, $plan['email']),
                $actor,
                $plan['status'] === VolunteerAssignment::STATUS_ACCEPTED ? ['status' => VolunteerAssignment::STATUS_ACCEPTED] : []
            );
            if ($plan['status'] === VolunteerAssignment::STATUS_DECLINED) {
                $assignments->respond($assignment, VolunteerAssignment::STATUS_DECLINED, $actor, null, VolunteerResponse::CHANNEL_COORDINATOR);
            }
            $this->importResult['imported']['assignments']++;
        }

        if ($history !== []) {
            $schedule = $result['schedule'];
            $pastEvents = $assignments->getScheduleService()->findEvents($schedule, $historyStart, $today->modify('-1 day'));
            $event = end($pastEvents);
            if ($event !== false) {
                $this->importVolunteerHistory($schedule, $event, $history, $positions, $emailMap, $actor);
            }
        }

        return array_map(static fn (VolunteerOccurrence $occurrence): int => (int) $occurrence->getId(), $occurrences);
    }

    /**
     * Import completed service directly so past rosters remain read-only in the
     * assignment service and never enter the notification outbox.
     *
     * @param array<string, string[]> $history served volunteers by position name
     * @param array<string, VolunteerPosition> $positions the team's positions by name
     */
    private function importVolunteerHistory(
        VolunteerSchedule $schedule,
        Event $event,
        array $history,
        array $positions,
        array $emailMap,
        User $actor
    ): void {
        $scheduledOn = (clone $event->getStart())->modify('-3 days');
        $occurrence = new VolunteerOccurrence();
        $occurrence->setScheduleId((int) $schedule->getId());
        $occurrence->setEventId((int) $event->getId());
        $occurrence->setOccurrenceDate($event->getStart('Y-m-d'));
        $occurrence->setStatus(VolunteerOccurrence::STATUS_SCHEDULED);
        $occurrence->setGeneratedDate($scheduledOn);
        $occurrence->save();
        $this->importResult['imported']['occurrences']++;

        $requirements = [];
        foreach (VolunteerRequirementQuery::create()
            ->filterByScheduleId((int) $schedule->getId())
            ->filterByOccurrenceId(null)
            ->find() as $requirement) {
            $requirements[(int) $requirement->getPositionId()] = (int) $requirement->getId();
        }

        foreach ($history as $positionName => $emails) {
            $positionId = (int) $positions[$positionName]->getId();
            foreach ($emails as $email) {
                $assignment = new VolunteerAssignment();
                $assignment->setOccurrenceId((int) $occurrence->getId());
                $assignment->setPositionId($positionId);
                $assignment->setPersonId($this->volunteerPersonId($emailMap, $email));
                $assignment->setRequirementId($requirements[$positionId]);
                $assignment->setStatus(VolunteerAssignment::STATUS_COMPLETED);
                $assignment->setSource(VolunteerAssignment::SOURCE_COORDINATOR);
                $assignment->setAssignedDate($scheduledOn);
                $assignment->setAssignedByPersonId((int) $actor->getId());
                $assignment->save();
                $this->importResult['imported']['assignments']++;
            }
        }
    }

    /** A coordinator or team leader is one of the ministry's volunteers, as the scopes API makes them. */
    private function grantVolunteerScope(
        VolunteerMinistryService $ministries,
        int $ministryId,
        int $personId,
        string $scopeType,
        int $scopeId,
        User $actor
    ): void {
        $authz = $ministries->getAuthorizationService();
        if (!$authz->canGrantScope($actor, $scopeType, $scopeId)) {
            throw VolunteerException::forbidden(gettext('Not authorized to grant this scope'));
        }
        $authz->grantScope($personId, $scopeType, $scopeId, (int) $actor->getId());
        $ministries->joinPoolGroup($ministries->requirePoolGroup($ministryId), $personId);
    }

    private function volunteerPersonId(array $emailMap, string $email): int
    {
        return $emailMap[strtolower($email)] ?? throw new \RuntimeException("Volunteer '{$email}' is not in people.json");
    }

    /**
     * Demo people have real-looking addresses, so the messages the import queued, and the
     * reminders and alerts the background jobs would queue for it, are recorded as skipped.
     *
     * @param int[] $occurrenceIds
     */
    private function silenceVolunteerNotifications(int $lastNotificationId, array $occurrenceIds, VolunteerAssignmentService $assignments): void
    {
        $notifications = $assignments->getNotificationService();
        $now = DateTimeUtils::getToday();

        $live = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId($occurrenceIds, Criteria::IN)
            ->filterByStatus(VolunteerAssignmentService::LIVE_STATUSES, Criteria::IN)
            ->find();
        foreach ($live as $assignment) {
            $assignmentId = (int) $assignment->getId();
            $personId = (int) $assignment->getPersonId();
            $notifications->enqueue(
                VolunteerNotificationService::TYPE_REMINDER,
                $personId,
                $assignmentId,
                (int) $assignment->getOccurrenceId(),
                $now,
                $notifications->reminderKey($assignmentId, $personId)
            );
        }

        $coordinators = [];
        foreach (VolunteerScheduleQuery::create()->useVolunteerOccurrenceQuery()->filterById($occurrenceIds, Criteria::IN)->endUse()->distinct()->find() as $schedule) {
            $recipients = $assignments->getAuthorizationService()->getCoordinatorPersonIds((int) $schedule->getMinistryId(), (int) $schedule->getTeamId());
            foreach ($schedule->getVolunteerOccurrences() as $occurrence) {
                $coordinators[(int) $occurrence->getId()] = $recipients;
            }
        }
        foreach ($assignments->getOpenGaps($occurrenceIds) as $gap) {
            foreach ($coordinators[$gap['occurrenceId']] ?? [] as $coordinatorId) {
                $notifications->enqueue(
                    VolunteerNotificationService::TYPE_GAP_ALERT,
                    $coordinatorId,
                    null,
                    $gap['occurrenceId'],
                    $now,
                    $notifications->unfilledGapAlertKey($gap['occurrenceId'], $gap['positionId'], $coordinatorId),
                    ['positionId' => $gap['positionId']]
                );
            }
        }

        VolunteerNotificationQuery::create()
            ->filterById($lastNotificationId, Criteria::GREATER_THAN)
            ->filterByStatus(VolunteerNotification::STATUS_PENDING)
            ->update(['Status' => VolunteerNotification::STATUS_SKIPPED, 'LastError' => self::DEMO_NOTIFICATION_REASON]);
    }

    /**
     * Sign-in accounts for demo people from users.json, one per access type and
     * account state. Each gets a random password and no welcome email. A person
     * who already has an account, or a login name already in use, is skipped,
     * so a reload neither duplicates nor changes accounts.
     */
    private function importUsers(array $emailMap, DateTimeImmutable $today): void
    {
        $data = $this->loadJsonFile('users.json');
        if ($data === null) {
            $this->addWarning('User account import skipped: users.json missing or invalid');

            return;
        }

        $userService = new UserService();
        $actor = AuthenticationManager::getCurrentUser();
        foreach ($data['users'] ?? [] as $account) {
            $email = strtolower($account['email']);
            $personId = $emailMap[$email] ?? null;
            if ($personId === null) {
                $this->addWarning("Demo user '{$account['userName']}' skipped: {$email} is not in people.json");
                continue;
            }
            if (UserQuery::create()->findPk($personId) !== null
                || UserQuery::create()->filterByUserName($account['userName'])->exists()) {
                continue;
            }

            try {
                // One transaction, so a failed step leaves no half-configured account for a reload to skip.
                Propel::getWriteConnection(GroupTableMap::DATABASE_NAME)->transaction(function () use ($userService, $actor, $personId, $account, $today): void {
                    $con = Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);
                    $roleService = new UserRoleService();
                    // Before anything is read in this transaction.
                    $roleService->lockRoleSave($actor, null, $con);
                    $user = $userService->createUser($personId, $account['userName'], false);
                    $this->applyDemoUserState($user, $account, $today);
                    $roleService->saveRoles($actor, $user, $account['roles'] ?? [], null, $con);
                });
                $this->importResult['imported']['users']++;
            } catch (\Throwable $e) {
                $this->addWarning("Demo user '{$account['userName']}' import failed: {$e->getMessage()}");
            }
        }
    }

    /**
     * @param array<string, mixed> $account
     */
    private function applyDemoUserState(User $user, array $account, DateTimeImmutable $today): void
    {
        $state = $account['state'] ?? 'normal';
        if ($state !== 'neverSignedIn') {
            $daysAgo = (int) ($account['lastSignInDaysAgo'] ?? 1);
            $user->setLastLogin($today->modify("-{$daysAgo} days")->setTime(9, 30)->format('Y-m-d H:i:s'))
                ->setLoginCount(20 + $daysAgo)
                ->setNeedPasswordChange($state === 'mustChangePassword');
        }
        if ($state === 'twoFactorRequired') {
            $user->setTwoFactorAuthRequired(true);
        }
        $user->save();

        if ($state === 'locked') {
            SignInThrottle::lockAccount($user, self::DEMO_LOCKOUT_SECONDS);
        }
    }

    private function importImportantDates(?array $data, ConnectionInterface $con): void
    {
        $user = AuthenticationManager::getCurrentUser();
        if ($data === null || $user === null) {
            return;
        }

        $imported = $con->transaction(function () use ($data, $user, $con): int {
            // A legacy demo has no receipt and may already contain staff corrections.
            $receipt = ConfigQuery::create()->filterByName(self::IMPORTANT_DATES_STATE)->lockForUpdate()->select(['Value'])->findOne($con);
            if ($receipt === null) {
                return 0;
            }

            $processed = array_fill_keys(json_decode($receipt, true, flags: JSON_THROW_ON_ERROR), true);
            $samples = [];
            $typeKeys = [];
            $familyIds = [];
            $personIds = [(int) $user->getId()];
            foreach (['families' => Family::class, 'people' => Person::class] as $group => $ownerClass) {
                foreach ($data[$group] ?? [] as $entry) {
                    $fixtureId = $entry['externalId'];
                    $sampleKey = $fixtureId . ':' . $entry['type'];
                    if (isset($processed[$sampleKey])) {
                        continue;
                    }
                    $owner = $this->congregationRecords[$fixtureId] ?? null;
                    if (!$owner instanceof $ownerClass) {
                        $this->addWarning("Important date skipped: fixture '{$fixtureId}' was not resolved");
                        continue;
                    }
                    $samples[$sampleKey] = [$owner, $entry];
                    $typeKeys[$entry['type']] = true;
                    if ($owner instanceof Family) {
                        $familyIds[] = (int) $owner->getId();
                    } else {
                        $personIds[] = (int) $owner->getId();
                    }
                }
            }

            if ($samples === []) {
                return 0;
            }

            sort($familyIds);
            foreach (array_unique($familyIds) as $id) {
                PersonDeletionService::lockFamily($id, $con);
            }
            PersonDeletionService::lockPeople($personIds, $con);

            $service = new ImportantDateService();
            $typesByKey = [];
            $ids = ImportantDateTypeQuery::create()->filterByKey(array_keys($typeKeys))->select(['Id'])->find($con)->getData();
            foreach (ImportantDateTypeQuery::create()->filterById($ids)->orderById()->lockForUpdate()->find($con) as $type) {
                $typesByKey[$type->getKey()] = $type->getId();
            }

            $imported = 0;
            foreach ($samples as $sampleKey => [$owner, $entry]) {
                $entry['typeId'] = $typesByKey[$entry['type']] ?? null;
                try {
                    if ($owner instanceof Person) {
                        $service->addPersonDate($owner, $entry, $user);
                    } else {
                        $service->addFamilyDate($owner, $entry, $user);
                    }
                    $imported++;
                } catch (ImportantDateRefusedException $e) {
                    $this->addWarning("Important date skipped for fixture '{$entry['externalId']}': {$e->getMessage()}");
                }
                // A refusal can reflect a staff decision. Revisit only unresolved owners.
                $processed[$sampleKey] = true;
            }

            $receipt = json_encode(array_keys($processed), JSON_THROW_ON_ERROR);
            ConfigQuery::create()->filterByName(self::IMPORTANT_DATES_STATE)->update(['Value' => $receipt], $con);

            return $imported;
        });
        $this->importResult['imported']['important_dates'] = $imported;
    }

    private function loadJsonFile(string $filename): ?array
    {
        $filepath = self::DATA_PATH . '/' . $filename;

        if (!file_exists($filepath)) {
            $this->importResult['errors'][] = "Data file not found: {$filename}";
            return null;
        }

        try {
            $json = file_get_contents($filepath);
            $data = json_decode($json, true, 512);

            if (!is_array($data)) {
                $this->importResult['errors'][] = "Invalid JSON in file: {$filename}";
                return null;
            }

            return $data;
        } catch (JsonException $e) {
            $this->importResult['errors'][] = "JSON parse error in file {$filename}: {$e->getMessage()}";
            return null;
        }
    }

    private function importFinancial(): void
    {
        $this->importResult['givingFailed'] = true;
        $data = $this->loadJsonFile('finance.json');
        if (!$data) {
            $this->addWarning('Financial data import skipped: finance.json missing or invalid');
            return;
        }

        $today = new DateTimeImmutable('today', DateTimeUtils::getConfiguredTimezone());
        $con = Propel::getWriteConnection(DonationFundTableMap::DATABASE_NAME);
        try {
            [$fundMap, $counts] = $con->transaction(function () use ($data, $today, $con): array {
                // Serialize demo finance imports on the operating fund seeded at installation.
                DonationFundQuery::create()
                    ->filterByName(DemoGivingService::GENERAL_FUND)
                    ->_or()
                    ->filterById(self::OPERATING_FUND_ID)
                    ->lockForUpdate()
                    ->find($con);
                // Lock the envelope settings before any plain read, so a person save cannot commit a number this import then reuses.
                EnvelopeService::lockEnvelopeSettings($con);

                $fundMap = $this->importDonationFunds($data['funds'] ?? [], $con);
                $counts = (new DemoGivingService(PledgeWriter::forCurrentUser()))->import($this->familyMap, $fundMap, $today, $con);

                return [$fundMap, $counts];
            });
        } catch (Exception $e) {
            $this->importResult['imported']['funds'] = 0;
            $this->addWarning("Demo finance import rolled back: {$e->getMessage()}");
            return;
        }
        $this->importResult['givingFailed'] = false;
        $this->importResult['imported'] = array_replace($this->importResult['imported'], $counts);

        $year = (int) $today->format('Y');
        $this->importFundRaisers($data['fundraisers'] ?? [], $fundMap, $year - 1, $year);
    }

    /** @param array<array<string,mixed>> $fundsData */
    private function importDonationFunds(array $fundsData, ConnectionInterface $con): array
    {
        $fundMap = [];
        foreach ($fundsData as $fd) {
            $name = $fd['name'] ?? '';
            if ($name === '') {
                continue;
            }
            // Reuse the existing fund with that name. The demo's general fund is the install's
            // operating fund even when an older install still calls it something else, so a
            // reload keeps its offerings on the fund earlier demo pledges use.
            $existing = DonationFundQuery::create()->filterByName($name)->findOne($con)
                ?? ($name === DemoGivingService::GENERAL_FUND ? DonationFundQuery::create()->findPk(self::OPERATING_FUND_ID, $con) : null);
            if ($existing) {
                $fundMap[$name] = $existing->getId();
                continue;
            }
            $fund = new DonationFund();
            $fund->setName($name);
            $fund->setDescription($fd['description'] ?? '');
            $fund->setActive(isset($fd['active']) ? ($fd['active'] ? 'true' : 'false') : 'true');
            $fund->setOrder((int)($fd['order'] ?? 1));
            $fund->save($con);
            $fundMap[$name] = $fund->getId();
            $this->importResult['imported']['funds']++;
        }
        return $fundMap;
    }

    /**
     * @param array<array<string,mixed>> $fundraisers
     * @param array<string,int>          $fundMap
     */
    private function importFundRaisers(array $fundraisers, array $fundMap, int $prevYear, int $currYear): void
    {
        $connection = Propel::getWriteConnection(FundRaiserTableMap::DATABASE_NAME);
        foreach ($fundraisers as $fr) {
            $title = (string) ($fr['title'] ?? 'Fundraiser');
            $type = (string) ($fr['type'] ?? 'Auction');
            $fundId = $fundMap[(string) ($fr['fund'] ?? '')] ?? null;

            // Demo fundraisers use the model's default EnteredBy of 0.
            $existing = FundRaiserQuery::create()
                ->filterByTitle($title)
                ->filterByType($type)
                ->filterByFundId($fundId)
                ->filterByEnteredBy(0)
                ->exists($connection);
            if ($existing) {
                continue;
            }

            $connection->beginTransaction();
            try {
                $fundraiser = new FundRaiser();
                $fundraiser->setTitle($title);
                $fundraiser->setDescription((string) ($fr['description'] ?? ''));
                $fundraiser->setType($type);
                $fundraiser->setStatus((string) ($fr['status'] ?? 'Active'));
                $fundraiser->setDate($this->demoFundraiserDate($fr, 'date_offset_days', $prevYear, $currYear));
                $fundraiser->setEnteredDate($this->demoFundraiserDate($fr, 'entered_offset_days', $prevYear, $currYear, true));
                $endDate = $this->demoFundraiserEndDate($fr, $prevYear, $currYear);
                if ($endDate !== null) {
                    $fundraiser->setEndDate($endDate);
                }
                if (isset($fr['goal']) && $fr['goal'] !== '') {
                    $fundraiser->setGoalAmount((float) $fr['goal']);
                }
                $fundraiser->setFundId($fundId);
                $fundraiser->save($connection);

                foreach ($fr['paddles'] ?? [] as $paddle) {
                    $personId = $this->demoPersonId((string) ($paddle['email'] ?? ''));
                    if ($personId === null) {
                        continue;
                    }
                    $row = new PaddleNum();
                    $row->setPnFrId($fundraiser->getId());
                    $row->setPnNum((int) ($paddle['number'] ?? 0));
                    $row->setPnPerId($personId);
                    $row->save($connection);
                }

                $enteredOn = $fundraiser->getEnteredDate();
                $entered = $enteredOn instanceof \DateTimeInterface ? $enteredOn->format('Y-m-d') : (string) $enteredOn;
                foreach ($fr['items'] ?? [] as $item) {
                    $donorId = $this->demoPersonId((string) ($item['donor'] ?? ''));
                    if ($donorId === null) {
                        continue;
                    }
                    $buyerEmail = (string) ($item['buyer'] ?? '');
                    $buyerId = $buyerEmail === '' ? null : $this->demoPersonId($buyerEmail);
                    if ($buyerEmail !== '' && $buyerId === null) {
                        continue;
                    }
                    $donated = new DonatedItem();
                    $donated->setItem((string) ($item['code'] ?? ''));
                    $donated->setFrId($fundraiser->getId());
                    $donated->setDonorId($donorId);
                    $donated->setBuyerId($buyerId);
                    $donated->setMultibuy(!empty($item['multibuy']) ? 1 : 0);
                    $donated->setTitle((string) ($item['title'] ?? ''));
                    $donated->setDescription((string) ($item['description'] ?? ''));
                    $donated->setSellprice((float) ($item['sell'] ?? 0));
                    $donated->setEstprice((float) ($item['estimate'] ?? 0));
                    $donated->setMinimum((float) ($item['minimum'] ?? 0));
                    $donated->setMaterialValue((float) ($item['material'] ?? 0));
                    $donated->setEnteredby(1);
                    $donated->setEntereddate($entered);
                    $donated->save($connection);

                    foreach ($item['purchases'] ?? [] as $purchase) {
                        $buyer = $this->demoPersonId((string) ($purchase['email'] ?? ''));
                        if ($buyer === null) {
                            continue;
                        }
                        $multibuy = new Multibuy();
                        $multibuy->setMbPerId($buyer);
                        $multibuy->setMbItemId($donated->getId());
                        $multibuy->setMbCount((int) ($purchase['count'] ?? 1));
                        $multibuy->save($connection);
                    }
                }
                $connection->commit();
                $this->importResult['imported']['fundraisers']++;
            } catch (\Throwable $e) {
                $connection->rollBack();
                $this->addWarning("Fundraiser '{$title}' import failed: {$e->getMessage()}");
            }
        }
    }

    /**
     * A fixed month/day in prev or curr year, or a day offset from today.
     *
     * @param array<string, mixed> $fr
     */
    private function demoFundraiserDate(array $fr, string $offsetKey, int $prevYear, int $currYear, bool $entered = false): string
    {
        if (isset($fr[$offsetKey])) {
            return (new DateTimeImmutable('today'))->modify(sprintf('%+d days', (int) $fr[$offsetKey]))->format('Y-m-d');
        }

        $yearKey = $entered ? ($fr['entered_year'] ?? 'prev') : ($fr['year'] ?? 'prev');
        $year = $yearKey === 'prev' ? $prevYear : $currYear;
        $month = (int) ($entered ? ($fr['entered_month'] ?? 1) : ($fr['month'] ?? 1));
        $day = (int) ($entered ? ($fr['entered_day'] ?? 1) : ($fr['day'] ?? 1));

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /** @param array<string,mixed> $fr */
    private function demoFundraiserEndDate(array $fr, int $prevYear, int $currYear): ?string
    {
        if (isset($fr['end_offset_days'])) {
            return (new DateTimeImmutable('today'))->modify(sprintf('%+d days', (int) $fr['end_offset_days']))->format('Y-m-d');
        }
        if (!isset($fr['end_month'], $fr['end_day'])) {
            return null;
        }
        $year = (($fr['year'] ?? 'prev') === 'prev') ? $prevYear : $currYear;

        return sprintf('%04d-%02d-%02d', $year, (int) $fr['end_month'], (int) $fr['end_day']);
    }

    private function demoPersonId(string $email): ?int
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }
        $id = $this->personEmailToId[$email] ?? null;
        if ($id === null) {
            $this->addWarning("Fundraiser person '{$email}' was not imported");
        }

        return $id;
    }


    /**
     * @param array<int, mixed> $members
     */
    private static function familyPortrait(Family $family, array $members): string
    {
        if (count($members) === 1) {
            return self::personPortrait($members[0]);
        }

        $size = min(count($members), 6);
        $variants = match ($size) {
            2, 3 => 6,
            4 => 1,
            5 => 2,
            6 => 3,
        };
        $identity = implode('|', [$family->getName(), $family->getAddress1(), $family->getZip()]);
        $variant = self::portraitVariant($identity, $variants);

        return "families/household-{$size}-{$variant}.jpg";
    }


    /**
     * @param array<string, mixed> $member
     */
    private static function personPortrait(array $member): string
    {
        $birthYear = (int) ($member['birthYear'] ?? 0);
        $identity = strtolower(trim($member['email'] ?? '')) ?: implode('|', [
            $member['firstName'] ?? '', $member['middleName'] ?? '', $member['lastName'] ?? '',
            $birthYear, $member['birthMonth'] ?? '', $member['birthDay'] ?? '',
        ]);
        $gender = match (strtolower($member['gender'] ?? '')) {
            'female' => 'female',
            'male' => 'male',
            default => self::portraitVariant('gender:' . $identity, 2) === 1 ? 'female' : 'male',
        };

        // Compare fixture dates against a fixed year so a rerun preserves the portrait.
        $age = $birthYear > 0 ? self::PORTRAIT_REFERENCE_YEAR - $birthYear : null;
        [$ageGroup, $variants] = match (true) {
            $age !== null && $age < 18 => ['child', 8],
            $age !== null && $age >= 60 => ['senior', 3],
            default => ['adult', 5],
        };
        $variant = self::portraitVariant($identity, $variants);

        return "people/{$ageGroup}-{$gender}-{$variant}.jpg";
    }

    private static function portraitVariant(string $identity, int $variants): int
    {
        $hash = hash('sha256', 'churchcrm-demo-portraits-v1:' . $identity);

        return (int) hexdec(substr($hash, 0, 4)) % $variants + 1;
    }

    private function importDemoPortrait(Family|Person $entity, string $asset): void
    {
        $type = $entity instanceof Family ? 'Family' : 'Person';
        $photo = $entity->getPhoto();
        if ($photo->hasUploadedPhoto()) {
            return;
        }
        try {
            $destination = $photo->getStoragePath('jpg');
        } catch (\RuntimeException) {
            $this->addWarning('Failed to import demo portrait', ['type' => $type, 'id' => $entity->getId(), 'asset' => $asset]);

            return;
        }

        if (!FileSystemUtils::copyFile(self::DATA_PATH . '/images/' . $asset, $destination)) {
            $this->addWarning('Failed to import demo portrait', ['type' => $type, 'id' => $entity->getId(), 'asset' => $asset]);
        }
    }
}
