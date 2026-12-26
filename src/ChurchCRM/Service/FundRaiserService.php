<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\DonatedItemQuery;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\FundRaiser;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\Map\DonatedItemTableMap;
use ChurchCRM\model\ChurchCRM\Map\PaddleNumTableMap;
use ChurchCRM\model\ChurchCRM\MultibuyQuery;
use ChurchCRM\model\ChurchCRM\PaddleNum;
use ChurchCRM\model\ChurchCRM\PaddleNumQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Service class for Fundraiser module aggregations.
 *
 * All queries use Perpl ORM (Query classes + TableMap constants).
 * Raw SQL / Propel::getConnection() is intentionally absent — every
 * access goes through the ORM layer for consistency and type safety.
 */
class FundRaiserService
{
    private \Psr\Log\LoggerInterface $logger;

    public function __construct()
    {
        $this->logger = LoggerUtils::getAppLogger();
    }

    /**
     * Deletes a fundraiser that has no donated items or buyer paddle numbers.
     * Returns 0 once it is gone, otherwise the number of blocking records.
     *
     * The fundraiser row is locked while items and paddle numbers are counted,
     * and every write takes a shared lock on the same row (DonatedItem::preSave,
     * PaddleNum::preSave), so a record saved at the same moment either lands
     * before the count or is refused.
     */
    public function deleteIfEmpty(int $id, ?ConnectionInterface $con = null): int
    {
        $con ??= Propel::getServiceContainer()->getWriteConnection(DonatedItemTableMap::DATABASE_NAME);

        return $con->transaction(function () use ($id, $con): int {
            $stmt = $con->prepare('SELECT fr_ID FROM fundraiser_fr WHERE fr_ID = :id FOR UPDATE');
            $stmt->execute([':id' => $id]);
            if ($stmt->fetch() === false) {
                return 0;
            }

            $itemCount = DonatedItemQuery::create()->filterByFrId($id)->count($con);
            if ($itemCount > 0) {
                return $itemCount;
            }

            $buyerCount = PaddleNumQuery::create()->filterByPnFrId($id)->count($con);
            if ($buyerCount > 0) {
                return $buyerCount;
            }

            FundRaiserQuery::create()->filterById($id)->delete($con);

            return 0;
        });
    }

    /**
     * Takes a shared lock on the fundraiser row inside the caller's transaction and
     * refuses the write when the fundraiser is gone. Raw SQL: the ORM has no row lock.
     */
    public static function lockForItemWrite(int $fundraiserId, ?ConnectionInterface $con = null): void
    {
        $con ??= Propel::getServiceContainer()->getWriteConnection(DonatedItemTableMap::DATABASE_NAME);
        $stmt = $con->prepare('SELECT fr_ID FROM fundraiser_fr WHERE fr_ID = :id LOCK IN SHARE MODE');
        $stmt->execute([':id' => $fundraiserId]);
        if ($stmt->fetch() === false) {
            throw new \RuntimeException(gettext('Fundraiser not found'));
        }
    }

    /**
     * Serialize changes to paddle assignments and multibuy purchases with item writes.
     */
    public static function lockForPaddleChange(int $fundraiserId, ConnectionInterface $con): bool
    {
        return FundRaiserQuery::create()->filterById($fundraiserId)->select(['Id'])->lockForUpdate()->findOne($con) !== null;
    }

    /**
     * Whether the write failed because another buyer holds the number in the fundraiser.
     */
    public static function isPaddleNumberConflict(\Throwable $error): bool
    {
        for ($cursor = $error; $cursor !== null; $cursor = $cursor->getPrevious()) {
            if ($cursor instanceof \PDOException && (int) ($cursor->errorInfo[1] ?? 0) === 1062
                && str_contains($cursor->getMessage(), 'paddlenum_pn_fr_num_uidx')) {
                return true;
            }
        }

        return false;
    }

    public function hasPaddleMultibuyPurchases(int $fundraiserId, int $personId, int $paddleId, ConnectionInterface $con): bool
    {
        if (PaddleNumQuery::create()->filterByPnFrId($fundraiserId)->filterByPnPerId($personId)
            ->filterByPnId($paddleId, Criteria::NOT_EQUAL)->exists($con)) {
            return false;
        }

        $itemIds = DonatedItemQuery::create()->filterByFrId($fundraiserId)->select(['Id'])->find($con)->toArray();

        return $itemIds !== [] && MultibuyQuery::create()->filterByMbItemId($itemIds)->filterByMbPerId($personId)->exists($con);
    }

    public function getMultibuyItemsForBuyer(int $fundraiserId, ?int $buyerId, ?ConnectionInterface $con = null): iterable
    {
        $query = DonatedItemQuery::create()->filterByFrId($fundraiserId);
        $purchasedIds = $buyerId === null ? [] : MultibuyQuery::create()
            ->filterByMbPerId($buyerId)->select(['MbItemId'])->find($con)->toArray();

        if ($purchasedIds === []) {
            return $query->filterByMultibuy(1)->find($con);
        }

        // A historical purchase remains editable after its item type changes.
        return $query->condition('multibuy', 'DonatedItem.Multibuy = ?', 1)
            ->condition('purchased', 'DonatedItem.Id IN ?', $purchasedIds)
            ->where(['multibuy', 'purchased'], Criteria::LOGICAL_OR)
            ->find($con);
    }

    /**
     * Returns an associative array keyed by fundraiser ID, with per-fundraiser
     * aggregates needed by the landing-page DataTable.
     *
     * Each value is:
     *   [
     *     'items'   => int,    // donated item count
     *     'raised'  => float,  // sold items (buyer > 0 AND sell > 0) plus multibuy quantity x sell-price
     *     'est'     => float,  // SUM di_estprice
     *     'buyers'  => int,    // paddle number count
     *   ]
     *
     * Batched ORM queries, zero per-row N+1.
     *
     * @param  int[] $fundraiserIds When provided and non-empty, limits the aggregation
     *                              to only these fundraiser IDs (avoids full-table scans
     *                              on large installs when the listing is filtered).
     * @return array<int, array{items:int, raised:float, est:float, buyers:int}>
     */
    public function getListSummaries(array $fundraiserIds = []): array
    {
        if (empty($fundraiserIds)) {
            return [];
        }

        $this->logger->debug('FundRaiserService::getListSummaries — fetching aggregates');

        // -- Items aggregates ------------------------------------------------
        // "Raised" mirrors getViewModel(): single-buyer sales here, multibuy purchases added below.
        $itemQuery = DonatedItemQuery::create();
        if (!empty($fundraiserIds)) {
            $itemQuery->filterByFrId($fundraiserIds);
        }
        $itemRows = $itemQuery
            ->addAsColumn('frId', DonatedItemTableMap::COL_DI_FR_ID)
            ->addAsColumn('items', 'COUNT(*)')
            ->addAsColumn('est', 'COALESCE(SUM(' . DonatedItemTableMap::COL_DI_ESTPRICE . '), 0)')
            ->groupBy('FrId')
            ->select(['frId', 'items', 'est'])
            ->find();

        $summaries = [];
        foreach ($itemRows as $row) {
            $id             = (int) $row['frId'];
            $summaries[$id] = [
                'items'  => (int)   $row['items'],
                'raised' => 0.0,
                'est'    => (float) $row['est'],
                'buyers' => 0,
            ];
        }

        foreach ($this->getSingleBuyerSales($fundraiserIds) as $id => $sales) {
            $summaries[$id]['raised'] += array_sum($sales);
        }

        foreach ($this->getMultibuySales($fundraiserIds) as $id => $sales) {
            $summaries[$id]['raised'] += array_sum(array_column($sales, 'total'));
        }

        // -- Buyer aggregates ------------------------------------------------
        $buyerQuery = PaddleNumQuery::create();
        if (!empty($fundraiserIds)) {
            $buyerQuery->filterByPnFrId($fundraiserIds);
        }
        $buyerRows = $buyerQuery
            ->addAsColumn('frId', PaddleNumTableMap::COL_PN_FR_ID)
            ->addAsColumn('buyers', 'COUNT(*)')
            ->groupBy('PnFrId')
            ->select(['frId', 'buyers'])
            ->find();

        foreach ($buyerRows as $row) {
            $id = (int) $row['frId'];
            if (!isset($summaries[$id])) {
                $summaries[$id] = ['items' => 0, 'raised' => 0.0, 'est' => 0.0, 'buyers' => 0];
            }
            $summaries[$id]['buyers'] = (int) $row['buyers'];
        }

        $this->logger->debug('FundRaiserService::getListSummaries — done', ['count' => count($summaries)]);

        return $summaries;
    }

    /**
     * Returns aggregate statistics for a single fundraiser view page.
     *
     * Loads item and paddle-number data via ORM and computes aggregates in PHP —
     * avoids complex sub-queries while keeping zero per-row N+1.
     *
     * @return array{
     *   items: int,
     *   itemsSold: int,
     *   multibuyQuantities: array<int, int>,
     *   unassignedSaleItemIds: int[],  // recorded single-buyer sales whose buyer holds no paddle; not counted until reconciled
     *   sellThroughPct: float,
     *   totalRaised: float,
     *   avgSalePrice: float,
     *   highestSale: float,
     *   totalEstValue: float,
     *   totalMaterialValue: float,
     *   buyers: int,
     *   totalRaised_formatted: string,
     *   avgSalePrice_formatted: string,
     *   highestSale_formatted: string,
     *   totalEstValue_formatted: string,
     *   totalMaterialValue_formatted: string,
     * }
     */
    public function getViewModel(int $id): array
    {
        $this->logger->debug('FundRaiserService::getViewModel', ['id' => $id]);

        // -- Item stats via ORM object iteration (no raw SQL) -----------------
        $items = DonatedItemQuery::create()
            ->filterByFrId($id)
            ->find();

        $itemsTotal    = count($items);
        $unassignedSaleItemIds = [];
        $itemsSold     = 0;
        $unitsSold     = 0;
        $totalRaised   = 0.0;
        $highestSale   = 0.0;
        $totalEstValue = 0.0;
        $totalMatValue = 0.0;

        $singleBuyerSales   = $this->getSingleBuyerSales([$id])[$id] ?? [];
        $multibuySales      = $this->getMultibuySales([$id])[$id] ?? [];
        $multibuyQuantities = array_map(static fn (array $sale): int => $sale['quantity'], $multibuySales);

        foreach ($items as $item) {
            $sell = (float) $item->getSellprice();
            $est  = (float) $item->getEstprice();
            $mat  = (float) $item->getMaterialValue();
            $totalEstValue += $est;
            $totalMatValue += $mat;
            $isSingleSale = isset($singleBuyerSales[$item->getId()]);
            if (!$isSingleSale && $sell > 0 && $item->getBuyerId() !== null) {
                $unassignedSaleItemIds[] = $item->getId();
            }
            $multibuy     = $multibuySales[$item->getId()] ?? null;
            if (!$isSingleSale && $multibuy === null) {
                continue;
            }
            $itemsSold++;
            if ($isSingleSale) {
                $unitsSold++;
                $totalRaised += $sell;
            }
            if ($multibuy !== null) {
                $unitsSold += $multibuy['quantity'];
                $totalRaised += $multibuy['total'];
            }
            $highestSale = max($highestSale, $sell);
        }

        $sellThroughPct = $itemsTotal > 0
            ? round(($itemsSold / $itemsTotal) * 100, 1)
            : 0.0;
        $avgSalePrice = $unitsSold > 0
            ? round($totalRaised / $unitsSold, 2)
            : 0.0;

        // -- Buyer count via ORM ----------------------------------------------
        $buyers = PaddleNumQuery::create()
            ->filterByPnFrId($id)
            ->count();

        return [
            'items'                        => $itemsTotal,
            'itemsSold'                    => $itemsSold,
            'multibuyQuantities'           => $multibuyQuantities,
            'unassignedSaleItemIds'        => $unassignedSaleItemIds,
            'sellThroughPct'               => $sellThroughPct,
            'totalRaised'                  => $totalRaised,
            'avgSalePrice'                 => $avgSalePrice,
            'highestSale'                  => $highestSale,
            'totalEstValue'                => $totalEstValue,
            'totalMaterialValue'           => $totalMatValue,
            'buyers'                       => $buyers,
            'totalRaised_formatted'        => CurrencyFormatter::format($totalRaised),
            'avgSalePrice_formatted'       => CurrencyFormatter::format($avgSalePrice),
            'highestSale_formatted'        => CurrencyFormatter::format($highestSale),
            'totalEstValue_formatted'      => CurrencyFormatter::format($totalEstValue),
            'totalMaterialValue_formatted' => CurrencyFormatter::format($totalMatValue),
        ];
    }

    /**
     * Returns this-fiscal-year aggregates for the landing-page stat widgets.
     *
     * "This fiscal year" means fundraisers whose fr_date falls within the current fiscal year
     * as determined by FiscalYearUtils (respects the iFYMonth system configuration).
     * Previously used a calendar year (Jan 1–Dec 31); this was updated in issue #9378.
     *
     * @return array{activeCount:int, raisedThisYear:float, itemsThisYear:int, buyersThisYear:int}
     */
    public function getWidgetStats(): array
    {
        $this->logger->debug('FundRaiserService::getWidgetStats');

        // Use fiscal year boundaries instead of calendar year
        $fyDates   = FiscalYearUtils::getFiscalYearDatesById(FiscalYearUtils::getCurrentFiscalYearId());
        $yearStart = $fyDates['startDate'];
        $yearEnd   = $fyDates['endDate'];

        $activeCount = count($this->getActiveFundraiserCollection());

        // This-fiscal-year fundraiser IDs (step 1 of 2-step approach)
        $yearIds = FundRaiserQuery::create()
            ->filterByDate(['min' => $yearStart, 'max' => $yearEnd])
            ->select(['Id'])
            ->find()
            ->toArray();

        $raisedThisYear = 0.0;
        $itemsThisYear  = 0;
        $buyersThisYear = 0;

        if (!empty($yearIds)) {
            $itemsThisYear = DonatedItemQuery::create()->filterByFrId($yearIds)->count();

            foreach ($this->getSingleBuyerSales($yearIds) as $sales) {
                $raisedThisYear += array_sum($sales);
            }
            foreach ($this->getMultibuySales($yearIds) as $sales) {
                $raisedThisYear += array_sum(array_column($sales, 'total'));
            }

            // Buyer count for this fiscal year's fundraisers
            $buyersThisYear = PaddleNumQuery::create()
                ->filterByPnFrId($yearIds)
                ->count();
        }

        return [
            'activeCount'    => $activeCount,
            'raisedThisYear' => $raisedThisYear,
            'itemsThisYear'  => $itemsThisYear,
            'buyersThisYear' => $buyersThisYear,
        ];
    }

    /**
     * Single-buyer sales per fundraiser and item id => sell price. As on Buyer Statements, a sale
     * counts only while its buyer holds a paddle number in the item's fundraiser. The recorded
     * buyer and price stay on the item until staff change them.
     *
     * @param  int[] $fundraiserIds
     * @return array<int, array<int, float>>
     */
    private function getSingleBuyerSales(array $fundraiserIds): array
    {
        $paddleHolders = [];
        foreach (PaddleNumQuery::create()->filterByPnFrId($fundraiserIds)->find() as $paddle) {
            if ($paddle->getPnPerId() !== null) {
                $paddleHolders[$paddle->getPnFrId()][$paddle->getPnPerId()] = true;
            }
        }

        $sales = [];
        foreach (DonatedItemQuery::create()->filterByFrId($fundraiserIds)->find() as $item) {
            $frId    = (int) $item->getFrId();
            $buyerId = $item->getBuyerId();
            $price   = (float) $item->getSellprice();
            // Only sales with an assigned buyer and a paddle count.
            if ($price > 0 && $buyerId !== null && isset($paddleHolders[$frId][$buyerId])) {
                $sales[$frId][$item->getId()] = $price;
            }
        }

        return $sales;
    }

    /**
     * Multibuy purchases per fundraiser and item. As on Buyer Statements, a purchase counts
     * only while its buyer holds a paddle number in the item's fundraiser.
     *
     * @param  int[] $fundraiserIds
     * @return array<int, array<int, array{quantity:int, total:float}>>
     */
    private function getMultibuySales(array $fundraiserIds): array
    {
        $items = [];
        foreach (DonatedItemQuery::create()->filterByFrId($fundraiserIds)->find() as $item) {
            $items[$item->getId()] = $item;
        }
        if ($items === []) {
            return [];
        }

        $paddleHolders = [];
        foreach (PaddleNumQuery::create()->filterByPnFrId($fundraiserIds)->find() as $paddle) {
            if ($paddle->getPnPerId() !== null) {
                $paddleHolders[$paddle->getPnFrId()][$paddle->getPnPerId()] = true;
            }
        }

        $sales = [];
        foreach (MultibuyQuery::create()->filterByMbItemId(array_keys($items))->find() as $row) {
            $item     = $items[$row->getMbItemId()];
            $frId     = (int) $item->getFrId();
            $quantity = (int) $row->getMbCount();
            if ($quantity <= 0 || !isset($paddleHolders[$frId][$row->getMbPerId()])) {
                continue;
            }
            $sale = $sales[$frId][$item->getId()] ?? ['quantity' => 0, 'total' => 0.0];
            $sale['quantity'] += $quantity;
            $sale['total'] += round($quantity * (float) $item->getSellprice(), 2);
            $sales[$frId][$item->getId()] = $sale;
        }

        return $sales;
    }

    /**
     * Returns the count of fundraisers not Closed AND not archived by end date.
     *
     * Used by the navigation menu counter. Callers are responsible for any
     * session-level caching (e.g. storing in $_SESSION['iFundraiserActiveCount']
     * and invalidating on state changes).
     *
     * Mirrors getWidgetStats() and fundraiser.php active/archived split logic
     * so the sidebar badge matches the stat card and table.
     */
    public function getActiveFundraiserCount(): int
    {
        $this->logger->debug('FundRaiserService::getActiveFundraiserCount');
        return count($this->getActiveFundraiserCollection());
    }

    /**
     * Why a fundraiser cannot be deleted, or null when it can. Donated items and buyer
     * paddle numbers must be removed first so deletion never destroys auction records.
     */
    public function getDeleteBlocker(int $fundraiserId): ?string
    {
        $itemCount = DonatedItemQuery::create()->filterByFrId($fundraiserId)->count();
        if ($itemCount > 0) {
            return sprintf(
                gettext('Cannot delete fundraiser: %d donated items are still associated. Remove the items first.'),
                $itemCount
            );
        }

        $buyerCount = PaddleNumQuery::create()->filterByPnFrId($fundraiserId)->count();
        if ($buyerCount > 0) {
            return sprintf(
                gettext('Cannot delete fundraiser: %d buyer numbers are still assigned. Clear the buyer numbers first.'),
                $buyerCount
            );
        }

        return null;
    }

    /**
     * The paddle number to suggest for a new buyer: one past the highest number in use.
     */
    public function getNextPaddleNumber(int $fundraiserId): int
    {
        $highest = PaddleNumQuery::create()
            ->filterByPnFrId($fundraiserId)
            ->orderByPnNum(Criteria::DESC)
            ->findOne();

        return $highest !== null ? (int) $highest->getPnNum() + 1 : 1;
    }

    /**
     * Gives the next free paddle numbers, in the order given, to the people who are not yet
     * buyers in the fundraiser. IDs that no longer match a person record are skipped.
     *
     * @param  int[] $personIds
     * @return array{added: int, existing: int}|null null when the fundraiser is gone
     */
    public function addBuyers(int $fundraiserId, array $personIds): ?array
    {
        $con = Propel::getServiceContainer()->getWriteConnection(PaddleNumTableMap::DATABASE_NAME);

        return $con->transaction(function () use ($fundraiserId, $personIds, $con): ?array {
            if (!self::lockForPaddleChange($fundraiserId, $con)) {
                return null;
            }

            $existingPersonIds = [];
            foreach (PersonQuery::create()->filterById($personIds)->find($con) as $person) {
                $existingPersonIds[$person->getId()] = true;
            }

            $nextNumber = 1;
            $buyerIds   = [];
            foreach (PaddleNumQuery::create()->filterByPnFrId($fundraiserId)->find($con) as $paddle) {
                $buyerIds[$paddle->getPnPerId()] = true;
                $nextNumber = max($nextNumber, $paddle->getPnNum() + 1);
            }

            $result = ['added' => 0, 'existing' => 0];
            foreach (array_unique($personIds) as $personId) {
                if (!isset($existingPersonIds[$personId])) {
                    continue;
                }
                if (isset($buyerIds[$personId])) {
                    $result['existing']++;
                    continue;
                }
                (new PaddleNum())
                    ->setPnNum($nextNumber)
                    ->setPnFrId($fundraiserId)
                    ->setPnPerId($personId)
                    ->save($con);
                $nextNumber++;
                $result['added']++;
            }

            return $result;
        });
    }

    /**
     * Why the person cannot be recorded as the buyer of an item in the fundraiser, or null when
     * they can. A sale counts only while its buyer holds a paddle number in the item's
     * fundraiser, so a buyer without one is refused. An unassigned buyer records no sale.
     *
     * Call it inside the sale's transaction, before the item is saved. It reads the latest
     * committed buyer numbers and holds a share lock on the buyer's number until the sale
     * commits: a removal or reassignment saved first refuses the sale, and one saved later
     * waits for the sale and then leaves its recorded buyer and price in place.
     */
    public function getBuyerBlocker(int $fundraiserId, ?int $buyerId, ConnectionInterface $con): ?string
    {
        if ($buyerId === null) {
            return null;
        }

        $holdsPaddle = $buyerId > 0 && PaddleNumQuery::create()
            ->filterByPnFrId($fundraiserId)
            ->filterByPnPerId($buyerId)
            ->lockForShare()
            ->exists($con);

        return $holdsPaddle
            ? null
            : gettext('The buyer has no buyer number in this fundraiser. Add them to the buyer list, then record the sale.');
    }

    public function isPaddleNumberTaken(int $fundraiserId, int $number, int $exceptPaddleId = 0): bool
    {
        return PaddleNumQuery::create()
            ->filterByPnFrId($fundraiserId)
            ->filterByPnNum($number)
            ->filterByPnId($exceptPaddleId, Criteria::NOT_EQUAL)
            ->exists();
    }

    /**
     * Returns scalar rows for fundraisers that are not Closed AND not past their end date.
     * Used by both getWidgetStats() and getActiveFundraiserCount() to avoid code duplication.
     * Mirrors the active/archived split logic in fundraiser.php.
     *
     * Uses a DB-level status filter and column projection to avoid full ORM hydration —
     * returns lightweight associative rows instead of hydrated FundRaiser objects.
     *
     * @return array<int, array{Id:string, Date:string|null, EndDate:string|null, Status:string|null}>
     */
    private function getActiveFundraiserCollection(): array
    {
        $todayDate = DateTimeUtils::getTodayDate();
        $activeFundraisers = [];

        // Filter Closed fundraisers at the DB level; project only the columns we need
        // to avoid fully hydrating every row as a Propel object.
        $candidates = FundRaiserQuery::create()
            ->filterByStatus('Closed', \Propel\Runtime\ActiveQuery\Criteria::NOT_EQUAL)
            ->_or()->filterByStatus(null)  // MySQL: NULL != 'Closed' is UNKNOWN, not TRUE — include NULL-status rows explicitly
            ->select(['Id', 'Date', 'EndDate', 'Status'])
            ->find();

        foreach ($candidates as $row) {
            $status  = $row['Status'] ?? 'Active';
            $endDate = $row['EndDate'];

            // Fundraisers with Active or Planning status and no explicit end date are
            // open-ended — always count them as active. Falling back to the start date
            // (Date) would silently archive such fundraisers the day after they started.
            if ($endDate === null && in_array($status, ['Active', 'Planning'], true)) {
                $activeFundraisers[] = $row;
                continue;
            }

            $effectiveEnd = $endDate ?? $row['Date'];
            if ($effectiveEnd !== null && $effectiveEnd < $todayDate) {
                continue;
            }

            $activeFundraisers[] = $row;
        }

        return $activeFundraisers;
    }

    /**
     * Applies optional Tier-1 fields (endDate, status, goalAmount, type, fundId) from an
     * input array to a FundRaiser model. Shared by the REST API and the legacy MVC editor
     * form so both surfaces validate identically instead of duplicating the rules.
     *
     * Callers only pass the fields they received; all guards use array_key_exists() so
     * omitted fields are never touched. $fr->getDate() (the start date) must already be
     * set before calling this, since the end-date check compares against it.
     *
     * @param  array<string, mixed> $input
     * @return string|null Gettext error message on validation failure, or null on success.
     */
    public function applyFields(FundRaiser $fr, array $input): ?string
    {
        if (array_key_exists('endDate', $input)) {
            $endDate = trim((string) ($input['endDate'] ?? ''));
            if ($endDate !== '') {
                $parsedEnd = DateTimeUtils::parseDatePicker($endDate, true);
                if ($parsedEnd === null) {
                    return gettext('Not a valid end date');
                }
                // End date must not precede start date. Compare Y-m-d strings (not DateTime
                // instants) so this holds regardless of what timezone Propel hydrated onto
                // the stored start date.
                $startDate = $fr->getDate();
                if ($startDate !== null && $parsedEnd < $startDate->format('Y-m-d')) {
                    return gettext('End date must be on or after the start date');
                }
                $fr->setEndDate($parsedEnd);
            } else {
                $fr->setEndDate(null);
            }
        }
        if (array_key_exists('status', $input)) {
            $status = (string) ($input['status'] ?? 'Active');
            if (!in_array($status, ['Planning', 'Active', 'Closed'], true)) {
                return gettext('Invalid status value');
            }
            $fr->setStatus($status);
        }
        if (array_key_exists('goalAmount', $input)) {
            $goal = $input['goalAmount'];
            if ($goal !== null && $goal !== '') {
                if (!is_numeric($goal)) {
                    return gettext('goalAmount must be a non-negative number');
                }
                $goalFloat = (float) $goal;
                if ($goalFloat < 0) {
                    return gettext('goalAmount must be non-negative');
                }
                $fr->setGoalAmount($goalFloat);
            } else {
                $fr->setGoalAmount(null);
            }
        }
        if (array_key_exists('type', $input)) {
            $type         = (string) ($input['type'] ?? 'Auction');
            $allowedTypes = ['Silent Auction', 'Live Auction', 'Raffle', 'Gala', 'Mixed', 'Auction'];
            if (!in_array($type, $allowedTypes, true)) {
                return gettext('Invalid type value');
            }
            $fr->setType($type);
        }
        if (array_key_exists('fundId', $input)) {
            $fundId = $input['fundId'];
            if ($fundId !== null && $fundId !== '') {
                $fundIdInt = (int) $fundId;
                if ($fundIdInt > 0 && DonationFundQuery::create()->findPk($fundIdInt) === null) {
                    return gettext('Donation fund not found');
                }
                $fr->setFundId($fundIdInt > 0 ? $fundIdInt : null);
            } else {
                $fr->setFundId(null);
            }
        }

        return null;
    }
}
