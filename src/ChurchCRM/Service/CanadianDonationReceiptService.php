<?php

namespace ChurchCRM\Service;

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEvent;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEventQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptSource;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptSourceQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptYear;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptYearQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\CanadianDonationReceiptTableMap;
use ChurchCRM\model\ChurchCRM\Map\CanadianDonationReceiptYearTableMap;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use InvalidArgumentException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use RuntimeException;
use setasign\Fpdi\FpdiException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PdfReader;
use Throwable;
use ZipArchive;

/**
 * The Canadian official receipt register: numbering, issuance, cancellation,
 * replacement, import of receipts made before the register, retrieval of the
 * retained originals, and export.
 *
 * An issued receipt is never rebuilt. Its PDF is rendered once, from the snapshot
 * stored with its serial, kept in the private archive with its SHA-256, and every
 * later download returns those bytes. A correction is a replacement with its own
 * serial; the receipt it replaces is cancelled and kept.
 */
class CanadianDonationReceiptService
{
    public const TEMPLATE_VERSION = 'ca-receipt-3';

    private const string KEY_PATTERN = '/^[A-Za-z0-9-]{16,64}$/D';
    private const int EVENT_DETAIL_LIMIT = 500;

    /** Every person id the register records, by table, in the order receipt writers lock those tables. */
    private const array ACTOR_COLUMNS = [
        [CanadianDonationReceiptYearQuery::class, 'Year', ['ReconciledBy']],
        [CanadianDonationReceiptQuery::class, 'Id', ['PreparedBy', 'IssuedBy', 'CancelledBy']],
        [CanadianDonationReceiptEventQuery::class, 'Id', ['ActorPerId']],
    ];

    /** The PDF the review step previews: every selected family, marked as a draft, with no serial and no signature. */
    public static function draftPdf(array $input): string
    {
        $batch = GivingStatementService::canadianBatch($input);
        $draft = Bootstrapper::inChurchLocale(static fn (): string => gettext('DRAFT'));
        $entries = [];
        foreach ($batch['families'] as $familyId => $family) {
            $snapshot = self::snapshot($batch, $familyId);
            $entries[] = ['serial' => $draft, 'issueDate' => $batch['issueDate'], 'snapshot' => $snapshot, 'grossCents' => self::scheduleCents($snapshot)];
        }

        return self::render($entries, true, null);
    }

    /**
     * Problems that keep the register from issuing another annual receipt for
     * this family-year: an active annual receipt, or a payment already covered
     * by an active receipt (an imported individual receipt, for example).
     *
     * @param Pledge[] $payments
     *
     * @return string[]
     */
    public static function conflicts(int $familyId, int $year, array $payments, ?int $ignoreReceiptId = null, ?ConnectionInterface $con = null): array
    {
        $problems = [];
        $annualQuery = CanadianDonationReceiptQuery::create()
            ->filterByFamId($familyId)
            ->filterByYear($year)
            ->filterByKind(CanadianDonationReceipt::KIND_ANNUAL)
            ->filterByState(CanadianDonationReceipt::STATE_CANCELLED, Criteria::NOT_EQUAL)
            ->orderById();
        if ($ignoreReceiptId !== null) {
            $annualQuery->filterById($ignoreReceiptId, Criteria::NOT_EQUAL);
        }
        $annual = $annualQuery->findOne($con);
        if ($annual !== null) {
            $problems[] = sprintf(gettext('This family already has receipt No. %s for this year. To add or correct gifts, replace that receipt from the receipt register.'), $annual->getSerial());
        }
        $ids = array_map(static fn (Pledge $payment): int => (int) $payment->getId(), $payments);
        if ($ids !== []) {
            $covered = CanadianDonationReceiptSourceQuery::create()->filterByActivePledgeId($ids, Criteria::IN)->find($con);
            foreach ($covered as $source) {
                if ($source->getReceiptId() !== $ignoreReceiptId && $source->getReceiptId() !== $annual?->getId()) {
                    $problems[] = sprintf(gettext('A payment is already on receipt No. %s.'), $source->getReceipt()->getSerial());
                }
            }
        }
        $imports = CanadianDonationReceiptQuery::create()->filterByFamId($familyId)->filterByYear($year)
            ->filterByOrigin(CanadianDonationReceipt::ORIGIN_IMPORTED)->filterByKind(CanadianDonationReceipt::KIND_INDIVIDUAL)
            ->filterByState(CanadianDonationReceipt::STATE_ISSUED)->find($con);
        foreach ($imports as $import) {
            if ($import->getId() !== $ignoreReceiptId && self::needsMatching($import)) {
                $problems[] = sprintf(gettext('Receipt No. %s covers gifts that were not in ChurchCRM when it was imported. Match them to their payments on that receipt before issuing another receipt for this year.'), $import->getSerial());
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * The issued annual receipt of each family that has one for the year.
     *
     * @param int[] $familyIds
     *
     * @return array<int, array{id: int, serial: string, grossCents: int}> by family ID
     */
    public static function issuedAnnualReceipts(array $familyIds, int $year, ?int $ignoreReceiptId = null): array
    {
        $receipts = [];
        if ($familyIds === []) {
            return $receipts;
        }
        $query = CanadianDonationReceiptQuery::create()
            ->filterByFamId($familyIds, Criteria::IN)
            ->filterByYear($year)
            ->filterByKind(CanadianDonationReceipt::KIND_ANNUAL)
            ->filterByState(CanadianDonationReceipt::STATE_ISSUED)
            ->orderById();
        foreach ($query->find() as $receipt) {
            if ($receipt->getId() !== $ignoreReceiptId) {
                $receipts[(int) $receipt->getFamId()] ??= ['id' => (int) $receipt->getId(), 'serial' => (string) $receipt->getSerial(), 'grossCents' => (int) $receipt->getGrossCents()];
            }
        }

        return $receipts;
    }

    /**
     * An imported receipt whose gifts were not in ChurchCRM, and that Finance has
     * not yet matched to payments entered since. Until then any payment of that
     * family-year could be one of its gifts.
     */
    public static function needsMatching(CanadianDonationReceipt $receipt): bool
    {
        return $receipt->getState() === CanadianDonationReceipt::STATE_ISSUED
            && $receipt->getOrigin() === CanadianDonationReceipt::ORIGIN_IMPORTED
            && ($receipt->getSnapshotData()['gifts_outside_ledger'] ?? false) === true
            && !CanadianDonationReceiptEventQuery::create()->filterByReceiptId($receipt->getId())->filterByAction('match')->exists();
    }

    /**
     * Payments of the receipt's family in its gift year that no active receipt covers.
     *
     * @return Pledge[]
     */
    public static function unreceiptedPayments(CanadianDonationReceipt $receipt): array
    {
        $familyId = (int) $receipt->getFamId();
        if ($familyId <= 0) {
            return [];
        }
        $year = (int) $receipt->getYear();
        $payments = iterator_to_array(PledgeQuery::create()->filterForTaxReport($year . '-01-01', $year . '-12-31', [], [$familyId])->find());
        $ids = array_map(static fn (Pledge $payment): int => (int) $payment->getId(), $payments);
        $covered = $ids === [] ? [] : array_map(intval(...), CanadianDonationReceiptSourceQuery::create()->filterByActivePledgeId($ids, Criteria::IN)->select(['ActivePledgeId'])->find()->getData());

        return array_values(array_filter($payments, static fn (Pledge $payment): bool => !in_array((int) $payment->getId(), $covered, true)));
    }

    /**
     * Records which payments an imported receipt covered once its gifts are in
     * ChurchCRM, or that none of the family-year's payments are on it. Either
     * answer lets the register issue for that family-year again.
     *
     * @param int[] $paymentIds
     */
    public static function matchGifts(int $receiptId, array $paymentIds, bool $noneMatch): CanadianDonationReceipt
    {
        $paymentIds = array_values(array_unique(array_map(intval(...), $paymentIds)));
        if ($paymentIds === [] && !$noneMatch) {
            throw new InvalidArgumentException(gettext('Choose the payments this receipt covered, or confirm that none of them are on it.'));
        }
        try {
            return self::atomically(function (ConnectionInterface $con) use ($receiptId, $paymentIds): CanadianDonationReceipt {
                $receipt = self::lockReceipt($receiptId, $con);
                if ($receipt === null) {
                    throw new InvalidArgumentException(gettext('Receipt not found.'));
                }
                if (!self::needsMatching($receipt)) {
                    throw new InvalidArgumentException(gettext('This receipt has no gifts left to match.'));
                }
                $available = [];
                foreach (self::unreceiptedPayments($receipt) as $payment) {
                    $available[(int) $payment->getId()] = $payment;
                }
                foreach ($paymentIds as $id) {
                    if (!isset($available[$id])) {
                        throw new InvalidArgumentException(gettext('Choose only payments of this family in the gift year.'));
                    }
                    self::addSource($receipt, $available[$id], true, $con);
                }
                self::log('match', $receipt, ['payments' => count($paymentIds)], $con);

                return $receipt;
            });
        } catch (\Propel\Runtime\Exception\PropelException $error) {
            if (self::isDuplicate($error)) {
                throw new InvalidArgumentException(gettext('That receipt number, family-year or payment is already on an active receipt in the register.'), previous: $error);
            }
            throw $error;
        }
    }

    /**
     * What stops issuance for the whole run before any family is processed.
     *
     * @return string[]
     */
    public static function issuanceProblems(int $year): array
    {
        $problems = [];
        if (!self::isYearReconciled($year)) {
            $problems[] = sprintf(gettext('Reconcile %d in the receipt register before issuing: import every receipt made for that year outside the register, or confirm there are none.'), $year);
        }
        $archive = CanadianReceiptArchiveService::problem();
        if ($archive !== '') {
            $problems[] = $archive;
        }

        return $problems;
    }

    /**
     * Issues one annual receipt per selected family. The whole selection is
     * checked first and nothing is issued when any family fails the check. Then
     * each family is issued on its own: a failure for one family does not undo
     * another's receipt. Repeating a request with the same key returns the
     * receipts the first request made.
     *
     * @return array<int, array{familyId: int, name: string, ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string}>
     */
    public static function issue(array $input, string $idempotencyKey): array
    {
        self::requireKey($idempotencyKey);
        $options = GivingStatementService::canadianOptions($input);
        $key = static fn (int $familyId): string => hash('sha256', 'issue|' . $options['year'] . '|' . $familyId . '|' . $idempotencyKey);
        $results = [];
        $remaining = [];
        foreach ($options['familyIds'] as $familyId) {
            $existing = CanadianDonationReceiptQuery::create()->filterByIdempotencyKey($key($familyId))->findOne();
            if ($existing !== null) {
                $results[$familyId] = ['familyId' => $familyId, 'name' => $existing->getDonorName()] + self::result($existing, true);
            } else {
                $remaining[] = $familyId;
            }
        }
        if ($remaining !== []) {
            $problems = self::issuanceProblems($options['year']);
            if ($problems !== []) {
                throw new InvalidArgumentException(implode(' ', $problems));
            }
            $batch = GivingStatementService::canadianBatch(['family' => array_map(strval(...), $remaining)] + $input);
            foreach ($batch['families'] as $familyId => $family) {
                $results[$familyId] = ['familyId' => $familyId, 'name' => $family['family']->getName()] + self::issueFamily($batch, $familyId, $key($familyId));
            }
        }

        return array_values(array_replace(array_flip($options['familyIds']), $results));
    }

    /**
     * Replaces an issued annual receipt with a new one from the reviewed current
     * gifts: a new serial, today's date and a line naming the receipt it replaces.
     * The old receipt stays active until the new one is stored, then both switch
     * in one transaction.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string}
     */
    public static function replace(int $receiptId, array $input, string $idempotencyKey): array
    {
        self::requireKey($idempotencyKey);
        $key = hash('sha256', 'replace|' . $receiptId . '|' . $idempotencyKey);
        $existing = CanadianDonationReceiptQuery::create()->filterByIdempotencyKey($key)->findOne();
        if ($existing !== null) {
            return self::result($existing, true);
        }
        $reason = self::reason($input['reason'] ?? '', gettext('Enter the reason for the replacement.'));
        $predecessor = self::findReceipt($receiptId);
        if ($predecessor->getState() !== CanadianDonationReceipt::STATE_ISSUED || $predecessor->getKind() !== CanadianDonationReceipt::KIND_ANNUAL) {
            throw new InvalidArgumentException(gettext('Only an issued annual receipt can be replaced.'));
        }
        $familyId = (int) $predecessor->getFamId();
        if ($familyId <= 0) {
            throw new InvalidArgumentException(gettext('The family on this receipt no longer exists, so a replacement cannot be prepared from its gifts.'));
        }
        $input['calendarYear'] = (string) $predecessor->getYear();
        $input['family'] = [(string) $familyId];
        $batch = GivingStatementService::canadianBatch($input, $receiptId);
        $problems = self::issuanceProblems($batch['year']);
        if ($problems !== []) {
            throw new InvalidArgumentException(implode(' ', $problems));
        }

        $snapshot = self::snapshot($batch, $familyId) + ['replaces' => $predecessor->getSerial()];
        $reserved = false;
        try {
            $receipt = self::atomically(function (ConnectionInterface $con) use ($batch, $familyId, $snapshot, $predecessor, $reason, $key, &$reserved): CanadianDonationReceipt {
                // Every lock before the first plain read, so the snapshot nextSerial() reads starts after the waits.
                self::lockYear($batch['year'], $con);
                $current = self::lockReceipt($predecessor->getId(), $con);
                $existing = CanadianDonationReceiptQuery::create()->filterByIdempotencyKey($key)->findOne($con);
                if ($existing !== null) {
                    return $existing;
                }
                if ($current === null || $current->getState() !== CanadianDonationReceipt::STATE_ISSUED) {
                    throw new InvalidArgumentException(gettext('This receipt is no longer active. Open the register to see what replaced it.'));
                }
                $receipt = self::prepare($batch, $familyId, $snapshot, $key, $con, $current, $reason);
                self::log('prepare', $receipt, ['serial' => $receipt->getSerial(), 'replaces' => $current->getSerial()], $con);
                $reserved = true;

                return $receipt;
            }, $familyId);
        } catch (InvalidArgumentException | \UnexpectedValueException $error) {
            return ['ok' => false, 'repeated' => false, 'receiptId' => null, 'serial' => null, 'message' => $error->getMessage()];
        } catch (\Propel\Runtime\Exception\PropelException $error) {
            $duplicate = self::duplicateError($error);
            if ($duplicate === null) {
                throw $error;
            }

            return self::duplicateResult($duplicate);
        }

        return $reserved ? self::finalize($receipt, $batch['signature'], $reason) : self::result($receipt, true);
    }

    /** Finishes a receipt a crash left prepared, from its own snapshot. */
    public static function finish(int $receiptId): array
    {
        $receipt = self::findReceipt($receiptId);
        if ($receipt->getState() !== CanadianDonationReceipt::STATE_PREPARED) {
            return self::result($receipt, true);
        }
        $signature = TaxSignatureService::hasUploaded() ? TaxSignatureService::image() : null;
        if ($signature === null || !hash_equals((string) $receipt->getSignatureSha256(), hash('sha256', $signature))) {
            throw new InvalidArgumentException(gettext('The signature changed since this receipt was prepared. Cancel it and issue the receipt again.'));
        }

        return self::finalize($receipt, $signature, (string) $receipt->getReplaceReason());
    }

    /** Cancels a prepared or issued receipt; its serial, original and coverage history stay. */
    public static function cancel(int $receiptId, string $reason, string $idempotencyKey): CanadianDonationReceipt
    {
        self::requireKey($idempotencyKey);
        $reason = self::reason($reason, gettext('Enter the reason for the cancellation.'));

        return self::atomically(function (ConnectionInterface $con) use ($receiptId, $reason): CanadianDonationReceipt {
            $receipt = self::lockReceipt($receiptId, $con);
            if ($receipt === null) {
                throw new InvalidArgumentException(gettext('Receipt not found.'));
            }
            if ($receipt->getState() !== CanadianDonationReceipt::STATE_CANCELLED) {
                self::markCancelled($receipt, $reason, $con);
                self::log('cancel', $receipt, ['serial' => $receipt->getSerial()], $con);
            }

            return $receipt;
        });
    }

    public static function isYearReconciled(int $year): bool
    {
        return CanadianDonationReceiptYearQuery::create()->findPk($year) !== null;
    }

    public static function reconcileYear(int $year, string $note): void
    {
        if ($year < 1991 || $year > (int) DateTimeUtils::getToday()->format('Y')) {
            throw new InvalidArgumentException(gettext('Choose a valid donation calendar year.'));
        }
        self::atomically(function (ConnectionInterface $con) use ($year, $note): void {
            if (CanadianDonationReceiptYearQuery::create()->findPk($year, $con) !== null) {
                return;
            }
            (new CanadianDonationReceiptYear())
                ->setYear($year)
                ->setReconciledBy(FinanceAuditService::currentActorId())
                ->setReconciledAt(new \DateTimeImmutable())
                ->setNote(mb_substr(trim($note), 0, 1000) ?: null)
                ->save($con);
            self::log('reconcile', null, [], $con, $year);
        });
    }

    /**
     * Records a receipt made before the register, by serial, so its number is
     * never reused and the payments it covers are never receipted again.
     *
     * @param int[] $paymentIds
     * @param array<string, mixed> $input
     */
    public static function import(array $input, array $paymentIds, ?string $pdf, string $idempotencyKey): CanadianDonationReceipt
    {
        self::requireKey($idempotencyKey);
        $key = hash('sha256', 'import|' . $idempotencyKey);
        $existing = CanadianDonationReceiptQuery::create()->filterByIdempotencyKey($key)->findOne();
        if ($existing !== null) {
            return $existing;
        }
        $serial = trim((string) ($input['serial'] ?? ''));
        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._\/-]{0,39}$/uD', $serial)) {
            throw new InvalidArgumentException(gettext('Enter the original receipt number, up to 40 letters, digits, spaces, dots, dashes or slashes.'));
        }
        $year = filter_var($input['year'] ?? null, FILTER_VALIDATE_INT);
        if ($year === false || $year < 1991 || $year > (int) DateTimeUtils::getToday()->format('Y')) {
            throw new InvalidArgumentException(gettext('Choose a valid donation calendar year.'));
        }
        $family = FamilyQuery::create()->findPk((int) ($input['familyId'] ?? 0));
        if ($family === null) {
            throw new InvalidArgumentException(gettext('Choose the family the receipt was issued to.'));
        }
        $kind = (string) ($input['kind'] ?? '');
        if (!in_array($kind, [CanadianDonationReceipt::KIND_ANNUAL, CanadianDonationReceipt::KIND_INDIVIDUAL], true)) {
            throw new InvalidArgumentException(gettext('Choose whether the receipt was annual or for individual gifts.'));
        }
        $name = trim((string) ($input['donorName'] ?? ''));
        if ($name === '' || mb_strlen($name) > 300) {
            throw new InvalidArgumentException(gettext('Enter the donor name as printed on the original receipt.'));
        }
        $issueDate = DateTimeUtils::parseIsoDate((string) ($input['issueDate'] ?? ''), 1991);
        if ($issueDate === '' || $issueDate > DateTimeUtils::getTodayDate() || $issueDate < $year . '-01-01') {
            throw new InvalidArgumentException(gettext('Enter the original issue date: on or after the start of the gift year and no later than today.'));
        }
        $evidence = trim((string) ($input['evidence'] ?? ''));
        if ($evidence === '' || mb_strlen($evidence) > 1000) {
            throw new InvalidArgumentException(gettext('Describe the evidence for this receipt: who issued it and where the record is kept.'));
        }
        $active = ($input['state'] ?? '') === 'active';
        $cancelReason = $active ? null : self::reason($input['cancelReason'] ?? '', gettext('Enter why the original receipt was cancelled.'));
        if ($pdf !== null && !str_starts_with($pdf, '%PDF-')) {
            throw new InvalidArgumentException(gettext('The attached original must be a PDF file.'));
        }

        $payments = [];
        $available = [];
        foreach (PledgeQuery::create()->filterForTaxReport($year . '-01-01', $year . '-12-31', [], [(int) $family->getId()])->find() as $payment) {
            $available[(int) $payment->getId()] = $payment;
        }
        foreach (array_unique(array_map(intval(...), $paymentIds)) as $id) {
            if (!isset($available[$id])) {
                throw new InvalidArgumentException(gettext('Choose only payments of this family in the gift year.'));
            }
            $payments[] = $available[$id];
        }
        $outsideLedger = $active && $kind === CanadianDonationReceipt::KIND_INDIVIDUAL && $payments === [];
        if ($outsideLedger && ($input['giftsOutsideLedger'] ?? '') !== '1') {
            throw new InvalidArgumentException(gettext('Choose the payments this receipt covered, or confirm that its gifts are not recorded in ChurchCRM.'));
        }
        if (CanadianDonationReceiptQuery::create()->filterBySerial($serial)->exists()) {
            throw new InvalidArgumentException(sprintf(gettext('Receipt No. %s is already in the register.'), $serial));
        }
        $stored = $pdf !== null ? CanadianReceiptArchiveService::store($year, $serial, $pdf) : null;
        $schedule = array_map(static fn (Pledge $payment): array => self::scheduleRow($payment, false), $payments);
        $snapshot = ['imported' => true, 'year' => $year, 'family_id' => (int) $family->getId(), 'donor' => ['name' => $name, 'address' => ''], 'schedule' => $schedule, 'gifts_outside_ledger' => $outsideLedger];
        $cents = self::scheduleCents($snapshot);

        try {
            return self::atomically(function (ConnectionInterface $con) use ($serial, $family, $year, $kind, $name, $snapshot, $cents, $issueDate, $active, $cancelReason, $stored, $key, $evidence, $payments, $outsideLedger): CanadianDonationReceipt {
                if (
                    $active
                    && $kind === CanadianDonationReceipt::KIND_ANNUAL
                    && CanadianDonationReceiptQuery::create()
                        ->filterByFamId((int) $family->getId())
                        ->filterByYear($year)
                        ->filterByKind(CanadianDonationReceipt::KIND_ANNUAL)
                        ->filterByState(CanadianDonationReceipt::STATE_CANCELLED, Criteria::NOT_EQUAL)
                        ->exists($con)
                ) {
                    throw new InvalidArgumentException(gettext('That receipt number, family-year or payment is already on an active receipt in the register.'));
                }
                $now = new \DateTimeImmutable();
                $actor = FinanceAuditService::currentActorId();
                $receipt = (new CanadianDonationReceipt())
                    ->setSerial($serial)->setFamId((int) $family->getId())->setYear($year)->setKind($kind)
                    ->setOrigin(CanadianDonationReceipt::ORIGIN_IMPORTED)->setRevision(1)
                    ->setState($active ? CanadianDonationReceipt::STATE_ISSUED : CanadianDonationReceipt::STATE_CANCELLED)
                    ->setActiveAnnualKey($active && $kind === CanadianDonationReceipt::KIND_ANNUAL ? self::annualKey((int) $family->getId(), $year) : null)
                    ->setDonorName($name)->setSnapshot(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
                    ->setGrossCents($cents)->setAdvantageCents(0)->setEligibleCents($cents)
                    ->setIssueDate($issueDate)->setTemplateVersion('imported')
                    ->setPreparedBy($actor)->setPreparedAt($now)->setIssuedBy($actor)->setIssuedAt($now)
                    ->setCancelledBy($active ? null : $actor)->setCancelledAt($active ? null : $now)->setCancelReason($cancelReason)
                    ->setPdfRef($stored['ref'] ?? null)->setPdfSha256($stored['sha256'] ?? null)
                    ->setIdempotencyKey($key)->setEvidence($evidence);
                $receipt->save($con);
                foreach ($payments as $payment) {
                    self::addSource($receipt, $payment, $active, $con);
                }
                self::log('import', $receipt, ['serial' => $serial, 'original' => $stored !== null, 'outsideLedger' => $outsideLedger], $con);

                return $receipt;
            }, (int) $family->getId());
        } catch (\Propel\Runtime\Exception\PropelException $error) {
            if (self::isDuplicate($error)) {
                throw new InvalidArgumentException(gettext('That receipt number, family-year or payment is already on an active receipt in the register.'), previous: $error);
            }
            throw $error;
        }
    }

    /** Printed across the top of every page of a copy. Fixed legal text: the same in every language. */
    public const COPY_STAMP = 'COPY — not a second receipt / COPIE — pas un second reçu';

    /**
     * The retained original, byte for byte, after checking it against the stored
     * SHA-256. A missing or damaged file is an error to restore from backup; it is
     * never rebuilt from current data.
     *
     * @return array{bytes: string, filename: string}
     */
    public static function original(int $receiptId): array
    {
        $receipt = self::findReceipt($receiptId);
        $bytes = self::retainedOriginal($receipt);
        self::log('download', $receipt);
        $label = 'Receipt-' . $receipt->getSerial() . ($receipt->getState() === CanadianDonationReceipt::STATE_CANCELLED ? '-CANCELLED' : '') . '-archive-copy';

        return ['bytes' => $bytes, 'filename' => $label];
    }

    /**
     * The retained original with every page marked as a copy, for a donor who asks
     * for the receipt again. The original file and its fingerprint stay untouched.
     *
     * @return array{bytes: string, filename: string}
     */
    public static function copy(int $receiptId): array
    {
        $receipt = self::findReceipt($receiptId);
        if ($receipt->getState() === CanadianDonationReceipt::STATE_CANCELLED) {
            throw new RuntimeException(gettext('A cancelled receipt is not given out again. Download its original for your records, or give the donor its replacement.'));
        }
        $original = self::retainedOriginal($receipt);
        if (self::copyWouldDropMarks($original)) {
            throw new RuntimeException(gettext('This original has form fields or annotations that a copy would leave out. Give the donor a printout of the original instead.'));
        }
        $bytes = self::stampAsCopy($original);
        self::log('copy', $receipt);

        return ['bytes' => $bytes, 'filename' => 'Receipt-' . $receipt->getSerial() . '-COPY'];
    }

    /** Whether Download Copy can give the donor everything the retained original shows. */
    public static function copyAvailable(CanadianDonationReceipt $receipt): bool
    {
        if ($receipt->getState() !== CanadianDonationReceipt::STATE_ISSUED || !$receipt->hasRetainedOriginal() || !CanadianReceiptArchiveService::isConfigured()) {
            return false;
        }
        $original = CanadianReceiptArchiveService::read((string) $receipt->getPdfRef(), (string) $receipt->getPdfSha256());

        return $original !== null && !self::copyWouldDropMarks($original);
    }

    /**
     * A copy imports each page's content only: form fields and other annotations are
     * dropped, so an imported original that shows the donor or amounts in them cannot
     * be copied. Only links and popups without an appearance of their own are safe.
     */
    private static function copyWouldDropMarks(string $original): bool
    {
        try {
            $parser = new PdfParser(StreamReader::createByString($original));
            $reader = new PdfReader($parser);
            for ($number = 1; $number <= $reader->getPageCount(); $number++) {
                $annotations = PdfType::resolve(PdfDictionary::get($reader->getPage($number)->getPageDictionary(), 'Annots'), $parser);
                if (!$annotations instanceof PdfArray) {
                    continue;
                }
                foreach ($annotations->value as $entry) {
                    $annotation = PdfType::resolve($entry, $parser);
                    $subtype = PdfType::resolve(PdfDictionary::get($annotation, 'Subtype'), $parser);
                    $hasAppearance = !PdfType::resolve(PdfDictionary::get($annotation, 'AP'), $parser) instanceof PdfNull;
                    if ($hasAppearance || !$subtype instanceof PdfName || !in_array($subtype->value, ['Link', 'Popup'], true)) {
                        return true;
                    }
                }
            }
        } catch (FpdiException) {
            return true;
        }

        return false;
    }

    private static function retainedOriginal(CanadianDonationReceipt $receipt): string
    {
        if ($receipt->getState() === CanadianDonationReceipt::STATE_PREPARED) {
            throw new RuntimeException(gettext('This receipt was prepared but never issued, so it has no original to download.'));
        }
        if (!$receipt->hasRetainedOriginal()) {
            throw new RuntimeException(gettext('No original PDF was kept for this receipt. It cannot be downloaded as an original; replace or reconcile it instead.'));
        }
        $bytes = CanadianReceiptArchiveService::read((string) $receipt->getPdfRef(), (string) $receipt->getPdfSha256());
        if ($bytes === null) {
            self::log('fail', $receipt, ['stage' => 'original']);
            throw new RuntimeException(gettext('The retained original PDF is missing or does not match its recorded fingerprint. Restore the receipt archive from backup; the receipt is never rebuilt from current data.'));
        }

        return $bytes;
    }

    /** Each page of the original, as issued, under a copy banner and watermark. */
    private static function stampAsCopy(string $original): string
    {
        $mpdf = MpdfRenderer::createDocument(['mode' => 'utf-8', 'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0, 'margin_header' => 0, 'margin_footer' => 0]);
        $mpdf->SetWatermarkText('COPY / COPIE', 0.12);
        $mpdf->showWatermarkText = true;
        $pages = $mpdf->setSourceFile(StreamReader::createByString($original));
        for ($number = 1; $number <= $pages; $number++) {
            $page = $mpdf->importPage($number);
            $size = $mpdf->getTemplateSize($page);
            $mpdf->AddPageByArray(['orientation' => $size['orientation'], 'sheet-size' => [$size['width'], $size['height']]]);
            $mpdf->useTemplate($page);
            $mpdf->SetFont('dejavusans', 'B', 10);
            $mpdf->SetTextColor(176, 0, 32);
            $mpdf->SetXY(0, 5);
            $mpdf->Cell($size['width'], 8, self::COPY_STAMP, 0, 0, 'C');
        }

        return $mpdf->Output('', 'S');
    }

    /**
     * Receipts that may need a replacement because their source payments changed
     * since issue: a covered payment edited or deleted, or new gifts in the year
     * of an annual receipt. The receipts themselves never change.
     *
     * @param CanadianDonationReceipt[] $receipts
     *
     * @return array<int, string[]>
     */
    public static function reviewFlags(array $receipts): array
    {
        $active = array_filter($receipts, static fn (CanadianDonationReceipt $receipt): bool => $receipt->isActive());
        if ($active === []) {
            return [];
        }
        $sources = [];
        foreach (CanadianDonationReceiptSourceQuery::create()->filterByReceiptId(array_map(static fn ($r) => $r->getId(), $active), Criteria::IN)->find() as $source) {
            $sources[$source->getReceiptId()][] = $source;
        }
        $pledgeIds = [];
        foreach ($sources as $rows) {
            foreach ($rows as $source) {
                $pledgeIds[] = $source->getPledgeId();
            }
        }
        $current = [];
        if ($pledgeIds !== []) {
            foreach (PledgeQuery::create()->filterById($pledgeIds, Criteria::IN)->find() as $payment) {
                $current[(int) $payment->getId()] = $payment;
            }
        }

        $annual = array_filter($active, static fn (CanadianDonationReceipt $receipt): bool => $receipt->getKind() === CanadianDonationReceipt::KIND_ANNUAL && $receipt->getFamId() !== null);
        $yearPayments = [];
        if ($annual !== []) {
            $years = array_map(static fn (CanadianDonationReceipt $receipt): int => (int) $receipt->getYear(), $annual);
            $familyIds = array_values(array_unique(array_map(static fn (CanadianDonationReceipt $receipt): int => (int) $receipt->getFamId(), $annual)));
            foreach (PledgeQuery::create()->filterForTaxReport(min($years) . '-01-01', max($years) . '-12-31', [], $familyIds)->find() as $payment) {
                $yearPayments[(int) $payment->getFamId() . ':' . $payment->getDate('Y')][] = (int) $payment->getId();
            }
        }

        $flags = [];
        foreach ($active as $receipt) {
            foreach ($sources[$receipt->getId()] ?? [] as $source) {
                $payment = $current[$source->getPledgeId()] ?? null;
                if ($payment === null) {
                    $flags[$receipt->getId()][] = gettext('A payment on this receipt was deleted or re-entered.');
                } elseif (self::paymentCents($payment) !== (int) $source->getCents() || $payment->getDate('Y-m-d') !== $source->getDate('Y-m-d')) {
                    $flags[$receipt->getId()][] = gettext('A payment on this receipt changed after it was issued.');
                } elseif ($receipt->getFamId() !== null && (int) $payment->getFamId() !== (int) $receipt->getFamId()) {
                    $flags[$receipt->getId()][] = gettext('A payment on this receipt now belongs to another family.');
                }
            }
            if ($receipt->getKind() === CanadianDonationReceipt::KIND_ANNUAL && $receipt->getFamId() !== null) {
                $yearIds = $yearPayments[(int) $receipt->getFamId() . ':' . (int) $receipt->getYear()] ?? [];
                $coveredIds = array_map(static fn ($source) => $source->getPledgeId(), $sources[$receipt->getId()] ?? []);
                if (array_diff($yearIds, $coveredIds) !== []) {
                    $flags[$receipt->getId()][] = gettext('Gifts were recorded for this year after the receipt was issued.');
                }
            }
            if (self::needsMatching($receipt)) {
                $flags[$receipt->getId()][] = gettext('Its gifts were not in ChurchCRM when it was imported. Match them to their payments once they are entered.');
            }
            if (isset($flags[$receipt->getId()])) {
                $flags[$receipt->getId()] = array_values(array_unique($flags[$receipt->getId()]));
            }
        }

        return $flags;
    }

    /** @return CanadianDonationReceipt[] oldest first: the receipts this one replaced, itself, and its replacements */
    public static function chain(CanadianDonationReceipt $receipt): array
    {
        $chain = [$receipt];
        $cursor = $receipt;
        while ($cursor->getReplacesId() !== null && ($cursor = CanadianDonationReceiptQuery::create()->findPk($cursor->getReplacesId())) !== null) {
            array_unshift($chain, $cursor);
        }
        $cursor = $receipt;
        while (($cursor = self::replacement($cursor)) !== null) {
            $chain[] = $cursor;
        }

        return $chain;
    }

    /** The replacement that was issued for this receipt; failed attempts were never issued. */
    public static function replacement(CanadianDonationReceipt $receipt): ?CanadianDonationReceipt
    {
        return CanadianDonationReceiptQuery::create()->filterByReplacesId($receipt->getId())->filterByIssuedAt(null, Criteria::ISNOTNULL)->findOne();
    }

    /**
     * A zip of the register for backup: every receipt with its snapshot and
     * coverage, the event log, each retained original under pdf/, and SHA256SUMS
     * to check them. With a year, only that gift year, for a smaller file.
     * Returns the path of a temporary file the caller removes.
     */
    public static function export(?int $year = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'crm-receipts-');
        $staging = $path === false ? false : $path . '-pdf';
        $zip = new ZipArchive();
        if ($staging === false || !@mkdir($staging, 0700) || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            self::removeExport($path, $staging);
            throw new RuntimeException(gettext('The receipt register export could not be created.'));
        }
        $open = true;
        try {
            $count = self::writeExport($zip, $staging, self::exportRows($year), $year);
            $open = false;
            if (!$zip->close()) {
                throw new RuntimeException('ZipArchive::close() failed');
            }
        } catch (Throwable $error) {
            LoggerUtils::getAppLogger()->error('Canadian receipt register export failed', ['exception' => $error]);
            if ($open) {
                $zip->unchangeAll();
                @$zip->close();
            }
            self::removeExport($path, $staging);
            throw new RuntimeException(gettext('The receipt register export could not be created. No backup was made.'), previous: $error);
        }
        self::removeExport(null, $staging);
        try {
            self::log('export', null, ['receipts' => $count['receipts'], 'originals' => $count['originals']] + ($year !== null ? ['year' => $year] : []), null, $year);
        } catch (Throwable $error) {
            self::removeExport($path, false);
            throw $error;
        }

        return $path;
    }

    /**
     * Every row the export writes, read in one repeatable-read transaction so the
     * receipts, coverage, years and events agree with each other.
     *
     * @return array{receipts: CanadianDonationReceipt[], serials: array<int, string>, sources: array<int, array[]>, years: array[], events: CanadianDonationReceiptEvent[]}
     */
    private static function exportRows(?int $year): array
    {
        $con = Propel::getWriteConnection(CanadianDonationReceiptTableMap::DATABASE_NAME);
        $pooling = Propel::isInstancePoolingEnabled();
        Propel::disableInstancePooling();
        $con->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $con->beginTransaction();
        try {
            $serials = [];
            foreach (CanadianDonationReceiptQuery::create()->select(['Id', 'Serial'])->find($con) as $row) {
                $serials[(int) $row['Id']] = (string) $row['Serial'];
            }
            $receipts = iterator_to_array(CanadianDonationReceiptQuery::create()->_if($year !== null)->filterByYear($year)->_endif()->orderById()->find($con));
            $ids = array_map(static fn (CanadianDonationReceipt $receipt): int => (int) $receipt->getId(), $receipts);
            $sources = [];
            if ($ids !== []) {
                foreach (CanadianDonationReceiptSourceQuery::create()->filterByReceiptId($ids, Criteria::IN)->orderById()->find($con) as $source) {
                    $sources[$source->getReceiptId()][] = $source->toArray();
                }
            }
            $years = CanadianDonationReceiptYearQuery::create()->_if($year !== null)->filterByYear($year)->_endif()->orderByYear()->find($con)->toArray();
            $events = iterator_to_array(CanadianDonationReceiptEventQuery::create()->_if($year !== null)->filterByYear($year)->_endif()->orderById()->find($con));
            $con->commit();
        } catch (Throwable $error) {
            $con->rollBack();
            throw $error;
        } finally {
            if ($pooling) {
                Propel::enableInstancePooling();
            }
        }

        return ['receipts' => $receipts, 'serials' => $serials, 'sources' => $sources, 'years' => $years, 'events' => $events];
    }

    /**
     * @param array{receipts: CanadianDonationReceipt[], serials: array<int, string>, sources: array<int, array[]>, years: array[], events: CanadianDonationReceiptEvent[]} $rows
     *
     * @return array{receipts: int, originals: int}
     */
    private static function writeExport(ZipArchive $zip, string $staging, array $rows, ?int $year): array
    {
        $add = static function (bool $ok): void {
            if (!$ok) {
                throw new RuntimeException('A ZIP entry could not be added');
            }
        };
        $cell = static fn (mixed $value): mixed => is_string($value) ? CsvExporter::escapeFormulaInjection($value) : $value;
        $receipts = [];
        $sums = [];
        $missing = [];
        $serials = $rows['serials'];
        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, ['serial', 'year', 'family_id', 'donor', 'kind', 'origin', 'revision', 'state', 'issue_date', 'gross_cents', 'eligible_cents', 'replaces', 'cancel_reason', 'pdf', 'pdf_sha256'], ',', '"', '');
        foreach ($rows['receipts'] as $receipt) {
            $row = $receipt->toArray();
            $row['Snapshot'] = $receipt->getSnapshotData();
            $row['Sources'] = $rows['sources'][$receipt->getId()] ?? [];
            $receipts[] = $row;
            fputcsv($csv, array_map($cell, [
                $receipt->getSerial(), $receipt->getYear(), $receipt->getFamId(), $receipt->getDonorName(), $receipt->getKind(), $receipt->getOrigin(),
                $receipt->getRevision(), $receipt->getState(), $receipt->getIssueDate('Y-m-d'), $receipt->getGrossCents(), $receipt->getEligibleCents(),
                $serials[$receipt->getReplacesId() ?? 0] ?? '', $receipt->getCancelReason(), $receipt->getPdfRef(), $receipt->getPdfSha256(),
            ]), ',', '"', '');
            if ($receipt->hasRetainedOriginal()) {
                $copy = $staging . '/' . $receipt->getId() . '.pdf';
                if (!CanadianReceiptArchiveService::copyVerified((string) $receipt->getPdfRef(), (string) $receipt->getPdfSha256(), $copy)) {
                    $missing[] = $receipt->getSerial() . '  pdf/' . $receipt->getPdfRef();
                } else {
                    $add($zip->addFile($copy, 'pdf/' . $receipt->getPdfRef()));
                    $sums[] = $receipt->getPdfSha256() . '  pdf/' . $receipt->getPdfRef();
                }
            }
        }
        rewind($csv);
        $add($zip->addFromString('register.csv', (string) stream_get_contents($csv)));
        fclose($csv);
        $add($zip->addFromString('register.json', json_encode(['exported' => DateTimeUtils::getToday()->format(DATE_ATOM), 'year' => $year, 'receipts' => $receipts, 'years' => $rows['years']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
        $events = fopen('php://temp', 'w+');
        fputcsv($events, ['id', 'receipt', 'year', 'date', 'actor', 'action', 'detail', 'data'], ',', '"', '');
        foreach ($rows['events'] as $event) {
            fputcsv($events, array_map($cell, [$event->getId(), $serials[$event->getReceiptId() ?? 0] ?? '', $event->getYear(), $event->getDate('Y-m-d H:i:s'), $event->getActorPerId(), $event->getAction(), self::eventText($event), $event->getDetail()]), ',', '"', '');
        }
        rewind($events);
        $add($zip->addFromString('events.csv', (string) stream_get_contents($events)));
        fclose($events);
        $add($zip->addFromString('SHA256SUMS', implode("\n", $sums) . "\n"));
        if ($missing !== []) {
            $add($zip->addFromString('MISSING.txt', implode("\n", $missing) . "\n"));
        }
        $add($zip->addFromString('README.txt', implode("\n", [
            gettext('ChurchCRM Canadian receipt register export'),
            $year !== null ? sprintf(gettext('Gift year: %d'), $year) : '',
            '',
            'register.csv, register.json: ' . gettext('every receipt ever numbered, cancelled ones included, with snapshots and covered payments'),
            'events.csv: ' . gettext('the receipt event log'),
            'pdf/: ' . gettext('the retained original of each issued receipt'),
            'SHA256SUMS: ' . gettext('fingerprints of the originals') . ' (sha256sum -c SHA256SUMS)',
            'MISSING.txt: ' . gettext('originals that were missing or damaged when this export ran'),
            '',
            gettext('The register itself is in every database backup.'),
            gettext('To restore originals, upload this export on the receipt register page. Each PDF is written back only when it matches the fingerprint the register recorded.'),
            gettext('The upload limit of the server must be at least the size of this file. An export of one gift year is smaller.'),
            gettext('Keep exports at the charity’s Canadian records location.'),
            '',
        ])));

        return ['receipts' => count($receipts), 'originals' => count($sums)];
    }

    private static function removeExport(string|false|null $path, string|false $staging): void
    {
        if (is_string($path)) {
            @unlink($path);
        }
        if (is_string($staging) && is_dir($staging)) {
            foreach (glob($staging . '/*.pdf') ?: [] as $copy) {
                @unlink($copy);
            }
            @rmdir($staging);
        }
    }

    /**
     * Writes originals back from an export zip. A file is restored only when it
     * belongs to a register row, its SHA-256 matches that row, and the archived
     * copy is missing or damaged.
     *
     * @return array{restored: int, intact: int, rejected: int, absent: int}
     */
    public static function restore(string $zipPath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException(gettext('Upload a receipt register export (.zip).'));
        }
        $counts = ['restored' => 0, 'intact' => 0, 'rejected' => 0, 'absent' => 0];
        try {
            foreach (CanadianDonationReceiptQuery::create()->filterByPdfRef(null, Criteria::ISNOTNULL)->find() as $receipt) {
                $ref = (string) $receipt->getPdfRef();
                $sha = (string) $receipt->getPdfSha256();
                if (CanadianReceiptArchiveService::isIntact($ref, $sha)) {
                    $counts['intact']++;
                    continue;
                }
                $stat = $zip->statName('pdf/' . $ref);
                if ($stat === false || $stat['size'] > 20 * 1024 * 1024) {
                    $counts['absent']++;
                    continue;
                }
                $bytes = $zip->getFromName('pdf/' . $ref);
                if ($bytes !== false && CanadianReceiptArchiveService::restore($ref, $sha, $bytes)) {
                    $counts['restored']++;
                } else {
                    $counts['rejected']++;
                }
            }
        } finally {
            $zip->close();
        }
        self::log('restore', null, $counts);

        return $counts;
    }

    /**
     * Whether the register names the person as who reconciled a year, or prepared, issued or
     * cancelled a receipt, or acted in an event. Locking reads, so a receipt write that holds
     * the person's row (FinanceAuditService::lockActor) is seen despite an earlier snapshot.
     */
    public static function hasActed(int $personId, ?ConnectionInterface $con = null): bool
    {
        foreach (self::ACTOR_COLUMNS as [$queryClass, $key, $columns]) {
            if (self::actorQuery($queryClass, $columns, $personId)->select([$key])->lockForShare()->findOne($con) !== null) {
                return true;
            }
        }

        return false;
    }

    /** How many register actions name the person: one per reconciled year, receipt step and event. */
    public static function actorCount(int $personId, ?ConnectionInterface $con = null): int
    {
        $count = 0;
        foreach (self::ACTOR_COLUMNS as [$queryClass, , $columns]) {
            foreach ($columns as $column) {
                $count += $queryClass::create()->filterBy($column, $personId)->count($con);
            }
        }

        return $count;
    }

    /**
     * Points the register's actions by a merged duplicate at the person kept, the same human,
     * so the register keeps naming who acted. This is the one rewrite the register allows, and
     * it is itself an event: who merged, the removed and kept ids, and what moved.
     *
     * @return int the actions moved
     */
    public static function repointActor(int $duplicateId, int $winnerId, int $actorPersonId, ConnectionInterface $con): int
    {
        FinanceAuditService::lockActor($actorPersonId, $con);
        $moved = [];
        foreach (self::ACTOR_COLUMNS as [$queryClass, , $columns]) {
            foreach ($columns as $column) {
                $count = $queryClass::create()->filterBy($column, $duplicateId)->update([$column => $winnerId], $con);
                if ($count > 0) {
                    $moved[$column] = $count;
                }
            }
        }
        if ($moved !== []) {
            self::log('merge', null, ['from' => $duplicateId, 'to' => $winnerId, 'moved' => $moved], $con, null, $actorPersonId);
        }

        return array_sum($moved);
    }

    /**
     * Re-points every Canadian receipt of a merged duplicate family onto the
     * kept family inside the merge transaction. Keeps annual lookup keys
     * consistent when the winner has no active annual receipt for that year,
     * and clears the moved receipt's active annual key when both families
     * already hold one so both receipts stay on the winner without violating
     * uniqueness.
     *
     * @return list<string> serials of moved receipts, ordered by receipt id
     */
    public static function mergeFamilyReceipts(int $duplicateFamilyId, int $winnerFamilyId, int $actorPersonId, ConnectionInterface $con): array
    {
        FinanceAuditService::lockActor($actorPersonId, $con);
        $duplicateReceipts = CanadianDonationReceiptQuery::create()
            ->filterByFamId($duplicateFamilyId)
            ->orderById()
            ->lockForUpdate()
            ->find($con);
        if ($duplicateReceipts->count() === 0) {
            return [];
        }

        $claimedYears = [];
        foreach (
            CanadianDonationReceiptQuery::create()
                ->filterByFamId($winnerFamilyId)
                ->filterByKind(CanadianDonationReceipt::KIND_ANNUAL)
                ->filterByState(CanadianDonationReceipt::STATE_CANCELLED, Criteria::NOT_EQUAL)
                ->lockForUpdate()
                ->select(['Year'])
                ->find($con) as $year
        ) {
            $claimedYears[(int) $year] = true;
        }

        $movedIds = [];
        $serials = [];
        foreach ($duplicateReceipts as $receipt) {
            $update = ['FamId' => $winnerFamilyId];
            if ($receipt->getActiveAnnualKey() !== null) {
                $year = (int) $receipt->getYear();
                if (!isset($claimedYears[$year])) {
                    $update['ActiveAnnualKey'] = self::annualKey($winnerFamilyId, $year);
                    $claimedYears[$year] = true;
                } else {
                    $update['ActiveAnnualKey'] = null;
                }
            }
            CanadianDonationReceiptQuery::create()->filterById($receipt->getId())->update($update, $con);
            $movedIds[] = (int) $receipt->getId();
            $serials[] = (string) $receipt->getSerial();
        }

        foreach (array_chunk($movedIds, 50) as $chunk) {
            self::log(
                'family_merge',
                null,
                ['from' => $duplicateFamilyId, 'to' => $winnerFamilyId, 'moved' => count($chunk), 'receiptIds' => $chunk],
                $con,
                null,
                $actorPersonId
            );
        }

        return $serials;
    }

    /**
     * @param class-string $queryClass
     * @param string[] $columns
     */
    private static function actorQuery(string $queryClass, array $columns, int $personId): ModelCriteria
    {
        $query = $queryClass::create();
        foreach ($columns as $index => $column) {
            if ($index > 0) {
                $query->_or();
            }
            $query->filterBy($column, $personId);
        }

        return $query;
    }

    /** @return CanadianDonationReceiptEvent[] */
    public static function events(CanadianDonationReceipt $receipt): array
    {
        return iterator_to_array(CanadianDonationReceiptEventQuery::create()->filterByReceiptId($receipt->getId())->orderById()->find());
    }

    public static function findReceipt(int $receiptId): CanadianDonationReceipt
    {
        $receipt = CanadianDonationReceiptQuery::create()->findPk($receiptId);
        if ($receipt === null) {
            throw new InvalidArgumentException(gettext('Receipt not found.'));
        }

        return $receipt;
    }

    /**
     * An amount of this receipt in the currency it was issued in, never a later
     * setting. Imported receipts predate the register and were issued in Canadian dollars.
     */
    public static function amount(CanadianDonationReceipt $receipt, int $cents): string
    {
        $snapshot = $receipt->getSnapshotData();
        if (!is_array($snapshot['currency'] ?? null)) {
            $snapshot['currency'] = [
                'symbol' => '$',
                'position' => CurrencyFormatter::position(),
                'thousands' => (string) SystemConfig::getValue('sThousandsSeparator'),
                'decimal' => (string) SystemConfig::getValue('sDecimalSeparator'),
            ];
        }

        return self::money($cents, $snapshot);
    }

    public static function formatCents(int $cents): string
    {
        return self::money($cents, ['currency' => [
            'symbol' => CurrencyFormatter::symbol(),
            'position' => CurrencyFormatter::position(),
            'thousands' => (string) SystemConfig::getValue('sThousandsSeparator'),
            'decimal' => (string) SystemConfig::getValue('sDecimalSeparator'),
        ]]);
    }

    /**
     * @param array<string, mixed> $batch
     * @return array{ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string}
     */
    private static function issueFamily(array $batch, int $familyId, string $key): array
    {
        $existing = CanadianDonationReceiptQuery::create()->filterByIdempotencyKey($key)->findOne();
        if ($existing !== null) {
            return self::result($existing, true);
        }
        $snapshot = self::snapshot($batch, $familyId);
        $reserved = false;
        try {
            $receipt = self::atomically(function (ConnectionInterface $con) use ($batch, $familyId, $snapshot, $key, &$reserved): CanadianDonationReceipt {
                self::lockYear($batch['year'], $con);
                $existing = CanadianDonationReceiptQuery::create()->filterByIdempotencyKey($key)->findOne($con);
                if ($existing !== null) {
                    return $existing;
                }
                $conflicts = self::conflicts($familyId, $batch['year'], $batch['families'][$familyId]['payments'], null, $con);
                if ($conflicts !== []) {
                    throw new InvalidArgumentException(implode(' ', $conflicts));
                }
                $receipt = self::prepare($batch, $familyId, $snapshot, $key, $con);
                self::log('prepare', $receipt, ['serial' => $receipt->getSerial()], $con);
                $reserved = true;

                return $receipt;
            }, $familyId);
        } catch (InvalidArgumentException | \UnexpectedValueException $error) {
            return ['ok' => false, 'repeated' => false, 'receiptId' => null, 'serial' => null, 'message' => $error->getMessage()];
        } catch (\Propel\Runtime\Exception\PropelException $error) {
            $duplicate = self::duplicateError($error);
            if ($duplicate === null) {
                throw $error;
            }

            return self::duplicateResult($duplicate);
        }

        return $reserved ? self::finalize($receipt, $batch['signature'], '') : self::result($receipt, true);
    }

    /**
     * Reserves the serial and writes the prepared row and its coverage. A
     * replacement holds no active coverage until it is issued, because its
     * predecessor keeps it until then.
     *
     * @param array<string, mixed> $batch
     */
    private static function prepare(array $batch, int $familyId, array $snapshot, string $key, ConnectionInterface $con, ?CanadianDonationReceipt $replaces = null, ?string $reason = null): CanadianDonationReceipt
    {
        $active = $replaces === null;
        $family = $batch['families'][$familyId];
        $current = CanadianGiftReviewService::payments($familyId, $batch['year'], $con);
        $review = CanadianGiftReviewService::reviewed($familyId, $batch['year'], $current, $con);
        if (CanadianGiftReviewService::sourceToken($current) !== CanadianGiftReviewService::sourceToken($family['payments'])
            || $review['problems'] !== [] || $review['gifts'] !== $snapshot['actual_gifts']) {
            throw new InvalidArgumentException(gettext('The payments or gift review changed. Check the current gifts before issuing a receipt.'));
        }
        $totals = $snapshot['totals'];
        $base = $batch['year'] . '-' . ($family['envelope'] > 0 ? $family['envelope'] : 'F' . $familyId);
        $receipt = (new CanadianDonationReceipt())
            ->setSerial(self::nextSerial($base, $con))
            ->setFamId($familyId)
            ->setYear($batch['year'])
            ->setKind(CanadianDonationReceipt::KIND_ANNUAL)
            ->setOrigin(CanadianDonationReceipt::ORIGIN_REGISTER)
            ->setRevision($replaces === null ? 1 : $replaces->getRevision() + 1)
            ->setReplacesId($replaces?->getId())
            ->setReplaceReason($reason)
            ->setState(CanadianDonationReceipt::STATE_PREPARED)
            ->setActiveAnnualKey($active ? self::annualKey($familyId, $batch['year']) : null)
            ->setDonorName($family['name'])
            ->setSnapshot(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
            ->setGrossCents($totals['gross_cents'])
            ->setAdvantageCents($totals['advantage_cents'])
            ->setEligibleCents($totals['eligible_cents'])
            ->setIssueDate($batch['issueDate'])
            ->setSigner($batch['legal']['signer'])
            ->setSignatureSha256(hash('sha256', $batch['signature']))
            ->setTemplateVersion(self::TEMPLATE_VERSION)
            ->setPreparedBy(FinanceAuditService::currentActorId())
            ->setPreparedAt(new \DateTimeImmutable())
            ->setIdempotencyKey($key);
        $receipt->save($con);
        foreach ($family['payments'] as $payment) {
            self::addSource($receipt, $payment, $active, $con);
        }

        return $receipt;
    }

    /**
     * Renders the prepared receipt from its snapshot, stores the PDF, then marks it
     * issued. When anything fails the reserved serial is cancelled, never reused.
     * When another request already issued or cancelled the receipt, it is left as
     * it is: the PDF this request wrote is removed and the receipt is reported.
     *
     * @return array{ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string}
     */
    private static function finalize(CanadianDonationReceipt $receipt, string $signature, string $reason): array
    {
        $stored = null;
        try {
            $pdf = self::render([[
                'serial' => $receipt->getSerial(), 'issueDate' => $receipt->getIssueDate('Y-m-d'),
                'snapshot' => $receipt->getSnapshotData(), 'grossCents' => (int) $receipt->getGrossCents(),
            ]], false, $signature);
            $stored = CanadianReceiptArchiveService::store((int) $receipt->getYear(), $receipt->getSerial(), $pdf);
            $issued = self::atomically(function (ConnectionInterface $con) use ($receipt, $stored, $reason): CanadianDonationReceipt {
                $current = self::lockReceipt($receipt->getId(), $con);
                if ($current === null) {
                    throw new RuntimeException(gettext('The receipt was cancelled while it was being prepared.'));
                }
                if ($current->getState() !== CanadianDonationReceipt::STATE_PREPARED) {
                    // Another request finished or cancelled this receipt first.
                    return $current;
                }
                if ($current->getReplacesId() !== null) {
                    $old = self::lockReceipt($current->getReplacesId(), $con);
                    if ($old === null || $old->getState() !== CanadianDonationReceipt::STATE_ISSUED) {
                        throw new RuntimeException(gettext('The receipt being replaced is no longer active.'));
                    }
                    self::markCancelled($old, $reason, $con);
                    self::log('replace', $old, ['by' => $current->getSerial()], $con);
                    $annualKey = self::annualKey((int) $current->getFamId(), (int) $current->getYear());
                    if (!CanadianDonationReceiptQuery::create()->filterByActiveAnnualKey($annualKey)->filterById($current->getId(), Criteria::NOT_EQUAL)->exists($con)) {
                        $current->setActiveAnnualKey($annualKey);
                    }
                    foreach (CanadianDonationReceiptSourceQuery::create()->filterByReceiptId($current->getId())->find($con) as $source) {
                        $source->setActivePledgeId($source->getPledgeId())->save($con);
                    }
                }
                $current->setState(CanadianDonationReceipt::STATE_ISSUED)
                    ->setIssuedBy(FinanceAuditService::currentActorId())
                    ->setIssuedAt(new \DateTimeImmutable())
                    ->setPdfRef($stored['ref'])
                    ->setPdfSha256($stored['sha256'])
                    ->save($con);
                self::log('issue', $current, ['serial' => $current->getSerial()], $con);

                return $current;
            });
        } catch (Throwable $error) {
            return self::failed($receipt, $error, $stored['ref'] ?? null);
        }
        if ($issued->getPdfRef() !== $stored['ref']) {
            CanadianReceiptArchiveService::discard($stored['ref']);

            return self::result($issued, true);
        }

        return self::result($issued, false);
    }

    /**
     * After a failed finalization: cancels the receipt if it is still prepared,
     * so its serial is never reused, and removes the PDF written for it. When
     * another request finished the receipt first, reports that receipt as it is.
     *
     * @return array{ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string}
     */
    private static function failed(CanadianDonationReceipt $receipt, Throwable $error, ?string $storedRef): array
    {
        LoggerUtils::getAppLogger()->error('Canadian receipt could not be issued', ['serial' => $receipt->getSerial(), 'exception' => $error]);
        $message = $error instanceof RuntimeException || $error instanceof InvalidArgumentException ? $error->getMessage() : gettext('The receipt could not be rendered or stored.');
        $cancelled = false;
        try {
            $current = self::atomically(function (ConnectionInterface $con) use ($receipt, $message, &$cancelled): ?CanadianDonationReceipt {
                $current = self::lockReceipt($receipt->getId(), $con);
                if ($current !== null && $current->getState() === CanadianDonationReceipt::STATE_PREPARED) {
                    self::markCancelled($current, mb_substr(gettext('Preparation failed') . ': ' . $message, 0, 500), $con);
                    self::log('fail', $current, ['stage' => 'preparation', 'serial' => $current->getSerial(), 'reason' => $message], $con);
                    $cancelled = true;
                }

                return $current;
            });
        } catch (Throwable $cancelError) {
            LoggerUtils::getAppLogger()->error('Prepared Canadian receipt could not be cancelled after a failure', ['serial' => $receipt->getSerial(), 'exception' => $cancelError]);

            return self::unrecorded($receipt);
        }
        if ($storedRef !== null && $current?->getPdfRef() !== $storedRef) {
            CanadianReceiptArchiveService::discard($storedRef);
        }
        if (!$cancelled) {
            // Nothing was cancelled here, so never say the serial was.
            return $current !== null ? self::result($current, true) : self::unrecorded($receipt);
        }

        return ['ok' => false, 'repeated' => false, 'receiptId' => $receipt->getId(), 'serial' => $receipt->getSerial(), 'message' => sprintf(gettext('Receipt No. %s was cancelled because it could not be issued: %s'), $receipt->getSerial(), $message)];
    }

    /**
     * The failure was not recorded in the register, so the receipt's state is unknown here.
     *
     * @return array{ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string}
     */
    private static function unrecorded(CanadianDonationReceipt $receipt): array
    {
        return ['ok' => false, 'repeated' => false, 'receiptId' => $receipt->getId(), 'serial' => $receipt->getSerial(),
            'message' => sprintf(gettext('Receipt No. %s could not be issued, and the register could not record that. Open it in the receipt register before trying again.'), $receipt->getSerial())];
    }

    /** @return array{ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string} */
    private static function result(CanadianDonationReceipt $receipt, bool $repeated): array
    {
        return match ($receipt->getState()) {
            CanadianDonationReceipt::STATE_ISSUED => ['ok' => true, 'repeated' => $repeated, 'receiptId' => $receipt->getId(), 'serial' => $receipt->getSerial(),
                'message' => sprintf($repeated ? gettext('Receipt No. %s was already issued by this request.') : gettext('Receipt No. %s issued.'), $receipt->getSerial())],
            CanadianDonationReceipt::STATE_PREPARED => ['ok' => false, 'repeated' => $repeated, 'receiptId' => $receipt->getId(), 'serial' => $receipt->getSerial(),
                'message' => sprintf(gettext('Receipt No. %s is still being prepared. Open it in the receipt register to finish or cancel it.'), $receipt->getSerial())],
            default => ['ok' => false, 'repeated' => $repeated, 'receiptId' => $receipt->getId(), 'serial' => $receipt->getSerial(),
                'message' => sprintf(gettext('Receipt No. %s is cancelled: %s'), $receipt->getSerial(), (string) $receipt->getCancelReason())],
        };
    }

    private static function markCancelled(CanadianDonationReceipt $receipt, string $reason, ConnectionInterface $con): void
    {
        $receipt->setState(CanadianDonationReceipt::STATE_CANCELLED)
            ->setCancelledBy(FinanceAuditService::currentActorId())
            ->setCancelledAt(new \DateTimeImmutable())
            ->setCancelReason($reason)
            ->setActiveAnnualKey(null)
            ->save($con);
        foreach (CanadianDonationReceiptSourceQuery::create()->filterByReceiptId($receipt->getId())->filterByActivePledgeId(null, Criteria::ISNOTNULL)->find($con) as $source) {
            $source->setActivePledgeId(null)->save($con);
        }
    }

    private static function addSource(CanadianDonationReceipt $receipt, Pledge $payment, bool $active, ConnectionInterface $con): void
    {
        (new CanadianDonationReceiptSource())
            ->setReceiptId($receipt->getId())
            ->setPledgeId((int) $payment->getId())
            ->setActivePledgeId($active ? (int) $payment->getId() : null)
            ->setGroupKey($payment->getGroupKey())
            ->setDate($payment->getDate('Y-m-d'))
            ->setCents(self::paymentCents($payment))
            ->save($con);
    }

    /**
     * The first unused number for a base serial: the base itself, then -02, -03
     * and so on. Every serial ever recorded counts as used, cancelled and imported
     * ones included. The database compares the candidates, so a serial counts as
     * used whenever the unique serial index would call it equal.
     */
    private static function nextSerial(string $base, ConnectionInterface $con): string
    {
        $taken = static fn (string $serial): bool => CanadianDonationReceiptQuery::create()->filterBySerial($serial, Criteria::EQUAL)->exists($con);
        if (!$taken($base)) {
            return $base;
        }
        for ($suffix = 2; $taken(sprintf('%s-%02d', $base, $suffix)); $suffix++);

        return sprintf('%s-%02d', $base, $suffix);
    }

    /** Locks the reconciled year row, which serializes numbering for the year. */
    private static function lockYear(int $year, ConnectionInterface $con): void
    {
        CanadianDonationReceiptYearTableMap::removeInstanceFromPool((string) $year);
        if (CanadianDonationReceiptYearQuery::create()->filterByYear($year)->lockForUpdate()->findOne($con) === null) {
            throw new InvalidArgumentException(sprintf(gettext('Reconcile %d in the receipt register before issuing: import every receipt made for that year outside the register, or confirm there are none.'), $year));
        }
    }

    /** The row as committed, read under FOR UPDATE: a pooled object would skip both the query and the lock. */
    private static function lockReceipt(int $receiptId, ConnectionInterface $con): ?CanadianDonationReceipt
    {
        CanadianDonationReceiptTableMap::removeInstanceFromPool((string) $receiptId);

        return CanadianDonationReceiptQuery::create()->filterById($receiptId)->lockForUpdate()->findOne($con);
    }

    /** Everything the receipt prints, frozen at preparation. */
    private static function snapshot(array $batch, int $familyId): array
    {
        return Bootstrapper::inChurchLocale(static fn (): array => self::buildSnapshot($batch, $familyId));
    }

    /**
     * @param array<string, mixed> $batch
     */
    private static function buildSnapshot(array $batch, int $familyId): array
    {
        $family = $batch['families'][$familyId];

        return [
            'year' => $batch['year'],
            'family_id' => $familyId,
            'envelope' => $family['envelope'],
            'charity' => [
                'legal_name' => $batch['legal']['legal_name'],
                'registered_address' => $batch['legal']['registered_address'],
                'registration' => $batch['legal']['registration'],
                'locality' => $batch['legal']['locality'],
            ],
            'donor' => ['name' => $family['name'], 'address' => $family['address']],
            'schedule' => array_map(static fn (Pledge $payment): array => self::scheduleRow($payment, $batch['includeMemo']), $family['payments']),
            'actual_gifts' => $family['gifts'],
            'totals' => CanadianGiftReviewService::totals($family['gifts']),
            'closing' => $batch['closing'],
            'questions' => $batch['questions'],
            'sincerely' => $batch['sincerely'],
            'signer' => $batch['legal']['signer'],
            'currency' => [
                'symbol' => CurrencyFormatter::symbol(),
                'position' => CurrencyFormatter::position(),
                'thousands' => (string) SystemConfig::getValue('sThousandsSeparator'),
                'decimal' => (string) SystemConfig::getValue('sDecimalSeparator'),
            ],
        ];
    }

    private static function scheduleRow(Pledge $payment, bool $includeMemo): array
    {
        return [
            'payment_id' => (int) $payment->getId(),
            'date' => $payment->getDate('Y-m-d'),
            'fund' => $payment->getDonationFund()?->getName() ?? gettext('Undesignated'),
            'memo' => $includeMemo ? (string) $payment->getComment() : '',
            'cents' => self::paymentCents($payment),
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private static function scheduleCents(array $snapshot): int
    {
        return array_sum(array_map(static fn (array $row): int => (int) $row['cents'], $snapshot['schedule'] ?? []));
    }

    private static function paymentCents(Pledge $payment): int
    {
        try {
            return GivingStatementService::cents($payment->getAmount());
        } catch (InvalidArgumentException) {
            return (int) round((float) $payment->getAmount() * 100);
        }
    }

    /**
     * @param array<int, array{serial: string, issueDate: string, snapshot: array, grossCents: int}> $entries
     */
    private static function render(array $entries, bool $draft, ?string $signature): string
    {
        return (new MpdfRenderer())->renderToString('tax-report', static fn (): array => self::document($entries, $draft, $signature));
    }

    /**
     * Template data for official receipts, read only from the snapshots, so a
     * receipt prints what was reviewed and not the current settings.
     *
     * @param array<int, mixed> $entries
     */
    private static function document(array $entries, bool $draft, ?string $signature): array
    {
        $first = $entries[0]['snapshot'];
        $families = [];
        foreach ($entries as $entry) {
            $snapshot = $entry['snapshot'];
            $families[] = [
                'serial' => $entry['serial'],
                'salutation' => $snapshot['donor']['name'],
                'address' => $snapshot['donor']['address'],
                'replaces' => $snapshot['replaces'] ?? '',
                'total' => self::money($entry['grossCents'], $snapshot),
                'eligible' => self::money($snapshot['totals']['eligible_cents'] ?? $entry['grossCents'], $snapshot),
                'advantage' => self::money($snapshot['totals']['advantage_cents'] ?? 0, $snapshot),
                'advantages' => array_values(array_map(static fn (array $gift): array => [
                    'date' => DateTimeUtils::formatDate($gift['received_on']),
                    'description' => $gift['description'],
                    'amount' => self::money($gift['advantage_cents'], $snapshot),
                ], array_filter($snapshot['actual_gifts'] ?? [], static fn (array $gift): bool => $gift['advantage_cents'] > 0))),
                'gifts' => array_map(static fn (array $row): array => [
                    'date' => DateTimeUtils::formatDate($row['date']),
                    'fund' => $row['fund'],
                    'memo' => $row['memo'],
                    'amount' => self::money((int) $row['cents'], $snapshot),
                ], $snapshot['schedule']),
            ];
        }

        return [
            'canadian' => true,
            'draft' => $draft,
            'labels' => [
                'draft' => CanadianDonationReceipt::LABEL_DRAFT,
                'replaces' => CanadianDonationReceipt::LABEL_REPLACES,
                'tax_purposes' => CanadianDonationReceipt::LABEL_TAX_PURPOSES,
            ],
            'title' => CanadianDonationReceipt::LABEL_TITLE,
            'legal_name' => $first['charity']['legal_name'],
            'registered_address' => $first['charity']['registered_address'],
            'registration' => $first['charity']['registration'],
            'locality' => $first['charity']['locality'],
            'gift_year' => $first['year'],
            'issue_date' => DateTimeUtils::formatDate($entries[0]['issueDate']),
            'closing' => $first['closing'],
            'questions' => $first['questions'],
            'sincerely' => $first['sincerely'],
            'signer' => $first['signer'],
            'signature' => !$draft && $signature !== null ? 'data:image/png;base64,' . base64_encode($signature) : null,
            'remittance' => false,
            'families' => $families,
        ];
    }

    /**
     * An amount in the currency format frozen in the snapshot, so a receipt never prints a later setting.
     *
     * @param array<string, mixed> $snapshot
     */
    private static function money(int $cents, array $snapshot): string
    {
        $currency = $snapshot['currency'] ?? null;
        if (!is_array($currency)) {
            return self::formatCents($cents);
        }
        $whole = (string) abs(intdiv($cents, 100));
        $groups = array_map(strrev(...), str_split(strrev($whole), 3));
        $number = ($cents < 0 ? '-' : '') . implode($currency['thousands'], array_reverse($groups))
            . $currency['decimal'] . sprintf('%02d', abs($cents % 100));

        return $currency['position'] === 'after' ? $number . "\u{00A0}" . $currency['symbol'] : $currency['symbol'] . "\u{00A0}" . $number;
    }

    /**
     * Events keep their facts as data, so History reads in each user's language.
     *
     * @param array<string, mixed> $data
     */
    private static function log(string $action, ?CanadianDonationReceipt $receipt, array $data = [], ?ConnectionInterface $con = null, ?int $year = null, ?int $actorPersonId = null): void
    {
        if (isset($data['reason'])) {
            $data['reason'] = mb_substr((string) $data['reason'], 0, 300);
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $detail = json_encode($data, $flags);
        while (mb_strlen($detail) > self::EVENT_DETAIL_LIMIT && ($data['reason'] ?? '') !== '') {
            $data['reason'] = mb_substr($data['reason'], 0, -1);
            $detail = json_encode($data, $flags);
        }
        $event = (new CanadianDonationReceiptEvent())
            ->setReceiptId($receipt?->getId())
            ->setYear($receipt?->getYear() ?? $year)
            ->setDate(new \DateTimeImmutable())
            ->setActorPerId($actorPersonId ?? FinanceAuditService::currentActorId())
            ->setAction($action)
            ->setDetail($detail);
        if ($con !== null) {
            $event->save($con);

            return;
        }
        self::atomically(static fn (ConnectionInterface $con) => $event->save($con));
    }

    public static function eventText(CanadianDonationReceiptEvent $event): string
    {
        $data = json_decode((string) $event->getDetail(), true);
        if (!is_array($data)) {
            return (string) $event->getDetail();
        }
        $serial = (string) ($data['serial'] ?? '');
        $moved = (int) array_sum((array) ($data['moved'] ?? []));

        return match ($event->getAction()) {
            'prepare' => isset($data['replaces'])
                ? sprintf(gettext('Replacement No. %1$s reserved for receipt No. %2$s.'), $serial, (string) $data['replaces'])
                : sprintf(gettext('Receipt No. %s reserved.'), $serial),
            'issue' => sprintf(gettext('Receipt No. %s issued.'), $serial),
            'cancel' => sprintf(gettext('Receipt No. %s cancelled.'), $serial),
            'replace' => sprintf(gettext('Replaced by receipt No. %s.'), (string) ($data['by'] ?? '')),
            'reconcile' => gettext('Year reconciled.'),
            'import' => trim(sprintf(($data['original'] ?? false) ? gettext('Receipt No. %s imported with its original PDF.') : gettext('Receipt No. %s imported without its original PDF.'), $serial)
                . (($data['outsideLedger'] ?? false) ? ' ' . gettext('Its gifts are not recorded in ChurchCRM.') : '')),
            'match' => (int) ($data['payments'] ?? 0) === 0
                ? gettext('Confirmed that no payment in ChurchCRM is on this receipt.')
                : sprintf(ngettext('Matched to %d payment in ChurchCRM.', 'Matched to %d payments in ChurchCRM.', (int) $data['payments']), (int) $data['payments']),
            'fail' => ($data['stage'] ?? '') === 'preparation'
                ? sprintf(gettext('Receipt No. %s was cancelled because it could not be issued: %s'), $serial, (string) ($data['reason'] ?? ''))
                : gettext('The retained original was missing or damaged when it was requested.'),
            'download' => gettext('Original downloaded.'),
            'copy' => gettext('Copy downloaded.'),
            'export' => isset($data['year'])
                ? sprintf(gettext('Register for %1$d exported: %2$s, %3$s.'), (int) $data['year'], ...self::exportCounts($data))
                : sprintf(gettext('Register exported: %1$s, %2$s.'), ...self::exportCounts($data)),
            'restore' => sprintf(gettext('Originals restored: %1$d; already intact: %2$d; rejected: %3$d; not in the file: %4$d.'), (int) ($data['restored'] ?? 0), (int) ($data['intact'] ?? 0), (int) ($data['rejected'] ?? 0), (int) ($data['absent'] ?? 0)),
            'merge' => sprintf(ngettext('Person #%2$d was merged into person #%3$d: %1$d receipt action now names the person kept.', 'Person #%2$d was merged into person #%3$d: %1$d receipt actions now name the person kept.', $moved), $moved, (int) ($data['from'] ?? 0), (int) ($data['to'] ?? 0)),
            'family_merge' => sprintf(ngettext('Family #%2$d was merged into family #%3$d: %1$d receipt moved to the kept family.', 'Family #%2$d was merged into family #%3$d: %1$d receipts moved to the kept family.', $moved), $moved, (int) ($data['from'] ?? 0), (int) ($data['to'] ?? 0)),
            default => (string) $event->getDetail(),
        };
    }

    /**
     * The receipt and original counts of a register export, each in its own plural form.
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string}
     */
    private static function exportCounts(array $data): array
    {
        $receipts = (int) ($data['receipts'] ?? 0);
        $originals = (int) ($data['originals'] ?? 0);

        return [
            sprintf(ngettext('%d receipt', '%d receipts', $receipts), $receipts),
            sprintf(ngettext('%d original', '%d originals', $originals), $originals),
        ];
    }

    private static function annualKey(int $familyId, int $year): string
    {
        return $familyId . ':' . $year;
    }

    private static function reason(mixed $value, string $message): string
    {
        $reason = trim(is_scalar($value) ? (string) $value : '');
        if ($reason === '' || mb_strlen($reason) > 400) {
            throw new InvalidArgumentException($message);
        }

        return $reason;
    }

    private static function requireKey(string $key): void
    {
        if (!preg_match(self::KEY_PATTERN, $key)) {
            throw new InvalidArgumentException(gettext('This form expired. Reload the page and try again.'));
        }
    }

    private static function isDuplicate(Throwable $error): bool
    {
        return self::duplicateError($error) !== null;
    }

    private static function duplicateError(Throwable $error): ?\PDOException
    {
        for ($cursor = $error; $cursor !== null; $cursor = $cursor->getPrevious()) {
            if ($cursor instanceof \PDOException && (string) $cursor->getCode() === '23000') {
                return $cursor;
            }
        }

        return null;
    }

    /** @return array{ok: bool, repeated: bool, receiptId: ?int, serial: ?string, message: string} */
    private static function duplicateResult(\PDOException $error): array
    {
        $message = str_contains($error->getMessage(), 'cdr_Serial_uidx')
            ? gettext('The receipt number for this family is already in the register. Open the receipt register and check the receipts with the same number.')
            : gettext('Another request issued a receipt for this family or these payments first. Check the receipt register.');

        return ['ok' => false, 'repeated' => false, 'receiptId' => null, 'serial' => null, 'message' => $message];
    }

    /**
     * @template T
     *
     * @param callable(ConnectionInterface): T $work
     * @param int $familyId the family a receipt row written here names, or 0
     *
     * @return T
     */
    private static function atomically(callable $work, int $familyId = 0): mixed
    {
        $con = Propel::getWriteConnection(CanadianDonationReceiptTableMap::DATABASE_NAME);

        return $con->transaction(static function () use ($work, $con, $familyId): mixed {
            // The order FinanceAuditService::lockActor() describes: the family a new receipt names,
            // whose foreign key check would otherwise lock it after the person, then the acting
            // person, then register rows.
            PersonDeletionService::lockFamily($familyId, $con);
            FinanceAuditService::lockActor(null, $con);

            return $work($con);
        });
    }
}
