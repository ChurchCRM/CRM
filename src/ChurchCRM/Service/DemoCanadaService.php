<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\Deposit;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\Utils\FiscalYearUtils;
use DateTimeImmutable;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use RuntimeException;

/**
 * The Canada profile of the demo: a Canadian congregation configured for official
 * receipts, donor families giving in CAD across the last full calendar year, the
 * year's receipts issued, and one receipt replaced so the register shows a chain.
 * It runs after the standard demo import and is safe to run again.
 */
final class DemoCanadaService
{
    public const string PROFILE = 'canada';

    private const string REGISTRATION = '119000001RR0001';
    private const string DEPOSIT_COMMENT = 'Demo Canadian offering';
    // Above every envelope the standard demo generator assigns (1000 + person number).
    private const int ENVELOPE_BASE = 900001;
    private const string UNISSUED_EXTERNAL_ID = 'CA-F-002';
    private const string REPLACEMENT_EXTERNAL_ID = 'CA-F-001';
    private const array FUNDS =['General Fund', 'Missions & Outreach', 'Building Fund'];
    private const string REPLACEMENT_REASON = 'A December gift was recorded after the receipt was issued.';

    /** [family, head first name, spouse first name, street, city, province, postal code] */
    private const array DONORS = [
        ['Tremblay', 'Marc', 'Sophie', '214 Rideau Street', 'Ottawa', 'ON', 'K1N 5X8'],
        ['MacDonald', 'Ian', 'Fiona', '58 Bank Street', 'Ottawa', 'ON', 'K1P 5N2'],
        ['Singh', 'Harpreet', 'Jaspreet', '902 Bloor Street West', 'Toronto', 'ON', 'M6G 1L6'],
        ['Nguyen', 'Linh', 'Thanh', '77 Queen Street East', 'Toronto', 'ON', 'M5C 1S1'],
        ['Roy', 'Étienne', 'Camille', '1450 Rue Sainte-Catherine', 'Gatineau', 'QC', 'J8X 2Y5'],
        ['Campbell', 'Robert', 'Alison', '312 Main Street', 'Winnipeg', 'MB', 'R3B 1B2'],
        ['Chen', 'Wei', 'Mei', '4821 Granville Street', 'Vancouver', 'BC', 'V6C 1V3'],
        ['Okafor', 'Chidi', 'Ngozi', '36 King Street North', 'Waterloo', 'ON', 'N2J 2W9'],
        ['Fraser', 'Duncan', 'Heather', '119 Water Street', "St. John's", 'NL', 'A1C 1A6'],
        ['Gagnon', 'Luc', 'Isabelle', '640 Boulevard Charest Est', 'Quebec City', 'QC', 'G1K 3J1'],
    ];

    public function configure(): void
    {
        $values = [
            'sDefaultCity' => 'Ottawa',
            'sDefaultState' => 'ON',
            'sDefaultCountry' => 'Canada',
            'iChurchLatitude' => '45.4215',
            'iChurchLongitude' => '-75.6972',
            'sTimeZone' => 'America/Toronto',
            'sChurchName' => 'Maple Grove Community Church',
            'sChurchAddress' => '100 Elgin Street',
            'sChurchCity' => 'Ottawa',
            'sChurchState' => 'ON',
            'sChurchZip' => 'K2P 1L4',
            'sChurchCountry' => 'Canada',
            'sChurchPhone' => '613 555 0142',
            'sChurchEmail' => 'demo@churchcrm.io',
            'sTaxSigner' => 'Treasurer Anne Lavoie',
            'sCharityLegalName' => 'Maple Grove Community Church (fictional demo charity)',
            'sCharityRegisteredAddress' => '100 Elgin Street, Ottawa, ON K2P 1L4',
            'sCharityRegistrationNumber' => self::REGISTRATION,
            'sReceiptIssueLocality' => 'Ottawa, Ontario',
            'sCurrencySymbol' => '$',
            'plugin.holidays.countries' => 'CAN',
            'sCanadianReceiptArchivePath' => sys_get_temp_dir() . '/churchcrm-demo-receipts',
        ];
        foreach ($values as $name => $value) {
            SystemConfig::setValue($name, $value);
        }
        if (!TaxSignatureService::hasUploaded()) {
            TaxSignatureService::setImageFromBase64('data:image/png;base64,' . base64_encode(self::signaturePng()));
        }
    }

    /**
     * Creates the donor families and their giving for the last full calendar year, then
     * issues their official receipts and replaces one.
     *
     * @return array{canadianFamilies: int, canadianPayments: int, receipts: int, replacements: int, warnings: list<string>}
     */
    public function importDonors(DateTimeImmutable $today): array
    {
        $year = (int) $today->format('Y') - 1;
        $funds = $this->funds();
        $counts = ['canadianFamilies' => 0, 'canadianPayments' => 0, 'receipts' => 0, 'replacements' => 0, 'warnings' => []];

        $families = [];
        $donorIndex = [];
        foreach (self::DONORS as $index => $donor) {
            [$family, $created] = $this->family($donor, $index);
            if (!$created && !$this->familyMatchesFixture($family, $donor, $index)) {
                $counts['warnings'][] = self::skippedDonorWarning(
                    sprintf('CA-F-%03d', $index + 1),
                    (int) $family->getId(),
                    (string) $family->getName(),
                );
                continue;
            }
            $families[$family->getId()] = $family;
            $donorIndex[$family->getId()] = $index;
            $counts['canadianFamilies'] += $created ? 1 : 0;
        }

        $deposits = [];
        foreach ($families as $familyId => $family) {
            foreach ($this->gifts($family) as $month => $amounts) {
                $groupKey = $this->writeGiftGroupKey($family, $donorIndex[$familyId], $year, $month);
                if ($this->monthAlreadyPaid($family, $donorIndex[$familyId], $year, $month)) {
                    continue;
                }
                $deposits[$month] ??= $this->deposit($year, $month);
                $counts['canadianPayments'] += $this->pay($family, $deposits[$month], $funds, $amounts, $year, $month, $groupKey);
            }
        }

        $ids = array_keys($families);
        // Leave one donor available for the treasurer to issue a receipt during a demo.
        $pending = array_values(array_filter($ids, static fn (int $id): bool =>
            (string) $families[$id]->getExternalId() !== self::UNISSUED_EXTERNAL_ID
            && CanadianDonationReceiptQuery::create()->filterByFamId($id)->filterByYear($year)->count() === 0));
        if ($pending !== []) {
            if (!CanadianDonationReceiptService::isYearReconciled($year)) {
                CanadianDonationReceiptService::reconcileYear($year, 'Demo data: no receipts were made outside the register.');
            }
            foreach ($pending as $familyId) {
                $this->reviewDemoGifts($families[$familyId], $donorIndex[$familyId], $year);
            }
            $input = $this->receiptInput($year, $pending);
            foreach (CanadianDonationReceiptService::issue($input, hash('sha256', "demo canada issue|$year")) as $result) {
                if (!$result['ok']) {
                    throw new RuntimeException($result['name'] . ': ' . $result['message']);
                }
                $counts['receipts']++;
            }
            $replacementId = self::canadaReplacementFamilyId($families);
            if ($replacementId !== null) {
                $counts['replacements'] += $this->replaceOne($year, $replacementId, $families[$replacementId], $donorIndex[$replacementId], $funds, $deposits[12] ?? $this->deposit($year, 12));
            }
        }

        return $counts;
    }

    private function replaceOne(int $year, int $familyId, Family $family, int $donorIndex, array $funds, Deposit $deposit): int
    {
        $receipt = CanadianDonationReceiptQuery::create()->filterByFamId($familyId)->filterByYear($year)->findOne();
        if ($receipt === null) {
            return 0;
        }
        $lateKey = $this->writeLateGiftGroupKey($family, $donorIndex, $year);
        if (!$this->lateGiftAlreadyPaid($family, $donorIndex, $year)) {
            $this->pay($family, $deposit, $funds, [self::FUNDS[0] => 7500], $year, 12, $lateKey);
        }
        $this->reviewDemoGifts($family, $donorIndex, $year, true);
        $input = $this->receiptInput($year, [$familyId], (int) $receipt->getId()) + ['reason' => self::REPLACEMENT_REASON];
        $result = CanadianDonationReceiptService::replace((int) $receipt->getId(), $input, hash('sha256', "demo canada replace|$year|$familyId"));
        if (!$result['ok']) {
            throw new RuntimeException($result['message']);
        }

        return 1;
    }

    private function reviewDemoGifts(Family $family, int $index, int $year, bool $includeLate = false): void
    {
        $id = (int) $family->getId();
        $externalId = (string) $family->getExternalId();
        $envelope = (int) $family->getEnvelope();
        $standardEnvelope = self::ENVELOPE_BASE + $index;
        $payments = CanadianGiftReviewService::payments($id, $year);
        $review = CanadianGiftReviewService::reviewed($id, $year, $payments);
        if ($review['problems'] === []) {
            return;
        }

        if (!$review['can_confirm_separate_zero']) {
            throw new RuntimeException('The Canada demo leaves existing benefit reviews for Finance to confirm.');
        }

        $dates = [];
        foreach (array_keys($this->gifts($family)) as $month) {
            $date = $this->giftDate($year, $month);
            $dates[self::giftGroupKey($externalId, $id, $year, $month)] = $date;
            $dates[self::previousGiftGroupKey($externalId, $year, $month)] = $date;
            $dates[self::legacyGiftGroupKey($envelope, $year, $month)] = $date;
            $dates[self::legacyGiftGroupKey($standardEnvelope, $year, $month)] = $date;
        }
        if ($includeLate) {
            $date = $this->giftDate($year, 12);
            $dates[self::lateGiftGroupKey($externalId, $id, $year)] = $date;
            $dates[self::previousLateGiftGroupKey($externalId, $year)] = $date;
            $dates[self::legacyLateGiftGroupKey($envelope, $year)] = $date;
            $dates[self::legacyLateGiftGroupKey($standardEnvelope, $year)] = $date;
        }

        $deposits = DepositQuery::create()->filterByComment(self::DEPOSIT_COMMENT)
            ->filterByDate(['min' => "$year-01-01", 'max' => "$year-12-31"])->find();
        $demoDeposits = array_fill_keys($deposits->getPrimaryKeys(false), true);
        $anchors = [];
        $assignments = [];
        $details = [];
        foreach ($payments as $payment) {
            $key = (string) $payment->getGroupKey();
            if (!isset($dates[$key]) || $dates[$key] !== $payment->getDate('Y-m-d')
                || $payment->getMethod() !== 'CHECK' || GivingStatementService::cents($payment->getNondeductible()) !== 0
                || !isset($demoDeposits[(int) $payment->getDepId()])) {
                throw new RuntimeException('The Canada demo can only verify payments created by its synthetic donation fixtures.');
            }
            $paymentId = (int) $payment->getId();
            $anchor = $anchors[$key] ??= $paymentId;
            $assignments[$paymentId] = $anchor;
            $details[$anchor] = ['state' => 'none', 'evidence' => 'Synthetic Canada demo gift'];
        }
        CanadianGiftReviewService::save($id, $year, $review['token'], $assignments, $details);
    }

    /**
     * The acknowledgements a treasurer ticks in the receipt review, filled in for the demo donors.
     *
     * @param int[] $familyIds
     */
    private function receiptInput(int $year, array $familyIds, ?int $ignoreReceiptId = null): array
    {
        $input = ['calendarYear' => (string) $year, 'family' => array_map(strval(...), $familyIds),
            'signerAuthorized' => '1', 'monetaryOnly' => '1', 'receivedDatesVerified' => '1',
            'donorNames' => [], 'donorVerified' => [], 'mixedDonors' => [], 'snapshot' => []];
        $review = GivingStatementService::canadianReview(['year' => $year, 'familyIds' => $familyIds], $ignoreReceiptId);
        foreach ($review as $row) {
            $input['donorNames'][$row['id']] = $row['suggestedName'];
            $input['donorVerified'][$row['id']] = '1';
            $input['mixedDonors'][$row['id']] = 'no';
            $input['snapshot'][$row['id']] = $row['snapshot'];
        }

        return $input;
    }

    /** @return array<string, int> fund name → fund ID */
    private function funds(): array
    {
        $funds = [];
        foreach (DonationFundQuery::create()->filterByName(self::FUNDS)->find() as $fund) {
            $funds[$fund->getName()] = (int) $fund->getId();
        }
        $missing = array_diff(self::FUNDS, array_keys($funds));
        if ($missing !== []) {
            throw new RuntimeException('Missing demo donation funds: ' . implode(', ', $missing));
        }

        return $funds;
    }

    public static function giftGroupKey(string $externalId, int $familyId, int $year, int $month): string
    {
        return hash('sha256', 'demo canada|' . $externalId . '|' . $familyId . '|' . $year . '|' . $month);
    }

    public static function previousGiftGroupKey(string $externalId, int $year, int $month): string
    {
        return hash('sha256', 'demo canada|' . $externalId . '|' . $year . '|' . $month);
    }

    public static function legacyGiftGroupKey(int $envelope, int $year, int $month): string
    {
        return hash('sha256', 'demo canada|' . $envelope . '|' . $year . '|' . $month);
    }

    public static function lateGiftGroupKey(string $externalId, int $familyId, int $year): string
    {
        return hash('sha256', 'demo canada late|' . $externalId . '|' . $familyId . '|' . $year);
    }

    public static function previousLateGiftGroupKey(string $externalId, int $year): string
    {
        return hash('sha256', 'demo canada late|' . $externalId . '|' . $year);
    }

    public static function legacyLateGiftGroupKey(int $envelope, int $year): string
    {
        return hash('sha256', 'demo canada late|' . $envelope . '|' . $year);
    }

    /** @param list<bool> $ownedKeys */
    public static function canadaMonthAlreadyLoaded(array $ownedKeys): bool
    {
        return in_array(true, $ownedKeys, true);
    }

    public static function skippedDonorWarning(string $externalId, int $familyId, string $familyName): string
    {
        return sprintf(
            'Canada demo skipped synthetic gifts and receipts for family #%d (%s) matched by %s because its name, address, or member emails do not match the demo fixture',
            $familyId,
            $familyName,
            $externalId,
        );
    }

    /**
     * @param array<int, Family> $families
     */
    public static function canadaReplacementFamilyId(array $families): ?int
    {
        foreach ($families as $familyId => $family) {
            if ((string) $family->getExternalId() === self::REPLACEMENT_EXTERNAL_ID) {
                return (int) $familyId;
            }
        }

        return null;
    }

    public static function canadaWriteGiftGroupKey(
        string $externalId,
        int $familyId,
        int $envelope,
        int $standardEnvelope,
        int $year,
        int $month,
        bool $legacyKeyTakenByOtherFamily,
    ): string {
        if ($envelope === $standardEnvelope && $envelope > 0 && !$legacyKeyTakenByOtherFamily) {
            return self::legacyGiftGroupKey($envelope, $year, $month);
        }

        return self::giftGroupKey($externalId, $familyId, $year, $month);
    }

    public static function canadaWriteLateGiftGroupKey(
        string $externalId,
        int $familyId,
        int $envelope,
        int $standardEnvelope,
        int $year,
        bool $legacyKeyTakenByOtherFamily,
    ): string {
        if ($envelope === $standardEnvelope && $envelope > 0 && !$legacyKeyTakenByOtherFamily) {
            return self::legacyLateGiftGroupKey($envelope, $year);
        }

        return self::lateGiftGroupKey($externalId, $familyId, $year);
    }

    /**
     * @param list<string> $emails
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string} $donor
     */
    public static function canadaFamilyMatchesFixture(
        string $name,
        string $address,
        string $city,
        string $province,
        string $postal,
        string $country,
        array $emails,
        array $donor,
        int $index,
    ): bool {
        [$fixtureName, $head, $spouse, $street, $fixtureCity, $fixtureProvince, $fixturePostal] = $donor;
        $expected = [
            strtolower(sprintf('%s.%s.%d@example.org', iconv('UTF-8', 'ASCII//TRANSLIT', $head), iconv('UTF-8', 'ASCII//TRANSLIT', $fixtureName), $index + 1)),
            strtolower(sprintf('%s.%s.%d@example.org', iconv('UTF-8', 'ASCII//TRANSLIT', $spouse), iconv('UTF-8', 'ASCII//TRANSLIT', $fixtureName), $index + 1)),
        ];
        $have = array_map(strtolower(...), $emails);

        return $name === $fixtureName
            && $address === $street
            && $city === $fixtureCity
            && $province === $fixtureProvince
            && $postal === $fixturePostal
            && $country === 'Canada'
            && array_diff($expected, $have) === [];
    }

    /** @param list<int> $familyIds */
    public static function canadaGiftAlreadyRecorded(array $familyIds, int $familyId): bool
    {
        return in_array($familyId, $familyIds, true);
    }

    private function writeGiftGroupKey(Family $family, int $index, int $year, int $month): string
    {
        $envelope = (int) $family->getEnvelope();
        $legacyKey = self::legacyGiftGroupKey($envelope, $year, $month);

        return self::canadaWriteGiftGroupKey(
            (string) $family->getExternalId(),
            (int) $family->getId(),
            $envelope,
            self::ENVELOPE_BASE + $index,
            $year,
            $month,
            $this->groupOwnedByOtherFamily($legacyKey, (int) $family->getId(), $year),
        );
    }

    private function writeLateGiftGroupKey(Family $family, int $index, int $year): string
    {
        $envelope = (int) $family->getEnvelope();
        $legacyKey = self::legacyLateGiftGroupKey($envelope, $year);

        return self::canadaWriteLateGiftGroupKey(
            (string) $family->getExternalId(),
            (int) $family->getId(),
            $envelope,
            self::ENVELOPE_BASE + $index,
            $year,
            $this->groupOwnedByOtherFamily($legacyKey, (int) $family->getId(), $year),
        );
    }

    private function familyMatchesFixture(Family $family, array $donor, int $index): bool
    {
        $emails = [];
        foreach (PersonQuery::create()->filterByFamId((int) $family->getId())->select('Email')->find() as $email) {
            if (is_string($email) && $email !== '') {
                $emails[] = $email;
            }
        }

        return self::canadaFamilyMatchesFixture(
            (string) $family->getName(),
            (string) $family->getAddress1(),
            (string) $family->getCity(),
            (string) $family->getState(),
            (string) $family->getZip(),
            (string) $family->getCountry(),
            $emails,
            $donor,
            $index,
        );
    }

    private function groupOwnedByOtherFamily(string $groupKey, int $familyId, int $year): bool
    {
        return PledgeQuery::create()
            ->filterByGroupKey($groupKey)
            ->filterByFamId($familyId, Criteria::NOT_EQUAL)
            ->filterByDate(['min' => $year . '-01-01', 'max' => $year . '-12-31'])
            ->count() > 0;
    }

    private function monthAlreadyPaid(Family $family, int $index, int $year, int $month): bool
    {
        $familyId = (int) $family->getId();
        $externalId = (string) $family->getExternalId();
        $envelope = (int) $family->getEnvelope();
        $standardEnvelope = self::ENVELOPE_BASE + $index;

        return self::canadaMonthAlreadyLoaded([
            $this->groupOwnedByFamily(self::giftGroupKey($externalId, $familyId, $year, $month), $familyId, $year),
            $this->groupOwnedByFamily(self::previousGiftGroupKey($externalId, $year, $month), $familyId, $year),
            $this->groupOwnedByFamily(self::legacyGiftGroupKey($envelope, $year, $month), $familyId, $year),
            $this->groupOwnedByFamily(self::legacyGiftGroupKey($standardEnvelope, $year, $month), $familyId, $year),
        ]);
    }

    private function lateGiftAlreadyPaid(Family $family, int $index, int $year): bool
    {
        $familyId = (int) $family->getId();
        $externalId = (string) $family->getExternalId();
        $envelope = (int) $family->getEnvelope();
        $standardEnvelope = self::ENVELOPE_BASE + $index;

        return self::canadaMonthAlreadyLoaded([
            $this->groupOwnedByFamily(self::lateGiftGroupKey($externalId, $familyId, $year), $familyId, $year),
            $this->groupOwnedByFamily(self::previousLateGiftGroupKey($externalId, $year), $familyId, $year),
            $this->groupOwnedByFamily(self::legacyLateGiftGroupKey($envelope, $year), $familyId, $year),
            $this->groupOwnedByFamily(self::legacyLateGiftGroupKey($standardEnvelope, $year), $familyId, $year),
        ]);
    }

    private function groupOwnedByFamily(string $groupKey, int $familyId, int $year): bool
    {
        $familyIds = [];
        foreach (PledgeQuery::create()
            ->filterByGroupKey($groupKey)
            ->filterByFamId($familyId)
            ->filterByDate(['min' => $year . '-01-01', 'max' => $year . '-12-31'])
            ->select('FamId')
            ->find() as $id) {
            $familyIds[] = (int) $id;
        }

        return self::canadaGiftAlreadyRecorded($familyIds, $familyId);
    }

    /** @return array{0: Family, 1: bool} the family and whether this call created it */
    private function family(array $donor, int $index): array
    {
        [$name, $head, $spouse, $street, $city, $province, $postal] = $donor;
        $externalId = sprintf('CA-F-%03d', $index + 1);
        $family = FamilyQuery::create()->filterByExternalId($externalId)->findOne();
        if ($family !== null) {
            return [$family, false];
        }

        $con = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $family = $con->transaction(function () use ($donor, $index, $externalId, $con): Family {
            [$name, $head, $spouse, $street, $city, $province, $postal] = $donor;
            EnvelopeService::lockEnvelopeSettings($con);
            $envelope = EnvelopeService::nextDemoFamilyEnvelope(
                self::ENVELOPE_BASE + $index,
                FamilyQuery::create()->select('Envelope')->lockForUpdate()->find($con)->getData(),
                PersonQuery::create()->select('Envelope')->lockForUpdate()->find($con)->getData(),
                EnvelopeService::personEnvelopesEnabled(),
            );
            $family = (new Family())
                ->setExternalId($externalId)
                ->setName($name)
                ->setAddress1($street)
                ->setCity($city)
                ->setState($province)
                ->setZip($postal)
                ->setCountry('Canada')
                ->setEnvelope($envelope)
                ->setDateEntered(new DateTimeImmutable('-3 years'));
            $family->save($con);

            foreach ([[$head, 1, 1], [$spouse, 2, 2]] as $slot => [$first, $role, $gender]) {
                $person = (new Person())
                    ->setExternalId(sprintf('CA-P-%03d-%d', $index + 1, $slot + 1))
                    ->setFamId($family->getId())
                    ->setFirstName($first)
                    ->setLastName($name)
                    ->setFmrId($role)
                    ->setGender($gender)
                    ->setEmail(strtolower(sprintf('%s.%s.%d@example.org', iconv('UTF-8', 'ASCII//TRANSLIT', $first), iconv('UTF-8', 'ASCII//TRANSLIT', $name), $index + 1)))
                    ->setDateEntered(new DateTimeImmutable('-3 years'));
                $person->save($con);
            }

            return $family;
        });

        return [$family, true];
    }

    /**
     * One donor's gifts by month: fund name → cents. Most donors give monthly, with a few
     * giving to a second fund. The reserved donor gives quarterly.
     *
     * @return array<int, array<string, int>>
     */
    private function gifts(Family $family): array
    {
        $envelope = (int) $family->getEnvelope();
        $base = 4000 + (($envelope * 37) % 11) * 2500;
        $gifts = [];
        // A quarterly giver has a short official receipt that fits on one page.
        $months = (string) $family->getExternalId() === self::UNISSUED_EXTERNAL_ID ? [3, 6, 9, 12] : range(1, 12);
        foreach ($months as $month) {
            $amounts = [self::FUNDS[0] => $base + ($month % 3) * 500];
            if ($envelope % 3 === 0 && $month % 2 === 0) {
                $amounts[self::FUNDS[1]] = 2500;
            }
            if ($envelope % 4 === 0 && $month === 6) {
                $amounts[self::FUNDS[2]] = 15000;
            }
            $gifts[$month] = $amounts;
        }

        return $gifts;
    }

    private function deposit(int $year, int $month): Deposit
    {
        $date = $this->giftDate($year, $month);
        $deposit = DepositQuery::create()->filterByComment(self::DEPOSIT_COMMENT)->filterByDate($date)->findOne();
        if ($deposit === null) {
            $deposit = new Deposit();
            $deposit->setDate($date)->setComment(self::DEPOSIT_COMMENT)->setType('Bank')->setClosed(true)->save();
        }

        return $deposit;
    }

    private function giftDate(int $year, int $month): string
    {
        return sprintf('%04d-%02d-%02d', $year, $month, 10);
    }

    /** @param array<string, int> $amounts fund name → cents */
    private function pay(Family $family, Deposit $deposit, array $funds, array $amounts, int $year, int $month, string $groupKey): int
    {
        $date = $this->giftDate($year, $month);
        $saved = 0;
        foreach ($amounts as $fund => $cents) {
            (new Pledge())
                ->setFamId($family->getId())
                ->setFundId($funds[$fund])
                ->setFyId(FiscalYearUtils::getFiscalYearIdForDate($date))
                ->setDate($date)
                ->setPledgeOrPayment('Payment')
                ->setGroupKey($groupKey)
                ->setMethod('CHECK')
                ->setDepId($deposit->getId())
                ->setAmount($cents / 100)
                ->setNondeductible(0)
                ->save();
            $saved++;
        }

        return $saved;
    }

    /** A small handwritten-looking stroke: the receipts need a signature image, not a real one. */
    private static function signaturePng(): string
    {
        $image = imagecreatetruecolor(400, 120);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, 127));
        $ink = imagecolorallocate($image, 20, 40, 120);
        imagesetthickness($image, 3);
        $previous = [20, 80];
        for ($x = 20; $x <= 380; $x += 4) {
            $y = (int) round(70 + 28 * sin($x / 14) * cos($x / 53) - ($x / 40));
            imageline($image, $previous[0], $previous[1], $x, $y, $ink);
            $previous = [$x, $y];
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
