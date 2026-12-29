<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Giving by Person (#9313, GIV-43): pledged, given and remaining per person and
 * fund for a fiscal year, largest gifts first. Contributions by person, fund
 * giving by person, top contributors by fund and pledge progress by person are
 * this one table, filtered by fund.
 *
 * Only rows credited to a person are here; gifts to a family as a whole are in
 * the family pledge reports. A person's pledge counts their own gifts (D21).
 */
class GivingByPersonService
{
    /**
     * @return array<int, array{id: int, label: string}>
     */
    public static function fiscalYears(): array
    {
        return FiscalYearUtils::buildFiscalYearList((new FinancialService())->getOldestPledgeFyId());
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    public static function funds(): array
    {
        $funds = [];
        foreach (DonationFundQuery::create()->orderByOrder()->orderByName()->find() as $fund) {
            $funds[] = ['id' => (int) $fund->getId(), 'name' => (string) $fund->getName()];
        }

        return $funds;
    }

    /**
     * Defaults to the current fiscal year and every fund.
     *
     * @param array<string, mixed> $query
     * @return array{fyId: int, fundId: ?int}
     */
    public static function criteriaFromQuery(array $query): array
    {
        $fyId = InputUtils::filterInt($query['fyid'] ?? '');
        if (!in_array($fyId, array_column(self::fiscalYears(), 'id'), true)) {
            $fyId = FiscalYearUtils::getCurrentFiscalYearId();
        }
        $fundId = InputUtils::filterInt($query['fund'] ?? '');

        return [
            'fyId'   => $fyId,
            'fundId' => in_array($fundId, array_column(self::funds(), 'id'), true) ? $fundId : null,
        ];
    }

    /**
     * One row per person and fund, by amount given, then name.
     *
     * @return array<int, array{
     *   personId: int, name: string, deceased: bool, familyId: ?int, familyName: string, fundId: int, fundName: string,
     *   pledgedCents: int, givenCents: int, remainingCents: ?int,
     *   pledged: ?string, given: string, remaining: ?string, percent: ?string
     * }>
     */
    public static function rows(int $fyId, ?int $fundId = null): array
    {
        $query = PledgeQuery::create()
            ->filterByFyId($fyId)
            ->filterByPerId(null, Criteria::ISNOTNULL)
            ->leftJoinWithDonor()
            ->leftJoinWithFamily()
            ->leftJoinWithDonationFund();
        if ($fundId !== null) {
            $query->filterByFundId($fundId);
        }

        $rows = [];
        foreach ((new PledgeProgressService())->personProgress($query->find()) as $line) {
            $first = $line['pledges'][0] ?? $line['payments'][0];
            $pledgedCents = (int) round($line['pledged'] * 100);
            $givenCents = (int) round($line['given'] * 100);
            $hasPledge = $line['pledges'] !== [];
            $remainingCents = $hasPledge ? (int) round($line['remaining'] * 100) : null;
            $rows[] = [
                'personId'       => $line['personId'],
                'name'           => $first->getDonor()?->getFullName() ?? '#' . $line['personId'],
                'deceased'       => (bool) $first->getDonor()?->isDeceased(),
                'familyId'       => $line['familyId'],
                'familyName'     => $first->getFamily() !== null ? (string) $first->getFamily()->getName() : gettext('No family'),
                'fundId'         => $line['fundId'],
                'fundName'       => (string) $first->getDonationFund()?->getName(),
                'pledgedCents'   => $pledgedCents,
                'givenCents'     => $givenCents,
                'remainingCents' => $remainingCents,
                'pledged'        => $hasPledge ? CurrencyFormatter::format($pledgedCents / 100) : null,
                'given'          => CurrencyFormatter::format($givenCents / 100),
                'remaining'      => $hasPledge ? CurrencyFormatter::format($remainingCents / 100) : null,
                'percent'        => $hasPledge && $pledgedCents > 0 ? min(100, (int) round($givenCents * 100 / $pledgedCents)) . '%' : null,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['givenCents'], $a['name']] <=> [$a['givenCents'], $b['name']]);

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows from rows()
     *
     * @return array{0: string[], 1: array<int, array<int, string|int>>}
     */
    public static function csv(array $rows): array
    {
        $headers = [gettext('Person'), gettext('Family'), gettext('Fund'), gettext('Pledged'), gettext('Given'), gettext('Remaining'), gettext('Deceased')];
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = [
                $row['name'],
                $row['familyName'],
                $row['fundName'],
                number_format($row['pledgedCents'] / 100, 2, '.', ''),
                number_format($row['givenCents'] / 100, 2, '.', ''),
                $row['remainingCents'] === null ? '' : number_format($row['remainingCents'] / 100, 2, '.', ''),
                $row['deceased'] ? gettext('Yes') : '',
            ];
        }

        return [$headers, $lines];
    }

    public static function fileLabel(int $fyId, ?int $fundId): string
    {
        return 'GivingByPerson-' . $fyId . ($fundId === null ? '' : '-' . $fundId);
    }
}
