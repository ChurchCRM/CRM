<?php

namespace ChurchCRM\Service;

use ChurchCRM\Dashboard\EventsMenuItems;
use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\User;
use DateTime;

/**
 * Every count the staff page header and sidebar show, for one signed-in user.
 */
class HeaderBadgeService
{
    /**
     * Counts a user may not see are null.
     *
     * @return array{
     *     cart: int[],
     *     events: ?array<string, mixed>,
     *     openDeposits: ?int,
     *     expensesWaiting: ?int,
     *     activeFundraisers: ?int,
     *     selfRegister: array{count: int, approved: int, total: int},
     *     communityFeedback: int,
     *     timerJobsMinIntervalMinutes: int
     * }
     */
    public static function getBadges(User $user, ?DateTime $clientDate = null): array
    {
        $showFundraisers = SystemConfig::getBooleanValue('bEnabledFundraiser') && $user->isManageFundraisersEnabled();

        return [
            'cart' => Cart::getPersonIds(),
            'events' => $user->canViewEvents() ? EventsMenuItems::getDashboardItemValue($clientDate) : null,
            'openDeposits' => $user->isFinanceEnabled() ? (new DepositService())->getOpenDepositCount() : null,
            'expensesWaiting' => $user->isFinanceEnabled() ? array_sum(ExpenseService::waitingCounts()) : null,
            'activeFundraisers' => $showFundraisers ? (new FundRaiserService())->getActiveFundraiserCount() : null,
            'selfRegister' => self::getSelfRegisterCounts(),
            'communityFeedback' => CommunityFeedbackService::getPayload()['count'],
            'timerJobsMinIntervalMinutes' => SystemService::getTimerJobsMinIntervalMinutes(),
        ];
    }

    /**
     * @return array{count: int, approved: int, total: int}
     */
    public static function getSelfRegisterCounts(): array
    {
        $tally = fn (bool $needsReview): int => FamilyQuery::create()->filterByEnteredBy(Person::SELF_REGISTER)->filterByNeedsReview($needsReview)->count()
            + PersonService::selfRegisteredPersonQuery()->filterByNeedsReview($needsReview)->count();
        $pending = $tally(true);
        $approved = $tally(false);

        return ['count' => $pending, 'approved' => $approved, 'total' => $pending + $approved];
    }
}
