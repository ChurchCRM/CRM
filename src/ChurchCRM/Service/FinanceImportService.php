<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Exceptions\FinanceImportPreviewChangedException;
use ChurchCRM\Exceptions\FinanceImportRepairException;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FinanceImportReceipt;
use ChurchCRM\model\ChurchCRM\FinanceImportReceiptQuery;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use InvalidArgumentException;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Throwable;
use UnexpectedValueException;

final class FinanceImportService
{
    // Increment when the duplicate-review policy changes so pending drafts require a new review.
    public const int DUPLICATE_REVIEW_VERSION = 2;

    public function families(): array
    {
        return FamilyQuery::create()->orderByName()->orderById()->select(['Id', 'Name', 'Envelope', 'ExternalId', 'DateDeactivated'])->find()->getData();
    }

    public function matchFamilies(array $records, array $families): array
    {
        $byExternalId = [];
        $byEnvelope = [];
        $byName = [];
        foreach ($families as $family) {
            $externalId = (string) $family['ExternalId'];
            if ($externalId !== '') {
                $byExternalId[$externalId][] = $family['Id'];
            }
            if ($family['Envelope'] > 0) {
                $byEnvelope[$family['Envelope']][] = $family['Id'];
            }
            if ($family['Name'] !== '') {
                $byName[$family['Name']][] = $family['Id'];
            }
        }

        $matches = [];
        foreach ($records as $number => $record) {
            if (($record['skip'] ?? null) !== null) {
                continue;
            }
            $value = $record['family'];
            $envelope = ctype_digit($value) ? ltrim($value, '0') : '';
            $found = array_filter([
                'externalId' => $byExternalId[$value] ?? [],
                'envelope' => $byEnvelope[$envelope] ?? [],
                'name' => $byName[$value] ?? [],
            ]);
            $via = array_key_first($found);
            $id = $via !== null && count($found[$via]) === 1 ? (int) $found[$via][0] : null;
            $overlaps = [];
            if ($id !== null && $via === 'externalId') {
                foreach (['envelope', 'name'] as $other) {
                    $others = array_values(array_diff($found[$other] ?? [], [$id]));
                    if ($others !== []) {
                        $overlaps[$other] = $others;
                    }
                }
            }
            $matches[$number] = ['id' => $id, 'via' => $id === null ? null : $via, 'overlaps' => $overlaps];
        }

        return $matches;
    }

    public function resolveFamilies(array $matches, array $supplied, array $families): array
    {
        $familyIds = array_fill_keys(array_column($families, 'Id'), true);
        $resolved = [];
        foreach ($matches as $number => ['id' => $match, 'overlaps' => $overlaps]) {
            $selection = $match === null || $overlaps !== [] ? ($supplied[$number] ?? $match ?? '') : $match;
            if ($selection === 'skip') {
                $resolved[$number] = null;
                continue;
            }
            $id = filter_var($selection, FILTER_VALIDATE_INT);
            if ($id === false || !isset($familyIds[$id])) {
                throw new InvalidArgumentException(sprintf(gettext('Choose an existing family or skip CSV record %d.'), $number));
            }
            $resolved[$number] = $id;
        }

        return $resolved;
    }

    public function sourceFunds(array $records, array $matches): array
    {
        $values = array_values(array_unique(array_column(array_intersect_key($records, array_filter($matches)), 'fund')));
        sort($values, SORT_NATURAL | SORT_FLAG_CASE);

        return $values;
    }

    public function mapFunds(array $sources, array $choices, array $names): array
    {
        $funds = DonationFundQuery::create()->select(['Id', 'Name'])->find();
        $existing = array_column($funds->getData(), 'Name', 'Id');
        $mapped = [];
        foreach ($sources as $index => $source) {
            $selection = $choices[$index] ?? '';
            if ($selection === 'create') {
                $name = InputUtils::sanitizeText(is_string($names[$index] ?? null) ? $names[$index] : '');
                if ($name === '' || mb_strlen($name) > 30) {
                    throw new InvalidArgumentException(gettext('Enter a name of 1 to 30 characters for each new fund.'));
                }
                if (DonationFundQuery::create()->filterByName($name)->exists()) {
                    throw new InvalidArgumentException(sprintf(gettext('Choose the existing fund named %s.'), $name));
                }
                $mapped[$source] = ['id' => null, 'name' => $name];
                continue;
            }
            $id = filter_var($selection, FILTER_VALIDATE_INT);
            if ($id === false || !isset($existing[$id])) {
                throw new InvalidArgumentException(gettext('Choose an existing fund or create one for each source value.'));
            }
            $mapped[$source] = ['id' => $id, 'name' => $existing[$id]];
        }

        return $mapped;
    }

    /**
     * A match names what a row repeats: 'record' is the CSV record number, or 0 with 'payments' listing the ids of every
     * recorded payment it matches; 'check' is the check match of a row whose gift also matches.
     *
     * @param array<int, array> $overrides CSV record number => the match the reviewer saw when including it; a row that
     *                                     matches anything else at commit is skipped
     * @param array<int, array> $reviewed  the matches the reviewer was shown; a row among them that was not included stays
     *                                     skipped even when it no longer matches; a match marked 'gone' is a row an
     *                                     upgrade refresh kept for review after its match disappeared, skipped until a
     *                                     new choice includes it
     */
    public function preview(array $records, array $matches, array $funds, array $overrides = [], ?ConnectionInterface $connection = null, array $reviewed = []): array
    {
        $familyIds = array_values(array_unique(array_filter($matches)));
        $fundIds = array_values(array_unique(array_filter(array_column($funds, 'id'))));
        $seen = [];
        $seenChecks = [];
        if ($familyIds !== [] && $fundIds !== []) {
            $query = PledgeQuery::create()
                ->filterByFamId($familyIds)
                ->filterByFundId($fundIds)
                ->filterByDate(array_values(array_unique(array_filter(array_column($records, 'date')))));
            if ($connection !== null) {
                $query->lockForUpdate();
            }
            foreach ($query->orderById()->select(['Id', 'PledgeOrPayment', 'FamId', 'Date', 'Amount', 'FundId'])->find($connection) as $existing) {
                $key = self::duplicateKey($existing['PledgeOrPayment'], (int) $existing['FamId'], (string) $existing['Date'], (int) round((float) $existing['Amount'] * 100), 'id:' . $existing['FundId']);
                $seen[$key] ??= ['record' => 0, 'payments' => []];
                $seen[$key]['payments'][] = (int) $existing['Id'];
            }
        }
        $checks = array_values(array_unique(array_filter(array_column($records, 'check'))));
        if ($familyIds !== [] && $checks !== []) {
            $query = PledgeQuery::create()->filterByFamId($familyIds)->filterByPledgeOrPayment('Payment')->filterByCheckNo($checks);
            if ($connection !== null) {
                $query->lockForUpdate();
            }
            foreach ($query->orderById()->select(['Id', 'FamId', 'CheckNo'])->find($connection) as $existing) {
                $checkKey = self::checkKey((int) $existing['FamId'], (int) $existing['CheckNo']);
                $seenChecks[$checkKey] ??= ['record' => 0, 'payments' => []];
                $seenChecks[$checkKey]['payments'][] = (int) $existing['Id'];
            }
        }

        $result = ['matched' => 0, 'unmatched' => 0, 'imported' => 0, 'skipped' => [], 'invalidReasons' => [], 'duplicates' => [], 'matches' => [], 'overridden' => [], 'included' => [], 'byFund' => [], 'byFiscalYear' => [], 'byYear' => []];
        foreach ($records as $number => $record) {
            if (($record['skip'] ?? null) !== null) {
                $result['skipped'][$number] = $record['skip'];
                if ($record['skip'] === 'invalid') {
                    $result['invalidReasons'][$number] = $record['error'];
                }
                continue;
            }
            $familyId = $matches[$number];
            if ($familyId === null) {
                $result['unmatched']++;
                $result['skipped'][$number] = 'unmatched';
                continue;
            }
            $result['matched']++;
            $fund = $funds[$record['fund']];
            $fundKey = $fund['id'] === null ? 'new:' . mb_strtolower($fund['name']) : 'id:' . $fund['id'];
            $key = self::duplicateKey($record['type'], $familyId, $record['date'], $record['cents'], $fundKey);
            $checkKey = $record['type'] === 'Payment' && $record['check'] > 0 ? self::checkKey($familyId, $record['check']) : null;
            $checkMatch = $checkKey !== null ? ($seenChecks[$checkKey] ?? null) : null;
            $match = match (true) {
                isset($seen[$key]) => ['reason' => 'duplicate', ...$seen[$key], 'check' => $checkMatch],
                $checkMatch !== null => ['reason' => 'duplicateCheck', ...$checkMatch, 'check' => null],
                default => null,
            };
            // A refresh kept this row for review after the match it was reviewed against disappeared.
            // It stays listed and skipped until the reviewer makes a new row-level choice.
            $goneMatch = $match === null && ($reviewed[$number]['gone'] ?? false) === true ? $reviewed[$number] : null;
            if ($goneMatch !== null) {
                $result['duplicates'][] = $number;
                $result['matches'][$number] = $goneMatch;
                if (($overrides[$number] ?? null) !== $goneMatch) {
                    $result['skipped'][$number] = $goneMatch['reason'];
                    continue;
                }
            }
            if ($goneMatch === null && $match === null && isset($overrides[$number])) {
                $result['skipped'][$number] = $overrides[$number]['reason'];
                continue;
            }
            if ($goneMatch === null && $match === null && isset($reviewed[$number])) {
                $result['skipped'][$number] = $reviewed[$number]['reason'];
                continue;
            }
            if ($match !== null) {
                $result['duplicates'][] = $number;
                $result['matches'][$number] = $match;
                if (($overrides[$number] ?? null) !== $match) {
                    $result['skipped'][$number] = $match['reason'];
                    continue;
                }
                $result['overridden'][$number] = $match['check'] === null ? [$match['reason']] : [$match['reason'], 'duplicateCheck'];
            }
            $seen[$key] ??= ['record' => $number, 'payments' => []];
            if ($checkKey !== null) {
                $seenChecks[$checkKey] ??= ['record' => $number, 'payments' => []];
            }
            $result['included'][] = $number;
            $result['imported']++;
            $year = substr($record['date'], 0, 4);
            $fiscalYearId = FiscalYearUtils::getFiscalYearIdForDate($record['date']);
            self::addTotal($result['byFund'][$record['type']][$fundKey], $fund['name'], $record['cents']);
            self::addTotal(
                $result['byFiscalYear'][$record['type']][$fiscalYearId],
                FiscalYearUtils::getFiscalYearDatesById($fiscalYearId)['label'],
                $record['cents'],
            );
            self::addTotal($result['byYear'][$record['type']][$year], $year, $record['cents']);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $approvedPreview the preview snapshot the treasurer approved; when its
     *                                              matches or totals no longer hold at commit time, nothing
     *                                              is written and a fresh confirmation is asked for instead
     */
    public function commit(string $id, array $records, array $matches, array $funds, array $overrides, array $reviewed, array $approvedPreview, string $filename): array
    {
        AuthService::requireUserGroupMembership('financeSettings');
        AuthService::requireUserGroupMembership('bFinance');
        $userId = AuthenticationManager::getCurrentUser()->getId();
        $connection = Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $familyIds = array_values(array_unique(array_filter($matches)));
            if ($familyIds !== [] && FamilyQuery::create()->filterById($familyIds)->orderById()->lockForUpdate()->select(['Id'])->find($connection)->count() !== count($familyIds)) {
                throw new FinanceImportRepairException(4, gettext('A matched family was removed. Match the families again before importing.'));
            }

            $existing = $this->receipt($id, $userId, $connection);
            if ($existing !== null) {
                $connection->commit();

                return $existing;
            }

            $fundIds = array_values(array_unique(array_filter(array_column($funds, 'id'))));
            if ($fundIds !== [] && DonationFundQuery::create()->filterById($fundIds)->orderById()->lockForUpdate()->select(['Id'])->find($connection)->count() !== count($fundIds)) {
                throw new FinanceImportRepairException(5, gettext('A selected fund was removed. Map the funds again before importing.'));
            }
            $result = $this->preview($records, $matches, $funds, $overrides, $connection, $reviewed);
            $difference = self::previewDifference($approvedPreview, $result);
            if ($difference !== null) {
                throw new FinanceImportPreviewChangedException($result, self::previewChangedMessage($difference));
            }
            $fundService = new DonationFundService();
            $financialService = new FinancialService();
            $batchId = ImportBatchService::start($filename, $connection);
            $created = [];
            foreach ($result['included'] as $number) {
                $record = $records[$number];
                $fund = $funds[$record['fund']];
                $nameKey = mb_strtolower($fund['name']);
                try {
                    $fundId = $fund['id'] ?? ($created[$nameKey] ??= $fundService->createFund($fund['name'], '', batchId: $batchId)->getId());
                    $financialService->recordPledgeOrPayment((object) [
                        'type' => $record['type'],
                        'FamilyID' => $matches[$number],
                        'Date' => $record['date'],
                        'FYID' => FiscalYearUtils::getFiscalYearIdForDate($record['date']),
                        'DepositID' => null,
                        'iMethod' => $record['method'],
                        'iCheckNo' => $record['check'],
                        'transferReference' => $record['transferReference'] ?? null,
                        'schedule' => $record['schedule'],
                        'firstInstallment' => $record['date'],
                        'lastInstallment' => $record['end'],
                        'FundSplit' => [(object) [
                            'FundID' => $fundId,
                            'Amount' => $record['cents'] / 100,
                            'NonDeductible' => $record['deductible'] ? 0 : $record['cents'] / 100,
                            'Comment' => $record['note'],
                        ]],
                    ], historical: true, batchId: $batchId);
                } catch (InvalidArgumentException | UnexpectedValueException $error) {
                    throw new InvalidArgumentException(sprintf(gettext('CSV record %1$d: %2$s'), $number, $error->getMessage()), previous: $error);
                } catch (Throwable $error) {
                    LoggerUtils::getAppLogger()->error('Finance import row failed', ['record' => $number, 'exception' => $error::class]);
                    throw new InvalidArgumentException(sprintf(gettext('CSV record %d could not be saved. Check its fund and payment details.'), $number), previous: $error);
                }
            }
            unset($result['included'], $result['duplicates'], $result['matches']);
            $result['fundsCreated'] = count($created);
            $result['batchId'] = $batchId;
            $this->saveReceipt($id, $userId, $result, $connection);
            ImportBatchService::finish($batchId, $connection, self::batchReport($result, count($records)));
            $connection->commit();
            TelemetryService::captureImportCompleted('finance');

            return $result;
        } catch (Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    /**
     * How a preview recomputed at commit time differs from the approved snapshot, or null when the
     * treasurer would be saving exactly what they approved. A snapshot without an included list (a
     * draft from before snapshots were stored) cannot be compared and returns null.
     *
     * @param array<string, mixed> $approved
     * @param array<string, mixed> $current
     * @return array{records: int[], approvedCount: int, currentCount: int, approvedCents: int, currentCents: int, fiscalYearChanged: bool}|null
     */
    public static function previewDifference(array $approved, array $current): ?array
    {
        if (!isset($approved['included']) || !is_array($approved['included'])) {
            return null;
        }
        $changed = [];
        foreach (array_unique([...$approved['included'], ...($current['included'] ?? [])]) as $number) {
            if (in_array($number, $approved['included'], true) !== in_array($number, $current['included'] ?? [], true)) {
                $changed[] = (int) $number;
            }
        }
        foreach (['matches', 'skipped'] as $key) {
            foreach (array_unique([...array_keys($approved[$key] ?? []), ...array_keys($current[$key] ?? [])]) as $number) {
                if (($approved[$key][$number] ?? null) != ($current[$key][$number] ?? null)) {
                    $changed[] = (int) $number;
                }
            }
        }
        $approvedCents = self::previewCents($approved);
        $currentCents = self::previewCents($current);
        $countsChanged = ($approved['matched'] ?? null) !== ($current['matched'] ?? null)
            || ($approved['unmatched'] ?? null) !== ($current['unmatched'] ?? null);
        // The fiscal-year start month is a setting, so the same records and grand total can
        // land in a different fiscal year at commit time than the preview showed.
        $fiscalYearChanged = self::fiscalYearTotals($approved) !== self::fiscalYearTotals($current);
        if ($changed === [] && $approvedCents === $currentCents && !$countsChanged && !$fiscalYearChanged) {
            return null;
        }
        $changed = array_values(array_unique($changed));
        sort($changed);

        return [
            'records' => $changed,
            'approvedCount' => count($approved['included']),
            'currentCount' => count($current['included'] ?? []),
            'approvedCents' => $approvedCents,
            'currentCents' => $currentCents,
            'fiscalYearChanged' => $fiscalYearChanged,
        ];
    }

    /**
     * Fiscal-year allocation as type => fiscal-year ID => cents, ignoring labels so a
     * relabelled year alone does not ask for a fresh confirmation.
     *
     * @param array<string, mixed> $preview
     * @return array<string, array<string, int>>
     */
    private static function fiscalYearTotals(array $preview): array
    {
        $totals = [];
        foreach ($preview['byFiscalYear'] ?? [] as $type => $years) {
            foreach ($years as $fiscalYearId => $total) {
                $totals[$type][(string) $fiscalYearId] = (int) ($total['cents'] ?? 0);
            }
            ksort($totals[$type]);
        }
        ksort($totals);

        return $totals;
    }

    /**
     * @param array{records: int[], approvedCount: int, currentCount: int, approvedCents: int, currentCents: int, fiscalYearChanged: bool} $difference
     */
    private static function previewChangedMessage(array $difference): string
    {
        $message = sprintf(
            gettext('Matches or totals changed since you approved the preview: records to import from %1$d to %2$d, total from %3$s to %4$s.'),
            $difference['approvedCount'],
            $difference['currentCount'],
            CurrencyFormatter::format($difference['approvedCents'] / 100),
            CurrencyFormatter::format($difference['currentCents'] / 100),
        );
        if ($difference['fiscalYearChanged']) {
            $message .= ' ' . gettext('Fiscal-year totals changed.');
        }
        if ($difference['records'] !== []) {
            $shown = array_slice($difference['records'], 0, 10);
            $message .= ' ' . sprintf(
                ngettext('CSV record %s changed.', 'CSV records %s changed.', count($difference['records'])),
                implode(', ', $shown) . (count($difference['records']) > count($shown) ? ', …' : ''),
            );
        }

        return $message . ' ' . gettext('Review the updated preview and commit again to confirm the new numbers.');
    }

    /**
     * @param array<string, mixed> $preview
     */
    private static function previewCents(array $preview): int
    {
        $cents = 0;
        foreach ($preview['byFund'] ?? [] as $totals) {
            $cents += array_sum(array_column($totals, 'cents'));
        }

        return $cents;
    }

    /**
     * @param array<string, mixed> $preview
     */
    public function recordRefusal(array $preview, string $reason, ?int $repairStep = null, ?string $draftId = null): string
    {
        $id = bin2hex(random_bytes(16));
        $userId = AuthenticationManager::getCurrentUser()->getId();
        $skipped = $preview['skipped'] + array_fill_keys($preview['included'], 'refused');
        ksort($skipped);
        $this->saveReceipt($id, $userId, [
            'matched' => $preview['matched'],
            'unmatched' => $preview['unmatched'],
            'imported' => 0,
            'fundsCreated' => 0,
            'skipped' => $skipped,
            'invalidReasons' => $preview['invalidReasons'] ?? [],
            'byFund' => [],
            'byFiscalYear' => [],
            'byYear' => [],
            'refusal' => $reason,
            ...($repairStep === null ? [] : ['repairStep' => $repairStep]),
            ...($draftId === null ? [] : ['draftId' => $draftId]),
        ]);

        return $id;
    }

    public function receipt(string $id, int $userId, ?ConnectionInterface $connection = null): ?array
    {
        $receipt = FinanceImportReceiptQuery::create()->filterById($id)->filterByUserId($userId)->findOne($connection);

        return $receipt === null ? null : json_decode($receipt->getSummary(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function recentReceipts(int $userId): iterable
    {
        return FinanceImportReceiptQuery::create()->filterByUserId($userId)
            ->orderByCreatedAt('desc')->orderById('desc')->limit(20)->find();
    }

    private function saveReceipt(string $id, int $userId, array $summary, ?ConnectionInterface $connection = null): void
    {
        (new FinanceImportReceipt())
            ->setId($id)
            ->setUserId($userId)
            ->setCreatedAt(new \DateTimeImmutable())
            ->setSummary(json_encode($summary, JSON_THROW_ON_ERROR))
            ->save($connection);
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function batchReport(array $result, int $rows): array
    {
        $report = ['rows' => $rows, 'expected' => ['funds' => $result['fundsCreated']], 'cents' => []];
        foreach (['Pledge' => 'pledges', 'Payment' => 'payments'] as $type => $kind) {
            $totals = $result['byFund'][$type] ?? [];
            $report['expected'][$kind] = array_sum(array_column($totals, 'count'));
            $report['cents'][$kind] = array_sum(array_column($totals, 'cents'));
        }
        $reasons = array_count_values($result['skipped']);
        $report['skipped'] = [
            'unmatchedFamily' => $reasons['unmatched'] ?? 0,
            'duplicateGift' => $reasons['duplicate'] ?? 0,
            'duplicateCheck' => $reasons['duplicateCheck'] ?? 0,
            'refundGift' => $reasons['refund'] ?? 0,
            'zeroGift' => $reasons['zero'] ?? 0,
            'invalidRow' => $reasons['invalid'] ?? 0,
        ];
        $overridden = array_count_values(array_merge([], ...array_values($result['overridden'])));
        $report['notes'] = [
            'includedDuplicateGift' => $overridden['duplicate'] ?? 0,
            'includedDuplicateCheck' => $overridden['duplicateCheck'] ?? 0,
        ];

        return $report;
    }

    private static function duplicateKey(string $type, int $familyId, string $date, int $cents, string $fund): string
    {
        return implode('|', [$type, $familyId, $date, $cents, $fund]);
    }

    private static function checkKey(int $familyId, int $check): string
    {
        return $familyId . '|' . $check;
    }

    private static function addTotal(?array &$total, string $label, int $cents): void
    {
        $total ??= ['label' => $label, 'count' => 0, 'cents' => 0];
        $total['count']++;
        $total['cents'] += $cents;
    }
}
