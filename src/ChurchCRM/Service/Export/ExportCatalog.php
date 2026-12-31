<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\User;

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
            return $user->isManageGroupsEnabled() && SystemConfig::getBooleanValue('bEnabledSundaySchool');
        }
        if (str_starts_with($kind, 'groups.')) {
            return $user->isManageGroupsEnabled();
        }

        return match ($kind) {
            ExportKind::PEOPLE_REPORT_CSV => $user->canExportPeopleLists(),
            ExportKind::PEOPLE_LABELS => empty($payload['csv']) || $user->canExportPeopleLists(),
            ExportKind::PEOPLE_CONFIRMATION => $user->isEditRecordsEnabled(),
            ExportKind::ADMIN_PEOPLE_CSV, ExportKind::ADMIN_CHMEETINGS => $user->canExportPeople(),
            default => true,
        };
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
