<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\Note as BaseNote;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\PersonDeletionService;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Skeleton subclass for representing a row from the 'note_nte' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Note extends BaseNote
{
    /** System note texts. They are stored in English and translated when shown, so every reader sees their own language. */
    public const IMPORTED_FROM_CSV = 'Imported from CSV';
    public const CREATED = 'Created';
    public const UPDATED = 'Updated';
    public const PROFILE_IMAGE_DELETED = 'Profile Image Deleted';
    public const PROFILE_IMAGE_UPLOADED = 'Profile Image uploaded';
    public const FAMILY_DATA_VERIFIED = 'Family Data Verified';
    public const VERIFICATION_EMAIL_SENT = 'Verification email sent';
    public const VERIFICATION_URL_CREATED = 'Verification URL created';
    public const NO_CHANGES = 'No Changes';
    public const ADDED_TO_GROUP = 'Added to group: %s';
    public const DELETED_FROM_GROUP = 'Deleted from group: %s';
    public const NOTE_DELETED = 'Note by %s deleted';
    public const EDITED_IN_MEMBER_PORTAL = 'Edited via the Member Portal: %s';
    public const DIRECTORY_LISTED = 'Directory: Listed';
    public const DIRECTORY_NOT_LISTED = 'Directory: Not listed';
    public const DIRECTORY_LISTED_HIDES = 'Directory: Listed; hides %s';
    public const DIRECTORY_NOT_LISTED_HIDES = 'Directory: Not listed; hides %s';
    public const DIRECTORY_PORTAL_LISTED = 'Directory (via the Member Portal): Listed';
    public const DIRECTORY_PORTAL_NOT_LISTED = 'Directory (via the Member Portal): Not listed';
    public const DIRECTORY_PORTAL_LISTED_HIDES = 'Directory (via the Member Portal): Listed; hides %s';
    public const DIRECTORY_PORTAL_NOT_LISTED_HIDES = 'Directory (via the Member Portal): Not listed; hides %s';

    /**
     * Locks the people this note points at, so a deletion that is checking
     * their history (PersonDeletionService::assertCanDelete) finishes first
     * instead of deleting a note it never saw (#10485).
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        PersonDeletionService::lockFamily((int) $this->getFamId(), $con);
        PersonDeletionService::lockPeople([(int) $this->getPerId(), (int) $this->getEnteredBy(), (int) $this->getEditedBy()], $con);

        return parent::preSave($con);
    }

    public function setEntered($enteredBy): void
    {
        $this->setDateEntered(new \DateTimeImmutable());
        $this->setEnteredBy($enteredBy);
    }

    /**
     * Stores a system note as an English sentence with %s placeholders and its values.
     * A string value is shown as given; a list value holds English words, shown
     * translated and joined with commas. The sentence is listed in sentence(), the words in word().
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

    /** The note text in the reader's language. Notes people write are shown as written. */
    public function getDisplayText(): string
    {
        $text = (string) $this->getText();
        if ($this->getType() === 'note') {
            return $text;
        }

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

    /** The reader's language for each English sentence a system note stores; null for any other text, such as a member's own words. */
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

    /** The reader's language for each English word a system note stores in a list value; null for any other text. */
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

    public function getEditLink(): string
    {
        return '#note-' . $this->getId();
    }

    public function getDeleteLink(): string
    {
        return 'data-delete-note-' . $this->getId();
    }

    public function getDisplayEditedDate(string $format = 'Y-m-d h:i:s'): string
    {
        if (!empty($this->getDateLastEdited())) {
            return $this->getDateLastEdited($format);
        } else {
            return $this->getDateEntered($format);
        }
    }

    public function getDisplayEditedBy(): int
    {
        if ($this->getEditedBy() !== 0) {
            return $this->getEditedBy();
        } else {
            return $this->getEnteredBy();
        }
    }

    public function isPrivate(): bool
    {
        return $this->getPrivate() !== 0;
    }

    /**
     * Returns true if the given user may see this note.
     *
     * Rules:
     * - Public notes are visible to all authenticated users with Notes access.
     * - The note's author always sees their own private note.
     * - Admins see all private notes (canReadPrivateNotes() → isAdmin()).
     * - Other Notes=1 non-admin, non-author users cannot see another user's
     *   private note (filtered out, not 403).
     *
     * Note-level visibility is enforced here; Notes role access is enforced at
     * the route/middleware layer (NotesReadAuthMiddleware / NotesRoleAuthMiddleware).
     */
    public function isVisibleTo(User $user): bool
    {
        if (!$this->isPrivate()) {
            return true;
        }
        // Author always sees their own private note
        if ($this->getEnteredBy() === $user->getId()) {
            return true;
        }
        // Everyone else (non-admin, non-author) is denied by canReadPrivateNotes() → false.
        // Admins pass (canReadPrivateNotes() → isAdmin()). Kept as a call so a future
        // ABAC delegate rule can grant per-record access.
        return $user->canReadPrivateNotes($this->getPerId(), $this->getFamId());
    }

    /**
     * @deprecated Use isVisibleTo(User $user) instead.
     *             This method exists only for backward compatibility.
     */
    public function isVisible(int $userId): bool
    {
        // Public notes visible to everyone
        if (!$this->isPrivate()) {
            return true;
        }
        // Private notes visible only to creator (legacy: no admin override)
        return $this->getEnteredBy() === $userId;
    }
}
