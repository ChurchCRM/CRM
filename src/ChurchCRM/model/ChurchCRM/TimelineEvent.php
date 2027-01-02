<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\TimelineEvent as BaseTimelineEvent;
use ChurchCRM\Service\PersonDeletionService;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Append-only person and family timeline audit event ('timeline_event').
 */
class TimelineEvent extends BaseTimelineEvent
{
    /** System audit texts stored in English and translated per reader. */
    public const string IMPORTED_FROM_CSV = 'Imported from CSV';
    public const string CREATED = 'Created';
    public const string UPDATED = 'Updated';
    public const string PROFILE_IMAGE_DELETED = 'Profile Image Deleted';
    public const string PROFILE_IMAGE_UPLOADED = 'Profile Image uploaded';
    public const string FAMILY_DATA_VERIFIED = 'Family Data Verified';
    public const string VERIFICATION_EMAIL_SENT = 'Verification email sent';
    public const string VERIFICATION_URL_CREATED = 'Verification URL created';
    public const string NO_CHANGES = 'No Changes';
    public const string ADDED_TO_GROUP = 'Added to group: %s';
    public const string DELETED_FROM_GROUP = 'Deleted from group: %s';
    public const string NOTE_DELETED = 'Note by %s deleted';
    public const string EDITED_IN_MEMBER_PORTAL = 'Edited via the Member Portal: %s';
    public const string DIRECTORY_LISTED = 'Directory: Listed';
    public const string DIRECTORY_NOT_LISTED = 'Directory: Not listed';
    public const string DIRECTORY_LISTED_HIDES = 'Directory: Listed; hides %s';
    public const string DIRECTORY_NOT_LISTED_HIDES = 'Directory: Not listed; hides %s';
    public const string DIRECTORY_PORTAL_LISTED = 'Directory (via the Member Portal): Listed';
    public const string DIRECTORY_PORTAL_NOT_LISTED = 'Directory (via the Member Portal): Not listed';
    public const string DIRECTORY_PORTAL_LISTED_HIDES = 'Directory (via the Member Portal): Listed; hides %s';
    public const string DIRECTORY_PORTAL_NOT_LISTED_HIDES = 'Directory (via the Member Portal): Not listed; hides %s';

    /** All audit event types owned by timeline_event. */
    public const array AUDIT_TYPES = [
        'create',
        'edit',
        'directory',
        'photo',
        'group',
        'verify',
        'verify-link',
        'verify-URL',
        'user',
        'login',
        'delete-note',
        'grade',
        'merge',
    ];

    /** Automatic bookkeeping types that do not block hard deletion on their own. */
    public const array NON_SUBSTANTIVE_TYPES = ['create', 'edit'];

    /**
     * Locks the family and people this event references in the same order as
     * Note::preSave() and PersonDeletionService::assertCanDelete() so a
     * concurrent deletion check waits for this write instead of missing it.
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        PersonDeletionService::lockFamily((int) $this->getFamId(), $con);
        PersonDeletionService::lockPeople([(int) $this->getPerId(), (int) $this->getActorId()], $con);

        return parent::preSave($con);
    }

    /**
     * Stores a system event as an English sentence with %s placeholders and its values.
     * A string value is shown as given; a list value holds English words, shown
     * translated and joined with commas.
     *
     * @param string|list<string> ...$values
     */
    public function setSystemText(string $sentence, string|array ...$values): static
    {
        return $this->setText(json_encode(
            ['sentence' => $sentence, 'values' => $values],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
        ));
    }

    /** The event text in the reader's language. */
    public function getDisplayText(): string
    {
        $text = (string) $this->getText();

        $system = json_decode($text, true);
        if (!is_array($system) || !is_string($system['sentence'] ?? null) || !is_array($system['values'] ?? null)) {
            return self::sentence($text) ?? $text;
        }

        $values = array_map(self::displayValue(...), $system['values']);
        try {
            return vsprintf(self::sentence($system['sentence']) ?? $system['sentence'], $values);
        } catch (\ValueError) {
            return vsprintf($system['sentence'], $values);
        }
    }

    /**
     * The one read rule for timeline events. Standard events are visible to any
     * authenticated user who can view the record; restricted events (such as
     * private merge details) are visible only to the actor who recorded them
     * and to users who may read private notes.
     */
    public function isVisibleTo(User $user): bool
    {
        return !$this->isRestricted()
            || $this->getActorId() === $user->getId()
            || $user->canReadPrivateNotes($this->getPerId(), $this->getFamId());
    }

    private static function displayValue(mixed $value): string
    {
        if (!is_array($value)) {
            return InputUtils::escapeHTML((string) $value);
        }

        return implode(', ', array_map(
            static fn (mixed $word): string => InputUtils::escapeHTML(self::word((string) $word) ?? (string) $word),
            $value
        ));
    }

    /** The reader's language for each English sentence a system event stores; null for any other text. */
    private static function sentence(string $english): ?string
    {
        return match ($english) {
            self::IMPORTED_FROM_CSV => gettext('Imported from CSV'),
            self::CREATED => gettext('Created'),
            self::UPDATED => gettext('Updated'),
            self::PROFILE_IMAGE_DELETED => gettext('Profile Image Deleted'),
            self::PROFILE_IMAGE_UPLOADED => gettext('Profile Image uploaded'),
            self::FAMILY_DATA_VERIFIED => gettext('Family Data Verified'),
            self::VERIFICATION_EMAIL_SENT => gettext('Verification email sent'),
            self::VERIFICATION_URL_CREATED => gettext('Verification URL created'),
            self::NO_CHANGES => gettext('No Changes'),
            self::ADDED_TO_GROUP => gettext('Added to group') . ': %s',
            self::DELETED_FROM_GROUP => gettext('Deleted from group') . ': %s',
            self::NOTE_DELETED => gettext('Note by %s deleted'),
            self::EDITED_IN_MEMBER_PORTAL => gettext('Edited via the Member Portal: %s'),
            self::DIRECTORY_LISTED => gettext('Directory: Listed'),
            self::DIRECTORY_NOT_LISTED => gettext('Directory: Not listed'),
            self::DIRECTORY_LISTED_HIDES => gettext('Directory: Listed; hides %s'),
            self::DIRECTORY_NOT_LISTED_HIDES => gettext('Directory: Not listed; hides %s'),
            self::DIRECTORY_PORTAL_LISTED => gettext('Directory (via the Member Portal): Listed'),
            self::DIRECTORY_PORTAL_NOT_LISTED => gettext('Directory (via the Member Portal): Not listed'),
            self::DIRECTORY_PORTAL_LISTED_HIDES => gettext('Directory (via the Member Portal): Listed; hides %s'),
            self::DIRECTORY_PORTAL_NOT_LISTED_HIDES => gettext('Directory (via the Member Portal): Not listed; hides %s'),
            default => null,
        };
    }

    /** The reader's language for each English word a system event stores in a list value; null for any other text. */
    private static function word(string $english): ?string
    {
        return match ($english) {
            'Unknown' => gettext('Unknown'),
            'Title' => gettext('Title'),
            'First Name' => gettext('First Name'),
            'Middle Name' => gettext('Middle Name'),
            'Last Name' => gettext('Last Name'),
            'Suffix' => gettext('Suffix'),
            'Email' => gettext('Email'),
            'Work Email' => gettext('Work Email'),
            'Home Phone' => gettext('Home Phone'),
            'Mobile Phone' => gettext('Mobile Phone'),
            'Work Phone' => gettext('Work Phone'),
            'Birthday' => gettext('Birthday'),
            'Language' => gettext('Language'),
            'Address' => gettext('Address'),
            'Address Line 2' => gettext('Address Line 2'),
            'City' => gettext('City'),
            'State' => gettext('State'),
            'ZIP Code' => gettext('ZIP Code'),
            'Country' => gettext('Country'),
            'Wedding Date' => gettext('Wedding Date'),
            // Stored words stay the lowercase English below; each maps to the catalog's
            // canonical term, lowercased so the reader sees the same mid-sentence wording.
            'family addresses' => mb_strtolower(gettext("Family's Addresses")),
            'family home phone' => mb_strtolower(gettext('Family Home Phone')),
            'address' => mb_strtolower(gettext('Address')),
            'home phone' => mb_strtolower(gettext('Home Phone')),
            'cell phone' => mb_strtolower(gettext('Cell Phone')),
            'work phone' => mb_strtolower(gettext('Work Phone')),
            'email' => mb_strtolower(gettext('Email')),
            'work email' => mb_strtolower(gettext('Work Email')),
            'birthday' => mb_strtolower(gettext('Birthday')),
            'wedding date' => mb_strtolower(gettext('Wedding Date')),
            default => null,
        };
    }
}
