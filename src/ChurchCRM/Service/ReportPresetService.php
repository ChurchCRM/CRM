<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\PersonCustomMaster;
use ChurchCRM\model\ChurchCRM\ReportPreset;
use ChurchCRM\model\ChurchCRM\ReportPresetQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\DateTimeUtils;
use InvalidArgumentException;

/**
 * Per-user saved option sets for one report.
 *
 * A preset holds only the fields of that report's options form, keyed by form field name.
 * Loading it fills the form, so the report runs through its own route and validation.
 * Dates are ISO Y-m-d.
 */
class ReportPresetService
{
    public const MAX_PER_REPORT = 50;
    private const int MAX_NAME = 100;
    private const int MAX_LIST = 20000;
    private const int MAX_TEXT = 2000;

    private const array FINANCE_REPORTS = [
        'giving-statements', 'zero-givers', 'family-pledge-summary', 'pledge-comparison',
        'missing-pledges', 'pledge-reminders', 'voting-members', 'deposits', 'year-end',
    ];

    /**
     * Whether this user may open the report the presets belong to; null for an unknown report.
     */
    public function canUse(User $user, string $report): ?bool
    {
        if ($this->fields($report) === null) {
            return null;
        }

        return !in_array($report, self::FINANCE_REPORTS, true) || $user->isFinanceEnabled();
    }

    /**
     * @return list<array{id: int, name: string, options: array<string, mixed>}>
     */
    public function list(User $user, string $report): array
    {
        $presets = [];
        foreach (ReportPresetQuery::create()->filterByUserId($user->getId())->filterByReport($report)->orderByName()->find() as $preset) {
            $presets[] = ['id' => (int) $preset->getId(), 'name' => $preset->getName(), 'options' => json_decode($preset->getOptions(), true) ?: []];
        }

        return $presets;
    }

    /**
     * Saving under an existing name replaces that preset.
     *
     * @param array<string, mixed> $input
     *
     * @throws InvalidArgumentException when the name or an option is not valid
     */
    public function save(User $user, string $report, string $name, array $input): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidArgumentException(gettext('Enter a preset name of up to 100 characters.'));
        }
        if ($report === 'directory') {
            (new CustomFieldService())->refuseDirectoryPresetSaveWhenFieldsSkipped();
        }
        $options = $this->validate($report, $input);

        $mine = static fn (): ReportPresetQuery => ReportPresetQuery::create()->filterByUserId($user->getId())->filterByReport($report);
        $preset = $mine()->filterByName($name)->findOne();
        if ($preset === null) {
            if ($mine()->count() >= self::MAX_PER_REPORT) {
                throw new InvalidArgumentException(gettext('This report has too many saved presets. Delete one first.'));
            }
            $preset = (new ReportPreset())->setUserId($user->getId())->setReport($report);
        }
        $preset->setName($name)->setOptions(json_encode((object) $options, JSON_THROW_ON_ERROR))->save();

        return (int) $preset->getId();
    }

    public function delete(User $user, string $report, int $id): bool
    {
        $preset = ReportPresetQuery::create()->filterByUserId($user->getId())->filterByReport($report)->filterById($id)->findOne();
        $preset?->delete();

        return $preset !== null;
    }

    /**
     * Keep the report's own fields and reject a value its form could not send.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, string|list<string>>
     */
    private function validate(string $report, array $input): array
    {
        $options = [];
        foreach ($this->fields($report) ?? [] as $name => $rule) {
            if (!array_key_exists($name, $input)) {
                continue;
            }
            $options[$name] = $this->clean($rule, $input[$name])
                ?? throw new InvalidArgumentException(sprintf(gettext('Invalid value for %s.'), $name));
        }
        if ($options === []) {
            throw new InvalidArgumentException(gettext('There are no report options to save.'));
        }
        if ($report === 'voting-members') {
            VotingMembersService::criteria(array_filter($options, static fn (string|array $value): bool => $value !== ''));
        }

        return $options;
    }

    /**
     * @param array{0: string, 1?: mixed} $rule
     *
     * @return string|list<string>|null null when the value is not valid
     */
    private function clean(array $rule, mixed $value): string|array|null
    {
        [$type] = $rule;
        if ($type === 'ids' || $type === 'choices') {
            if (!is_array($value) || count($value) > self::MAX_LIST) {
                return null;
            }
            $items = [];
            foreach ($value as $item) {
                $clean = $this->clean($type === 'ids' ? ['int'] : ['choice', $rule[1]], $item);
                if ($clean === null || $clean === '') {
                    return null;
                }
                $items[] = $clean;
            }

            return $items;
        }
        if (!is_scalar($value)) {
            return null;
        }
        if ($type === 'marker') {
            return mb_substr((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value), 0, 20);
        }
        $value = trim((string) $value);

        if ($type === 'text') {
            return mb_strlen($value) <= self::MAX_TEXT ? $value : null;
        }
        if ($type === 'choice') {
            return in_array($value, array_map(strval(...), $rule[1]), true) ? $value : null;
        }
        if ($value === '') {
            return '';
        }

        return match ($type) {
            'int' => ctype_digit($value) && strlen($value) <= 9 ? $value : null,
            'amount' => preg_match('/^[0-9]{1,12}([.,][0-9]{1,3}){0,4}$/', $value) === 1 ? $value : null,
            'date' => DateTimeUtils::parseIsoDate($value) ?: null,
            default => null,
        };
    }

    /**
     * The options form of each report: field name => [type, allowed values].
     *
     * @return array<string, array{0: string, 1?: array<int, string|int>}>|null
     */
    private function fields(string $report): ?array
    {
        if (str_starts_with($report, 'people-')) {
            return $this->peopleReportFields(substr($report, strlen('people-')));
        }

        $filters = ['classList' => ['ids'], 'family' => ['ids'], 'funds' => ['ids']];
        $dates = ['DateStart' => ['date'], 'DateEnd' => ['date']];
        $letterhead = ['choice', ['graphic', 'address', 'none']];

        return match ($report) {
            'giving-statements' => $dates + $filters + [
                'datetype' => ['choice', ['Payment', 'Deposit']],
                'deposit' => ['int'],
                'personId' => ['int'],
                'minimum' => ['amount'],
                'remittance' => ['choice', ['yes', 'no']],
            ],
            'zero-givers' => $dates + ['letterhead' => $letterhead],
            'year-end' => ['year' => ['int']],
            'family-pledge-summary' => ['FYID' => ['int']] + $filters,
            'pledge-comparison' => ['firstFY' => ['int'], 'secondFY' => ['int']],
            'missing-pledges' => ['pledgedFY' => ['int'], 'missingFY' => ['int']],
            'pledge-reminders' => ['FYID' => ['int']] + $filters + [
                'pledge_filter' => ['choice', ['pledge', 'all']],
                'only_owe' => ['choice', ['yes', 'no']],
            ],
            'voting-members' => [
                'classList' => ['ids'],
                'AsOf' => ['date'],
                'MinimumAge' => ['int'],
                'MembershipMonths' => ['int'],
                'RequireDonationYears' => ['int'],
                'FYID' => ['int'],
            ],
            'deposits' => $dates + $filters + [
                'deposit' => ['int'],
                'datetype' => ['choice', ['Deposit', 'Payment']],
                'output' => ['choice', ['pdf', 'csv']],
                'sort' => ['choice', ['deposit', 'fund', 'family']],
                'detail_level' => ['choice', ['detail', 'medium', 'summary']],
                'method' => ['choices', ['CHECK', 'CASH', 'CREDITCARD', 'BANKDRAFT', 'TRANSFER', 'NONCASH']],
            ],
            'directory' => $this->directoryFields(),
            'letters-and-labels' => [
                'labeltype' => ['choice', LabelSheetService::labelTypes()],
                'labelfont' => ['choice', LabelSheetService::fontNames()],
                'labelfontsize' => ['choice', LabelSheetService::fontSizes()],
                'recipientnamingmethod' => ['choice', ['salutationutility', 'familyname']],
            ],
            default => null,
        };
    }

    public static function directoryCustomFieldKey(PersonCustomMaster $field): string
    {
        // Display order can change and a deleted column can be reused for a different field.
        return 'bCustom-' . hash('sha256', serialize([
            $field->getId(), $field->getName(), $field->getTypeId(), $field->getFieldSecurity(), $field->getSpecial(),
        ]));
    }

    private function directoryFields(): array
    {
        $flag = ['choice', ['', '1']];
        $fields = [
            'sDirClassifications' => ['ids'],
            'GroupID' => ['ids'],
            'sDirRoleHead' => ['ids'],
            'sDirRoleSpouse' => ['ids'],
            'sDirRoleChild' => ['ids'],
            'sDirLayout' => ['choice', ['pages', 'booklet']],
            'NumCols' => ['choice', [1, 2, 3]],
            'PageSize' => ['choice', ['letter', 'legal', 'a4']],
            'FSize' => ['choice', [6, 8, 10, 12, 14, 16]],
            'sDirMemberFlag' => ['marker'],
        ];
        foreach (['bExcludeInactive', 'bDirAddress', 'bDirMailingAddress', 'bDirWedding', 'bDirBirthday', 'bDirFamilyPhone',
            'bDirFamilyWork', 'bDirFamilyCell', 'bDirPersonalPhone', 'bDirPersonalWork', 'bDirPersonalCell',
            'bDirPersonalEmail', 'bDirPersonalWorkEmail', 'bDirPhoto', 'bDirClassification', 'bDirUseTitlePage'] as $name) {
            $fields[$name] = $flag;
        }
        foreach ((new CustomFieldService())->getVisiblePersonFields() as $customField) {
            $fields[self::directoryCustomFieldKey($customField)] = $flag;
        }
        foreach (['sChurchName', 'sChurchAddress', 'sChurchCity', 'sChurchState', 'sChurchZip', 'sChurchPhone', 'sDirectoryDisclaimer'] as $name) {
            $fields[$name] = ['text'];
        }

        return $fields;
    }

    private function peopleReportFields(string $slug): ?array
    {
        $params = (new PeopleReportService())->getReport($slug)['params'] ?? [];
        if ($params === []) {
            return null;
        }

        return array_map(static fn (array $param): array => match ($param['type']) {
            'date' => ['date'],
            'classification', 'events' => ['ids'],
            default => ['int'],
        }, $params);
    }
}
