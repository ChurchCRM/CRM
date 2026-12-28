<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\EmailLogQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\User;

class TimelineService
{
    private readonly User $currentUser;

    public function __construct()
    {
        $this->currentUser = AuthenticationManager::getCurrentUser();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getForFamily(int $familyID): array
    {
        $timeline = [];

        // Fetch ALL note-table rows for the family (notes AND system/audit events).
        // The note table stores both user-entered notes (type='note') and system
        // audit entries (type='create', 'edit', 'photo', 'group', 'delete-note', …).
        //
        // Visibility rules (#9036):
        //   - plain-auth (no Notes flag): system/audit items only; user notes stripped.
        //   - Notes=1 non-admin: user notes filtered by isVisibleTo() (own private notes
        //     visible, other users' private notes hidden); all system/audit items visible.
        //   - Admin: everything visible.
        $familyNotes = NoteQuery::create()->findByFamId($familyID);
        foreach ($familyNotes as $dbNote) {
            // Strip user-entered note items for plain-auth users.
            // System/audit types (create, edit, photo, …) are never gated on Notes.
            if ($dbNote->getType() === 'note' && !$this->currentUser->canReadNotes()) {
                continue;
            }
            $item = $this->noteToTimelineItem($dbNote);
            if ($item !== null) {
                $timeline[$item['key']] = $item;
            }
        }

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
    private function notesForPerson(int $personID, ?string $noteType = null): array
    {
        $timeline = [];

        // Fetch note-table rows for this person, optionally filtered by type.
        // When $noteType is specified (e.g. 'note' for the public notes panel)
        // we skip the fetch entirely for plain-auth users since all rows in that
        // subset would be stripped anyway. When $noteType is null (full timeline),
        // we still fetch so that system/audit entries (type≠'note') are included
        // for plain-auth users.
        $canReadNotes = $this->currentUser->canReadNotes();
        if ($noteType === 'note' && !$canReadNotes) {
            return $timeline;
        }

        $personQuery = NoteQuery::create()
            ->filterByPerId($personID);
        if ($noteType !== null) {
            $personQuery->filterByType($noteType);
        }
        foreach ($personQuery->find() as $dbNote) {
            // Strip user-entered note items for plain-auth users.
            // System/audit types (create, edit, photo, …) bypass the Notes gate.
            if ($dbNote->getType() === 'note' && !$canReadNotes) {
                continue;
            }
            $item = $this->noteToTimelineItem($dbNote);
            if ($item !== null) {
                $timeline[$item['key']] = $item;
            }
        }

        return $timeline;
    }

    /**
     * @return array<string, mixed>[]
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
        $timeline = $this->notesForPerson($personID, 'note');

        return $this->sortTimeline($timeline);
    }

    public function getForPerson(int $personID): array
    {
        $timeline = array_merge(
            $this->notesForPerson($personID, null),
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
     * Convert a Note ORM object to a timeline item array, applying the
     * visibility policy from #9036:
     *
     * - Public notes: visible to all authenticated users with Notes access.
     * - Private notes (author == current user): full content, edit link shown.
     * - Private notes (viewer passes canReadPrivateNotes()): full content shown.
     * - Edit and delete links: only for the author or an administrator, as the API allows.
     * - Private notes (Notes=1 non-admin non-author): omitted entirely (return null).
     *   No placeholder is returned — the item is completely absent from the timeline.
     * - Private notes (plain-auth, no Notes flag): omitted entirely (return null) —
     *   note-type items are already stripped upstream before this method is reached.
     *
     * The private badge ($item['isPrivate']) is preserved so the UI can still render
     * the "Private" chip for notes the current user can see.
     *
     * @return mixed|null
     */
    public function noteToTimelineItem(Note $dbNote)
    {
        // isVisibleTo() handles: public→true, private-own→true, else→false.
        // Notes=1 non-admin non-authors get nothing, not a redacted placeholder (Issue #9039).
        if (!$dbNote->isVisibleTo($this->currentUser)) {
            return null;
        }

        $displayEditedBy = $this->resolveAuthorName($dbNote);
        $canModify = $dbNote->getType() === 'note'
            && ($this->currentUser->isAdmin() || $dbNote->getEnteredBy() === $this->currentUser->getId());
        $editLink   = $canModify ? $dbNote->getEditLink() : '';
        $deleteLink = $canModify ? 'api-delete-note-' . $dbNote->getId() : '';

        $item = $this->createTimeLineItem(
            $dbNote->getId(),
            $dbNote->getType(),
            $dbNote->getDisplayEditedDate(),
            $dbNote->getDisplayEditedDate('Y'),
            gettext('by') . ' ' . $displayEditedBy,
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

    private function resolveAuthorName(Note $dbNote): string
    {
        if ($dbNote->getDisplayEditedBy() === Person::SELF_REGISTER) {
            return gettext('Self-Registration');
        }
        if ($dbNote->getDisplayEditedBy() === Person::SELF_VERIFY) {
            return gettext('Self Verification');
        }
        if ($dbNote->getDisplayEditedBy() === Person::UPGRADE) {
            return gettext('System Upgrade');
        }
        if ($dbNote->getDisplayEditedBy() === Person::SCHEDULED_TASK) {
            return gettext('Scheduled Task');
        }
        $editor = PersonQuery::create()->findPk($dbNote->getDisplayEditedBy());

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
        return self::TYPE_CATEGORIES[(string)$type] ?? 'notes';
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
