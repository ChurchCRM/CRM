<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\portal\FormerUserSignInEmail;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PortalSigninAuditQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Portal\Auth\SignInAudit;
use ChurchCRM\Portal\Auth\SignInAuditEvent;
use ChurchCRM\Portal\MemberLanguage;
use ChurchCRM\Utils\LoggerUtils;
use DomainException;
use Propel\Runtime\ActiveQuery\Criteria;
use Throwable;

/**
 * Offers to email each person whose self-service account the 7.8.3 upgrade
 * removed how to sign in now (member sign-in design §12). They are found by the
 * "removed by the upgrade" note on their timeline. Only people the member rule
 * lets in, with an email that can be used, are emailed, once each.
 */
final class FormerSelfServiceUserNoticeService
{
    public const REMOVAL_NOTE = 'Member Portal account removed by the upgrade';

    private const CLOSED_KEY = 'bMemberSignInFormerUsersEmailClosed';

    public function __construct(private readonly MemberSignInListService $lists = new MemberSignInListService())
    {
    }

    /**
     * @return array{offered: bool, pending: int, unreachable: array<int, array{id: int, name: string}>, subject: string, body: string}
     */
    public function summary(): array
    {
        $former = $this->formerUserIds();
        $told = $this->toldIds();
        $remaining = array_values(array_diff($former, $told));
        $pending = $this->lists->maySignInNowAmong($remaining);
        $unreachableIds = $this->lists->emailAttentionAmong($remaining);

        $unreachable = [];
        if ($unreachableIds !== []) {
            foreach (PersonQuery::create()->filterById($unreachableIds, Criteria::IN)->orderByLastName()->orderByFirstName()->find() as $person) {
                $unreachable[] = ['id' => (int) $person->getId(), 'name' => $person->getFullName()];
            }
        }

        return [
            'offered' => SystemConfig::getBooleanValue('bMemberSignIn') && !SystemConfig::getBooleanValue(self::CLOSED_KEY) && $pending !== [],
            'pending' => count($pending),
            'unreachable' => $unreachable,
            'subject' => FormerUserSignInEmail::subject(),
            'body' => FormerUserSignInEmail::bodyText(),
        ];
    }

    /**
     * Emails every former user still to be told, each in their own language.
     * Sending is a choice made once: the offer closes afterwards.
     *
     * @return array{sent: int, failed: int}
     *
     * @throws DomainException when member sign-in is off or the offer was already used
     */
    public function send(User $actor): array
    {
        if (!SystemConfig::getBooleanValue('bMemberSignIn')) {
            throw new DomainException(gettext('Turn on member sign-in first.'), 409);
        }
        if (SystemConfig::getBooleanValue(self::CLOSED_KEY)) {
            throw new DomainException(gettext('This offer is closed.'), 409);
        }

        $remaining = array_values(array_diff($this->formerUserIds(), $this->toldIds()));
        $ids = $this->lists->maySignInNowAmong($remaining);
        $sent = 0;
        $failed = 0;
        foreach (PersonQuery::create()->filterById($ids, Criteria::IN)->find() as $person) {
            if ($this->tell($person, $actor)) {
                ++$sent;
            } else {
                ++$failed;
            }
        }
        if ($failed === 0) {
            $this->close();
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** Chooses not to send. The office list stays. */
    public function close(): void
    {
        SystemConfig::setValue(self::CLOSED_KEY, '1');
    }

    private function tell(Person $person, User $actor): bool
    {
        $personId = (int) $person->getId();
        try {
            $sent = (bool) MemberLanguage::inLanguageOf($personId, static fn (): bool => (new FormerUserSignInEmail($person))->send());
        } catch (Throwable $e) {
            LoggerUtils::getAppLogger()->error('Could not send the former Member Portal user email', ['personId' => $personId, 'exception' => $e->getMessage()]);

            return false;
        }
        if ($sent) {
            SignInAudit::record(SignInAuditEvent::FORMER_USER_TOLD, $personId, actorUserId: (int) $actor->getPersonId(), email: trim((string) $person->getEmail()));
        }

        return $sent;
    }

    /** @return int[] */
    private function formerUserIds(): array
    {
        $ids = NoteQuery::create()
            ->filterByType(User::NOTE_TYPE_ACCOUNT)
            ->filterByEnteredBy(Person::UPGRADE)
            ->filterByText(self::REMOVAL_NOTE)
            ->filterByPerId(0, Criteria::GREATER_THAN)
            ->select('PerId')
            ->distinct()
            ->find()
            ->toArray();

        return array_map(intval(...), $ids);
    }

    /** @return int[] */
    private function toldIds(): array
    {
        $ids = PortalSigninAuditQuery::create()
            ->filterByEvent(SignInAuditEvent::FORMER_USER_TOLD->value)
            ->filterByPersonId(null, Criteria::ISNOTNULL)
            ->select('PersonId')
            ->distinct()
            ->find()
            ->toArray();

        return array_map(intval(...), $ids);
    }
}
