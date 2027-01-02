<?php

namespace ChurchCRM\Volunteer\Service;

use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\Map\VolunteerAssignmentTableMap;
use ChurchCRM\model\ChurchCRM\Map\VolunteerOccurrenceTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\VolunteerAssignment;
use ChurchCRM\model\ChurchCRM\VolunteerAssignmentQuery;
use ChurchCRM\model\ChurchCRM\VolunteerMinistry;
use ChurchCRM\model\ChurchCRM\VolunteerMinistryQuery;
use ChurchCRM\model\ChurchCRM\VolunteerNotificationQuery;
use ChurchCRM\model\ChurchCRM\VolunteerOccurrence;
use ChurchCRM\model\ChurchCRM\VolunteerOccurrenceQuery;
use ChurchCRM\model\ChurchCRM\VolunteerPosition;
use ChurchCRM\model\ChurchCRM\VolunteerPositionQuery;
use ChurchCRM\model\ChurchCRM\VolunteerQualification;
use ChurchCRM\model\ChurchCRM\VolunteerRequirement;
use ChurchCRM\model\ChurchCRM\VolunteerRequirementDefaultQuery;
use ChurchCRM\model\ChurchCRM\VolunteerRequirementQuery;
use ChurchCRM\model\ChurchCRM\VolunteerResponse;
use ChurchCRM\model\ChurchCRM\VolunteerResponseQuery;
use ChurchCRM\model\ChurchCRM\VolunteerSchedule;
use ChurchCRM\model\ChurchCRM\VolunteerScheduleQuery;
use ChurchCRM\model\ChurchCRM\VolunteerSwap;
use ChurchCRM\model\ChurchCRM\VolunteerSwapQuery;
use ChurchCRM\model\ChurchCRM\VolunteerTeamQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Volunteer\VolunteerException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Psr\Log\LoggerInterface;

/**
 * Volunteer Management v2 — the assignment, response, gap and substitution workflow
 * (#9709, epic #9701).
 *
 * Normative: design §2.11 (the row, §2.11.1 lifecycle, §2.11.2 invariants I1–I8,
 * §2.11.3 the derived gap), §2.12 (append-only responses), §2.13 (swaps), §3.4 (this
 * signature list), §3.6 (which change enqueues which notification) and §4.6 (who may
 * do what).
 *
 * Five things about this class are load-bearing and should not be "simplified" away:
 *
 * 1. **`getGaps()` is THE gap implementation.** §2.11.3 says a persisted gap is a cache
 *    that will disagree with the assignments the first time a decline is processed off
 *    the happy path, so there is no gap table and no second derivation. The occurrence
 *    list, the occurrence detail, the staffing view, `GET /gaps` and (later) the
 *    dashboard and the self-service opportunities list all call this one method.
 *    `declined` and `cancelled` rows simply do not count as live, which is how "a
 *    decline creates a gap" falls out with no extra code at all.
 *
 * 2. **Every mutation takes the acting `User` and authorizes through
 *    `VolunteerAuthorizationService`.** The route middleware has already answered "may
 *    this caller touch this record"; the service answers it again because the service
 *    is also reachable from the member surface and (later) a timer job,
 *    where no entity middleware ran. UI hiding is never the gate (D5).
 *
 * 3. **Historical rows are immutable (I6).** Once an occurrence's end has passed the
 *    only write allowed is `pending|accepted → completed`. Responses are append-only
 *    (§2.12) and are never updated or deleted by anything here.
 *
 * 4. **Swap approval is ONE transaction** (§2.13) that moves the original to
 *    `substituted`, inserts the replacement, appends a response row to both and enqueues
 *    the outbox rows. The original is never edited beyond its status, so the audit trail
 *    #9709 promises survives intact.
 *
 * 5. **Notifications are enqueued, never sent.** `VolunteerNotificationService::enqueue()`
 *    is called inside the same transaction as the state change (§2.14), so a rolled-back
 *    decline leaves no alert behind. Delivery is #9710's.
 *
 * Errors are `VolunteerException` — the shared Volunteer v2 error carrying its own
 * HTTP status, so a route handler renders `getStatusCode()` and never re-derives one
 * from the message. The statuses are fixed by §2.11.2 and §4.8: I2 is `403`, I1/I3/I5
 * and every illegal transition are `409`, I4 is `400`.
 */
class VolunteerAssignmentService
{
    /** Statuses that occupy a slot, and therefore close a gap (§2.11.3). */
    public const LIVE_STATUSES = [
        VolunteerAssignment::STATUS_PENDING,
        VolunteerAssignment::STATUS_ACCEPTED,
    ];

    /**
     * Statuses that count as "this person served (or is down to serve) on that date"
     * for the last-served rotation ordering. See `getEligiblePeople()`.
     */
    private const array SERVED_STATUSES = [
        VolunteerAssignment::STATUS_PENDING,
        VolunteerAssignment::STATUS_ACCEPTED,
        VolunteerAssignment::STATUS_COMPLETED,
    ];

    /**
     * A row in one of these states is spent and may be re-used by a later assign()
     * of the same person to the same position on the same occurrence (I8). Anything
     * else is either live (I1 refuses a duplicate) or history (I6 refuses a rewrite).
     */
    private const array REUSABLE_STATUSES = [
        VolunteerAssignment::STATUS_DECLINED,
        VolunteerAssignment::STATUS_CANCELLED,
    ];

    private readonly LoggerInterface $logger;

    private readonly VolunteerAuthorizationService $authz;

    private readonly VolunteerMinistryService $ministries;

    private readonly VolunteerQualificationService $qualifications;

    private readonly VolunteerScheduleService $schedules;

    private readonly VolunteerNotificationService $notifications;

    public function __construct(
        ?VolunteerAuthorizationService $authz = null,
        ?VolunteerMinistryService $ministries = null,
        ?VolunteerQualificationService $qualifications = null,
        ?VolunteerScheduleService $schedules = null,
        ?VolunteerNotificationService $notifications = null
    ) {
        // Constructor injection with defaults, not a container (F17): the collaborators
        // are memoising (the authorization service caches scope rows per request), so
        // handing the same instances down matters, but there is nothing to wire.
        $this->authz = $authz ?? new VolunteerAuthorizationService();
        $this->ministries = $ministries ?? new VolunteerMinistryService($this->authz);
        $this->qualifications = $qualifications ?? new VolunteerQualificationService($this->authz, $this->ministries);
        $this->schedules = $schedules ?? new VolunteerScheduleService();
        $this->notifications = $notifications ?? new VolunteerNotificationService();
        $this->logger = LoggerUtils::getAppLogger();
    }

    public function getAuthorizationService(): VolunteerAuthorizationService
    {
        return $this->authz;
    }

    public function getNotificationService(): VolunteerNotificationService
    {
        return $this->notifications;
    }

    public function getScheduleService(): VolunteerScheduleService
    {
        return $this->schedules;
    }

    /**
     * The occurrence's day or time changed: each live volunteer is asked again. The answer
     * goes back to "Needs an answer" and the assignment message is queued with the new
     * day and time.
     *
     * The live rows are locked and re-read before they are written (#14865), the way
     * respond() does: a coordinator who cancels an assignment while the event moves
     * either waits for this transaction or is seen by it, and the cancellation is never
     * overwritten with a stale "pending". Event::save() calls this inside its own
     * transaction; Propel nests transactions by count, without savepoints, so the
     * re-ask commits or rolls back with the event save.
     */
    public function reaskForChangedOccurrence(VolunteerOccurrence $occurrence, ?ConnectionInterface $con = null): int
    {
        $connection = $con ?? Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            // Plain rows, not objects: a pooled object would keep the status it was
            // loaded with, while the locking read returns the committed one.
            $locked = VolunteerAssignmentQuery::create()
                ->filterByOccurrenceId((int) $occurrence->getId())
                ->filterByStatus(self::LIVE_STATUSES, Criteria::IN)
                ->select(['Id', 'Status'])
                ->lockForUpdate()
                ->find($connection);

            $asked = 0;
            foreach ($locked as $row) {
                $assignment = VolunteerAssignmentQuery::create()->findPk((int) $row['Id'], $connection);
                if ($assignment === null) {
                    continue;
                }
                if ($assignment->getStatus() !== $row['Status']) {
                    $assignment->reload(false, $connection);
                }
                if (!in_array($assignment->getStatus(), self::LIVE_STATUSES, true)) {
                    continue;
                }

                if ($assignment->getStatus() !== VolunteerAssignment::STATUS_PENDING) {
                    $assignment->setStatus(VolunteerAssignment::STATUS_PENDING);
                    $assignment->setRespondedDate(null);
                    $assignment->save($connection);
                }
                $this->notifications->requeueForMovedOccurrence($assignment);
                $asked++;
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        if ($asked > 0) {
            $this->logger->info('Volunteers asked again after an occurrence moved', [
                'occurrenceId' => $occurrence->getId(),
                'count' => $asked,
            ]);
        }

        return $asked;
    }

    // ── Assign ─────────────────────────────────────────────────────────────

    /**
     * Put a person on a position for an occurrence.
     *
     * Enforces, in this order and for the reasons §2.11.2 gives:
     *
     *   I4  the position belongs to the occurrence's schedule's ministry (and team,
     *       when the position is team-scoped)                              → 400
     *   I5  the occurrence is neither cancelled nor already over            → 409
     *   I2  the person holds an ACTIVE qualification for the position       → 403
     *   I3  the person is in the ministry's volunteer pool Group, unless the caller
     *       passes allowOutsidePool (which is logged) — NOT applied to self
     *       sign-up, which tests qualification only (D19)                   → 409
     *   I1  one row per (occurrence, position, person) — a live duplicate   → 409
     *   I8  …but a spent row (declined/cancelled) is RE-USED, reset to pending
     *
     * I7/D16 is deliberately absent from that list: a person holding another position
     * on the same occurrence is allowed, unconditionally, with no override flag. The
     * staffing view warns; the API returns 201.
     *
     * @param array{requirementId?: int|null, allowOutsidePool?: bool, source?: string, notes?: string|null, assignedBy?: int|null, status?: string, confirmAccepted?: bool} $opts
     *
     * @throws VolunteerException
     */
    public function assign(
        VolunteerOccurrence $occurrence,
        VolunteerPosition $position,
        int $personId,
        User $actor,
        array $opts = []
    ): VolunteerAssignment {
        $selfSignup = ($opts['source'] ?? VolunteerAssignment::SOURCE_COORDINATOR) === VolunteerAssignment::SOURCE_SELF_SIGNUP;

        if (!$selfSignup && !$this->authz->canManageOccurrence($actor, $occurrence)) {
            throw VolunteerException::forbidden(gettext('Not authorized for this occurrence'));
        }

        return $this->place($occurrence, $position, $personId, (int) $actor->getId(), $opts);
    }

    /**
     * assign() after its authorization check. `$actorPersonId` is who records the assignment:
     * the assigner unless `assignedBy` says otherwise, and the responder of a pre-accepted one.
     * The daily top-up comes in here directly (D32): it acts for whoever chose the default,
     * not for whichever user's page load ran the timer jobs.
     *
     * @param array{requirementId?: int|null, allowOutsidePool?: bool, source?: string, notes?: string|null, assignedBy?: int|null, status?: string, confirmAccepted?: bool} $opts
     *
     * @throws VolunteerException
     */
    private function place(
        VolunteerOccurrence $occurrence,
        VolunteerPosition $position,
        int $personId,
        int $actorPersonId,
        array $opts
    ): VolunteerAssignment {
        $source = $opts['source'] ?? VolunteerAssignment::SOURCE_COORDINATOR;
        $selfSignup = $source === VolunteerAssignment::SOURCE_SELF_SIGNUP;

        $schedule = $this->schedules->requireSchedule($occurrence);
        $this->assertPositionBelongsToSchedule($position, $schedule);
        $this->assertOccurrenceAssignable($occurrence);
        $this->assertPersonExists($personId);
        $this->assertQualified($personId, $position);

        $allowOutsidePool = (bool) ($opts['allowOutsidePool'] ?? false);
        $inPool = $this->isInPool($personId, $schedule);
        // D19: self sign-up tests QUALIFICATION ONLY. Being in the pool is no longer a
        // precondition for anything — qualifying somebody now puts them in the ministry's
        // Group, so the only way to be qualified and outside it is to have been taken out
        // deliberately, and refusing that person's own offer to serve would be the
        // opposite of what the coordinator who left the qualification in place meant.
        // The coordinator path is unchanged: assigning somebody ELSE from outside the
        // pool is still a decision that has to be made on purpose, with the override.
        if (!$inPool && !$selfSignup) {
            if (!$allowOutsidePool) {
                throw VolunteerException::conflict(gettext(
                    'That person is not in a volunteer pool for this ministry. Re-send with the out-of-pool override to assign them anyway.'
                ));
            }

            // The override is a deliberate coordinator decision, so it is auditable.
            $this->logger->info('Volunteer assigned from outside the pool', [
                'personId' => $personId,
                'positionId' => $position->getId(),
                'occurrenceId' => $occurrence->getId(),
                'actor' => $actorPersonId,
            ]);
        }

        $existing = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId((int) $occurrence->getId())
            ->filterByPositionId((int) $position->getId())
            ->filterByPersonId($personId)
            ->findOne();

        if ($existing !== null && !in_array($existing->getStatus(), self::REUSABLE_STATUSES, true)) {
            // I1: the unique key would refuse this anyway; answering 409 here means the
            // caller gets a sentence rather than a driver error.
            throw VolunteerException::conflict(gettext('That person is already assigned to this position on this occurrence'));
        }

        $requirementId = $this->resolveRequirementId($occurrence, $position, $opts['requirementId'] ?? null);

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            // I8: the SAME row comes back, reset — never a second row, and the response
            // history hanging off it survives, which is the point of reusing it.
            $assignment = $existing ?? new VolunteerAssignment();
            $reused = $existing !== null;

            $assignment->setOccurrenceId((int) $occurrence->getId());
            $assignment->setPositionId((int) $position->getId());
            $assignment->setPersonId($personId);
            $assignment->setRequirementId($requirementId);
            $assignment->setStatus($opts['status'] ?? VolunteerAssignment::STATUS_PENDING);
            $assignment->setSource($source);
            $assignment->setAssignedDate(DateTimeUtils::getToday());
            $assignment->setAssignedByPersonId(
                array_key_exists('assignedBy', $opts)
                    ? $opts['assignedBy']
                    : ($selfSignup ? null : $actorPersonId)
            );
            // A coordinator may assign somebody as already ACCEPTED (the Generate
            // Occurrences dialog's "Set as Accepted", 2026-09-18): the response is
            // recorded on the volunteer's behalf, channel `coordinator`, exactly as
            // respond() would record it, so the audit trail says who typed it.
            $preAccepted = !$selfSignup && $assignment->getStatus() === VolunteerAssignment::STATUS_ACCEPTED;
            $assignment->setRespondedDate($preAccepted ? DateTimeUtils::getToday() : null);
            $assignment->setNotes($this->normalizeNote($opts['notes'] ?? null));
            $assignment->save($connection);

            if ($preAccepted) {
                $this->appendResponse(
                    $assignment,
                    $actorPersonId,
                    VolunteerAssignment::STATUS_ACCEPTED,
                    VolunteerResponse::CHANNEL_COORDINATOR,
                    null,
                    $connection
                );
            }

            // §3.6: assigning enqueues the "you are on the roster, please answer"
            // message. Self-signup is already answered, so #9712 enqueues the
            // `signup_confirm` receipt on that path instead — inside this same
            // transaction (§2.14), so a rolled-back signup leaves no confirmation
            // behind. A pre-accepted assignment is answered too, so it asks nothing;
            // "Record they accepted" sends the same receipt in the coordinator's name.
            // The reminder before the date still goes out like any other.
            if ($selfSignup) {
                $this->notifications->enqueueSignupConfirm($assignment);
            } elseif (!$preAccepted) {
                $this->notifications->enqueueAssignment($assignment);
            } elseif ($opts['confirmAccepted'] ?? false) {
                $this->notifications->enqueueSignupConfirm($assignment, $actorPersonId);
            }

            $connection->commit();

            $this->logger->info($reused ? 'Volunteer assignment reopened' : 'Volunteer assignment created', [
                'assignmentId' => $assignment->getId(),
                'occurrenceId' => $occurrence->getId(),
                'positionId' => $position->getId(),
                'personId' => $personId,
                'source' => $source,
                'inPool' => $inPool,
                'actor' => $actorPersonId,
            ]);

            return $assignment;
        } catch (\Throwable $e) {
            $connection->rollBack();
            if ($e instanceof VolunteerException) {
                throw $e;
            }

            throw VolunteerException::conflict(gettext('That assignment could not be saved'));
        }
    }

    /**
     * Self sign-up (§3.3.3). #9712 owns the endpoint; the rule lives here so the
     * capacity and qualification checks cannot be re-implemented on that surface.
     *
     * @throws VolunteerException
     */
    public function selfSignup(VolunteerOccurrence $occurrence, VolunteerPosition $position, User $actor): VolunteerAssignment
    {
        if (!$position->getSelfAssignable()) {
            throw VolunteerException::forbidden(gettext('This position is assigned by its team leader or coordinator, not by signing up'));
        }

        $personId = (int) $actor->getId();
        $this->assertCapacityAvailable($occurrence, $position);

        return $this->assign($occurrence, $position, $personId, $actor, [
            'source' => VolunteerAssignment::SOURCE_SELF_SIGNUP,
            'status' => VolunteerAssignment::STATUS_ACCEPTED,
            'assignedBy' => null,
        ]);
    }

    // ── Respond and status changes ─────────────────────────────────────────

    /**
     * Record an accept or a decline (§2.11.1, §2.12).
     *
     * One method serves both surfaces. The member endpoint calls it with the volunteer
     * as `$actor` and `channel = 'web'`; the coordinator endpoint calls it with the
     * coordinator and `channel = 'coordinator'`, which is how "a volunteer phoned to say
     * they cannot make it" is recorded with an honest audit trail — the response row
     * carries whoever actually typed it, not whoever it is about.
     *
     * **Idempotent** (§2.12, §6.6): when the requested response already matches the
     * current status the assignment is returned unchanged and **no** response row is
     * appended. A double-tapped phone is harmless.
     *
     * @throws VolunteerException
     */
    public function respond(
        VolunteerAssignment $assignment,
        string $response,
        User $actor,
        ?string $comment = null,
        string $channel = VolunteerResponse::CHANNEL_WEB
    ): VolunteerAssignment {
        if (!in_array($response, [VolunteerAssignment::STATUS_ACCEPTED, VolunteerAssignment::STATUS_DECLINED], true)) {
            throw VolunteerException::invalid(gettext('A response must be accepted or declined'));
        }

        $isSelf = (int) $assignment->getPersonId() === (int) $actor->getId();
        $isCoordinator = $this->authz->canManageAssignment($actor, $assignment);

        if (!$isSelf && !$isCoordinator) {
            throw VolunteerException::forbidden(gettext('Not authorized for this assignment'));
        }

        // A response typed by the coordinator is recorded as such even when they happen
        // to be answering for themselves — the channel describes the surface, not the
        // relationship.
        if ($channel === VolunteerResponse::CHANNEL_COORDINATOR && !$isCoordinator) {
            throw VolunteerException::forbidden(gettext("Only a coordinator may record a response on someone else's behalf"));
        }

        // Idempotency FIRST, before the transition table: "accept an accepted
        // assignment" is not an illegal transition, it is a no-op (§2.12).
        if ($assignment->getStatus() === $response) {
            return $assignment;
        }

        $this->assertTransitionAllowed($assignment, $response);
        $this->assertNotHistorical($assignment);

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            // A double-tapped answer races here: lock the row and re-check, so the second
            // request is the no-op above and cannot re-arm an alert the first one sent.
            $lockedStatus = VolunteerAssignmentQuery::create()
                ->filterById((int) $assignment->getId())
                ->select(['Status'])
                ->lockForUpdate()
                ->findOne($connection);
            if ($lockedStatus !== $assignment->getStatus()) {
                $assignment->reload(false, $connection);
                if ($assignment->getStatus() === $response) {
                    $connection->commit();

                    return $assignment;
                }
                $this->assertTransitionAllowed($assignment, $response);
            }

            $now = DateTimeUtils::getToday();

            $assignment->setStatus($response);
            $assignment->setRespondedDate($now);
            $assignment->save($connection);

            $this->appendResponse($assignment, (int) $actor->getId(), $response, $channel, $comment, $connection);

            if ($response === VolunteerAssignment::STATUS_DECLINED) {
                // The slot is free again, so nothing is owed to this person any more.
                $this->notifications->cancelPendingFor((int) $assignment->getId());

                // §3.6: only a decline the VOLUNTEER made alerts the coordinators. One
                // the coordinator recorded enqueues nothing — they already know, and
                // mailing them their own data entry is noise.
                if ($channel === VolunteerResponse::CHANNEL_WEB) {
                    $this->notifyGapOpened($assignment, true);
                } else {
                    $this->notifyGapOpened($assignment, false);
                }
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Volunteer assignment response recorded', [
            'assignmentId' => $assignment->getId(),
            'response' => $response,
            'channel' => $channel,
            'actor' => $actor->getId(),
        ]);

        return $assignment;
    }

    /**
     * The coordinator status endpoint (§3.3.2). `accepted` / `declined` are responses
     * recorded on the volunteer's behalf and go through `respond()`; `cancelled` is a
     * coordinator act and goes through `cancel()`. Nothing else is reachable from the
     * API — `substituted` is only ever produced by `approveSwap()` and `completed` only
     * by `markCompleted()`.
     *
     * @throws VolunteerException
     */
    public function setStatus(
        VolunteerAssignment $assignment,
        string $status,
        User $actor,
        ?string $comment = null
    ): VolunteerAssignment {
        return match ($status) {
            VolunteerAssignment::STATUS_ACCEPTED, VolunteerAssignment::STATUS_DECLINED => $this->respond(
                $assignment,
                $status,
                $actor,
                $comment,
                VolunteerResponse::CHANNEL_COORDINATOR
            ),
            VolunteerAssignment::STATUS_CANCELLED => $this->cancel($assignment, $actor, $comment),
            default => throw VolunteerException::invalid(gettext('That status cannot be set directly')),
        };
    }

    /**
     * Cancel an assignment. Coordinator-only, and terminal (§2.11.1).
     *
     * Idempotent in the same sense `respond()` is: cancelling a cancelled row returns
     * it unchanged rather than appending a second `cancelled` response.
     *
     * @throws VolunteerException
     */
    public function cancel(VolunteerAssignment $assignment, User $actor, ?string $comment = null): VolunteerAssignment
    {
        if (!$this->authz->canManageAssignment($actor, $assignment)) {
            throw VolunteerException::forbidden(gettext('Not authorized for this assignment'));
        }

        if ($assignment->getStatus() === VolunteerAssignment::STATUS_CANCELLED) {
            return $assignment;
        }

        $this->assertTransitionAllowed($assignment, VolunteerAssignment::STATUS_CANCELLED);
        $this->assertNotHistorical($assignment);

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $assignment->setStatus(VolunteerAssignment::STATUS_CANCELLED);
            $assignment->save($connection);

            $this->appendResponse(
                $assignment,
                (int) $actor->getId(),
                VolunteerResponse::RESPONSE_CANCELLED,
                VolunteerResponse::CHANNEL_COORDINATOR,
                $comment,
                $connection
            );

            $this->notifications->cancelPendingFor((int) $assignment->getId());
            // A coordinator cancelling knows the slot is open; no gap_alert is owed.
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Volunteer assignment cancelled', [
            'assignmentId' => $assignment->getId(),
            'actor' => $actor->getId(),
        ]);

        return $assignment;
    }

    /**
     * `DELETE /assignments/{id}` (§3.3.2): "cancel — never hard-deletes once responded;
     * hard-deletes only a pending, never-notified row".
     *
     * "Never-notified" is read against the outbox, which is the only record of what the
     * volunteer has been told: a row is hard-deletable only when **no** notification was
     * ever enqueued for it. Because `assign()` always enqueues one, an assignment a
     * coordinator created is in practice always **cancelled and kept** — which is the
     * behaviour the audit-trail requirement asks for, and what the staffing view shows
     * as a `Cancelled` badge rather than a row that silently vanishes. The delete branch
     * exists for rows created without a message being owed, and keeps the endpoint
     * honest about what §3.3.2 promises.
     *
     * DELETE is also **idempotent on a finished row**: an assignment that is already
     * declined, cancelled, substituted or completed is returned unchanged rather than
     * answering `409`. "Take this off the roster" has already happened, and a teardown
     * or a double-click should not be an error.
     *
     * @return array{assignment: ?VolunteerAssignment, deleted: bool}
     *
     * @throws VolunteerException
     */
    public function cancelOrDelete(VolunteerAssignment $assignment, User $actor, ?string $comment = null): array
    {
        if (!$this->authz->canManageAssignment($actor, $assignment)) {
            throw VolunteerException::forbidden(gettext('Not authorized for this assignment'));
        }

        if (!in_array($assignment->getStatus(), self::LIVE_STATUSES, true)) {
            return ['assignment' => $assignment, 'deleted' => false];
        }

        $hasHistory = VolunteerResponseQuery::create()
            ->filterByAssignmentId((int) $assignment->getId())
            ->count() > 0;
        $hasSwaps = VolunteerSwapQuery::create()
            ->filterByAssignmentId((int) $assignment->getId())
            ->count() > 0;
        $wasNotified = VolunteerNotificationQuery::create()
            ->filterByAssignmentId((int) $assignment->getId())
            ->count() > 0;
        $isReplacement = $assignment->getReplacesAssignmentId() !== null;

        if (
            $assignment->getStatus() === VolunteerAssignment::STATUS_PENDING
            && !$hasHistory
            && !$hasSwaps
            && !$wasNotified
            && !$isReplacement
        ) {
            $assignmentId = (int) $assignment->getId();
            $assignment->delete();

            $this->logger->info('Volunteer assignment deleted', [
                'assignmentId' => $assignmentId,
                'actor' => $actor->getId(),
            ]);

            return ['assignment' => null, 'deleted' => true];
        }

        return ['assignment' => $this->cancel($assignment, $actor, $comment), 'deleted' => false];
    }

    // ── Swaps (§2.13) ──────────────────────────────────────────────────────

    /**
     * The assignee proposes a substitute who has already agreed (D13, UC2).
     *
     * The proposer must be the assignee — this is the volunteer's own act, and the
     * coordinator's equivalent is simply to cancel and assign someone else. At most one
     * `proposed` swap may exist per assignment; MySQL has no partial unique index, so
     * that is enforced here and answers `409`.
     *
     * @throws VolunteerException
     */
    public function proposeSubstitute(
        VolunteerAssignment $assignment,
        int $substitutePersonId,
        User $actor,
        ?string $comment = null
    ): VolunteerSwap {
        if ((int) $assignment->getPersonId() !== (int) $actor->getId()) {
            throw VolunteerException::forbidden(gettext('Only the assigned volunteer may propose a substitute'));
        }

        if (!in_array($assignment->getStatus(), self::LIVE_STATUSES, true)) {
            throw VolunteerException::conflict(gettext('This assignment is no longer active'))
                ->withExtra(['currentStatus' => $assignment->getStatus()]);
        }

        $occurrence = $this->requireOccurrence($assignment);
        $this->assertOccurrenceAssignable($occurrence);

        if ($substitutePersonId === (int) $assignment->getPersonId()) {
            throw VolunteerException::invalid(gettext('You cannot propose yourself as your own substitute'));
        }

        $this->assertPersonExists($substitutePersonId);

        $position = $this->requirePosition((int) $assignment->getPositionId());
        // I2 applies to the replacement too (§2.13) — a substitute who is not qualified
        // is not a substitute.
        $this->assertQualified($substitutePersonId, $position);

        $clash = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId((int) $assignment->getOccurrenceId())
            ->filterByPositionId((int) $assignment->getPositionId())
            ->filterByPersonId($substitutePersonId)
            ->filterByStatus(self::LIVE_STATUSES, Criteria::IN)
            ->findOne();
        if ($clash !== null) {
            throw VolunteerException::forbidden(gettext('That person already holds this position on this occurrence'));
        }

        $pending = VolunteerSwapQuery::create()
            ->filterByAssignmentId((int) $assignment->getId())
            ->filterByStatus(VolunteerSwap::STATUS_PROPOSED)
            ->findOne();
        if ($pending !== null) {
            throw VolunteerException::conflict(gettext('A substitute has already been proposed for this assignment'));
        }

        $schedule = $this->schedules->requireSchedule($occurrence);

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $swap = new VolunteerSwap();
            $swap->setAssignmentId((int) $assignment->getId());
            $swap->setProposedByPersonId((int) $actor->getId());
            $swap->setProposedPersonId($substitutePersonId);
            $swap->setStatus(VolunteerSwap::STATUS_PROPOSED);
            $swap->setProposedDate(DateTimeUtils::getToday());
            $swap->setComment($this->normalizeNote($comment));
            $swap->save($connection);

            // §2.13: every swap state leaves a matching response row on the ORIGINAL.
            $this->appendResponse(
                $assignment,
                (int) $actor->getId(),
                VolunteerResponse::RESPONSE_SUBSTITUTE_PROPOSED,
                VolunteerResponse::CHANNEL_WEB,
                $comment,
                $connection
            );

            $this->notifications->enqueueSwapProposed(
                $swap,
                (int) $occurrence->getId(),
                $this->coordinatorsFor($schedule)
            );

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Volunteer substitute proposed', [
            'swapId' => $swap->getId(),
            'assignmentId' => $assignment->getId(),
            'proposedBy' => $actor->getId(),
            'substitute' => $substitutePersonId,
        ]);

        return $swap;
    }

    /**
     * Approve a swap — **one transaction** (§2.13).
     *
     * The original goes `accepted → substituted`, a NEW row is inserted for the
     * substitute with `source = 'substitute'`, `status = 'accepted'` (the substitute has
     * already agreed — that is what "propose a substitute who has already agreed" means)
     * and `vasg_Replaces_vasg_ID` pointing at the original. A response row is appended to
     * both, and both parties are told the outcome. The original is never edited beyond
     * its status, so the audit trail survives.
     *
     * @return array{swap: VolunteerSwap, originalAssignment: VolunteerAssignment, replacementAssignment: VolunteerAssignment}
     *
     * @throws VolunteerException
     */
    public function approveSwap(VolunteerSwap $swap, User $actor, ?string $comment = null): array
    {
        $assignment = $this->requireSwapAssignment($swap);
        $this->assertCanDecideSwap($swap, $assignment, $actor);

        $occurrence = $this->requireOccurrence($assignment);
        $this->assertOccurrenceAssignable($occurrence);

        $position = $this->requirePosition((int) $assignment->getPositionId());
        $substitutePersonId = (int) $swap->getProposedPersonId();

        // Re-validated at DECISION time, not just at proposal time: a qualification can
        // be revoked in between, and the coordinator must not be able to approve a swap
        // that assign() would refuse.
        $this->assertQualified($substitutePersonId, $position);

        $existing = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId((int) $assignment->getOccurrenceId())
            ->filterByPositionId((int) $assignment->getPositionId())
            ->filterByPersonId($substitutePersonId)
            ->findOne();
        if ($existing !== null && in_array($existing->getStatus(), self::LIVE_STATUSES, true)) {
            throw VolunteerException::conflict(gettext('That person already holds this position on this occurrence'));
        }

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $assignment->setStatus(VolunteerAssignment::STATUS_SUBSTITUTED);
            $assignment->save($connection);

            // I1/I8 again: a spent row for the substitute on this very slot is reused,
            // so an approve after an earlier decline by the same person still works.
            $replacement = $existing ?? new VolunteerAssignment();
            $replacement->setOccurrenceId((int) $assignment->getOccurrenceId());
            $replacement->setPositionId((int) $assignment->getPositionId());
            $replacement->setPersonId($substitutePersonId);
            $replacement->setRequirementId($assignment->getRequirementId());
            $replacement->setStatus(VolunteerAssignment::STATUS_ACCEPTED);
            $replacement->setSource(VolunteerAssignment::SOURCE_SUBSTITUTE);
            $replacement->setAssignedDate(DateTimeUtils::getToday());
            $replacement->setAssignedByPersonId((int) $actor->getId());
            $replacement->setRespondedDate(DateTimeUtils::getToday());
            $replacement->setReplacesAssignmentId((int) $assignment->getId());
            $replacement->save($connection);

            $swap->setStatus(VolunteerSwap::STATUS_APPROVED);
            $swap->setDecidedDate(DateTimeUtils::getToday());
            $swap->setDecidedByPersonId((int) $actor->getId());
            if ($comment !== null) {
                $swap->setComment($this->normalizeNote($comment));
            }
            $swap->save($connection);

            $this->appendResponse(
                $assignment,
                (int) $actor->getId(),
                VolunteerResponse::RESPONSE_SUBSTITUTE_APPROVED,
                VolunteerResponse::CHANNEL_COORDINATOR,
                $comment,
                $connection
            );
            $this->appendResponse(
                $replacement,
                (int) $actor->getId(),
                VolunteerResponse::RESPONSE_ACCEPTED,
                VolunteerResponse::CHANNEL_COORDINATOR,
                $comment,
                $connection
            );

            // The original is no longer owed anything; the replacement is.
            $this->notifications->cancelPendingFor((int) $assignment->getId());
            $this->notifications->enqueueAssignment($replacement);
            $this->notifications->enqueueSwapResolved($swap, (int) $occurrence->getId());

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Volunteer substitution approved', [
            'swapId' => $swap->getId(),
            'originalAssignmentId' => $assignment->getId(),
            'replacementAssignmentId' => $replacement->getId(),
            'actor' => $actor->getId(),
        ]);

        return [
            'swap' => $swap,
            'originalAssignment' => $assignment,
            'replacementAssignment' => $replacement,
        ];
    }

    /**
     * Reject a swap: the original stays `accepted` and the proposer is told (§2.13).
     * The coordinator may then cancel and assign someone else, which is the ordinary
     * gap loop and needs no special case.
     *
     * @throws VolunteerException
     */
    public function rejectSwap(VolunteerSwap $swap, User $actor, ?string $comment = null): VolunteerSwap
    {
        $assignment = $this->requireSwapAssignment($swap);
        $this->assertCanDecideSwap($swap, $assignment, $actor);

        $occurrence = $this->requireOccurrence($assignment);

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $swap->setStatus(VolunteerSwap::STATUS_REJECTED);
            $swap->setDecidedDate(DateTimeUtils::getToday());
            $swap->setDecidedByPersonId((int) $actor->getId());
            if ($comment !== null) {
                $swap->setComment($this->normalizeNote($comment));
            }
            $swap->save($connection);

            $this->appendResponse(
                $assignment,
                (int) $actor->getId(),
                VolunteerResponse::RESPONSE_SUBSTITUTE_REJECTED,
                VolunteerResponse::CHANNEL_COORDINATOR,
                $comment,
                $connection
            );

            $this->notifications->enqueueSwapResolved($swap, (int) $occurrence->getId());

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Volunteer substitution rejected', [
            'swapId' => $swap->getId(),
            'assignmentId' => $assignment->getId(),
            'actor' => $actor->getId(),
        ]);

        return $swap;
    }

    /**
     * Withdraw a proposal. **Proposer only** (§2.13, §3.3.3) — a coordinator approves or
     * rejects, they do not withdraw on someone's behalf. Appends a
     * `substitute_withdrawn` response row and changes nothing else: the original stays
     * exactly as it was.
     *
     * @throws VolunteerException
     */
    public function withdrawSwap(VolunteerSwap $swap, User $actor, ?string $comment = null): VolunteerSwap
    {
        if ((int) $swap->getProposedByPersonId() !== (int) $actor->getId()) {
            throw VolunteerException::forbidden(gettext('Only the volunteer who proposed a substitute may withdraw it'));
        }

        if ($swap->getStatus() !== VolunteerSwap::STATUS_PROPOSED) {
            throw VolunteerException::conflict(gettext('This substitution request has already been decided'))
                ->withExtra(['currentStatus' => $swap->getStatus()]);
        }

        $assignment = $this->requireSwapAssignment($swap);

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $swap->setStatus(VolunteerSwap::STATUS_WITHDRAWN);
            $swap->setDecidedDate(DateTimeUtils::getToday());
            $swap->setDecidedByPersonId((int) $actor->getId());
            if ($comment !== null) {
                $swap->setComment($this->normalizeNote($comment));
            }
            $swap->save($connection);

            $this->appendResponse(
                $assignment,
                (int) $actor->getId(),
                VolunteerResponse::RESPONSE_SUBSTITUTE_WITHDRAWN,
                VolunteerResponse::CHANNEL_WEB,
                $comment,
                $connection
            );

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Volunteer substitution withdrawn', [
            'swapId' => $swap->getId(),
            'assignmentId' => $assignment->getId(),
            'actor' => $actor->getId(),
        ]);

        return $swap;
    }

    // ── Gaps (§2.11.3) — the single implementation ─────────────────────────

    /**
     * Derive live / gap / open counts for every effective requirement of every
     * occurrence asked about.
     *
     *     live(R) = assignments on (O, R.position) whose status is pending or accepted
     *     gap(R)  = max(0, R.MinCount - live(R))
     *     open(R) = (R.MaxCount ?? R.MinCount) - live(R)      -- self-signup capacity
     *
     * The occurrence totals sum them, plus `capacity` = Σ (R.MaxCount ?? R.MinCount): no
     * requirement is uncapped, because a NULL MaxCount means "same as MinCount" (§2.10).
     *
     * Two queries in total regardless of how many occurrences are asked about — one for
     * the assignments, one (inside `getEffectiveRequirements()`) per occurrence for the
     * requirement merge. Callers that need counts for a LIST hand in every id at once.
     *
     * @param int[] $occurrenceIds
     *
     * @return array<int, array{
     *     requirements: array<int, array{requirementId: ?int, positionId: int, positionName: ?string, minCount: int, maxCount: ?int, liveCount: int, gapCount: int, openCount: int, pendingCount: int, acceptedCount: int, source: string}>,
     *     liveCount: int, gapCount: int, openCount: int, pendingCount: int, requiredCount: int, capacity: int, requirementCount: int
     * }> keyed by occurrence id
     */
    public function getGaps(array $occurrenceIds): array
    {
        $occurrenceIds = array_values(array_unique(array_map(intval(...), $occurrenceIds)));
        if ($occurrenceIds === []) {
            return [];
        }

        // occurrence id → position id → status → count
        $counts = [];
        $rows = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId($occurrenceIds, Criteria::IN)
            ->select(['OccurrenceId', 'PositionId', 'Status'])
            ->find();

        foreach ($rows as $row) {
            $occurrenceId = (int) $row['OccurrenceId'];
            $positionId = (int) $row['PositionId'];
            $status = (string) $row['Status'];
            $counts[$occurrenceId][$positionId][$status] = ($counts[$occurrenceId][$positionId][$status] ?? 0) + 1;
        }

        $result = [];
        foreach ($occurrenceIds as $occurrenceId) {
            $requirements = [];
            // `requirementCount` is how many positions this occurrence can actually
            // take someone in — a requirement whose capacity (`max ?? min`) is zero is a
            // deliberate "not this week", not a slot. It is NOT `requiredCount`, which
            // adds the minimums up: a Min 0 / Max 1 requirement is a real slot with no
            // required body. Only this number can tell "nobody has set any staffing
            // needs" apart from "everything asked for is filled", which is exactly the
            // bug where an unplanned occurrence reported itself fully staffed at 0/0.
            $totals = [
                'liveCount' => 0,
                'gapCount' => 0,
                'openCount' => 0,
                'pendingCount' => 0,
                'requiredCount' => 0,
                'capacity' => 0,
                'requirementCount' => 0,
            ];

            foreach ($this->schedules->getEffectiveRequirements($occurrenceId) as $positionId => $requirement) {
                $positionId = (int) $positionId;
                $byStatus = $counts[$occurrenceId][$positionId] ?? [];

                $pending = (int) ($byStatus[VolunteerAssignment::STATUS_PENDING] ?? 0);
                $accepted = (int) ($byStatus[VolunteerAssignment::STATUS_ACCEPTED] ?? 0);
                $live = $pending + $accepted;

                $min = (int) $requirement->getMinCount();
                $max = $requirement->getMaxCount() === null ? null : (int) $requirement->getMaxCount();
                $capacity = $max ?? $min;

                $requirements[$positionId] = [
                    'requirementId' => $requirement->getId() === null ? null : (int) $requirement->getId(),
                    'positionId' => $positionId,
                    'positionName' => $this->positionName($positionId),
                    'minCount' => $min,
                    'maxCount' => $max,
                    'liveCount' => $live,
                    'gapCount' => max(0, $min - $live),
                    'openCount' => max(0, $capacity - $live),
                    'pendingCount' => $pending,
                    'acceptedCount' => $accepted,
                    // Which level the row came from, so a screen can say "overridden
                    // for this week" without re-deriving the merge (§2.10).
                    'source' => $requirement->getOccurrenceId() === null ? 'schedule' : 'occurrence',
                ];

                $totals['liveCount'] += $live;
                $totals['gapCount'] += max(0, $min - $live);
                $totals['openCount'] += max(0, $capacity - $live);
                $totals['pendingCount'] += $pending;
                $totals['requiredCount'] += $min;
                $totals['capacity'] += $capacity;
                if ($capacity > 0) {
                    $totals['requirementCount']++;
                }
            }

            $result[$occurrenceId] = ['requirements' => $requirements] + $totals;
        }

        return $result;
    }

    /**
     * The flat gap list `GET /gaps` and the coordinator dashboard want: one entry per
     * (occurrence, position) that is genuinely short.
     *
     * @param int[] $occurrenceIds
     *
     * @return array<int, array{occurrenceId: int, positionId: int, positionName: ?string, minCount: int, maxCount: ?int, liveCount: int, gapCount: int, openCount: int, pendingCount: int}>
     */
    public function getOpenGaps(array $occurrenceIds): array
    {
        $gaps = [];
        foreach ($this->getGaps($occurrenceIds) as $occurrenceId => $summary) {
            foreach ($summary['requirements'] as $requirement) {
                if ($requirement['gapCount'] <= 0) {
                    continue;
                }
                $gaps[] = [
                    'occurrenceId' => (int) $occurrenceId,
                    'positionId' => $requirement['positionId'],
                    'positionName' => $requirement['positionName'],
                    'minCount' => $requirement['minCount'],
                    'maxCount' => $requirement['maxCount'],
                    'liveCount' => $requirement['liveCount'],
                    'gapCount' => $requirement['gapCount'],
                    'openCount' => $requirement['openCount'],
                    'pendingCount' => $requirement['pendingCount'],
                ];
            }
        }

        return $gaps;
    }

    /**
     * The ministry's schedules the caller may actually see (§4.4).
     *
     * A ministry coordinator, a global volunteer manager and an administrator see the
     * whole ministry; a team leader sees only the schedules of the teams they lead — and
     * a person may lead several teams in the same ministry, so the team ids are unioned
     * rather than reduced to one. Scoping is done in the QUERY, never after hydration.
     *
     * @return int[] schedule ids; `[]` means "nothing in this ministry is visible"
     */
    private function visibleScheduleIds(int $ministryId, User $user): array
    {
        $query = VolunteerScheduleQuery::create()->filterByMinistryId($ministryId);

        if (!$this->authz->isGlobalManager($user) && !$this->authz->canManageMinistry($user, $ministryId)) {
            // Not a coordinator of this ministry: the only way in is a team scope, and it
            // reaches exactly the teams that scope names.
            $teamIds = $this->authz->getManagedTeamIds($user);
            if ($teamIds === []) {
                return [];
            }
            $query->filterByTeamId($teamIds, Criteria::IN);
        }

        return array_map(intval(...), $query->select(['Id'])->find()->toArray());
    }

    /**
     * Occurrences of those schedules that have not happened yet.
     *
     * "Future" is read at day granularity first — `vocc_OccurrenceDate >= today` is the
     * indexed filter the rest of V2 ranges on — and then narrowed by the occurrence's
     * real start, which for a linked occurrence lives on the event
     * (`VolunteerScheduleService::resolveOccurrenceWindow()`, the one method allowed to
     * decide it). An occurrence with no resolvable start at all is treated as still to
     * come, which is the same choice `assertNotHistorical()` makes.
     *
     * @param int[] $scheduleIds
     *
     * @return int[] occurrence ids
     */
    private function upcomingOccurrenceIds(array $scheduleIds, ?string $status = null): array
    {
        if ($scheduleIds === []) {
            return [];
        }

        $query = VolunteerOccurrenceQuery::create()
            ->filterByScheduleId($scheduleIds, Criteria::IN)
            ->filterByOccurrenceDate(DateTimeUtils::getTodayDate(), Criteria::GREATER_EQUAL);

        if ($status !== null) {
            $query->filterByStatus($status);
        }

        // `getToday()` is "now in the church's timezone", despite the name.
        $now = DateTimeUtils::getToday();
        $ids = [];
        foreach ($query->orderByOccurrenceDate()->find() as $occurrence) {
            $start = $this->schedules->resolveOccurrenceWindow($occurrence)['start'] ?? null;
            if ($start !== null && $start < $now) {
                continue;
            }
            $ids[] = (int) $occurrence->getId();
        }

        return $ids;
    }

    /**
     * The ministry overview's "Unfilled Positions" number (design §5.4 as amended).
     *
     * The sum of the open slots — `max(0, required - live)` per effective requirement —
     * over every future, scheduled occurrence of the ministry the caller may see. The
     * arithmetic is NOT re-derived here: it is `getGaps()`, the single gap implementation
     * (§2.11.3), handed every occurrence id at once so a ministry with a quarter of
     * generated dates costs one pass rather than one query per week.
     */
    public function countUnfilledPositions(int $ministryId, User $user): int
    {
        $occurrenceIds = $this->upcomingOccurrenceIds(
            $this->visibleScheduleIds($ministryId, $user),
            VolunteerOccurrence::STATUS_SCHEDULED
        );

        if ($occurrenceIds === []) {
            return 0;
        }

        $unfilled = 0;
        foreach ($this->getGaps($occurrenceIds) as $summary) {
            $unfilled += (int) $summary['gapCount'];
        }

        return $unfilled;
    }

    /**
     * Take one person out of a ministry entirely — the Volunteers tab's "Remove
     * Volunteer" (design §5.4 as amended).
     *
     * Four things, in ONE transaction, in this order:
     *
     *   1. every ACTIVE qualification they hold for a position of this ministry is
     *      revoked through `VolunteerQualificationService::revokeQualification()`, so §2.7's
     *      "revocation is deactivation" still holds and the grant history survives;
     *   2. every LIVE assignment of theirs on a still-to-come occurrence of this
     *      ministry is cancelled through `cancel()` — the ordinary status-change path,
     *      so the outbox rows are cancelled with it and the response trail is appended
     *      rather than rewritten. Nothing is hard-deleted here that the cancel path
     *      would not have deleted itself;
     *   3. they are removed from the ministry's pool Group through the managed-write
     *      context, which is what lets a coordinator without `ManageGroups` do it;
     *   4. every schedule default of this ministry naming them is deleted (D32, D35); revoking
     *      a single qualification keeps the default, left open while they are not qualified.
     *
     * A past assignment is left exactly as it is: it is service history, and this action
     * is about the future.
     *
     * @return array{qualifications: int, assignments: int, removedFromPool: bool, defaults: int}
     *
     * @throws VolunteerException 403 outside scope, 404 for an unknown person
     */
    public function removeVolunteerFromMinistry(VolunteerMinistry $ministry, int $personId, User $actor): array
    {
        $ministryId = (int) $ministry->getId();

        // Layer three (§4.5): the route's middleware has usually decided this already,
        // but a non-HTTP caller must not be able to skip it.
        if (!$this->authz->canManageMinistry($actor, $ministryId)) {
            throw VolunteerException::forbidden(gettext('Not authorized for this ministry'));
        }

        if (PersonQuery::create()->findPk($personId) === null) {
            throw VolunteerException::notFound(gettext('Person not found'));
        }

        $scheduleIds = $this->visibleScheduleIds($ministryId, $actor);
        $occurrenceIds = $this->upcomingOccurrenceIds($scheduleIds);
        $assignments = $occurrenceIds === []
            ? []
            : iterator_to_array(
                VolunteerAssignmentQuery::create()
                    ->filterByPersonId($personId)
                    ->filterByOccurrenceId($occurrenceIds, Criteria::IN)
                    ->filterByStatus(self::LIVE_STATUSES, Criteria::IN)
                    ->find(),
                false
            );

        $qualifications = array_filter(
            $this->qualifications->listQualificationsForPerson($personId, [$ministryId]),
            static fn (VolunteerQualification $qualification): bool => (bool) $qualification->getActive()
        );

        $defaults = $scheduleIds === []
            ? []
            : iterator_to_array(
                VolunteerRequirementDefaultQuery::create()
                    ->filterByPersonId($personId)
                    ->useRequirementQuery()
                    ->filterByScheduleId($scheduleIds, Criteria::IN)
                    ->endUse()
                    ->find(),
                false
            );

        $connection = Propel::getWriteConnection(VolunteerAssignmentTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            foreach ($qualifications as $qualification) {
                $this->qualifications->revokeQualification($qualification, $actor);
            }

            foreach ($assignments as $assignment) {
                $this->cancel($assignment, $actor);
            }

            $removedFromPool = $this->ministries->isInPool($ministryId, $personId);
            if ($removedFromPool) {
                $this->ministries->removePoolMember($ministryId, $personId, $actor);
            }

            foreach ($defaults as $default) {
                $default->delete();
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Volunteer removed from ministry', [
            'ministryId' => $ministryId,
            'personId' => $personId,
            'qualifications' => count($qualifications),
            'assignments' => count($assignments),
            'removedFromPool' => $removedFromPool,
            'defaults' => count($defaults),
            'actor' => $actor->getId(),
        ]);

        return [
            'qualifications' => count($qualifications),
            'assignments' => count($assignments),
            'removedFromPool' => $removedFromPool,
            'defaults' => count($defaults),
        ];
    }

    /**
     * Staffing roll-up per EVENT, for the surfaces that show events rather than
     * occurrences: the calendar feed's `extendedProps` and the event view's Volunteers
     * card (#9713, design §3.5, E13).
     *
     * Scoped, not global. Staffing counts are coordinator information, so an event is
     * reported on only when the caller may manage at least one occurrence linked to it —
     * an administrator or global volunteer manager sees every one, a coordinator or team
     * leader only theirs, and everyone else gets an empty map. Scoping is done in the
     * QUERY (§4.4), through the schedule, using the same ministry-OR-team condition the
     * occurrence list uses; it is not re-derived per row after hydration.
     *
     * An event with no linked occurrence the caller may see is simply absent from the
     * result, which is what lets the feed leave such an event's `extendedProps`
     * completely untouched rather than decorating it with zeroes.
     *
     * Cancelled occurrences are excluded: a cancelled service is not short of anybody.
     *
     * @param int[] $eventIds
     *
     * @return array<int, array{gapCount: int, liveCount: int, requiredCount: int, staffed: bool, occurrenceIds: int[]}> keyed by event id
     */
    public function getEventStaffingSummary(array $eventIds, User $user): array
    {
        $eventIds = array_values(array_filter(array_unique(array_map(intval(...), $eventIds))));
        if ($eventIds === []) {
            return [];
        }

        $scheduleQuery = VolunteerScheduleQuery::create();

        if (!$this->authz->isGlobalManager($user)) {
            $ministryIds = $this->authz->getManagedMinistryIds($user);
            $teamIds = $this->authz->getManagedTeamIds($user);
            if ($ministryIds === [] && $teamIds === []) {
                return [];
            }

            $scheduleQuery
                ->condition('byMinistry', 'VolunteerSchedule.MinistryId IN ?', $ministryIds === [] ? [0] : $ministryIds)
                ->condition('byTeam', 'VolunteerSchedule.TeamId IN ?', $teamIds === [] ? [0] : $teamIds)
                ->where(['byMinistry', 'byTeam'], Criteria::LOGICAL_OR);
        }

        $scheduleIds = array_map(intval(...), $scheduleQuery->select(['Id'])->find()->toArray());
        if ($scheduleIds === []) {
            return [];
        }

        // occurrence id → event id, for the roll-up below.
        $occurrenceToEvent = [];
        $rows = VolunteerOccurrenceQuery::create()
            ->filterByScheduleId($scheduleIds, Criteria::IN)
            ->filterByEventId($eventIds, Criteria::IN)
            ->filterByStatus(VolunteerOccurrence::STATUS_SCHEDULED)
            ->select(['Id', 'EventId'])
            ->find();

        foreach ($rows as $row) {
            $occurrenceToEvent[(int) $row['Id']] = (int) $row['EventId'];
        }

        if ($occurrenceToEvent === []) {
            return [];
        }

        $summary = [];
        // One getGaps() call for every occurrence at once — a month of calendar must not
        // fan out into one query per event.
        foreach ($this->getGaps(array_keys($occurrenceToEvent)) as $occurrenceId => $gaps) {
            $eventId = $occurrenceToEvent[(int) $occurrenceId] ?? 0;
            if ($eventId === 0) {
                continue;
            }

            $summary[$eventId] ??= [
                'gapCount' => 0,
                'liveCount' => 0,
                'requiredCount' => 0,
                'staffed' => true,
                'occurrenceIds' => [],
            ];

            $summary[$eventId]['gapCount'] += $gaps['gapCount'];
            $summary[$eventId]['liveCount'] += $gaps['liveCount'];
            $summary[$eventId]['requiredCount'] += $gaps['requiredCount'];
            $summary[$eventId]['occurrenceIds'][] = (int) $occurrenceId;
        }

        foreach ($summary as $eventId => $row) {
            $summary[$eventId]['staffed'] = $row['gapCount'] === 0;
        }

        return $summary;
    }

    /**
     * Every assignment row of one occurrence, grouped by position id — what the staffing
     * view renders under each requirement card.
     *
     * @return array<int, VolunteerAssignment[]>
     */
    public function getAssignmentsByPosition(int $occurrenceId): array
    {
        $grouped = [];
        $rows = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId($occurrenceId)
            ->orderByPositionId()
            ->orderById()
            ->find();

        foreach ($rows as $assignment) {
            $grouped[(int) $assignment->getPositionId()][] = $assignment;
        }

        return $grouped;
    }

    // ── The eligible picker (§3.3.2, §2.17 rotation) ───────────────────────

    /**
     * Who may be assigned to this position on this occurrence.
     *
     * The set is **qualified ∩ (pool ∪ qualified-but-flagged)**: everyone actively
     * qualified is offered, and whether they are in a pool group is reported as
     * `inPool` rather than used as a filter. §5.5 is explicit that an out-of-pool
     * qualified person appears under a "Not in the pool" divider and is assignable with
     * the override — hiding them would make the override unreachable from the UI.
     *
     * Ordering is `lastServedDate ASC NULLS FIRST` — **the rotation** (§2.17). There is
     * no rotation table and no algorithm: the person who has served least recently is
     * simply offered first.
     *
     * `lastServedDate` is the latest occurrence date, up to today, on which the person holds
     * or held a live-or-completed assignment **anywhere in this ministry**, not just on this
     * position. The design says "last served date" without narrowing it; ministry-wide
     * is what UC1's "assignments rotate" means in practice — someone who ran the milk
     * station last Sunday should not be top of the espresso list this Sunday. The ORDER
     * counts future dates too, so scheduling four weeks ahead in one sitting rotates rather
     * than offering the same person every week; the date shown never lies in the future.
     *
     * `conflictPositionId` carries I7/D16: the person already holds ANOTHER position on
     * this occurrence. It is an annotation, never a filter and never an error — the UI
     * warns and proceeds (§5.5).
     *
     * @return array<int, array{personId: int, displayName: string, inPool: bool, lastServedDate: ?string, conflictPositionId: ?int, conflictPositionName: ?string}>
     */
    public function getEligiblePeople(VolunteerOccurrence $occurrence, VolunteerPosition $position, ?string $query = null): array
    {
        $schedule = $this->schedules->requireSchedule($occurrence);

        return $this->buildEligibleList($schedule, $position, (int) $occurrence->getId(), $query);
    }

    /**
     * The same picker for a schedule whose occurrences do not exist yet — the Generate
     * Occurrences dialog's "Fill by default with" field (2026-09-18). Same people, same
     * rotation order, same `inPool` annotation; only the double-duty annotation is absent,
     * because there is no occurrence to hold another position on.
     *
     * @return array<int, array{personId: int, displayName: string, inPool: bool, lastServedDate: ?string, conflictPositionId: ?int, conflictPositionName: ?string}>
     */
    public function getEligiblePeopleForSchedule(VolunteerSchedule $schedule, VolunteerPosition $position, ?string $query = null): array
    {
        return $this->buildEligibleList($schedule, $position, null, $query);
    }

    /**
     * The same list for a schedule that does not exist yet — the new-event dialog's "Fill by
     * default with" (D24), whose schedule is created with the events. The pool it annotates
     * is the position's team's, which is exactly what that schedule's would be.
     *
     * @return array<int, array{personId: int, displayName: string, inPool: bool, lastServedDate: ?string, conflictPositionId: ?int, conflictPositionName: ?string}>
     */
    public function getEligiblePeopleForPosition(VolunteerPosition $position, ?string $query = null): array
    {
        $unsaved = (new VolunteerSchedule())
            ->setMinistryId((int) $position->getMinistryId())
            ->setTeamId((int) $position->getTeamId());

        return $this->buildEligibleList($unsaved, $position, null, $query);
    }

    /**
     * One Generate run (D32): the dialog's defaults saved on the schedule, its occurrences
     * made, then every saved default assigned on the occurrences THIS run created. Saving and
     * generating are one transaction, so a refused default leaves nothing made; the
     * assignments come after, one by one, each allowed to fail on its own occurrence.
     *
     * `$requirements` null leaves the saved defaults as they are. `$actor` null is the daily
     * top-up.
     *
     * @param array<int, mixed>|null $requirements list of {positionId, defaults: [{personId, accepted?}]} (D35)
     *
     * @return array{created: int, existing: int, from: string, through: string, createdIds: int[], assigned: int, skipped: int, unqualified: int}
     *
     * @throws VolunteerException for a default that cannot be saved
     * @throws \RuntimeException  when the run would exceed the occurrence cap
     */
    public function generateWithDefaults(
        VolunteerSchedule $schedule,
        ?\DateTimeInterface $through,
        ?array $requirements,
        ?User $actor
    ): array {
        $con = Propel::getWriteConnection(VolunteerOccurrenceTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            if ($requirements !== null && $actor !== null) {
                $this->schedules->saveDefaults($schedule, $requirements, $actor);
            }
            $result = $this->schedules->generateOccurrences($schedule, $through);
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();

            throw $e;
        }

        return $result + $this->assignScheduleDefaults($schedule, $result['createdIds'], $actor);
    }

    /**
     * A new schedule makes its occurrences on Save (D33): created and generated up to the
     * scheduling horizon in one transaction, then the defaults its staffing needs carry are
     * assigned on them, as a Generate run assigns them. `generated` is null for a schedule
     * saved inactive, which makes none.
     *
     * @param array<string, mixed> $fields the schedule create payload (§3.3.2)
     *
     * @return array{schedule: VolunteerSchedule, generated: array{created: int, existing: int, from: string, through: string, createdIds: int[], assigned: int, skipped: int, unqualified: int}|null}
     *
     * @throws VolunteerException 403 when the actor may not create for the team
     * @throws \RuntimeException  when a §2.8 invariant fails or the run would exceed the cap
     */
    public function createScheduleWithOccurrences(VolunteerMinistry $ministry, array $fields, User $actor): array
    {
        $result = $this->schedules->createScheduleAndGenerate($ministry, $fields, $actor);
        $run = $result['generated'];

        return [
            'schedule' => $result['schedule'],
            'generated' => $run === null ? null : $run + $this->assignScheduleDefaults($result['schedule'], $run['createdIds'], $actor),
        ];
    }

    /**
     * Each position's saved defaults (D32, D35), in their order, on occurrences a run has just
     * created — never on older ones, so changing a default reassigns nobody. A person who no
     * longer holds an active qualification for the position leaves their slot open and is
     * counted `unqualified`; a refusal of the assignment rules on one occurrence (over,
     * cancelled, no room left, already assigned) is counted `skipped`. The people came from the
     * qualified list, so the out-of-pool override is carried as the Assign dialog carries it (I3).
     *
     * With an actor (Generate, a new schedule, Staff them) the assignments are theirs. Without one —
     * the daily top-up — whoever chose the default is the assigner and, for an accepted
     * default, the one recorded as answering on the volunteer's behalf.
     *
     * @param int[] $occurrenceIds
     *
     * @return array{assigned: int, skipped: int, unqualified: int}
     */
    public function assignScheduleDefaults(VolunteerSchedule $schedule, array $occurrenceIds, ?User $actor): array
    {
        $counts = ['assigned' => 0, 'skipped' => 0, 'unqualified' => 0];
        if ($occurrenceIds === []) {
            return $counts;
        }

        $needs = VolunteerRequirementQuery::create()
            ->filterByScheduleId((int) $schedule->getId())
            ->filterByOccurrenceId(null)
            ->orderByPositionId()
            ->find();
        $occurrences = null;

        foreach ($needs as $need) {
            $defaults = $this->schedules->defaultsOf($need);
            if ($defaults === []) {
                continue;
            }
            $occurrences ??= VolunteerOccurrenceQuery::create()
                ->filterById($occurrenceIds, Criteria::IN)
                ->orderByOccurrenceDate()
                ->find();
            $position = $this->requirePosition((int) $need->getPositionId());

            foreach ($defaults as $default) {
                $personId = (int) $default->getPersonId();

                if (!VolunteerScheduleService::holdsQualification($personId, (int) $position->getId())) {
                    $counts['unqualified'] += $occurrences->count();
                    $this->logger->warning('Volunteer default left open: the person is no longer qualified', [
                        'scheduleId' => $schedule->getId(),
                        'positionId' => $position->getId(),
                        'personId' => $personId,
                        'occurrences' => $occurrences->count(),
                    ]);
                    continue;
                }

                $setBy = $default->getSetByPersonId() === null ? null : (int) $default->getSetByPersonId();
                $opts = [
                    'allowOutsidePool' => true,
                    'status' => $default->getAccepted()
                        ? VolunteerAssignment::STATUS_ACCEPTED
                        : VolunteerAssignment::STATUS_PENDING,
                ];

                foreach ($occurrences as $occurrence) {
                    try {
                        $this->assertCapacityAvailable($occurrence, $position);
                        if ($actor !== null) {
                            $this->assign($occurrence, $position, $personId, $actor, $opts);
                        } else {
                            $this->place($occurrence, $position, $personId, $setBy ?? $personId, $opts + ['assignedBy' => $setBy]);
                        }
                        $counts['assigned']++;
                    } catch (VolunteerException $e) {
                        $counts['skipped']++;
                        $this->logger->info('Volunteer default assignment skipped', [
                            'occurrenceId' => $occurrence->getId(),
                            'positionId' => $position->getId(),
                            'personId' => $personId,
                            'reason' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * @return array<int, array{personId: int, displayName: string, inPool: bool, lastServedDate: ?string, conflictPositionId: ?int, conflictPositionName: ?string}>
     */
    private function buildEligibleList(VolunteerSchedule $schedule, VolunteerPosition $position, ?int $occurrenceId, ?string $query): array
    {
        $qualifiedIds = $this->qualifications->getQualifiedPersonIds((int) $position->getId());
        if ($qualifiedIds === []) {
            return [];
        }

        $poolIds = array_flip($this->ministries->getPoolPersonIds(
            (int) $schedule->getMinistryId(),
            $schedule->getTeamId() === null ? null : (int) $schedule->getTeamId()
        ));

        $served = $this->lastServedDates($qualifiedIds, (int) $schedule->getMinistryId());
        $lastServed = $served['past'];
        $rotation = $served['latest'];
        $conflicts = $occurrenceId === null
            ? []
            : $this->conflictingPositions($occurrenceId, $qualifiedIds, (int) $position->getId());
        // Already on this position for this occurrence: assigning them again is a 409 (I1).
        $alreadyAssigned = $occurrenceId === null ? [] : array_flip(array_map(intval(...), VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId($occurrenceId)
            ->filterByPositionId((int) $position->getId())
            ->filterByStatus(self::REUSABLE_STATUSES, Criteria::NOT_IN)
            ->select('PersonId')
            ->find()
            ->getData()));

        $needle = $query === null ? '' : mb_strtolower(trim($query));

        $people = [];
        foreach (PersonQuery::create()->filterById($qualifiedIds, Criteria::IN)->find() as $person) {
            /** @var Person $person */
            $personId = (int) $person->getId();
            $displayName = (string) $person->getFullName();

            if (isset($alreadyAssigned[$personId])) {
                continue;
            }
            if ($needle !== '' && !str_contains(mb_strtolower($displayName), $needle)) {
                continue;
            }

            $conflictPositionId = $conflicts[$personId] ?? null;

            $people[] = [
                'personId' => $personId,
                'displayName' => $displayName,
                'inPool' => isset($poolIds[$personId]),
                'lastServedDate' => $lastServed[$personId] ?? null,
                'conflictPositionId' => $conflictPositionId,
                'conflictPositionName' => $conflictPositionId === null ? null : $this->positionName($conflictPositionId),
            ];
        }

        // NULLS FIRST, then oldest date, then name so the order is stable when several
        // people have never served — which, on a brand-new ministry, is everyone. The
        // order uses future assignments as well (see above), the shown date does not.
        usort($people, static function (array $a, array $b) use ($rotation): int {
            $aDate = $rotation[$a['personId']] ?? null;
            $bDate = $rotation[$b['personId']] ?? null;
            if ($aDate === null && $bDate === null) {
                return strcasecmp($a['displayName'], $b['displayName']);
            }
            if ($aDate === null) {
                return -1;
            }
            if ($bDate === null) {
                return 1;
            }

            return $aDate <=> $bDate ?: strcasecmp($a['displayName'], $b['displayName']);
        });

        return $people;
    }

    // ── The member surface (§3.3.3, #9712) ─────────────────────────────────

    /**
     * "What is open that I could actually sign up for?" — `GET /me/opportunities`.
     *
     * The list is derived, never stored, and derived from the **same** `getGaps()`
     * every other surface uses (§2.11.3): an opportunity is one effective requirement
     * of one occurrence with `openCount > 0`. Everything else here is a filter that
     * makes the list honest, i.e. every row it returns is a row `selfSignup()` would
     * accept.
     *
     * **D19 removed the pool filter (I3).** Qualification is the whole eligibility test
     * on this surface now, on both sides: the list offers what `selfSignup()` accepts,
     * and `selfSignup()` accepts what the list offers. A person who is qualified but has
     * been taken out of the ministry's Group still sees, and can still take, the slot
     * their qualification says they may serve in. The filters that remain:
     *
     *   - the position is one I hold an **active** qualification for (I2), and is
     *     itself active — so the list is server-side eligibility, never the client's
     *     idea of it;
     *   - the occurrence is `scheduled` and not already over (I5);
     *   - I do not already hold that position on that occurrence (I1).
     *
     * Holding a *different* position on the same occurrence is **not** a filter
     * (D16/I7): the row stays, annotated with `alreadyServing`, and §5.6's warning is
     * what the screen does with it. Hiding it would quietly make double-duty
     * impossible from the member side, which is the opposite of the product decision.
     *
     * @return array<int, array{occurrenceId: int, positionId: int, positionName: ?string, ministryName: ?string, teamName: ?string, occurrenceDate: ?string, start: ?string, end: ?string, openCount: int, minCount: int, maxCount: ?int, liveCount: int, gapCount: int, alreadyServing: bool, alreadyServingPositionNames: string[]}>
     */
    public function listOpportunitiesForPerson(
        int $personId,
        \DateTimeInterface $from,
        \DateTimeInterface $to
    ): array {
        $positions = $this->activePositionsFor($personId);
        if ($positions === []) {
            return [];
        }

        $ministryIds = array_values(array_unique(array_map(
            static fn (VolunteerPosition $p): int => (int) $p->getMinistryId(),
            $positions
        )));

        $schedules = [];
        foreach (VolunteerScheduleQuery::create()->filterByMinistryId($ministryIds, Criteria::IN)->find() as $schedule) {
            $schedules[(int) $schedule->getId()] = $schedule;
        }
        if ($schedules === []) {
            return [];
        }

        $occurrences = VolunteerOccurrenceQuery::create()
            ->filterByScheduleId(array_keys($schedules), Criteria::IN)
            ->filterByOccurrenceDate($from->format('Y-m-d'), Criteria::GREATER_EQUAL)
            ->filterByOccurrenceDate($to->format('Y-m-d'), Criteria::LESS_EQUAL)
            ->filterByStatus(VolunteerOccurrence::STATUS_SCHEDULED)
            ->orderByOccurrenceDate()
            ->orderById()
            ->limit(VolunteerScheduleService::MAX_OCCURRENCE_LIST)
            ->find();

        $occurrenceRows = iterator_to_array($occurrences, false);
        if ($occurrenceRows === []) {
            return [];
        }

        $occurrenceIds = array_map(static fn (VolunteerOccurrence $o): int => (int) $o->getId(), $occurrenceRows);
        $gaps = $this->getGaps($occurrenceIds);

        // My live rows on every occurrence in the window, in one query: the I1 filter
        // and the D16 annotation both come out of it.
        $mine = [];
        foreach (
            VolunteerAssignmentQuery::create()
                ->filterByPersonId($personId)
                ->filterByOccurrenceId($occurrenceIds, Criteria::IN)
                ->filterByStatus(self::LIVE_STATUSES, Criteria::IN)
                ->find() as $assignment
        ) {
            $mine[(int) $assignment->getOccurrenceId()][(int) $assignment->getPositionId()] = true;
        }

        $now = DateTimeUtils::getToday();
        $opportunities = [];

        foreach ($occurrenceRows as $occurrence) {
            $occurrenceId = (int) $occurrence->getId();
            $schedule = $schedules[(int) $occurrence->getScheduleId()] ?? null;
            if ($schedule === null) {
                continue;
            }

            // I5, the half a date filter cannot express: today's occurrence may
            // already be over.
            $window = $this->schedules->resolveOccurrenceWindow($occurrence);
            if (($window['end'] ?? null) !== null && $window['end'] < $now) {
                continue;
            }

            $held = $mine[$occurrenceId] ?? [];

            foreach ($gaps[$occurrenceId]['requirements'] ?? [] as $positionId => $requirement) {
                $positionId = (int) $positionId;

                if (!isset($positions[$positionId]) || $requirement['openCount'] <= 0 || isset($held[$positionId])) {
                    continue;
                }

                // I4: a position is offered only by its own team's schedules (D18 —
                // every position and every schedule names a team).
                $positionTeamId = (int) $positions[$positionId]->getTeamId();
                $scheduleTeamId = (int) $schedule->getTeamId();
                if ($positionTeamId !== $scheduleTeamId) {
                    continue;
                }

                $alsoHere = array_values(array_map(
                    fn (int $otherPositionId): string => (string) $this->positionName($otherPositionId),
                    array_keys($held)
                ));

                $opportunities[] = [
                    'occurrenceId' => $occurrenceId,
                    'positionId' => $positionId,
                    'positionName' => $requirement['positionName'],
                    'ministryName' => $this->ministryName((int) $schedule->getMinistryId()),
                    'teamName' => $this->teamName($scheduleTeamId),
                    'occurrenceDate' => $occurrence->getOccurrenceDate('Y-m-d'),
                    'start' => $window['start'] === null ? null : $window['start']->format('Y-m-d H:i:s'),
                    'end' => $window['end'] === null ? null : $window['end']->format('Y-m-d H:i:s'),
                    'openCount' => (int) $requirement['openCount'],
                    'minCount' => (int) $requirement['minCount'],
                    'maxCount' => $requirement['maxCount'],
                    'liveCount' => (int) $requirement['liveCount'],
                    'gapCount' => (int) $requirement['gapCount'],
                    // D16/I7 — an annotation the card warns on, never a filter.
                    'alreadyServing' => $alsoHere !== [],
                    'alreadyServingPositionNames' => $alsoHere,
                ];
            }
        }

        // Soonest first: S6 is "what needs me next", not a catalogue.
        usort($opportunities, static fn (array $a, array $b): int => [$a['start'] ?? '', $a['positionName'] ?? '']
            <=> [$b['start'] ?? '', $b['positionName'] ?? '']);

        return $opportunities;
    }

    /**
     * Who this volunteer may offer as their substitute — the S5 picker (§5.6, CR1).
     *
     * A thin, deliberately *narrower* view of `getEligiblePeople()`: the same
     * qualified-and-annotated list, minus the volunteer themselves and minus anyone
     * who already holds this position on this occurrence. Those are exactly the two
     * cases `proposeSubstitute()` refuses, so the picker cannot offer a name the
     * server will then reject — which is the whole reason it is a separate endpoint
     * rather than the coordinator's `/eligible`.
     *
     * Out-of-pool qualified people are kept (`inPool` says which): `proposeSubstitute()`
     * does not apply I3, so they genuinely are proposable.
     *
     * @return array<int, array{personId: int, displayName: string, inPool: bool, lastServedDate: ?string, conflictPositionId: ?int, conflictPositionName: ?string}>
     */
    public function getSubstituteCandidates(VolunteerAssignment $assignment, ?string $query = null): array
    {
        $occurrence = $this->requireOccurrence($assignment);
        $position = $this->requirePosition((int) $assignment->getPositionId());

        $taken = [(int) $assignment->getPersonId() => true];
        foreach (
            VolunteerAssignmentQuery::create()
                ->filterByOccurrenceId((int) $occurrence->getId())
                ->filterByPositionId((int) $position->getId())
                ->filterByStatus(self::LIVE_STATUSES, Criteria::IN)
                ->select(['PersonId'])
                ->find() as $personId
        ) {
            $taken[(int) $personId] = true;
        }

        return array_values(array_filter(
            $this->getEligiblePeople($occurrence, $position, $query),
            static fn (array $person): bool => !isset($taken[$person['personId']])
        ));
    }

    /**
     * Every ACTIVE position this person holds an ACTIVE qualification for, keyed by id.
     *
     * @return array<int, VolunteerPosition>
     */
    private function activePositionsFor(int $personId): array
    {
        $positionIds = [];
        foreach ($this->qualifications->listQualificationsForPerson($personId) as $qualification) {
            if ($qualification->getActive()) {
                $positionIds[(int) $qualification->getPositionId()] = true;
            }
        }
        if ($positionIds === []) {
            return [];
        }

        $positions = [];
        foreach (
            VolunteerPositionQuery::create()
                ->filterById(array_keys($positionIds), Criteria::IN)
                ->filterByActive(true)
                // A position its team leader or coordinator fills is never an
                // opportunity, however qualified the member is (2026-09-18).
                ->filterBySelfAssignable(true)
                ->find() as $position
        ) {
            $positions[(int) $position->getId()] = $position;
        }

        return $positions;
    }

    private function ministryName(int $ministryId): ?string
    {
        $ministry = VolunteerMinistryQuery::create()->findPk($ministryId);

        return $ministry === null ? null : (string) $ministry->getName();
    }

    private function teamName(int $teamId): ?string
    {
        $team = VolunteerTeamQuery::create()->findPk($teamId);

        return $team === null ? null : (string) $team->getName();
    }

    // ── Completion (§2.11.1) ───────────────────────────────────────────────

    /**
     * Move `pending`/`accepted` assignments to `completed` once their occurrence has
     * ended. Called from the timer job (#9710 wires it); safe to run repeatedly.
     *
     * "Never blocks on attendance" (§2.11.1): when the occurrence is linked and the
     * person has an `event_attend` check-in, completion is recorded knowing that;
     * otherwise it is recorded anyway. V2 writes nothing to `event_attend` (E10).
     *
     * @return int rows completed
     */
    public function markCompleted(\DateTimeInterface $upTo): int
    {
        $completed = 0;

        $candidates = VolunteerAssignmentQuery::create()
            ->filterByStatus(self::LIVE_STATUSES, Criteria::IN)
            ->find();

        $occurrenceIds = [];
        foreach ($candidates as $assignment) {
            $occurrenceIds[(int) $assignment->getOccurrenceId()] = true;
        }
        $occurrences = [];
        if ($occurrenceIds !== []) {
            foreach (VolunteerOccurrenceQuery::create()->filterById(array_keys($occurrenceIds), Criteria::IN)->find() as $occurrence) {
                $occurrences[(int) $occurrence->getId()] = $occurrence;
            }
        }

        foreach ($candidates as $assignment) {
            $occurrence = $occurrences[(int) $assignment->getOccurrenceId()] ?? null;
            if ($occurrence === null || $occurrence->getStatus() === VolunteerOccurrence::STATUS_CANCELLED) {
                continue;
            }

            $end = $this->occurrenceEnd($occurrence);
            if ($end === null || $end > $upTo) {
                continue;
            }

            $assignment->setStatus(VolunteerAssignment::STATUS_COMPLETED);
            $assignment->save();
            $this->notifications->cancelPendingFor((int) $assignment->getId());
            $completed++;
        }

        if ($completed > 0) {
            $this->logger->info('Volunteer assignments completed', [
                'count' => $completed,
                'upTo' => $upTo->format('Y-m-d H:i:s'),
            ]);
        }

        return $completed;
    }

    /**
     * Read-only attendance beside the roster (UC4, E10). Null once the anchored event
     * was deleted — there is no event to have checked in to.
     *
     * @param int[] $personIds
     *
     * @return array<int, string> person id → checked_in | checked_out | not_checked_in
     */
    public function getAttendance(VolunteerOccurrence $occurrence, array $personIds): array
    {
        $eventId = $occurrence->getEventId();
        if ($eventId === null || $personIds === []) {
            return [];
        }

        $attendance = [];
        foreach ($personIds as $personId) {
            $attendance[(int) $personId] = 'not_checked_in';
        }

        $rows = EventAttendQuery::create()
            ->filterByEventId((int) $eventId)
            ->filterByPersonId($personIds, Criteria::IN)
            ->find();

        foreach ($rows as $row) {
            $personId = (int) $row->getPersonId();
            if ($row->getCheckoutDate() !== null) {
                $attendance[$personId] = 'checked_out';
            } elseif ($row->getCheckinDate() !== null) {
                $attendance[$personId] = 'checked_in';
            }
        }

        return $attendance;
    }

    // ── Reads used by the routes ───────────────────────────────────────────

    /**
     * The append-only response history of one assignment, oldest first — what
     * `GET /assignments/{id}` returns so idempotency can be asserted (§6.6).
     *
     * @return VolunteerResponse[]
     */
    public function getResponses(int $assignmentId): array
    {
        return iterator_to_array(
            VolunteerResponseQuery::create()
                ->filterByAssignmentId($assignmentId)
                ->orderByResponseDate()
                ->orderById()
                ->find(),
            false
        );
    }

    /**
     * @return VolunteerSwap[]
     */
    public function getSwapsForAssignment(int $assignmentId): array
    {
        return iterator_to_array(
            VolunteerSwapQuery::create()
                ->filterByAssignmentId($assignmentId)
                ->orderById()
                ->find(),
            false
        );
    }

    /**
     * The swap queue, scoped to occurrences the caller may manage.
     *
     * Scoping happens in the QUERY (§4.4): the occurrence ids the caller can see are
     * resolved first and an empty allow-list short-circuits, rather than filtering
     * hydrated rows in PHP.
     *
     * @param int[] $occurrenceIds
     *
     * @return VolunteerSwap[]
     */
    public function listSwaps(array $occurrenceIds, ?string $status = null): array
    {
        if ($occurrenceIds === []) {
            return [];
        }

        $assignmentIds = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId($occurrenceIds, Criteria::IN)
            ->select(['Id'])
            ->find()
            ->toArray();

        if ($assignmentIds === []) {
            return [];
        }

        $query = VolunteerSwapQuery::create()
            ->filterByAssignmentId(array_map(intval(...), $assignmentIds), Criteria::IN);

        if ($status !== null && $status !== '') {
            $query->filterByStatus($status);
        }

        return iterator_to_array($query->orderById(Criteria::DESC)->find(), false);
    }

    /**
     * A person's own assignments, newest-first by occurrence date — `GET /me/assignments`.
     *
     * @return VolunteerAssignment[]
     */
    public function listAssignmentsForPerson(
        int $personId,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
        bool $includePast = false
    ): array {
        $query = VolunteerAssignmentQuery::create()
            ->filterByPersonId($personId)
            ->useOccurrenceQuery();

        if ($from !== null) {
            $query->filterByOccurrenceDate($from->format('Y-m-d'), Criteria::GREATER_EQUAL);
        } elseif (!$includePast) {
            $query->filterByOccurrenceDate(DateTimeUtils::getTodayDate(), Criteria::GREATER_EQUAL);
        }
        if ($to !== null) {
            $query->filterByOccurrenceDate($to->format('Y-m-d'), Criteria::LESS_EQUAL);
        }

        return iterator_to_array($query->endUse()->orderById()->find(), false);
    }

    /** Can this person still answer for this assignment? Drives the member UI's buttons. */
    public function canRespond(VolunteerAssignment $assignment): bool
    {
        if (!in_array($assignment->getStatus(), self::LIVE_STATUSES, true)) {
            return false;
        }

        $occurrence = VolunteerOccurrenceQuery::create()->findPk((int) $assignment->getOccurrenceId());
        if ($occurrence === null || $occurrence->getStatus() === VolunteerOccurrence::STATUS_CANCELLED) {
            return false;
        }

        $end = $this->occurrenceEnd($occurrence);

        return $end === null || $end >= DateTimeUtils::getToday();
    }

    public function canProposeSubstitute(VolunteerAssignment $assignment): bool
    {
        if (!$this->canRespond($assignment)) {
            return false;
        }

        return VolunteerSwapQuery::create()
            ->filterByAssignmentId((int) $assignment->getId())
            ->filterByStatus(VolunteerSwap::STATUS_PROPOSED)
            ->count() === 0;
    }

    // ── Internals ──────────────────────────────────────────────────────────

    /**
     * Append one row to the append-only history (§2.12). Never updates, never deletes.
     */
    private function appendResponse(
        VolunteerAssignment $assignment,
        int $personId,
        string $response,
        string $channel,
        ?string $comment,
        mixed $connection = null
    ): VolunteerResponse {
        $row = new VolunteerResponse();
        $row->setAssignmentId((int) $assignment->getId());
        $row->setPersonId($personId);
        $row->setResponse($response);
        $row->setResponseDate(DateTimeUtils::getToday());
        $row->setChannel($channel);
        $row->setComment($this->normalizeNote($comment));
        $row->save($connection);

        return $row;
    }

    /**
     * A slot has just opened. Alert the coordinators about the gap, and — only when the
     * volunteer declined it themselves — about the decline as well (§3.6).
     */
    private function notifyGapOpened(VolunteerAssignment $assignment, bool $includeDeclineAlert): void
    {
        $occurrence = VolunteerOccurrenceQuery::create()->findPk((int) $assignment->getOccurrenceId());
        if ($occurrence === null) {
            return;
        }

        $schedule = VolunteerScheduleQuery::create()->findPk((int) $occurrence->getScheduleId());
        if ($schedule === null) {
            return;
        }

        $coordinators = $this->coordinatorsFor($schedule);
        if ($coordinators === []) {
            return;
        }

        if ($includeDeclineAlert) {
            $this->notifications->enqueueDeclineAlert($assignment, $coordinators);
        }

        // Only alert about a gap that genuinely exists now — a position with a spare
        // volunteer already on it is not short just because one person dropped out.
        $summary = $this->getGaps([(int) $occurrence->getId()]);
        $gapCount = $summary[(int) $occurrence->getId()]['gapCount'] ?? 0;
        if ($gapCount > 0) {
            $this->notifications->enqueueGapAlert((int) $occurrence->getId(), $coordinators);
        }
    }

    /** @return int[] */
    private function coordinatorsFor(VolunteerSchedule $schedule): array
    {
        return $this->authz->getCoordinatorPersonIds(
            (int) $schedule->getMinistryId(),
            $schedule->getTeamId() === null ? null : (int) $schedule->getTeamId()
        );
    }

    /**
     * §2.11.1's transition table, and nothing else. An illegal move is a `409` carrying
     * the CURRENT status as a field, so a client can re-render the row without parsing
     * the sentence.
     *
     * @throws VolunteerException
     */
    private function assertTransitionAllowed(VolunteerAssignment $assignment, string $to): void
    {
        $from = (string) $assignment->getStatus();

        $legal = match ($from) {
            VolunteerAssignment::STATUS_PENDING => [
                VolunteerAssignment::STATUS_ACCEPTED,
                VolunteerAssignment::STATUS_DECLINED,
                VolunteerAssignment::STATUS_CANCELLED,
                VolunteerAssignment::STATUS_COMPLETED,
            ],
            VolunteerAssignment::STATUS_ACCEPTED => [
                VolunteerAssignment::STATUS_DECLINED,
                VolunteerAssignment::STATUS_CANCELLED,
                VolunteerAssignment::STATUS_SUBSTITUTED,
                VolunteerAssignment::STATUS_COMPLETED,
            ],
            // declined, cancelled, substituted and completed are terminal. A person can
            // be put back on the roster, but that is assign()'s I8 row reuse, not a
            // transition — and it resets the row rather than editing its state.
            default => [],
        };

        if (!in_array($to, $legal, true)) {
            throw VolunteerException::conflict(sprintf(
                /* translators: %1$s is the current assignment status, %2$s the requested one */
                gettext('This assignment is %1$s and cannot be changed to %2$s'),
                $from,
                $to
            ))->withExtra(['currentStatus' => $from, 'requestedStatus' => $to]);
        }
    }

    /**
     * I6: once an occurrence's end has passed the only write allowed is completion.
     *
     * @throws VolunteerException
     */
    private function assertNotHistorical(VolunteerAssignment $assignment): void
    {
        $occurrence = VolunteerOccurrenceQuery::create()->findPk((int) $assignment->getOccurrenceId());
        if ($occurrence === null) {
            return;
        }

        $end = $this->occurrenceEnd($occurrence);
        if ($end !== null && $end < DateTimeUtils::getToday()) {
            throw VolunteerException::conflict(gettext('This occurrence has already happened and its assignments can no longer be changed'))
                ->withExtra(['currentStatus' => $assignment->getStatus()]);
        }
    }

    /**
     * I5: a cancelled occurrence, or one that is already over, takes no new assignments.
     *
     * @throws VolunteerException
     */
    private function assertOccurrenceAssignable(VolunteerOccurrence $occurrence): void
    {
        if ($occurrence->getStatus() === VolunteerOccurrence::STATUS_CANCELLED) {
            throw VolunteerException::conflict(gettext('This occurrence has been canceled'));
        }

        $end = $this->occurrenceEnd($occurrence);
        if ($end !== null && $end < DateTimeUtils::getToday()) {
            throw VolunteerException::conflict(gettext('This occurrence has already happened'));
        }
    }

    /**
     * I4: the position must belong to the occurrence's schedule's ministry AND to the
     * team the schedule names. D18 made both sides `NOT NULL`, so this is now one
     * plain comparison rather than three cases — and there is no longer a position
     * that quietly belongs to every team at once.
     *
     * @throws VolunteerException
     */
    private function assertPositionBelongsToSchedule(VolunteerPosition $position, VolunteerSchedule $schedule): void
    {
        if ((int) $position->getMinistryId() !== (int) $schedule->getMinistryId()) {
            throw VolunteerException::invalid(gettext('That position belongs to a different ministry'));
        }

        if ((int) $position->getTeamId() !== (int) $schedule->getTeamId()) {
            throw VolunteerException::invalid(gettext('That position belongs to a different team'));
        }
    }

    /**
     * I2: an ACTIVE qualification at assign time. A revoked qualification blocks a NEW
     * assignment and leaves existing rows untouched (§2.7) — history stays valid because
     * the assignment references the person and the position, never the qualification row.
     *
     * @throws VolunteerException
     */
    private function assertQualified(int $personId, VolunteerPosition $position): void
    {
        $qualification = $this->qualifications->findQualification($personId, (int) $position->getId());

        if ($qualification === null || !$qualification->getActive()) {
            throw VolunteerException::forbidden(gettext('That person is not qualified for this position'));
        }
    }

    /** @throws VolunteerException */
    private function assertPersonExists(int $personId): void
    {
        if (PersonQuery::create()->findPk($personId) === null) {
            throw VolunteerException::notFound(gettext('Person not found'));
        }
    }

    /**
     * The self-signup capacity check (§3.3.3): `409` when the requirement is already at
     * `MaxCount`. Re-validated server-side at signup time whatever the UI offered.
     *
     * @throws VolunteerException
     */
    private function assertCapacityAvailable(VolunteerOccurrence $occurrence, VolunteerPosition $position): void
    {
        $summary = $this->getGaps([(int) $occurrence->getId()]);
        $requirement = $summary[(int) $occurrence->getId()]['requirements'][(int) $position->getId()] ?? null;

        if ($requirement === null) {
            throw VolunteerException::conflict(gettext('That position is not being staffed on this occurrence'));
        }

        if ($requirement['openCount'] <= 0) {
            throw VolunteerException::conflict(gettext('That position is already fully staffed'));
        }
    }

    /** One indexed row lookup against the ministry's pool Group (D19). */
    private function isInPool(int $personId, VolunteerSchedule $schedule): bool
    {
        return $this->ministries->isInPool((int) $schedule->getMinistryId(), $personId);
    }

    /**
     * Which effective requirement this assignment fills. The caller may name one, but it
     * must be for this position and this occurrence; otherwise the merge decides, which
     * is what makes `requirementId` optional on the API.
     */
    private function resolveRequirementId(VolunteerOccurrence $occurrence, VolunteerPosition $position, ?int $requested): ?int
    {
        $effective = $this->schedules->getEffectiveRequirements((int) $occurrence->getId());
        /** @var ?VolunteerRequirement $requirement */
        $requirement = $effective[(int) $position->getId()] ?? null;

        if ($requested !== null && $requirement !== null && (int) $requirement->getId() === $requested) {
            return $requested;
        }

        return $requirement === null ? null : (int) $requirement->getId();
    }

    /**
     * The last (or next) date each of these people is on the ministry's roster.
     *
     * One query, not one per person: the picker is opened with 15–200 qualified people
     * behind it and must not fan out.
     *
     * @param int[] $personIds
     *
     * @return array{latest: array<int, string>, past: array<int, string>} person id → `Y-m-d`:
     *         the latest date of all (the rotation order) and the latest up to today (shown)
     */
    private function lastServedDates(array $personIds, int $ministryId): array
    {
        if ($personIds === []) {
            return ['latest' => [], 'past' => []];
        }

        $occurrenceIds = $this->ministryOccurrenceIds($ministryId);
        if ($occurrenceIds === []) {
            return ['latest' => [], 'past' => []];
        }

        $today = (new \DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone()))->format('Y-m-d');
        $dates = [];
        $pastDates = [];
        $occurrenceDates = [];
        foreach (
            VolunteerOccurrenceQuery::create()
                ->filterById($occurrenceIds, Criteria::IN)
                ->select(['Id', 'OccurrenceDate'])
                ->find() as $row
        ) {
            $raw = $row['OccurrenceDate'];
            $occurrenceDates[(int) $row['Id']] = $raw instanceof \DateTimeInterface
                ? $raw->format('Y-m-d')
                : substr((string) $raw, 0, 10);
        }

        $rows = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId($occurrenceIds, Criteria::IN)
            ->filterByPersonId($personIds, Criteria::IN)
            ->filterByStatus(self::SERVED_STATUSES, Criteria::IN)
            ->select(['PersonId', 'OccurrenceId'])
            ->find();

        foreach ($rows as $row) {
            $personId = (int) $row['PersonId'];
            $date = $occurrenceDates[(int) $row['OccurrenceId']] ?? null;
            if ($date === null) {
                continue;
            }
            if (!isset($dates[$personId]) || $date > $dates[$personId]) {
                $dates[$personId] = $date;
            }
            if ($date <= $today && (!isset($pastDates[$personId]) || $date > $pastDates[$personId])) {
                $pastDates[$personId] = $date;
            }
        }

        return ['latest' => $dates, 'past' => $pastDates];
    }

    /**
     * I7/D16: which OTHER position each of these people already holds on this
     * occurrence. Reported so the UI can warn; never used to filter or block.
     *
     * @param int[] $personIds
     *
     * @return array<int, int> person id → the other position id
     */
    private function conflictingPositions(int $occurrenceId, array $personIds, int $excludePositionId): array
    {
        if ($personIds === []) {
            return [];
        }

        $conflicts = [];
        $rows = VolunteerAssignmentQuery::create()
            ->filterByOccurrenceId($occurrenceId)
            ->filterByPersonId($personIds, Criteria::IN)
            ->filterByStatus(self::LIVE_STATUSES, Criteria::IN)
            ->select(['PersonId', 'PositionId'])
            ->find();

        foreach ($rows as $row) {
            $positionId = (int) $row['PositionId'];
            if ($positionId === $excludePositionId) {
                continue;
            }
            $conflicts[(int) $row['PersonId']] ??= $positionId;
        }

        return $conflicts;
    }

    /** @return int[] */
    private function ministryOccurrenceIds(int $ministryId): array
    {
        $scheduleIds = array_map(intval(...), VolunteerScheduleQuery::create()
            ->filterByMinistryId($ministryId)
            ->select(['Id'])
            ->find()
            ->toArray());
        if ($scheduleIds === []) {
            return [];
        }

        return array_map(intval(...), VolunteerOccurrenceQuery::create()
            ->filterByScheduleId($scheduleIds, Criteria::IN)
            ->select(['Id'])
            ->find()
            ->toArray());
    }

    /**
     * The occurrence's real end, through the ONE method allowed to decide it
     * (`VolunteerScheduleService::resolveOccurrenceWindow()`, §3.4). Null when the
     * anchored event was deleted, in which case nothing here treats it as past.
     */
    private function occurrenceEnd(VolunteerOccurrence $occurrence): ?\DateTimeInterface
    {
        $window = $this->schedules->resolveOccurrenceWindow($occurrence);

        return $window['end'] ?? null;
    }

    private function positionName(int $positionId): ?string
    {
        $position = VolunteerPositionQuery::create()->findPk($positionId);

        return $position === null ? null : (string) $position->getName();
    }

    /** @throws VolunteerException */
    private function requireOccurrence(VolunteerAssignment $assignment): VolunteerOccurrence
    {
        $occurrence = VolunteerOccurrenceQuery::create()->findPk((int) $assignment->getOccurrenceId());
        if ($occurrence === null) {
            throw VolunteerException::notFound(gettext('Occurrence not found'));
        }

        return $occurrence;
    }

    /** @throws VolunteerException */
    private function requirePosition(int $positionId): VolunteerPosition
    {
        $position = VolunteerPositionQuery::create()->findPk($positionId);
        if ($position === null) {
            throw VolunteerException::notFound(gettext('Position not found'));
        }

        return $position;
    }

    /** @throws VolunteerException */
    private function requireSwapAssignment(VolunteerSwap $swap): VolunteerAssignment
    {
        $assignment = VolunteerAssignmentQuery::create()->findPk((int) $swap->getAssignmentId());
        if ($assignment === null) {
            throw VolunteerException::notFound(gettext('Assignment not found'));
        }

        return $assignment;
    }

    /** @throws VolunteerException */
    private function assertCanDecideSwap(VolunteerSwap $swap, VolunteerAssignment $assignment, User $actor): void
    {
        if (!$this->authz->canDecideSwapFor($actor, $assignment)) {
            throw VolunteerException::forbidden(gettext('Not authorized for this substitution request'));
        }

        if ($swap->getStatus() !== VolunteerSwap::STATUS_PROPOSED) {
            throw VolunteerException::conflict(gettext('This substitution request has already been decided'))
                ->withExtra(['currentStatus' => $swap->getStatus()]);
        }
    }

    private function normalizeNote(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, 255);
    }
}
