<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\notifications\ExpenseEmail;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Portal\MemberLanguage;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Email about a request after its decision is saved. A failure is logged and never undoes the decision.
 */
final class ExpenseNotificationService
{
    /** The actions whose result the requester is told about. */
    private const array REQUESTER_EVENTS = ['return', 'decline', 'approve', 'pay'];

    /**
     * @param string $action the action that was saved: 'submit' for a new or resent request, else an ExpenseStatus action
     */
    public function notify(Expense $expense, string $action, int $actorId, string $reason = ''): void
    {
        $event = match ($action) {
            'area_return' => 'return',
            'area_decline' => 'decline',
            default => $action,
        };
        try {
            if (($action === 'submit' || $action === 'area_approve') && $expense->getStatus() === ExpenseStatus::FinanceReview->value) {
                $this->toFinance($expense, $actorId);
            } elseif (in_array($event, self::REQUESTER_EVENTS, true) && ExpenseService::isRequest($expense)) {
                $this->toRequester($expense, $event, $actorId, $reason);
            }
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->warning('Expense notification failed', ['expense' => $expense->getId(), 'action' => $action, 'error' => $e->getMessage()]);
        }
    }

    /** @return int[] */
    public static function recipientIds(): array
    {
        $ids = array_filter(explode(',', (string) SystemConfig::getValue('sExpenseNotificationRecipientIDs')), is_numeric(...));

        return array_values(array_unique(array_map(intval(...), $ids)));
    }

    private function toFinance(Expense $expense, int $actorId): void
    {
        $ids = array_values(array_diff(self::recipientIds(), [$actorId]));
        if ($ids === []) {
            return;
        }
        $requester = $expense->getPersonId() === null ? null : PersonQuery::create()->findPk($expense->getPersonId());
        foreach (PersonQuery::create()->filterById($ids, Criteria::IN)->filterByDateDeceased(null, Criteria::ISNULL)->find() as $person) {
            $this->send($person, 'arrived', $expense, $requester?->getFullName() ?? '', '', true);
        }
    }

    private function toRequester(Expense $expense, string $action, int $actorId, string $reason): void
    {
        $requesterId = $expense->getPersonId();
        if ($requesterId === null || $requesterId === $actorId) {
            return;
        }
        $requester = PersonQuery::create()->findPk($requesterId);
        if ($requester === null) {
            return;
        }
        $this->send($requester, $action, $expense, $requester->getFullName(), $reason, false);
    }

    private function send(Person $to, string $event, Expense $expense, string $requesterName, string $reason, bool $toFinance): void
    {
        $address = trim((string) $to->getEmail());
        if ($address === '') {
            return;
        }
        $email = MemberLanguage::inLanguageOf((int) $to->getId(), fn (): ExpenseEmail => new ExpenseEmail(
            [$address],
            $event,
            (int) $expense->getId(),
            $requesterName,
            ExpenseEmail::money($expense->getAmount()),
            (string) $expense->getDescription(),
            $reason,
            $toFinance,
            $to->getFirstName(),
        ));
        $email->setLogContext((int) $to->getId());
        if (!$email->send()) {
            LoggerUtils::getAppLogger()->warning('Expense email not sent', ['expense' => $expense->getId(), 'event' => $event, 'error' => $email->getError()]);
        }
    }
}
