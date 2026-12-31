<?php

use ChurchCRM\dto\Notification;
use ChurchCRM\dto\Photo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Portal\Auth\EmailChangeChannel;
use ChurchCRM\Portal\Auth\SignInEmailPolicy;
use ChurchCRM\Service\KioskGuestService;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Service\RateLimiter;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\MiscUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

// Device routes - these are accessed by kiosk devices themselves (not admins)
// They use kiosk cookie authentication, not user authentication

/**
 * IDs of everyone on the kiosk's active class roster (group members + walk-in guests).
 * Iterates because array_column() reads zeros from a Propel ObjectCollection.
 *
 * @return list<int>
 */
function getKioskRosterIds(object $assignment): array
{
    $ids = [];
    foreach ($assignment->getActiveGroupMembers() as $member) {
        $ids[] = (int) $member->getId();
    }
    foreach ($assignment->getEventGuests() as $guest) {
        $ids[] = (int) $guest->getId();
    }

    return $ids;
}

/**
 * True when the kiosk may record $personId: on the active roster, or already attending the event (a checked-out guest).
 */
function isKioskRosterMember(object $assignment, int $personId): bool
{
    return in_array($personId, getKioskRosterIds($assignment), true)
        || EventAttendQuery::create()->filterByEventId($assignment->getEventId())->filterByPersonId($personId)->count() > 0;
}

/**
 * True when $guardianId is an adult family member of the child (the only people a kiosk may record).
 */
function isKioskGuardianOf(int $childId, int $guardianId): bool
{
    $child = PersonQuery::create()->findOneById($childId);

    return $child !== null && in_array($guardianId, array_column(getAdultFamilyMembers($child), 'Id'), true);
}

/**
 * Return the adult members of a person's family, excluding the person
 * themselves, formatted for the kiosk "Checked In By" / "Checked Out By"
 * picker.
 *
 * When a member has a complete, valid birth date, adulthood is determined by
 * age (>= 18). When birth date is absent or incomplete, the member falls back
 * to the role-based Family::getAdults() criterion (Head/Spouse roles per
 * system config) so that longstanding records without a stored DOB are not
 * silently excluded from the picker.
 *
 * Invalid calendar dates (e.g. Feb 30) are skipped to prevent DateTime
 * errors. Results are sorted alphabetically (LastName, then FirstName).
 * Returns [] when the person has no family.
 *
 * @return list<array{Id:int, FirstName:string, LastName:string, hasPhoto:bool, isGuardian:bool}>
 */
function getAdultFamilyMembers(Person $person): array
{
    $family = $person->getFamily();
    if ($family === null) {
        return [];
    }

    // Pre-compute role-based adult IDs (Head/Spouse) once; used as a fallback
    // for members whose birth date is unset or incomplete.
    $roleBasedAdultIds = array_map(
        fn (Person $p): int => (int) $p->getId(),
        $family->getAdults()
    );

    $today = DateTimeUtils::getToday();
    $members = [];
    $living = $family->getLivingPeople();
    Person::loadPhotoGuids($living);

    foreach ($living as $member) {
        if ((int) $member->getId() === (int) $person->getId()) {
            continue; // Exclude the person themselves
        }

        $birthYear  = $member->getBirthYear();
        $birthMonth = (int) $member->getBirthMonth();
        $birthDay   = (int) $member->getBirthDay();

        $hasDob = !empty($birthYear) && $birthMonth >= 1 && $birthDay >= 1;

        if ($hasDob) {
            // Validate calendar date before constructing DateTime; corrupt values
            // like Feb 30 would cause a fatal TypeError via diff() otherwise.
            if (!checkdate($birthMonth, $birthDay, (int) $birthYear)) {
                continue;
            }
            // sprintf guarantees a zero-padded ISO-8601 string; bare int
            // interpolation yields "1990-1-5" for Jan 5th which strict-format
            // parsers treat as invalid.
            $birthDate = DateTimeUtils::createDateTime(
                sprintf('%04d-%02d-%02d', (int) $birthYear, $birthMonth, $birthDay)
            );
            $birthAge = MiscUtils::ageOn($birthDate, $today);
            if ($birthAge === null || $birthAge->y < 18) {
                continue; // Under 18, or a birth date in the future
            }
        } else {
            // No complete birth date: fall back to role-based adult check
            // (Head/Spouse roles — same criterion as Family::getAdults()).
            // Preserves existing behavior for members with no recorded DOB.
            if (!in_array((int) $member->getId(), $roleBasedAdultIds, true)) {
                continue;
            }
        }

        $photo = $member->getPhoto();
        $members[] = [
            'Id'         => (int) $member->getId(), // explicit int cast — ensures strict in_array() works
            'FirstName'  => $member->getFirstName(),
            'LastName'   => $member->getLastName(),
            'hasPhoto'   => $photo->hasUploadedPhoto(),
            'isGuardian' => false,
        ];
    }

    // per_IsGuardian is lazyLoad="true" so historical upgrade scripts do not select it before
    // 7.10.0-guardian-flag.sql runs; load all eligible adults in one bulk query to avoid N+1.
    if ($members !== []) {
        $guardianById = [];
        $memberIds = array_column($members, 'Id');
        foreach (PersonQuery::create()->filterById($memberIds)->select(['Id', 'IsGuardian'])->find() as $row) {
            $guardianById[(int) $row['Id']] = (bool) $row['IsGuardian'];
        }
        foreach ($members as &$memberRow) {
            $memberRow['isGuardian'] = $guardianById[$memberRow['Id']] ?? false;
        }
        unset($memberRow);
    }

    // Show pre-approved guardians first, then sort alphabetically so the picker is predictable.
    usort($members, fn (array $a, array $b): int =>
        ($b['isGuardian'] <=> $a['isGuardian'])
        ?: (strcmp($a['LastName'], $b['LastName']) ?: strcmp($a['FirstName'], $b['FirstName']))
    );

    return $members;
}

/**
 * Validate kiosk device is found, accepted by admin, and has an active assignment
 * with a linked event. Returns [kiosk, assignment, event] on success or a
 * Response on failure.
 *
 * @return array{0: \ChurchCRM\model\ChurchCRM\KioskDevice, 1: \ChurchCRM\model\ChurchCRM\KioskAssignment, 2: \ChurchCRM\model\ChurchCRM\Event}|Response
 */
function requireAcceptedKioskWithEvent(callable $getKiosk, Response $response): array|Response
{
    $kiosk = $getKiosk();
    if ($kiosk === null) {
        return SlimUtils::renderErrorJSON($response, gettext('Kiosk device not found'), [], 401);
    }
    if (!$kiosk->getAccepted()) {
        return SlimUtils::renderErrorJSON($response, gettext('Kiosk device has not been accepted by an administrator'), [], 403);
    }
    $assignment = $kiosk->getActiveAssignment();
    if ($assignment === null) {
        return SlimUtils::renderErrorJSON($response, gettext('No active event assignment'), [], 403);
    }
    $event = $assignment->getEvent();
    if ($event === null) {
        return SlimUtils::renderErrorJSON($response, gettext('Assigned event not found'), [], 404);
    }

    return [$kiosk, $assignment, $event];
}

$app->group('/device', function (RouteCollectorProxy $group) use ($getKioskFromCookie): void {
    $group->get('', function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../templates/kioskDevices/');
        $pageObjects = ['sRootPath' => $_SESSION['sRootPath']];

        return $renderer->render($response, 'event-attendance-view.php', $pageObjects);
    });

    $group->get('/', function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../templates/kioskDevices/');
        $pageObjects = ['sRootPath' => $_SESSION['sRootPath']];

        return $renderer->render($response, 'event-attendance-view.php', $pageObjects);
    });

    // Heartbeat: only requires kiosk to exist (not accepted) so pending
    // devices can poll for acceptance status
    $group->get('/heartbeat', function (Request $request, Response $response) use ($getKioskFromCookie): Response {
        $kiosk = $getKioskFromCookie();
        if ($kiosk === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Kiosk device not found'), [], 401);
        }

        return SlimUtils::renderJSON($response, $kiosk->heartbeat());
    });

    $group->post('/checkin', function (Request $request, Response $response) use ($getKioskFromCookie): Response {
        $input = $request->getParsedBody();
        $personId = InputUtils::filterInt($input['PersonId'] ?? 0);
        if ($personId <= 0) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid person ID'), [], 400);
        }

        $checkedInById = InputUtils::filterInt($input['CheckedInById'] ?? 0) ?: null;

        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, $assignment, $event] = $result;

        if (!isKioskRosterMember($assignment, $personId)) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not in active class roster'), [], 403);
        }

        if ($checkedInById !== null && !isKioskGuardianOf($personId, $checkedInById)) {
            return SlimUtils::renderErrorJSON($response, gettext('Checked-in-by person is not an adult family member'), [], 403);
        }

        $status = $event->checkInPerson($personId, $checkedInById);

        return SlimUtils::renderJSON($response, $status);
    });

    $group->post('/checkout', function (Request $request, Response $response) use ($getKioskFromCookie): Response {
        $input = $request->getParsedBody();
        $personId = InputUtils::filterInt($input['PersonId'] ?? 0);
        if ($personId <= 0) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid person ID'), [], 400);
        }

        $checkedOutById = InputUtils::filterInt($input['CheckedOutById'] ?? 0) ?: null;

        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, $assignment, $event] = $result;

        if (!isKioskRosterMember($assignment, $personId)) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not in active class roster'), [], 403);
        }

        if ($checkedOutById !== null && !isKioskGuardianOf($personId, $checkedOutById)) {
            return SlimUtils::renderErrorJSON($response, gettext('Checked-out-by person is not an adult family member'), [], 403);
        }

        $status = $event->checkOutPerson($personId, $checkedOutById);

        return SlimUtils::renderJSON($response, $status);
    });

    $group->post('/triggerNotification', function (Request $request, Response $response) use ($getKioskFromCookie): Response {
        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [$kiosk, $assignment, $event] = $result;

        $input = $request->getParsedBody();
        $personId = InputUtils::filterInt($input['PersonId'] ?? 0);
        if ($personId <= 0) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid person ID'), [], 400);
        }

        if (!isKioskRosterMember($assignment, $personId)) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not in active class roster'), [], 403);
        }

        $Person = PersonQuery::create()
                ->findOneById($personId);

        if ($Person === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not found'), [], 404);
        }

        // Get event/group name for the notification
        $groups = $event->getGroups();
        $eventName = $groups->count() > 0 ? $groups->getFirst()->getName() : $event->getTitle();

        $family = $Person->getFamily();
        if ($family === null) {
            LoggerUtils::getAppLogger()->warning('triggerNotification: Person has no family', [
                'personId' => $personId,
                'personName' => $Person->getFirstName() . ' ' . $Person->getLastName(),
                'eventName' => $eventName,
            ]);
            return SlimUtils::renderErrorJSON($response, gettext('Person has no family'), [], 404);
        }

        $limiter = new RateLimiter('kiosk.notification', 10, 60);
        $kioskKey = (string) $kiosk->getId();
        if (!$limiter->attempt($kioskKey)) {
            $response = $response->withHeader('Retry-After', (string) max(1, $limiter->availableIn($kioskKey)));

            return SlimUtils::renderErrorJSON($response, gettext('Too many attempts'), [], 429);
        }

        LoggerUtils::getAppLogger()->info('triggerNotification: Sending notification', [
            'personId' => $personId,
            'personName' => $Person->getFirstName() . ' ' . $Person->getLastName(),
            'eventName' => $eventName,
            'familyId' => $family->getId(),
            'recipientCount' => count($family->getAdults()),
        ]);

        $Notification = new Notification();
        $Notification->setPerson($Person);
        $Notification->setRecipients($family->getAdults());
        $Notification->setEventName($eventName);
        $Notification->setProjectorText($event->getType() . '-' . $Person->getId());
        $status = $Notification->send();

        // Log notification result — send() returns ['status' => '', 'methods' => ['email: 1', 'sms: 1', ...]]
        // A method is successful when its string ends with ': 1' (PHP bool true cast to string)
        $methods = $status['methods'] ?? [];
        $anySuccess = !empty(array_filter($methods, fn ($m): bool => str_ends_with((string) $m, '1')));
        $logContext = [
            'personId' => $personId,
            'personName' => $Person->getFirstName() . ' ' . $Person->getLastName(),
            'eventName' => $eventName,
            'methods' => $methods,
        ];
        if ($anySuccess) {
            LoggerUtils::getAppLogger()->info('triggerNotification: Notification sent', $logContext);
        } else {
            LoggerUtils::getAppLogger()->warning('triggerNotification: No notification channel delivered', $logContext);
        }

        return SlimUtils::renderJSON($response, $status);
    });

    $group->get('/activeClassMembers', function (Request $request, Response $response) use ($getKioskFromCookie): Response {
        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, $assignment, $event] = $result;

        $members = $assignment->getActiveGroupMembers();
        $guests = $assignment->getEventGuests();
        $groups = $event->getGroups();
        $groupName = $groups->count() > 0 ? $groups->getFirst()->getName() : '';

        $allPersonIds = [];
        foreach ($members as $person) {
            $allPersonIds[] = (int) $person->getId();
        }
        foreach ($guests as $guest) {
            $allPersonIds[] = (int) $guest->getId();
        }
        $allergiesByPerson = PropertyService::getAllergiesForPersons($allPersonIds);

        // Build response array using Person object methods
        // Use configured timezone for "today" calculations
        $today = DateTimeUtils::getToday();
        $currentMonth = (int) $today->format('n');
        $currentYear = (int) $today->format('Y');
        $peopleData = [];

        /**
         * Build the standard person data array entry used by the kiosk.
         *
         * @param \ChurchCRM\model\ChurchCRM\Person $person
         * @param int|null  $statusOverride  Pass an int to override the Propel virtual column (e.g. for guests).
         * @param bool      $isGuest         Whether this person is a walk-in guest.
         */
        $buildPersonEntry = function ($person, ?int $statusOverride = null, bool $isGuest = false) use ($today, $currentMonth, $currentYear, $allergiesByPerson): array {
            $photo = $person->getPhoto();

            $birthMonth = (int) $person->getBirthMonth();
            $birthDay = (int) $person->getBirthDay();
            $birthYear = $person->getBirthYear();

            $age = null;
            if (!empty($birthYear) && $birthMonth > 0 && $birthDay > 0) {
                $birthDate = DateTimeUtils::createDateTime("$birthYear-$birthMonth-$birthDay");
                $age = MiscUtils::ageOn($birthDate, $today)?->y;
            }

            $birthdayThisMonth = ($birthMonth > 0 && $birthMonth === $currentMonth);
            $birthdayUpcoming  = false;
            $birthdayRecent    = false;
            $birthdayToday     = false;
            if ($birthMonth > 0 && $birthDay > 0) {
                $thisBirthday = DateTimeUtils::getToday();
                $thisBirthday->setDate($currentYear, $birthMonth, $birthDay);
                $interval  = $today->diff($thisBirthday);
                $daysDiff  = (int) $interval->format('%r%a');
                if ($daysDiff === 0) {
                    $birthdayToday    = true;
                    $birthdayUpcoming = true;
                } elseif ($daysDiff > 0 && $daysDiff <= 14) {
                    $birthdayUpcoming = true;
                } elseif ($daysDiff < 0 && $daysDiff >= -14) {
                    $birthdayRecent = true;
                }
            }

            $family   = $person->getFamily();
            $familyId = $family?->getId();

            $status = $statusOverride ?? (int) $person->getVirtualColumn('status');

            return [
                'Id'              => $person->getId(),
                'FirstName'       => $person->getFirstName(),
                'LastName'        => $person->getLastName(),
                'Gender'          => $person->getGender(),
                'age'             => $age,
                'birthdayThisMonth' => $birthdayThisMonth,
                'birthdayUpcoming'  => $birthdayUpcoming,
                'birthdayRecent'    => $birthdayRecent,
                'birthdayToday'     => $birthdayToday,
                'birthDay'        => $birthDay > 0 ? $birthDay : null,
                'birthMonth'      => $birthMonth > 0 ? $birthMonth : null,
                'hasPhoto'        => $photo->hasUploadedPhoto(),
                'RoleName'        => $isGuest ? '' : $person->getVirtualColumn('RoleName'),
                'status'          => $status,
                'familyId'        => $familyId,
                'isGuest'         => $isGuest,
                'allergy'         => $allergiesByPerson[(int) $person->getId()] ?? null,
            ];
        };

        Person::loadPhotoGuids($members);
        foreach ($members as $person) {
            $peopleData[] = $buildPersonEntry($person);
        }

        // Append walk-in guests (checked in to this event but not in the group)
        Person::loadPhotoGuids($guests);
        foreach ($guests as $guest) {
            $peopleData[] = $buildPersonEntry($guest, 1, true);
        }

        // Check if any notification method is configured
        $openLpPlugin = PluginManager::getPlugin('openlp');
        $openLpEnabled = $openLpPlugin !== null && $openLpPlugin->isEnabled() && $openLpPlugin->isConfigured();

        $vonagePlugin = PluginManager::getPlugin('vonage');
        $smsEnabled = $vonagePlugin !== null && $vonagePlugin->isEnabled() && $vonagePlugin->isConfigured();

        $notificationsEnabled = SystemConfig::isEmailEnabled() ||
                                $smsEnabled ||
                                $openLpEnabled;

        // Resolve checkedInBy per currently-checked-in person.
        // Batch-load all active attend records for this event in a single query,
        // then map by PersonId for O(1) lookup. Avoids N EventAttendQuery calls.
        /** @var array<int, \ChurchCRM\model\ChurchCRM\EventAttend> $attendByPersonId */
        $attendByPersonId = [];
        foreach (EventAttendQuery::create()
            ->filterByEventId($event->getId())
            ->filterByCheckoutDate(null, Criteria::ISNULL) // only currently checked-in records
            ->find() as $attendRecord) {
            $attendByPersonId[(int) $attendRecord->getPersonId()] = $attendRecord;
        }

        $checkerIds = [];
        foreach ($attendByPersonId as $attend) {
            $checkinId = (int) $attend->getCheckinId();
            if ($checkinId > 0) {
                $checkerIds[$checkinId] = $checkinId;
            }
        }

        /** @var array<int, array{Id:int, FirstName:string, LastName:string, hasPhoto:bool}> $checkerData */
        $checkerData = [];
        if ($checkerIds !== []) {
            $checkers = PersonQuery::create()->filterById($checkerIds, Criteria::IN)->find();
            Person::loadPhotoGuids($checkers);
            foreach ($checkers as $checker) {
                $checkerData[(int) $checker->getId()] = [
                    'Id'        => (int) $checker->getId(),
                    'FirstName' => $checker->getFirstName(),
                    'LastName'  => $checker->getLastName(),
                    'hasPhoto'  => $checker->getPhoto()->hasUploadedPhoto(),
                ];
            }
        }

        foreach ($peopleData as &$personEntry) {
            $attendRecord = (int) $personEntry['status'] === 1 ? ($attendByPersonId[$personEntry['Id']] ?? null) : null;
            $checker = $attendRecord !== null ? ($checkerData[(int) $attendRecord->getCheckinId()] ?? null) : null;
            if ($checker !== null) {
                // Only publish a checker who is an adult in the child's family (same rule as the photo route).
                $child = PersonQuery::create()->findOneById($personEntry['Id']);
                $adultIds = $child !== null ? array_column(getAdultFamilyMembers($child), 'Id') : [];
                if (!in_array($checker['Id'], $adultIds, true)) {
                    $checker = null;
                }
            }
            $personEntry['checkedInBy'] = $checker;
        }
        unset($personEntry); // break the reference from the foreach

        return SlimUtils::renderJSON($response, [
            'People' => $peopleData,
            'GroupName' => $groupName,
            'notificationsEnabled' => $notificationsEnabled,
        ]);
    });

    $group->get('/activeClassMember/{PersonId}/photo', function (Request $request, Response $response, array $args) use ($getKioskFromCookie): Response {
        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, $assignment] = $result;

        $personId = InputUtils::filterInt($args['PersonId'] ?? 0);
        if ($personId <= 0) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid person ID'), [], 400);
        }

        // Verify the person is in the active class roster (group members + event guests)
        // array_column() returns zeros on a Propel ObjectCollection (it reads
        // public props/array keys, not ORM getters), which silently 403s every
        // photo/family request with a confusing "not in roster" error. Iterate
        // and call ->getId() instead. See PR #8706 history; same trap recurred.
        $rosterIds = getKioskRosterIds($assignment);
        if (!in_array($personId, $rosterIds, true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not in active class roster'), [], 403);
        }

        $photo = new Photo('Person', $personId);
        if (!$photo->hasUploadedPhoto()) {
            return SlimUtils::renderErrorJSON($response, gettext('Photo not found'), [], 404);
        }

        $response->getBody()->write($photo->getPhotoBytes());

        return $response->withAddedHeader('Content-type', $photo->getPhotoContentType());
    });

    /**
     * Serve a photo of an adult family member (guardian) of a roster child.
     *
     * Authorization:
     * - {PersonId} must be in the active class roster (a child being tracked).
     * - {MemberId} must be an adult family member of that child (same logic as
     *   the /family endpoint — prevents enumeration of arbitrary person photos
     *   via a kiosk cookie).
     *
     * Used by the kiosk UI to display guardian photos in the
     * "Checked In By" / "Checked Out By" modal and on member cards.
     */
    $group->get('/activeClassMember/{PersonId}/family/{MemberId}/photo', function (Request $request, Response $response, array $args) use ($getKioskFromCookie): Response {
        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, $assignment] = $result;

        $personId = InputUtils::filterInt($args['PersonId'] ?? 0);
        $memberId = InputUtils::filterInt($args['MemberId'] ?? 0);

        if ($personId <= 0 || $memberId <= 0) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid person ID'), [], 400);
        }

        // Verify the child is in the active class roster.
        $rosterIds = getKioskRosterIds($assignment);
        if (!in_array($personId, $rosterIds, true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not in active class roster'), [], 403);
        }

        // Verify MemberId is an adult family member of the roster child.
        $person = PersonQuery::create()->findOneById($personId);
        if ($person === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not found'), [], 404);
        }
        $adultMembers = getAdultFamilyMembers($person);
        $adultMemberIds = array_column($adultMembers, 'Id');
        if (!in_array($memberId, $adultMemberIds, true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Member is not an adult family member of the roster child'), [], 403);
        }

        $photo = new Photo('Person', $memberId);
        if (!$photo->hasUploadedPhoto()) {
            return SlimUtils::renderErrorJSON($response, gettext('Photo not found'), [], 404);
        }

        $response->getBody()->write($photo->getPhotoBytes());

        return $response->withAddedHeader('Content-type', $photo->getPhotoContentType());
    });

    $group->get('/activeClassMember/{PersonId}/family', function (Request $request, Response $response, array $args) use ($getKioskFromCookie): Response {
        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, $assignment] = $result;

        $personId = InputUtils::filterInt($args['PersonId'] ?? 0);
        if ($personId <= 0) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid person ID'), [], 400);
        }

        // Verify the requested person is actually part of the kiosk's
        // active class roster (group members + event guests) — prevents
        // enumeration outside the assigned group's members.
        // array_column() returns zeros on a Propel ObjectCollection (it reads
        // public props/array keys, not ORM getters), which silently 403s every
        // photo/family request with a confusing "not in roster" error. Iterate
        // and call ->getId() instead. See PR #8706 history; same trap recurred.
        $rosterIds = getKioskRosterIds($assignment);
        if (!in_array($personId, $rosterIds, true)) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not in active class roster'), [], 403);
        }

        $person = PersonQuery::create()->findOneById($personId);
        if ($person === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not found'), [], 404);
        }

        return SlimUtils::renderJSON($response, ['members' => getAdultFamilyMembers($person)]);
    });

    $group->post('/registerGuest', function (Request $request, Response $response) use ($getKioskFromCookie): Response {
        // Authenticate before reading body params to avoid leaking endpoint structure
        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, , $event] = $result;

        $notReady = KioskGuestService::notReadyReason($event);
        if ($notReady !== null) {
            return SlimUtils::renderErrorJSON($response, $notReady, [], 409);
        }

        $input = $request->getParsedBody();

        $firstName = InputUtils::sanitizeText($input['FirstName'] ?? '');
        $lastName  = InputUtils::sanitizeText($input['LastName'] ?? '');

        if ($firstName === '' || $lastName === '') {
            return SlimUtils::renderErrorJSON($response, gettext('First name and last name are required'), [], 400);
        }
        // Schema enforces minimum 2 characters for first and last name
        if (mb_strlen($firstName) < 2 || mb_strlen($lastName) < 2) {
            return SlimUtils::renderErrorJSON($response, gettext('First name and last name must each be at least 2 characters'), [], 400);
        }
        // Schema enforces maximum 50 characters for first and last name (per_FirstName / per_LastName VARCHAR(50))
        if (mb_strlen($firstName) > 50 || mb_strlen($lastName) > 50) {
            return SlimUtils::renderErrorJSON($response, gettext('First name and last name must each be 50 characters or fewer'), [], 400);
        }

        $birthYear = InputUtils::filterInt($input['BirthYear'] ?? 0);
        $birthMonth = InputUtils::filterInt($input['BirthMonth'] ?? 0);
        $birthDay = InputUtils::filterInt($input['BirthDay'] ?? 0);
        $currentYear = (int) date('Y');
        $invalidBirthDate = ($birthYear !== 0 && ($birthYear < 1900 || $birthYear > $currentYear))
            || ($birthMonth !== 0 && ($birthMonth < 1 || $birthMonth > 12))
            || ($birthDay !== 0 && ($birthDay < 1 || $birthDay > 31))
            || ($birthMonth !== 0 && $birthDay !== 0 && !checkdate($birthMonth, $birthDay, $birthYear ?: 2000));
        if ($invalidBirthDate) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid Birth Date.'), [], 400);
        }

        $phone = InputUtils::sanitizeText($input['Phone'] ?? '');
        $email = InputUtils::sanitizeText($input['Email'] ?? '');
        if ($email !== '' && !EmailAddress::isValid($email)) {
            return SlimUtils::renderErrorJSON($response, EmailAddress::validationMessage(), [], 400);
        }

        if ($phone === '' && $email === '') {
            return SlimUtils::renderErrorJSON($response, gettext('A phone number or email address is required.'), [], 400);
        }

        $person = new Person();
        $person->setFirstName($firstName);
        $person->setLastName($lastName);
        $person->setDateEntered(DateTimeUtils::getNowDateTime());
        $person->setEnteredBy(Person::SELF_REGISTER);
        $person->setNeedsReview(true);
        $classificationId = SystemConfig::getIntValue('iKioskGuestClassification');
        if ($classificationId > 0 && ListOptionQuery::create()->filterById(1)->filterByOptionId($classificationId)->count() > 0) {
            $person->setClsId($classificationId);
        }
        if ($birthYear !== 0) {
            $person->setBirthYear($birthYear);
        }
        if ($birthMonth !== 0) {
            $person->setBirthMonth($birthMonth);
        }
        if ($birthDay !== 0) {
            $person->setBirthDay($birthDay);
        }
        if ($phone !== '') {
            $person->setCellPhone($phone);
        }
        if ($email !== '') {
            $person->setEmail($email);
        }

        (new KioskGuestService())->registerAndCheckIn($person, $event);
        (new SignInEmailPolicy())->recordChange($person, null, EmailChangeChannel::REGISTRATION, null);

        LoggerUtils::getAppLogger()->info('registerGuest: Walk-in guest registered and checked in', [
            'personId'  => $person->getId(),
            'eventId'   => $event->getId(),
            'eventTitle' => $event->getTitle(),
        ]);

        return SlimUtils::renderJSON($response, [
            'Id'        => $person->getId(),
            'FirstName' => $person->getFirstName(),
            'LastName'  => $person->getLastName(),
            'Gender'    => $person->getGender(),
            'age'       => null,
            'hasPhoto'  => false,
            'isGuest'   => true,
            'familyId'  => null,
            'status'    => 1,
        ]);
    });

    $group->post('/checkoutAll', function (Request $request, Response $response) use ($getKioskFromCookie): Response {
        $result = requireAcceptedKioskWithEvent($getKioskFromCookie, $response);
        if ($result instanceof Response) {
            return $result;
        }
        [, , $event] = $result;
        $checkedInPeople = $event->getEventAttends();
        
        $checkedOutCount = 0;
        foreach ($checkedInPeople as $attendance) {
            if ($attendance->getCheckoutDate() === null) {
                $event->checkOutPerson($attendance->getPersonId());
                $checkedOutCount++;
            }
        }

        return SlimUtils::renderJSON($response, [
            'success' => true,
            'checkedOut' => $checkedOutCount,
        ]);
    });
});

// Legacy routes - redirect to /device prefix
$app->get('/', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../templates/kioskDevices/');
    $pageObjects = ['sRootPath' => $_SESSION['sRootPath']];

    return $renderer->render($response, 'event-attendance-view.php', $pageObjects);
});
