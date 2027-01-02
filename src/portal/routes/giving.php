<?php

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Portal\Auth\LoginAsPerson;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\PortalAuthorizationService;
use ChurchCRM\Portal\Permissions\RequirePortalCapability;
use ChurchCRM\Portal\PortalGivingHistoryService;
use ChurchCRM\Portal\PortalNav;
use ChurchCRM\Portal\PortalPledgeService;
use ChurchCRM\Portal\PortalSelfService;
use ChurchCRM\Portal\PortalTwig;
use ChurchCRM\Service\GivingScope;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\PdfResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

// Member-facing year-end statement.
// The household statement goes to a head of household always, and to a spouse only with the
// `portal.giving.household` grant (#13453). Anyone else sees the gifts credited to them, or an
// empty statement when there are none.
$receivesHouseholdStatement = static fn (Family $family, Person $actor): bool => PortalSelfService::isAdultOf($family, $actor)
    && (GivingScope::isHeadOfHousehold($actor, $family) || GivingScope::forPortal($actor)->household);

$portalGivingActor = static function (Request $request): ?Person {
    $person = $request->getAttribute(PortalSelfService::ACTOR_ATTRIBUTE);
    return $person instanceof Person ? $person : null;
};

// The Giving and Pledges tabs need `portal.giving.pledges`. During Login as Person only an
// administrator with Finance sees them (T21).
$portalGivingTabs = static fn (?Person $actor): bool => $actor !== null
    && (new PortalAuthorizationService())->decideForPerson((int) $actor->getId(), CorePortalCapabilities::GIVING_PLEDGES)->allowed
    && (!LoginAsPerson::isActive() || LoginAsPerson::administrator()?->isFinanceEnabled() === true);

// The member's own statement for the year, or the giving summary PortalGivingHistoryService::statement() found.
$portalOwnStatement = static function (Response $response, array $found, int $year): Response {
    $statements = GivingStatementService::families($found['groups'], false, 0, $found['donated']);
    $pdf = (new MpdfRenderer())->renderToString('tax-report', static function () use ($statements, $found): array {
        $document = GivingStatementService::document($statements, $found['dateStart'], $found['dateEnd'], false, $found['asOf']);
        if ($found['summary']) {
            $document['title'] = $document['as_of'] === null ? gettext('Giving summary (not a tax statement)') : sprintf(gettext('Year-to-date giving summary as of %s (not a tax statement)'), $document['as_of']);
            $document['summary'] = true;
        }

        return $document;
    });

    return PdfResponse::create($response, $pdf, GivingStatementService::fileLabel($year, $statements[0]['salutation']));
};

// The Pledges tab (RFC 0004 §2.1). The cards are drawn here so a theme can override
// giving/partials/pledge-card.html.twig; the page's bundle opens the add, edit and end dialogs
// and talks to /api/portal/giving.
$portalPledgesPage = static function (Response $response, Person $actor): Response {
    $scope = GivingScope::forPortal($actor);
    $service = new PortalPledgeService($actor, $scope);
    $scheduleLabels = [
        'Once'      => gettext('Once'),
        'Weekly'    => gettext('Weekly'),
        'Monthly'   => gettext('Monthly'),
        'Quarterly' => gettext('Quarterly'),
        'Other'     => gettext('Other'),
    ];
    $pledges = array_map(static function (array $card) use ($scheduleLabels): array {
        $ownerLabel = match ($card['owner']) {
            PortalPledgeService::OWNER_ME        => gettext('You'),
            PortalPledgeService::OWNER_HOUSEHOLD => sprintf(gettext('%s household'), $card['ownerName']),
            default                              => $card['ownerName'],
        };
        $card['lines'] = array_map(static fn (array $line): array => $line + [
            'amountPerGiftText' => $line['amountPerGift'] === null ? null : CurrencyFormatter::format($line['amountPerGift']),
            'pledgedText'       => CurrencyFormatter::format($line['pledged']),
            'givenText'         => CurrencyFormatter::format($line['given']),
            'remainingText'     => CurrencyFormatter::format($line['remaining']),
        ], $card['lines']);

        return $card + [
            'ownerLabel'    => $ownerLabel,
            'fundNames'     => implode(', ', array_column($card['lines'], 'fundName')),
            'scheduleLabel' => $scheduleLabels[$card['schedule']] ?? $card['schedule'],
            'pledgedText'   => CurrencyFormatter::format($card['pledged']),
            'givenText'     => CurrencyFormatter::format($card['given']),
            'remainingText' => CurrencyFormatter::format($card['remaining']),
            'percent'       => $card['pledged'] > 0 ? (int) min(100, round($card['given'] / $card['pledged'] * 100)) : 0,
            'json'          => json_encode(array_intersect_key($card, array_flip(['id', 'fyId', 'owner', 'schedule', 'start', 'end', 'lines'])), JSON_THROW_ON_ERROR),
        ];
    }, $service->cards());
    $years = PortalPledgeService::pledgeYears();
    $today = DateTimeUtils::getTodayDate();
    // "Pledge again" for next year is offered in the last month of the fiscal year (D19).
    $pledgeAgain = (new \DateTimeImmutable($years[0]['endDate']))->modify('-1 month') < new \DateTimeImmutable($today);

    return PortalTwig::render($response, 'giving/pledges.html.twig', [
        'pageTitle'             => gettext('My Pledges'),
        'pledges'               => $pledges,
        'funds'                 => $service->funds(),
        'canPledgeForHousehold' => $service->canPledgeForHousehold(),
        'showHouseholdNote'     => $scope->familyId !== null && !$scope->household,
        'pledgeAgain'           => $pledgeAgain ? $years[1] : null,
        'scheduleLabels'        => array_intersect_key($scheduleLabels, array_flip(PortalPledgeService::SCHEDULES)),
        'givingConfig'          => [
            'apiBase'  => SystemURLs::getRootPath() . '/api/portal/giving/pledges',
            'today'    => $today,
            'years'    => $years,
            'currency' => CurrencyFormatter::toArray(),
        ],
    ], PortalNav::GIVING);
};

$group->get('/giving/statement', function (Request $request, Response $response) use ($portalGivingActor, $portalGivingTabs, $portalOwnStatement, $receivesHouseholdStatement): Response {
    $actor = $portalGivingActor($request);
    if (LoginAsPerson::isActive() && !$portalGivingTabs($actor)) {
        throw new HttpNotFoundException($request);
    }
    if (!$actor || !$actor->getFamily()) {
        return PortalTwig::render(
            $response,
            'family/none.html.twig',
            [
                'pageTitle' => gettext('You are not currently associated with a family'),
                'officeEmail' => trim(ChurchMetaData::getChurchEmail()),
                'officePhone' => trim(ChurchMetaData::getChurchPhone()),
                'officePhoneHref' => preg_replace('/[^0-9+]/', '', ChurchMetaData::getChurchPhone()),
            ],
            PortalNav::GIVING
        );
    }

    if (GivingStatementService::statementsBlocked()) {
        throw new HttpNotFoundException($request);
    }

    $previousEndYear = GivingStatementService::currentYear() - 1;
    $year = (int) ($request->getQueryParams()['year'] ?? $previousEndYear);
    if ($year > GivingStatementService::currentYear()) {
        throw new HttpNotFoundException($request);
    }
    if ($year < 1990) {
        $year = $previousEndYear;
    }
    $period = GivingStatementService::periodForYear($year);

    $family = $actor->getFamily();
    $isHousehold = $receivesHouseholdStatement($family, $actor);
    if (!$isHousehold) {
        // My Giving explains who receives statements when the member's own gifts are hidden.
        if (!$portalGivingTabs($actor)) {
            return $response->withStatus(303)->withHeader('Location', SystemURLs::getRootPath() . '/portal/giving');
        }
        // A head of household under 18 holds the household grant but is not a household adult.
        $own = (new PortalGivingHistoryService($actor, GivingScope::forPortal($actor)))->statement($year, creditedOnly: true);
        if ($own !== null) {
            return $portalOwnStatement($response, $own, $year);
        }
    }
    $criteria = ['dateStart' => $period['startDate'], 'dateEnd' => $period['endDate']] + GivingStatementService::criteriaFromQuery(['familyId' => $family->getId()]);

    // Only someone who receives the household statement gets the family's gifts.
    $groups = $isHousehold ? GivingStatementService::paymentsByStatement($criteria, GivingStatementService::MODE_HOUSEHOLD) : [];
    $statements = $isHousehold
        ? GivingStatementService::families($groups, false, 0, GivingStatementService::donatedByStatement($criteria, GivingStatementService::MODE_HOUSEHOLD, $groups))
        : [];
    if ($statements === []) {
        $statements = [GivingStatementService::emptyStatement($family, $isHousehold ? $family->getName() : $actor->getFullName())];
    }

    $fileLabel = GivingStatementService::fileLabel($year, $family->getName());

    $pdf = (new MpdfRenderer())->renderToString('tax-report', fn (): array => GivingStatementService::document($statements, $criteria['dateStart'], $criteria['dateEnd'], false, $criteria['asOf']));
    return PdfResponse::create($response, $pdf, $fileLabel);
});

// My Giving: the Giving tab, and the whole page while the tabs are off. The gifts and the
// member's own statement (RFC 0004 GIV-30, D3) follow the tabs; master's household statement
// stays with a head of household whatever the tabs, and with a spouse who holds the household
// grant, except during Login as Person, where it follows the tabs too.
$portalGivingPage = static function (Request $request, Response $response, ?Person $actor) use ($portalGivingTabs, $receivesHouseholdStatement): Response {
    $showGifts = $portalGivingTabs($actor);
    $family = $actor?->getFamily();
    $givingHidden = LoginAsPerson::isActive() && !$showGifts;
    $householdStatement = !$givingHidden && $family !== null && $receivesHouseholdStatement($family, $actor);
    $currentYear = GivingStatementService::currentYear();
    $previousYear = $currentYear - 1;
    $history = $showGifts ? new PortalGivingHistoryService($actor, GivingScope::forPortal($actor)) : null;

    $yearValues = [$currentYear => true];
    $givingYears = [];
    if ($householdStatement) {
        $firstYear = min($currentYear, GivingStatementService::yearForDate($family->getDateEntered('Y-m-d') ?: date('Y-m-d')));
        for ($value = $currentYear; $value >= $firstYear; --$value) {
            $yearValues[$value] = true;
        }
    }
    $familyGiftYears = $householdStatement
        ? GivingStatementService::giftYears(PledgeQuery::create()->filterByFamId((int) $family->getId())->filterByPledgeOrPayment('Payment'))
        : [];
    // A gift can be dated before the family record was created, so its year joins the choices.
    foreach (array_merge($familyGiftYears, $history?->giftYears() ?? [], $history?->donatedYears() ?? []) as $value) {
        $yearValues[$value] = true;
        $givingYears[$value] = true;
    }
    krsort($yearValues);
    $yearValues = array_filter($yearValues, static fn (int $value): bool => $value <= $currentYear, ARRAY_FILTER_USE_KEY);
    $years = array_map(static fn (int $value): array => [
        'value'     => $value,
        'label'     => GivingStatementService::yearLabel($value),
        'noGiving'  => ($householdStatement || $showGifts) && !isset($givingYears[$value]),
        'hasGiving' => isset($givingYears[$value]),
    ], array_keys($yearValues));

    // The last completed year, whose statement is final; the year in progress when it is the only one.
    $default = isset($yearValues[$previousYear]) ? $previousYear : $currentYear;
    $year = (int) ($request->getQueryParams()['year'] ?? $default);
    if (!isset($yearValues[$year])) {
        $year = $default;
    }

    $data = $history?->year($year, $householdStatement);
    $donated = $history?->donatedExpenses($year) ?? [];
    $own = $data !== null && ($data['rows'] !== [] || $donated !== []) ? $history->statement($year) : null;
    // Under household statements a head's own statement is the household's: offer it once.
    $ownIsHousehold = $own !== null && $householdStatement
        && GivingStatementService::mode() === GivingStatementService::MODE_HOUSEHOLD
        && array_key_first($own['groups']) === 'family-' . $family->getId();
    $money = static fn (float $amount): string => CurrencyFormatter::format($amount);

    return PortalTwig::render(
        $response,
        'giving/index.html.twig',
        [
            'pageTitle'          => gettext('My Giving'),
            'showGifts'          => $showGifts,
            'years'              => $years,
            'year'               => $year,
            'isHousehold'        => $householdStatement,
            'householdGifts'     => $history?->isHousehold() ?? false,
            'householdStatement' => $householdStatement,
            'givingHidden'       => $givingHidden,
            'ownStatement'       => $own !== null && !$ownIsHousehold,
            'statementsBlocked'  => GivingStatementService::statementsBlocked(),
            'rows'               => array_map(static fn (array $row): array => $row + ['amountText' => $money($row['amount'])], $data['rows'] ?? []),
            'funds'              => array_map(static fn (array $fund): array => $fund + ['totalText' => $money($fund['total'])], $data['funds'] ?? []),
            'totalText'          => $money($data['total'] ?? 0.0),
            'donated'            => $donated,
        ],
        PortalNav::GIVING
    );
};

// GET /portal/giving?year= — My Giving opens on the Giving tab.
$group->get('/giving', function (Request $request, Response $response) use ($portalGivingActor, $portalGivingPage): Response {
    return $portalGivingPage($request, $response, $portalGivingActor($request));
});

// GET /portal/giving/pledges — the Pledges tab.
$group->get('/giving/pledges', function (Request $request, Response $response) use ($portalGivingActor, $portalGivingTabs, $portalPledgesPage): Response {
    $actor = $portalGivingActor($request);
    if (!$portalGivingTabs($actor)) {
        return $response->withStatus(303)->withHeader('Location', SystemURLs::getRootPath() . '/portal/giving');
    }

    return $portalPledgesPage($response, $actor);
});

// GET /portal/giving/{year}/statement — the member's statement for the year as a PDF,
// or a giving summary of their own gifts when sGivingStatementMode gives them none.
$group->get('/giving/{year:[0-9]{4}}/statement', function (Request $request, Response $response, array $args) use ($portalGivingActor, $portalGivingTabs, $portalOwnStatement): Response {
    $actor = $portalGivingActor($request);
    if (!$portalGivingTabs($actor)) {
        throw new HttpNotFoundException($request);
    }
    $year = (int) $args['year'];
    $found = GivingStatementService::statementsBlocked() || $year > GivingStatementService::currentYear() ? null : (new PortalGivingHistoryService($actor, GivingScope::forPortal($actor)))->statement($year);
    if ($found === null) {
        throw new HttpNotFoundException($request);
    }

    return $portalOwnStatement($response, $found, $year);
})->add(RequirePortalCapability::any(CorePortalCapabilities::GIVING_PLEDGES));
