<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\PeopleReportService;

final class ExportCatalog
{
    public function __construct(
        private readonly PeopleExportBuilder $people = new PeopleExportBuilder(),
        private readonly GroupsExportBuilder $groups = new GroupsExportBuilder(),
        private readonly FinanceExportBuilder $finance = new FinanceExportBuilder(),
    ) {
    }

    public function supports(string $kind): bool
    {
        return in_array($kind, ExportKind::ALL, true);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function allows(string $kind, User $user, array $payload): bool
    {
        if (!$this->supports($kind)) {
            return false;
        }
        if (str_starts_with($kind, 'finance.')) {
            return $user->isFinanceEnabled();
        }
        if (in_array($kind, [ExportKind::GROUPS_CLASS_LIST, ExportKind::GROUPS_CLASS_ATTENDANCE, ExportKind::GROUPS_SS_CLASSLIST], true)) {
            return SystemConfig::getBooleanValue('bEnabledSundaySchool') && $this->managesClasses($user, $payload);
        }
        if (str_starts_with($kind, 'groups.')) {
            return $user->isManageGroupsEnabled();
        }

        return match ($kind) {
            ExportKind::PEOPLE_REPORT_CSV => $user->canExportPeopleLists() && $this->seesReport($user, $payload['slug'] ?? ''),
            ExportKind::PEOPLE_LABELS => (empty($payload['csv']) || $user->canExportPeopleLists()) && $this->seesReport($user, $payload['report'] ?? ''),
            ExportKind::PEOPLE_CONFIRMATION => $user->isEditRecordsEnabled(),
            ExportKind::ADMIN_PEOPLE_CSV, ExportKind::ADMIN_CHMEETINGS => $user->canExportPeople(),
            default => true,
        };
    }

    /**
     * A Sunday School manager without the group-management role exports Sunday School classes only.
     *
     * @param array<string, mixed> $payload
     */
    private function managesClasses(User $user, array $payload): bool
    {
        if ($user->isManageGroupsEnabled()) {
            return true;
        }
        if (!$user->canManageSundaySchool()) {
            return false;
        }
        $ids = (array) ($payload['classIds'] ?? $payload['groupIds'] ?? []);
        foreach ($ids === [] ? [] : GroupQuery::create()->findPks($ids) as $group) {
            if (!$user->canManageGroup($group)) {
                return false;
            }
        }

        return true;
    }

    private function seesReport(User $user, mixed $slug): bool
    {
        return !in_array($slug, PeopleReportService::EVENT_REPORTS, true) || $user->canViewEvents();
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function produce(string $kind, array $payload): ExportArtifact
    {
        if (str_starts_with($kind, 'finance.')) {
            return $this->finance->produce($kind, $payload);
        }
        if (str_starts_with($kind, 'groups.')) {
            return $this->groups->produce($kind, $payload);
        }

        return $this->people->produce($kind, $payload);
    }
}
