<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\RoleAudit;
use ChurchCRM\model\ChurchCRM\RoleAuditQuery;
use ChurchCRM\model\ChurchCRM\User;
use Propel\Runtime\ActiveQuery\Criteria;

final class AccessHistoryService
{
    private const int PAGE_SIZE = 50;

    public function history(User $viewer, string $action, int $actorId, int $page): array
    {
        $labels = [
            'role.assigned' => gettext('Assigned a role'),
            'role.revoked' => gettext('Removed a role'),
            'legacy.revoked' => gettext('Removed an old permission'),
            'role.created' => gettext('Created a role'),
            'role.updated' => gettext('Updated a role'),
            'role.deleted' => gettext('Deleted a role'),
            'role.disabled' => gettext('Disabled a role'),
            'role.enabled' => gettext('Enabled a role'),
            'owner.changed' => gettext('Changed the Owner'),
            'notes.private.read' => gettext('Read a private note'),
        ];

        $query = RoleAuditQuery::create();
        if ($action !== '') {
            $query->filterByAction($action);
        }
        if ($actorId > 0) {
            $query->filterByActorUserId($actorId);
        }
        $events = $query->orderByTime(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->offset(($page - 1) * self::PAGE_SIZE)
            ->limit(self::PAGE_SIZE + 1)
            ->find()
            ->getArrayCopy();
        $hasNext = count($events) > self::PAGE_SIZE;
        $events = array_slice($events, 0, self::PAGE_SIZE);

        $actions = [];
        foreach (RoleAuditQuery::create()->select('Action')->distinct()->find() as $key) {
            $actions[$key] = $labels[$key] ?? $key;
        }
        if ($action !== '') {
            $actions[$action] = $labels[$action] ?? $action;
        }
        natcasesort($actions);

        $actorIds = RoleAuditQuery::create()
            ->filterByActorUserId(null, Criteria::ISNOTNULL)
            ->select('ActorUserId')
            ->distinct()
            ->find()
            ->getArrayCopy();
        if ($actorId > 0) {
            $actorIds[] = $actorId;
        }
        $personIds = $actorIds;
        foreach ($events as $event) {
            if ($event->getAction() !== 'notes.private.read' && $event->getSubjectUserId() !== null) {
                $personIds[] = $event->getSubjectUserId();
            }
        }
        $names = [];
        if ($personIds !== []) {
            foreach (PersonQuery::create()->filterById(array_unique($personIds))->find() as $person) {
                $names[$person->getId()] = $person->getFullName();
            }
        }
        $name = static fn (int $id): string => $names[$id] ?? sprintf(gettext('User %d'), $id);
        $actors = [];
        foreach ($actorIds as $id) {
            $actors[$id] = $name((int) $id);
        }
        natcasesort($actors);

        $dateFormat = SystemConfig::getValue('sDateTimeFormat');
        $showNoteId = $viewer->canReadPrivateNotes();
        $roles = (new UserRoleService())->catalog();
        $rows = [];
        foreach ($events as $event) {
            $key = $event->getAction();
            $actor = $event->getActorUserId();
            $subject = $key === 'notes.private.read' ? null : $event->getSubjectUserId();
            $rows[] = [
                'key' => $key,
                'action' => $labels[$key] ?? $key,
                'detail' => $this->detail($event, $roles, $showNoteId),
                'actor' => $actor === null ? gettext('Unknown') : $name($actor),
                'subject' => $subject === null ? '' : $name($subject),
                'time' => $event->getTime($dateFormat),
                'isoTime' => $event->getTime(DATE_ATOM),
            ];
        }

        return ['rows' => $rows, 'actions' => $actions, 'actors' => $actors, 'hasNext' => $hasNext];
    }

    private function detail(RoleAudit $event, array $roles, bool $showNoteId): string
    {
        $privateRead = $event->getAction() === 'notes.private.read';
        if ($privateRead && !$showNoteId) {
            return '';
        }
        $raw = (string) $event->getDetail();
        $decoded = json_decode($raw, true);
        $detail = json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
        if ($privateRead) {
            if (is_array($detail) && isset($detail['timelineEventId'])) {
                $eventId = filter_var($detail['timelineEventId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                return $eventId !== false ? sprintf('#%d', $eventId) : '';
            }
            $number = is_array($detail) ? ($detail['noteId'] ?? null) : $detail;
            if (!is_int($number) && !is_string($number)) {
                return '';
            }
            $noteId = filter_var($number, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return $noteId !== false ? sprintf(gettext('Note #%d'), $noteId) : '';
        }
        if (!is_array($detail)) {
            return is_string($detail) ? $detail : $raw;
        }
        if (is_string($detail['name'] ?? null)) {
            return $detail['name'];
        }
        $role = $detail['role'] ?? '';

        return is_string($role) ? ($roles[$role]['name'] ?? $role) : '';
    }
}
