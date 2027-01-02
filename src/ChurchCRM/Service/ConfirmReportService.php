<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\verify\FamilyVerificationEmail;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustomQuery;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\MiscUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Family-data confirmation report: one sheet per family showing what is on record, with the
 * church's wording around it. The same `confirm-report` document is printed for a whole
 * church (or one family) and attached to each family's email.
 *
 * Routes (src/people/routes/people.php):
 *  GET  /people/report/verify        -> generateDownloadPDF()
 *  POST /people/report/verify/email  -> sendFamilyEmails()
 *
 * Callers authorize: both routes require the Edit Records permission.
 */
class ConfirmReportService
{
    /** Regex pattern matching valid person_custom column names (c1, c2, ...). */
    private const string CUSTOM_FIELD_PATTERN = '/^c\d+$/';

    /** @var array<string,string> Cache for ListOption role name lookups (key: "listId:optionId"). */
    private array $roleNameCache = [];

    /**
     * Every family that can receive an email: at least one valid address among its living
     * members' emails. Deceased members' addresses are never used.
     *
     * @return list<array{family: Family, members: list<Person>, emails: list<string>}>
     */
    public function emailTargets(?int $familyId, ?array $groupIds = null, ?array $cartIds = null): array
    {
        $targets = [];
        foreach ($this->families($familyId, true, $groupIds, $cartIds) as $family) {
            $members = $this->livingMembers($family);
            $emails = self::recipientEmails($family, $members);
            if ($emails !== []) {
                $targets[] = ['family' => $family, 'members' => $members, 'emails' => $emails];
            }
        }

        return $targets;
    }

    /**
     * The addresses a family's report is emailed to: each living member's
     * personal and work email, valid and de-duplicated.
     *
     * @param list<Person> $members living members of the family
     * @return list<string>
     */
    public static function recipientEmails(Family $family, array $members): array
    {
        $candidates = [];
        foreach ($members as $member) {
            if (!$family->isEmailable($member)) {
                continue;
            }
            $candidates[] = $member->getEmail();
            $candidates[] = $member->getWorkEmail();
        }

        $emails = [];
        foreach ($candidates as $candidate) {
            $address = trim((string) $candidate);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[strtolower($address)] = $address;
            }
        }

        return array_values($emails);
    }

    /**
     * Generate a combined download PDF for all active families (or one specific family).
     *
     * @param int|null $familyId If set, only include that one family.
     * @return array{bytes: string, label: string} PDF bytes and report filename label.
     */
    public function generateDownloadPDF(?int $familyId, ?array $groupIds = null, ?array $cartIds = null): array
    {
        $families = $this->families($familyId, false, $groupIds, $cartIds);

        $label = 'ConfirmReport-' . date(SystemConfig::getValue('sDateFilenameFormat'));
        if ($familyId !== null && count($families) === 1) {
            $label = 'ConfirmReport-' . $families[0]->getName();
        }

        $bytes = (new MpdfRenderer())->renderToString('confirm-report', function () use ($families): array {
            $sheets = [];
            foreach ($families as $family) {
                $sheets[] = $this->familySheet($family, $this->livingMembers($family), []);
            }

            return $this->document($sheets, 'graphic');
        });

        return ['bytes' => $bytes, 'label' => $label];
    }

    /**
     * Email each family a link to the member portal's My Family page (#11145),
     * where members review and edit their own details live. The printable PDF
     * stays available at people/report/verify; it is no longer attached here,
     * because a snapshot of emails, phones and birthdays is stale on arrival.
     *
     * Returns a structured result object instead of throwing on SMTP failure,
     * so callers can surface a specific error message to the user.
     *
     * @param int|null $familyId If set, only email that one family.
     * @param bool     $updated  Append "** Updated **" to the email subject.
     * @return ConfirmReportEmailResult Structured result with status/counts.
     */
    public function sendFamilyEmails(?int $familyId, bool $updated = false, ?array $groupIds = null, ?array $cartIds = null): ConfirmReportEmailResult
    {
        $senderId = (int) AuthenticationManager::getCurrentUser()->getId();

        $targets = $this->emailTargets($familyId, $groupIds, $cartIds);
        $sentCount = 0;
        $failedFamilies = [];

        foreach ($targets as $target) {
            $family = $target['family'];
            $famName = (string) $family->getName();

            $mail = new FamilyVerificationEmail($target['emails'], $famName, $updated);
            $mail->setLogContext(null, (int) $family->getId(), $senderId);

            if ($mail->send()) {
                $family->createTimeLineNote('verify-link');
                $sentCount++;
            } else {
                LoggerUtils::getAppLogger()->error(
                    'ConfirmReportService email error',
                    ['family' => $famName, 'error' => $mail->getError()]
                );
                $failedFamilies[] = $famName;
            }
        }

        if ($targets === []) {
            return new ConfirmReportEmailResult(ConfirmReportEmailResult::STATUS_NO_RECIPIENTS, 0, 0);
        }

        if ($failedFamilies === []) {
            return new ConfirmReportEmailResult(ConfirmReportEmailResult::STATUS_SUCCESS, $sentCount, 0);
        }

        return new ConfirmReportEmailResult(
            $sentCount === 0 ? ConfirmReportEmailResult::STATUS_SMTP_FAILURE : ConfirmReportEmailResult::STATUS_PARTIAL_FAILURE,
            $sentCount,
            count($failedFamilies),
            $failedFamilies,
        );
    }

    /**
     * Return preview data for the send-confirmation modal without actually sending.
     *
     * @param int|null $familyId If set, scope to a single family.
     * @return array{recipientCount: int, recipients: list<array{id: int, name: string, email: string}>, familiesWithoutEmail: list<array{id: int, name: string}>, templatePreview: array{subject: string, bodyExcerpt: string}}
     */
    public function getEmailPreview(?int $familyId, ?array $groupIds = null, ?array $cartIds = null): array
    {
        $recipients = [];
        $recipientIds = [];
        foreach ($this->emailTargets($familyId, $groupIds, $cartIds) as $target) {
            $family = $target['family'];
            $recipientIds[$family->getId()] = true;
            $recipients[] = [
                'id'    => $family->getId(),
                'name'  => $family->getName(),
                'email' => (string) ($family->getEmailRecipient()?->getEmail() ?: $target['emails'][0]),
            ];
        }

        $familiesWithoutEmail = [];
        foreach ($this->families($familyId, false, $groupIds, $cartIds) as $family) {
            if (!isset($recipientIds[$family->getId()])) {
                $familiesWithoutEmail[] = [
                    'id'   => $family->getId(),
                    'name' => $family->getName(),
                ];
            }
        }

        $subjectTemplate = sprintf(
            gettext("%s: Please verify your family's information"),
            gettext('[Family Name]')
        );

        $rawBody     = (string) SystemConfig::getValue('sConfirm1');
        $bodyPlain   = trim(strip_tags($rawBody));
        $bodyExcerpt = mb_strlen($bodyPlain) > 200
            ? mb_substr($bodyPlain, 0, 200) . '…'
            : $bodyPlain;

        return [
            'recipientCount'       => count($recipients),
            'recipients'           => $recipients,
            'familiesWithoutEmail' => $familiesWithoutEmail,
            'templatePreview'      => [
                'subject'     => $subjectTemplate,
                'bodyExcerpt' => $bodyExcerpt,
            ],
        ];
    }

    /**
     * Families in the report: the one asked for, else every active family.
     *
     * @return list<Family>
     */
    /**
     * @param int[]|null $groupIds
     * @param int[]|null $cartIds
     * @return list<Family>
     */
    private function families(
        ?int $familyId,
        bool $forEmail = false,
        ?array $groupIds = null,
        ?array $cartIds = null
    ): array {
        $query = FamilyQuery::create()->orderByName();
        if ($familyId !== null) {
            $query->filterById($familyId);
        } elseif (($groupIds !== null && $groupIds !== []) || $cartIds !== null) {
            $familyIds = $this->familyIdsFromSelection($groupIds, $cartIds);
            if ($familyIds === []) {
                return [];
            }
            $query->filterById($familyIds, Criteria::IN);
        }

        if ($familyId === null || $forEmail) {
            $query->filterByDateDeactivated(null);
        }
        if ($forEmail) {
            $query->filterByNeedsReview(false);
        }

        return iterator_to_array($query->find(), false);
    }

    /**
     * Resolve selected group IDs and/or cart person IDs to unique valid family IDs.
     *
     * @param int[]|null $groupIds
     * @param int[]|null $cartIds
     * @return list<int>
     */
    private function familyIdsFromSelection(?array $groupIds, ?array $cartIds): array
    {
        if ($cartIds !== null && $cartIds === [] && ($groupIds === null || $groupIds === [])) {
            return [];
        }

        $personQuery = PersonQuery::create();
        if ($groupIds !== null && $groupIds !== []) {
            $memberIds = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId(array_map(intval(...), $groupIds), Criteria::IN)
                ->select('PersonId')
                ->distinct()
                ->find()
                ->toArray();
            if ($memberIds === []) {
                return [];
            }
            $personQuery->filterById($memberIds, Criteria::IN);
        }
        if ($cartIds !== null) {
            $personQuery->filterById(array_map(intval(...), $cartIds), Criteria::IN);
        }

        $familyIds = [];
        foreach ($personQuery->find() as $person) {
            $famId = (int) $person->getFamId();
            if ($famId > 0) {
                $familyIds[$famId] = $famId;
            }
        }

        return array_values($familyIds);
    }

    /**
     * @return list<Person>
     */
    private function livingMembers(Family $family): array
    {
        $members = [];
        foreach (PersonQuery::create()->filterByFamId($family->getId())->orderByFmrId()->find() as $person) {
            if (!$person->isDeceased()) {
                $members[] = $person;
            }
        }

        return $members;
    }

    /**
     * The data the `confirm-report` template renders for one family.
     *
     * @param list<Person> $members
     * @param list<\ChurchCRM\model\ChurchCRM\PersonCustomMaster> $customFields fields the signed-in user may see
     */
    private function familySheet(Family $family, array $members, array $customFields): array
    {
        $details = [
            [gettext('Family Name'), (string) $family->getName()],
            [gettext('Address'), Family::formatAddressBlock($family->getPrimaryAddressParts(), ', ')],
        ];
        if ($family->hasDistinctMailingAddress()) {
            $details[] = [gettext('Mailing Address'), $family->getMailingAddressLines(', ')];
        }
        $details[] = [gettext('Home Phone'), (string) $family->getHomePhone()];
        $details[] = [gettext('Send Newsletter'), $family->isSendNewsletter() ? gettext('Yes') : gettext('No')];
        if ($family->getWeddingdate()) {
            $details[] = [gettext('Anniversary Date'), (string) $family->getWeddingdate(SystemConfig::getValue('sDateFormatLong'))];
        }

        $rows = [];
        $groups = [];
        foreach ($members as $member) {
            $rows[] = [
                'name' => $member->getFullName(),
                'gender' => $member->isMale() ? 'M' : ($member->isFemale() ? 'F' : ''),
                'role' => $member->getFamilyRoleName(),
                'classification' => (string) $member->getClassificationName(),
                'email' => (string) $member->getEmail(),
                'birthday' => $this->birthday($member),
                'cell_phone' => (string) $member->getCellPhone(),
                'work_phone' => (string) $member->getWorkPhone(),
                'custom_fields' => $this->customFieldValues($member, $customFields),
            ];

            $memberGroups = $this->groupLabels($member);
            if ($memberGroups !== []) {
                $groups[] = ['name' => $member->getFullName(), 'groups' => implode(', ', $memberGroups)];
            }
        }

        return [
            'salutation' => $family->getSalutation(),
            'mailing_address' => $family->getMailingAddressLines(),
            'details' => array_map(static fn (array $row): array => ['label' => $row[0], 'value' => $row[1]], $details),
            'members' => $rows,
            'groups' => $groups,
        ];
    }

    /**
     * The church's wording and the sheets, in the shape the `confirm-report` template takes.
     *
     * @param list<array<string, mixed>> $sheets
     */
    private function document(array $sheets, string $letterhead): array
    {
        $graphic = $letterhead === 'graphic' ? MpdfRenderer::graphicLetterhead() : null;
        $closing = [];
        foreach (['sConfirm2', 'sConfirm3', 'sConfirm4', 'sConfirm5', 'sConfirm6'] as $key) {
            $text = trim((string) SystemConfig::getValue($key));
            if ($text !== '') {
                $closing[] = $text;
            }
        }
        $signer = trim((string) SystemConfig::getValue('sConfirmSigner'));

        return [
            'letterhead' => $graphic !== null ? 'graphic' : 'address',
            'letterhead_image' => $graphic,
            'intro' => trim((string) SystemConfig::getValue('sConfirm1')),
            'closing' => $closing,
            'sincerely' => $signer !== '' ? trim((string) SystemConfig::getValue('sConfirmSincerely')) . ',' : '',
            'signer' => $signer,
            'families' => $sheets,
        ];
    }

    private function birthday(Person $member): string
    {
        if (empty($member->getBirthMonth()) || empty($member->getBirthDay())) {
            return '';
        }
        try {
            return MiscUtils::formatBirthDate($member->getBirthYear(), (string) $member->getBirthMonth(), (string) $member->getBirthDay(), false);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * "Group (Role)" for each group the person belongs to.
     *
     * @return list<string>
     */
    private function groupLabels(Person $member): array
    {
        $labels = [];
        foreach ($member->getPerson2group2roleP2g2rs() as $membership) {
            $group = $membership->getGroup();
            if ($group === null) {
                continue;
            }
            $roleName = $membership->getRoleId()
                ? $this->getRoleName((int) $group->getRoleListId(), (int) $membership->getRoleId())
                : '';
            $labels[] = $roleName !== '' ? $group->getName() . ' (' . $roleName . ')' : (string) $group->getName();
        }

        return $labels;
    }

    /**
     * A person's values for the custom fields the signed-in user may see, in display order.
     *
     * @param list<\ChurchCRM\model\ChurchCRM\PersonCustomMaster> $fields as returned by CustomFieldService::getVisiblePersonFields()
     * @return list<array{label: string, value: string}>
     */
    private function customFieldValues(Person $member, array $fields): array
    {
        if ($fields === []) {
            return [];
        }

        $query = PersonCustomQuery::create();
        foreach ($fields as $field) {
            if (preg_match(self::CUSTOM_FIELD_PATTERN, (string) $field->getId())) {
                $query->withColumn($field->getId());
            }
        }
        $stored = $query->findOneByPerId($member->getId());
        $virtualColumns = $stored ? $stored->getVirtualColumns() : [];

        $values = [];
        foreach ($fields as $field) {
            $fieldId = (string) $field->getId();
            $raw = preg_match(self::CUSTOM_FIELD_PATTERN, $fieldId) ? trim((string) ($virtualColumns[$fieldId] ?? '')) : '';
            $values[] = [
                'label' => (string) $field->getName(),
                'value' => $raw === '' ? '' : (string) CustomFieldUtils::display($field->getTypeId(), $raw, $field->getSpecial()),
            ];
        }

        return $values;
    }

    /**
     * Return the role name for a group role, caching results to avoid N+1 queries.
     */
    private function getRoleName(int $roleListId, int $roleId): string
    {
        $key = $roleListId . ':' . $roleId;
        if (!array_key_exists($key, $this->roleNameCache)) {
            $roleObj = ListOptionQuery::create()
                ->filterById($roleListId)
                ->filterByOptionId($roleId)
                ->findOne();
            $this->roleNameCache[$key] = $roleObj ? $roleObj->getOptionName() : '';
        }

        return $this->roleNameCache[$key];
    }
}
