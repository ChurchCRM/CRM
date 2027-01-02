<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\EmailLogQuery;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\TimelineEvent;
use ChurchCRM\model\ChurchCRM\TimelineEventQuery;
use ChurchCRM\model\ChurchCRM\User;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;

class TimelineService
{
    private readonly User $currentUser;

    public function __construct()
    {
        $this->currentUser = AuthenticationManager::getCurrentUser();
    }

    /**
     * Records an append-only timeline audit event.
     *
     * @param array<string, mixed>|null $payload
     */
    public static function record(
        string $type,
        int $actorId,
        string $text,
        ?int $personId = null,
        ?int $familyId = null,
        bool $restricted = false,
        ?array $payload = null,
        ?\DateTimeInterface $occurredAt = null,
        ?ConnectionInterface $con = null,
    ): TimelineEvent {
        $event = new TimelineEvent();
        if ($personId !== null && $personId > 0) {
            $event->setPerId($personId);
        }
        if ($familyId !== null && $familyId > 0) {
            $event->setFamId($familyId);
        }
        $event->setType($type);
        $event->setActorId($actorId);
        $event->setRestricted($restricted);
        $event->setText($text);
        if ($payload !== null) {
            $event->setPayload(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        $event->setOccurredAt($occurredAt ?? new \DateTimeImmutable());
        $event->save($con);

        return $event;
    }

    /**
     * Records a system timeline event whose English sentence and values are
     * stored as JSON and translated in each reader's language.
     *
     * @param list<string|list<string>> $values
     * @param array<string, mixed>|null $payload
     */
    public static function recordSystem(
        string $type,
        int $actorId,
        string $sentence,
        array $values = [],
        ?int $personId = null,
        ?int $familyId = null,
        bool $restricted = false,
        ?array $payload = null,
        ?\DateTimeInterface $occurredAt = null,
        ?ConnectionInterface $con = null,
    ): TimelineEvent {
        $event = new TimelineEvent();
        if ($personId !== null && $personId > 0) {
            $event->setPerId($personId);
        }
        if ($familyId !== null && $familyId > 0) {
            $event->setFamId($familyId);
        }
        $event->setType($type);
        $event->setActorId($actorId);
        $event->setRestricted($restricted);
        $event->setSystemText($sentence, ...$values);
        if ($payload !== null) {
            $event->setPayload(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        $event->setOccurredAt($occurredAt ?? new \DateTimeImmutable());
        $event->save($con);

        return $event;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getForFamily(int $familyID): array
    {
        $timeline = array_merge(
            $this->notesForFamily($familyID),
            $this->timelineEventsForFamily($familyID)
        );

        return $this->sortTimeline($timeline);
    }

    private function mayReadAttendance(int $personID): bool
    {
        $person = PersonQuery::create()->findPk($personID);

        return $person !== null && $this->currentUser->canReadAttendance($personID, (int) $person->getFamId());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function eventsForPerson(int $personID): array
    {
        $timeline = [];
        if (!$this->mayReadAttendance($personID)) {
            return $timeline;
        }
        $eventsByPerson = EventAttendQuery::create()->findByPersonId($personID);
        foreach ($eventsByPerson as $personEvent) {
            $event = $personEvent->getEvent();
            if ($event === null) {
                continue;
            }

            // Strip Quill empty markup ("<p><br /></p>") and any HTML so the
            // description renders cleanly in the timeline.
            $descText = trim(strip_tags((string) $event->getDesc()));

            $item = $this->createTimeLineItem(
                (string) $event->getId(),
                'cal',
                $event->getStart('Y-m-d H:i:s') ?: '',
                $event->getStart('Y') ?: '',
                $event->getTitle() ?: gettext('Event'),
                $event->getViewURI(),
                $descText,
                '',
                ''
            );
            $timeline[$item['key']] = $item;
        }

        return $timeline;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function notesForPerson(int $personID): array
    {
        $timeline = [];

        foreach (NoteQuery::create()->filterByPerId($personID)->find() as $dbNote) {
            $item = $this->noteToTimelineItem($dbNote);
            if ($item !== null) {
                $timeline[$item['key']] = $item;
            }
        }

        return $timeline;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function notesForFamily(int $familyID): array
    {
        $timeline = [];

        foreach (NoteQuery::create()->findByFamId($familyID) as $dbNote) {
            $item = $this->noteToTimelineItem($dbNote);
            if ($item !== null) {
                $timeline[$item['key']] = $item;
            }
        }

        return $timeline;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function timelineEventsForPerson(int $personID): array
    {
        $timeline = [];

        foreach (TimelineEventQuery::create()->filterByPerId($personID)->find() as $event) {
            $item = $this->eventToTimelineItem($event);
            if ($item !== null) {
                $timeline[$item['key']] = $item;
            }
        }

        return $timeline;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function timelineEventsForFamily(int $familyID): array
    {
        $timeline = [];

        foreach (TimelineEventQuery::create()->filterByFamId($familyID)->find() as $event) {
            $item = $this->eventToTimelineItem($event);
            if ($item !== null) {
                $timeline[$item['key']] = $item;
            }
        }

        return $timeline;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sortTimeline(array $timeline): array
    {
        krsort($timeline);

        $sortedTimeline = [];
        foreach ($timeline as $item) {
            $sortedTimeline[] = $item;
        }

        return $sortedTimeline;
    }

    public function getNotesForPerson(int $personID): array
    {
        $timeline = $this->notesForPerson($personID);

        return $this->sortTimeline($timeline);
    }

    public function getForPerson(int $personID): array
    {
        $timeline = array_merge(
            $this->notesForPerson($personID),
            $this->timelineEventsForPerson($personID),
            $this->eventsForPerson($personID),
            $this->emailsForPerson($personID)
        );

        return $this->sortTimeline($timeline);
    }

    /**
     * Email history rows (email_log_eml) as timeline items, category "email".
     *
     * @return array<string, array<string, mixed>>
     */
    private function emailsForPerson(int $personID): array
    {
        $timeline = [];
        $rows = EmailLogQuery::create()
            ->filterByPerId($personID)
            ->orderByDateSent(Criteria::DESC)
            ->limit(200)
            ->find();
        $senderIds = [];
        foreach ($rows as $row) {
            if ($row->getUsrId() !== null) {
                $senderIds[(int) $row->getUsrId()] = true;
            }
        }
        $senderNames = [];
        if ($senderIds !== []) {
            foreach (PersonQuery::create()->filterById(array_keys($senderIds), Criteria::IN)->find() as $sender) {
                $senderNames[(int) $sender->getId()] = $sender->getFullName();
            }
        }
        foreach ($rows as $row) {
            $label = EmailLogService::kindLabel((string) $row->getKind());
            $status = (string) $row->getStatus();
            $header = match ($status) {
                EmailLogService::STATUS_SENT => sprintf('%s: %s', $label, $row->getSubject()),
                EmailLogService::STATUS_QUEUED, EmailLogService::STATUS_SENDING => sprintf(gettext('%s queued: %s'), $label, $row->getSubject()),
                default => sprintf(gettext('%s not sent (%s): %s'), $label, $status, $row->getSubject()),
            };
            $item = $this->createTimeLineItem(
                'email-' . $row->getId(),
                'email',
                (string) $row->getDateSent('Y-m-d H:i:s'),
                (string) $row->getDateSent('Y'),
                $header,
                '',
                '',
                '',
                ''
            );
            $item['emailLogId'] = (int) $row->getId();
            $item['emailStatus'] = $status;
            $item['emailSentBy'] = $row->getUsrId() === null
                ? null
                : ($senderNames[(int) $row->getUsrId()] ?? null);
            $timeline[$item['key']] = $item;
        }

        return $timeline;
    }

    /**
     * A user note row as a timeline item, or null when this user may not see it.
     * There is no placeholder: a hidden note is absent.
     *
     * @return array<string, mixed>|null
     */
    public function noteToTimelineItem(Note $dbNote): ?array
    {
        if (!$dbNote->isVisibleTo($this->currentUser)) {
            return null;
        }

        NoteService::recordRead($dbNote, $this->currentUser);

        $byline = gettext('by') . ' ' . $this->resolveName($dbNote->getEnteredBy());
        if ($dbNote->getDisplayEditedBy() !== $dbNote->getEnteredBy()) {
            $byline .= ' (' . gettext('Last edited') . ': ' . $this->resolveName($dbNote->getDisplayEditedBy()) . ')';
        }
        $editLink   = $dbNote->canBeEditedBy($this->currentUser) ? $dbNote->getEditLink() : '';
        $deleteLink = $dbNote->canBeDeletedBy($this->currentUser) ? 'api-delete-note-' . $dbNote->getId() : '';

        $item = $this->createTimeLineItem(
            (string) $dbNote->getId(),
            $dbNote->getType() ?: 'note',
            $dbNote->getDisplayEditedDate(),
            $dbNote->getDisplayEditedDate('Y'),
            $byline,
            '',
            $dbNote->getDisplayText(),
            $editLink,
            $deleteLink,
        );

        // Override key to use 24-hour format so krsort orders notes and events correctly
        $item['key'] = $dbNote->getDisplayEditedDate('Y-m-d H:i:s') . '-' . $dbNote->getId();

        if ($dbNote->isPrivate()) {
            $item['isPrivate'] = true;
        }

        // "Read more" needs the id even when the viewer has no delete link
        $item['noteId'] = $dbNote->getId();

        return $item;
    }

    /**
     * A timeline audit event as a timeline item, or null when this user may not see it.
     *
     * @return array<string, mixed>|null
     */
    public function eventToTimelineItem(TimelineEvent $event): ?array
    {
        if (!$event->isVisibleTo($this->currentUser)) {
            return null;
        }

        self::recordRestrictedRead($event, $this->currentUser);

        $byline = gettext('by') . ' ' . $this->resolveName((int) $event->getActorId());
        $item = $this->createTimeLineItem(
            'event-' . $event->getId(),
            (string) $event->getType(),
            (string) $event->getOccurredAt('Y-m-d h:i:s'),
            (string) $event->getOccurredAt('Y'),
            $byline,
            '',
            $event->getDisplayText(),
        );

        $item['key'] = $event->getOccurredAt('Y-m-d H:i:s') . '-event-' . $event->getId();

        if ($event->isRestricted()) {
            $item['isPrivate'] = true;
        }

        return $item;
    }

    private static function recordRestrictedRead(TimelineEvent $event, User $viewer): void
    {
        if (!$event->isRestricted() || $event->getActorId() === $viewer->getId()) {
            return;
        }

        (new RoleAudit())
            ->setActorUserId($viewer->getId())
            ->setAction('notes.private.read')
            ->setDetail(json_encode(['timelineEventId' => $event->getId()], JSON_THROW_ON_ERROR))
            ->setTime(new \DateTimeImmutable())
            ->save();
    }

    private function resolveName(int $personId): string
    {
        if ($personId === Person::SELF_REGISTER) {
            return gettext('Self-Registration');
        }
        if ($personId === Person::SELF_VERIFY) {
            return gettext('Self Verification');
        }
        if ($personId === Person::UPGRADE) {
            return gettext('System Upgrade');
        }
        if ($personId === Person::SCHEDULED_TASK) {
            return gettext('Scheduled Task');
        }
        $editor = PersonQuery::create()->findPk($personId);

        return $editor !== null ? $editor->getFullName() : gettext('Unknown');
    }

    /**
     * Timeline categories used by the view-level filter chips. Notes are
     * the high-signal user content; calendar events and automatic system
     * activity are noisier and hidden by default on long timelines.
     * "account" is the login's lifecycle (created, deleted, password, 2FA,
     * sign-in disabled or enabled) and its staff sign-ins.
     *
     * @var array<string, string>
     */
    public const TYPE_CATEGORIES = [
        'cal'         => 'events',
        'event'       => 'events',
        'create'      => 'system',
        'edit'        => 'system',
        'directory'   => 'system',
        'photo'       => 'system',
        'group'       => 'system',
        'verify'      => 'system',
        'verify-link' => 'system',
        'verify-URL'  => 'system',
        'user'        => 'account',
        'login'       => 'account',
        'delete-note' => 'system',
        'grade'       => 'system',
        'merge'       => 'system',
        'email'       => 'email',
    ];

    /**
     * Map a timeline item type to one of the filter-chip categories.
     * Anything not explicitly mapped is treated as a user note.
     */
    public static function categoryForType($type): string
    {
        return self::TYPE_CATEGORIES[(string) $type] ?? 'notes';
    }

    public function createTimeLineItem(string $id, $type, string $datetime, $year, $header, $headerLink, $text, $editLink = '', $deleteLink = '')
    {
        $item['id'] = $id;
        $item['slim'] = true;
        $item['type'] = $type;
        $item['category'] = self::categoryForType($type);
        switch ($type) {
            case 'create':
                $item['style'] = 'fa-circle-plus';
                $item['color'] = 'primary';
                break;
            case 'edit':
                $item['style'] = 'fa-pencil';
                $item['color'] = 'primary';
                break;
            case 'directory':
                $item['style'] = 'fa-address-book';
                $item['color'] = 'primary';
                break;
            case 'photo':
                $item['style'] = 'fa-camera';
                $item['color'] = 'success';
                break;
            case 'email':
                $item['style'] = 'fa-envelope-open-text';
                $item['color'] = 'info';
                break;
            case 'group':
                $item['style'] = 'fa-users';
                $item['color'] = 'secondary';
                break;
            case 'cal':
                $item['style'] = 'fa-calendar';
                $item['color'] = 'success';
                break;
            case 'event':
                $item['style'] = 'fa-calendar-check';
                $item['color'] = 'success';
                break;
            case 'verify':
            case 'verify-link':
            case 'verify-URL':
                $item['style'] = 'fa-circle-check';
                $item['color'] = 'info';
                break;
            case 'user':
                $item['style'] = 'fa-user-shield';
                $item['color'] = 'secondary';
                break;
            case 'login':
                $item['style'] = 'fa-right-to-bracket';
                $item['color'] = 'secondary';
                break;
            case 'delete-note':
                $item['style'] = 'fa-trash';
                $item['color'] = 'danger';
                break;
            case 'merge':
                $item['style'] = 'fa-code-merge';
                $item['color'] = 'warning';
                break;
            default:
                $item['slim'] = false;
                $item['style'] = 'fa-note-sticky';
                $item['color'] = 'warning';
                $item['editLink'] = $editLink;
                $item['deleteLink'] = $deleteLink;
        }
        $item['header'] = $header;
        $item['headerLink'] = $headerLink;
        $item['text'] = $text;

        $item['datetime'] = $datetime;
        $item['year'] = $year;
        $item['key'] = $datetime . '-' . $id;

        return $item;
    }
}
