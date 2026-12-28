<?php

namespace ChurchCRM\Emails\notifications;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Portal\Auth\MemberSignInRule;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Tells the people chosen under People Settings → Event Notifications that a record changed.
 */
class EventNotificationEmail extends NotificationEmail
{
    // Settings that turn the notification of one event on
    public const NEW_FAMILY = 'bEnableNewFamilyNotification';
    public const FAMILY_NOTE = 'bEnableFamilyNoteNotification';
    public const PERSON_CHANGED = 'bEnablePersonChangedNotification';

    /**
     * Send the notification when its event is turned on and recipients are chosen.
     * Email failures are logged, not thrown, so a misconfigured SMTP never blocks a save.
     *
     * @param string $event one of the constants above
     * @param string $summary what happened, as plain text
     */
    public static function sendIfConfigured(string $event, string $subject, string $summary, string $url, string $buttonText): void
    {
        if (!SystemConfig::getBooleanValue($event)) {
            return;
        }
        $toAddresses = self::recipientAddresses();
        if ($toAddresses === []) {
            return;
        }
        $email = new self($toAddresses, $subject, $summary, $url, $buttonText);
        if (!$email->send()) {
            LoggerUtils::getAppLogger()->warning('Event notification email failed', ['event' => $event, 'error' => $email->getError()]);
        }
    }

    /**
     * @param string[] $toAddresses
     */
    public function __construct(
        array $toAddresses,
        private readonly string $subject,
        private readonly string $summary,
        private readonly string $url,
        private readonly string $buttonText,
    ) {
        parent::__construct($toAddresses, $subject);
    }

    /**
     * @return string[]
     */
    private static function recipientAddresses(): array
    {
        $ids = MemberSignInRule::idList(SystemConfig::getValue('sEventNotificationRecipientIDs'));
        if ($ids === []) {
            return [];
        }

        $addresses = [];
        foreach (PersonQuery::create()->filterById($ids, Criteria::IN)->filterByLiving()->find() as $person) {
            $addresses[] = trim((string) $person->getEmail());
        }

        return array_values(array_unique(array_filter($addresses)));
    }

    protected function getSubSubject(): string
    {
        return $this->subject;
    }

    public function getTokens(): array
    {
        return array_merge($this->getCommonTokens(), [
            'toName' => gettext('Notification Recipients'),
            'body'   => $this->summary,
        ]);
    }

    protected function getFullURL(): string
    {
        return $this->url;
    }

    protected function getButtonText(): string
    {
        return $this->buttonText;
    }

    protected function getLogKind(): string
    {
        return 'notification.event';
    }
}
