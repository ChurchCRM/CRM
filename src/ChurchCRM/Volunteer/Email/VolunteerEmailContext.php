<?php

namespace ChurchCRM\Volunteer\Email;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\DateTimeUtils;

/**
 * The "enough context to act" block every Volunteer v2 message carries (#9710,
 * design Appendix C): ministry and team, the position, the church wall-clock
 * date and time, and the location when the linked event has one.
 *
 * A value object, deliberately not an email base class. Appendix C requires the
 * seven subclasses to stay thin and reuse `BaseEmail` + the single Twig
 * template; without something like this each of them would carry its own copy
 * of the same five labelled lines and its own date formatting, which is exactly
 * how one message ends up printing a raw database string while the others do
 * not. The drain (`VolunteerNotificationService`) builds one of these per
 * outbox row and hands it to the subclass, so nothing here touches the ORM,
 * PHPMailer or the outbox.
 *
 * **Times are church wall-clock.** `$start` / `$end` come from
 * `VolunteerScheduleService::resolveOccurrenceWindow()`, i.e. wall-clock in
 * `sTimeZone` like every other V2 timestamp (timezone-handling.md), and are
 * rendered through `DateTimeUtils::formatDate($d, true)` so the site's
 * configured long-date format and 12- or 24-hour clock are used — never a raw DB
 * string and never UTC.
 */
final readonly class VolunteerEmailContext
{
    public function __construct(
        private string $ministryName,
        private ?string $teamName = null,
        private ?string $positionName = null,
        private ?\DateTimeInterface $start = null,
        private ?\DateTimeInterface $end = null,
        private ?string $locationName = null,
        private ?int $occurrenceId = null,
        private ?int $teamId = null,
        private bool $portalLinks = false,
        private bool $allDay = false
    ) {
    }

    /**
     * The same context with its links into the Member Portal, for a team leader who
     * has no Manage My Ministries access and so cannot open the admin pages.
     */
    public function withPortalLinks(): self
    {
        return new self(
            $this->ministryName,
            $this->teamName,
            $this->positionName,
            $this->start,
            $this->end,
            $this->locationName,
            $this->occurrenceId,
            $this->teamId,
            true,
            $this->allDay
        );
    }

    public function getMinistryName(): string
    {
        return $this->ministryName;
    }

    public function getTeamName(): ?string
    {
        return $this->teamName;
    }

    public function getPositionName(): ?string
    {
        return $this->positionName;
    }

    public function getOccurrenceId(): ?int
    {
        return $this->occurrenceId;
    }

    public function getStart(): ?\DateTimeInterface
    {
        return $this->start;
    }

    /** The occurrence's start in church wall-clock, or '' when it has none. */
    public function getWhen(): string
    {
        return $this->start === null ? '' : DateTimeUtils::formatDate($this->start, !$this->allDay);
    }

    /** Has the occurrence already finished? Used by the drain, not by the templates. */
    public function hasEnded(): bool
    {
        return $this->end !== null && $this->end < DateTimeUtils::getToday();
    }

    /**
     * The labelled context lines, one per line, ready to drop into the single
     * `{{body|nl2br}}` slot the shared template gives us.
     *
     * Colons sit outside `gettext()` (code-standards.md): they are UI
     * punctuation, not content for a translator to reproduce.
     */
    public function describe(): string
    {
        $lines = [gettext('Ministry') . ': ' . $this->ministryName];

        if ($this->teamName !== null && $this->teamName !== '') {
            $lines[] = gettext('Team') . ': ' . $this->teamName;
        }

        if ($this->positionName !== null && $this->positionName !== '') {
            $lines[] = gettext('Position') . ': ' . $this->positionName;
        }

        $when = $this->getWhen();
        if ($when !== '') {
            $lines[] = gettext('When') . ': ' . $when;
        }

        if ($this->locationName !== null && $this->locationName !== '') {
            $lines[] = gettext('Where') . ': ' . $this->locationName;
        }

        return implode("\n", $lines);
    }

    /** Absolute link to this occurrence's staffing view, for the coordinator alerts. */
    public function getOccurrenceURL(): string
    {
        if ($this->occurrenceId === null) {
            return '';
        }
        if ($this->portalLinks && $this->teamId !== null) {
            return SystemURLs::getURL() . '/portal/teams/' . $this->teamId . '/occurrences/' . $this->occurrenceId;
        }

        return SystemURLs::getURL() . '/ministries/occurrences/' . $this->occurrenceId;
    }

    /** Where a swap request is reviewed: the dashboard, or the date's portal page for a team leader. */
    public function getSwapReviewURL(): string
    {
        if ($this->portalLinks && $this->teamId !== null && $this->occurrenceId !== null) {
            return $this->getOccurrenceURL();
        }

        return self::getDashboardURL();
    }

    /**
     * Absolute link to the volunteer's own schedule, for the volunteer-facing mail.
     * It lives in the Member Portal (#9867), never in the admin shell.
     */
    public static function getMyScheduleURL(): string
    {
        return SystemURLs::getURL() . '/portal/volunteer/schedule';
    }

    /** Absolute link to the coordinator dashboard, where swap requests are reviewed. */
    public static function getDashboardURL(): string
    {
        return SystemURLs::getURL() . '/ministries/dashboard';
    }

    /** Absolute link to the team leader's My Teams page in the Member Portal. */
    public static function getMyTeamsURL(): string
    {
        return SystemURLs::getURL() . '/portal/teams';
    }
}
