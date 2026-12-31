<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\Decision;
use ChurchCRM\Authorization\Scope;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PortalGrant;
use ChurchCRM\model\ChurchCRM\PortalGrantQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\VolunteerMinistryQuery;
use ChurchCRM\model\ChurchCRM\VolunteerTeamQuery;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Portal\Auth\SignInAudit;
use ChurchCRM\Portal\Auth\SignInAuditEvent;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\PortalAuthorizationService;
use ChurchCRM\Portal\Permissions\PortalCapability;
use ChurchCRM\Portal\Permissions\PortalCapabilityRegistry;
use ChurchCRM\Utils\DateTimeUtils;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * Portal permissions an administrator gives one person (member sign-in design
 * §8.3 source 3, §8.6): a capability, a scope, an optional last day and a
 * reason. Every grant and removal is audited with the administrator, or not
 * made, and the person's worked-out grants are forgotten so the change applies
 * at once.
 *
 * The reason stays on the grant; the audit records only what was given, on
 * what, and until when (§14).
 */
final class PortalGrantService
{
    public const int REASON_MAX_LENGTH = 255;
    public const int SCOPE_CHOICE_LIMIT = 25;

    /** Scope types the person page can pick a scope for. */
    public const array GIVABLE_SCOPE_TYPES = [
        Scope::NONE,
        Scope::FAMILY,
        Scope::TEAM,
        Scope::MINISTRY,
        Scope::GROUP,
    ];

    /**
     * @throws InvalidArgumentException 400: an unknown capability, a missing or unknown scope, a missing or bad last day, a bad reason
     * @throws DomainException          409: the person already holds this capability on this scope, from any source
     */
    public function give(Person $person, User $actor, string $capability, ?int $scopeId, ?string $endsOn, string $reason): PortalGrant
    {
        $definition = PortalCapabilityRegistry::get($capability);
        if (!$definition instanceof PortalCapability) {
            throw new InvalidArgumentException(gettext('There is no such portal permission.'));
        }
        if (!in_array($definition->scopeType, self::GIVABLE_SCOPE_TYPES, true)) {
            throw new InvalidArgumentException(gettext('This permission cannot be given on the person page.'));
        }

        $scope = $definition->isScoped() ? new Scope($definition->scopeType, (int) $scopeId) : Scope::none();
        if ($definition->isScoped() && ($scope->id <= 0 || self::scopeNames([$scope]) === [])) {
            throw new InvalidArgumentException(gettext('Choose what the permission is for.'));
        }

        $endsAt = self::endOfDay($endsOn);
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException(gettext('Say why this permission is being given.'));
        }
        if (mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf(gettext('The reason can be at most %d characters long.'), self::REASON_MAX_LENGTH));
        }

        $personId = (int) $person->getId();
        foreach ((new PortalAuthorizationService())->effectiveGrantsForPerson($personId) as $held) {
            if ($held->capability === $capability && $held->scope->equals($scope)) {
                throw new DomainException(gettext('This person already has this permission.'), 409);
            }
        }

        // A grant that ended is given again on the same row.
        $now = self::now();
        $grant = PortalGrantQuery::create()
            ->filterByPersonId($personId)
            ->filterByCapability($capability)
            ->filterByScopeType($scope->type)
            ->filterByScopeId($scope->id)
            ->findOne();
        $grant ??= (new PortalGrant())
            ->setPersonId($personId)
            ->setCapability($capability)
            ->setScopeType($scope->type)
            ->setScopeId($scope->id);
        $grant->setEndsAt($endsAt)
            ->setReason($reason)
            ->setGrantedByUserId((int) $actor->getId())
            ->setGrantedAt($now);
        SignInAudit::withChange(
            function () use ($grant, $scope): void {
                $this->lockFamilyScope($scope->type, $scope->id, true);
                $grant->save();
            },
            static fn (): ?int => SignInAudit::record(
                SignInAuditEvent::GRANT_ADDED,
                $personId,
                actorUserId: (int) $actor->getId(),
                detail: self::auditDetail($grant),
            ),
        );
        PortalAuthorizationService::forget($personId);

        return $grant;
    }

    /**
     * @throws DomainException 404 when the person holds no given grant with this id
     */
    public function remove(Person $person, User $actor, int $grantId): void
    {
        $personId = (int) $person->getId();
        $grant = PortalGrantQuery::create()->filterByPersonId($personId)->findPk($grantId);
        if (!$grant instanceof PortalGrant) {
            throw new DomainException(gettext('This person has no such permission.'), 404);
        }

        $detail = self::auditDetail($grant);
        $scopeType = (string) $grant->getScopeType();
        $scopeId = (int) $grant->getScopeId();
        SignInAudit::withChange(
            function () use ($grant, $scopeType, $scopeId): void {
                $this->lockFamilyScope($scopeType, $scopeId, false);
                $grant->delete();
            },
            static fn (): ?int => SignInAudit::record(SignInAuditEvent::GRANT_REMOVED, $personId, actorUserId: (int) $actor->getId(), detail: $detail),
        );
        PortalAuthorizationService::forget($personId);
    }

    /**
     * A family merge holds the family row until it finishes. A family-scoped permission waits
     * on that row, so it cannot be given to a family the merge has removed.
     */
    private function lockFamilyScope(string $scopeType, int $scopeId, bool $requireFamily): void
    {
        if ($scopeType !== Scope::FAMILY || $scopeId <= 0) {
            return;
        }
        $connection = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        PersonDeletionService::lockFamily($scopeId, $connection);
        if ($requireFamily && !FamilyQuery::create()->filterById($scopeId)->exists($connection)) {
            throw new InvalidArgumentException(gettext('That family no longer exists.'));
        }
    }

    /**
     * Every capability an administrator can give here, for the picker.
     *
     * @return list<array<string, mixed>>
     */
    public static function givableCapabilities(): array
    {
        $choices = [];
        foreach (PortalAuthorizationService::describeCapabilities() as $capability) {
            if (in_array($capability['scopeType'], self::GIVABLE_SCOPE_TYPES, true)) {
                $choices[] = $capability + [
                    'ownerName' => self::ownerName($capability['owner']),
                    'statusLabel' => self::statusLabel($capability['status'], PortalCapabilityRegistry::get($capability['key'])),
                    'scopeLabel' => self::scopeTypeLabel($capability['scopeType']),
                    'scopeFieldLabel' => match ($capability['scopeType']) {
                        Scope::FAMILY => gettext('Family'),
                        Scope::TEAM => gettext('Team'),
                        Scope::MINISTRY => gettext('Ministry'),
                        Scope::GROUP => gettext('Group'),
                        default => '',
                    },
                ];
            }
        }

        return $choices;
    }

    /**
     * What the person page offers to give this person: not what they already
     * hold from any source. A scoped capability lists the scopes they hold in
     * `heldScopeIds` for the picker to leave out, until they hold all it offers.
     *
     * @return list<array<string, mixed>>
     */
    public static function givableCapabilitiesFor(int $personId): array
    {
        $held = [];
        foreach ((new PortalAuthorizationService())->effectiveGrantsForPerson($personId) as $grant) {
            $held[$grant->capability][$grant->scope->id] = $grant->scope->id;
        }

        $offeredCounts = [];
        $choices = [];
        foreach (self::givableCapabilities() as $choice) {
            $heldIds = array_values($held[$choice['key']] ?? []);
            if ($heldIds !== [] && ($choice['scopeType'] === Scope::NONE || self::holdsEveryScope($choice['scopeType'], $heldIds, $offeredCounts))) {
                continue;
            }
            $choices[] = $choice + ['heldScopeIds' => $heldIds];
        }

        return $choices;
    }

    /**
     * The given grants stored for a person, in effect or not, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function storedGrantsFor(int $personId): array
    {
        $rows = PortalGrantQuery::create()->filterByPersonId($personId)->orderByGrantedAt(Criteria::DESC)->orderById(Criteria::DESC)->find();
        $scopes = [];
        foreach ($rows as $row) {
            $scopes[] = new Scope((string) $row->getScopeType(), (int) $row->getScopeId());
        }
        $names = self::scopeNames($scopes);
        $now = self::now();

        $grants = [];
        foreach ($rows as $row) {
            $definition = PortalCapabilityRegistry::get((string) $row->getCapability());
            $scope = new Scope((string) $row->getScopeType(), (int) $row->getScopeId());
            $endsAt = $row->getEndsAt();
            $grants[] = [
                'grantId' => (int) $row->getId(),
                'capability' => (string) $row->getCapability(),
                'capabilityLabel' => $definition?->label ?? (string) $row->getCapability(),
                'known' => $definition instanceof PortalCapability,
                'scope' => $scope->toArray() + ['name' => $names[$scope->key()] ?? null],
                'endsAt' => $endsAt?->format('Y-m-d H:i:s'),
                'endsOnDisplay' => $endsAt === null ? null : DateTimeUtils::formatDate($endsAt),
                'ended' => !self::isInEffect($row, $now),
                'reason' => $row->getReason(),
                'grantedByUserId' => $row->getGrantedByUserId() === null ? null : (int) $row->getGrantedByUserId(),
                'grantedAt' => $row->getGrantedAt()?->format('Y-m-d H:i:s'),
            ];
        }

        return $grants;
    }

    /**
     * Families, teams, ministries or groups whose name contains the query, for
     * the scope picker, leaving out the ids in `$excludeIds`.
     *
     * @param int[] $excludeIds
     *
     * @return list<array{id: int, text: string}>
     *
     * @throws InvalidArgumentException for a scope type the picker does not offer
     */
    public function scopeChoices(string $type, string $query, array $excludeIds = []): array
    {
        $like = '%' . addcslashes(trim($query), '%_\\') . '%';
        $scopes = self::offeredScopes($type)->filterByName($like, Criteria::LIKE);
        if ($excludeIds !== []) {
            $scopes->filterById($excludeIds, Criteria::NOT_IN);
        }
        if ($type === Scope::TEAM) {
            $scopes->withColumn('Ministry.Name', 'MinistryName')->orderBy('MinistryName');
        }

        $choices = [];
        foreach ($scopes->orderByName()->limit(self::SCOPE_CHOICE_LIMIT)->find() as $scope) {
            $text = (string) $scope->getName();
            if ($type === Scope::FAMILY) {
                $city = trim((string) $scope->getCity());
                $text .= $city === '' ? '' : ' (' . $city . ')';
            } elseif ($type === Scope::TEAM) {
                $text = sprintf('%s (%s)', $text, $scope->getVirtualColumn('MinistryName'));
            }
            $choices[] = ['id' => (int) $scope->getId(), 'text' => $text];
        }

        return $choices;
    }

    /**
     * What the scope picker can offer for a scope type, before any search.
     *
     * @throws InvalidArgumentException for a scope type the picker does not offer
     */
    private static function offeredScopes(string $type): FamilyQuery|VolunteerTeamQuery|VolunteerMinistryQuery|GroupQuery
    {
        return match ($type) {
            Scope::FAMILY => FamilyQuery::create()->filterByDateDeactivated(null, Criteria::ISNULL),
            Scope::TEAM => VolunteerTeamQuery::create()->joinMinistry(),
            Scope::MINISTRY => VolunteerMinistryQuery::create(),
            Scope::GROUP => GroupQuery::create(),
            default => throw new InvalidArgumentException(gettext('There is no picker for this kind of scope.')),
        };
    }

    /**
     * Whether the held ids cover every scope the picker offers for the type.
     * Counting what the picker offers first keeps this to one query per type
     * for anyone who holds fewer scopes than that.
     *
     * @param int[]              $heldIds
     * @param array<string, int> $offeredCounts filled in per scope type
     */
    private static function holdsEveryScope(string $type, array $heldIds, array &$offeredCounts): bool
    {
        $offeredCounts[$type] ??= self::offeredScopes($type)->count();
        if ($offeredCounts[$type] > count($heldIds)) {
            return false;
        }

        return self::offeredScopes($type)->filterById($heldIds, Criteria::NOT_IN)->count() === 0;
    }

    /**
     * The name of each scope that still exists, by `Scope::key()`. A
     * scope of type `none` has no name; one of a type core does not know is
     * left out.
     *
     * @param Scope[] $scopes
     *
     * @return array<string, string>
     */
    public static function scopeNames(array $scopes): array
    {
        $ids = [];
        foreach ($scopes as $scope) {
            if ($scope->type !== Scope::NONE && $scope->id > 0) {
                $ids[$scope->type][$scope->id] = $scope->id;
            }
        }

        $names = [];
        foreach ($ids as $type => $typeIds) {
            $query = match ($type) {
                Scope::FAMILY => FamilyQuery::create(),
                Scope::TEAM => VolunteerTeamQuery::create(),
                Scope::MINISTRY => VolunteerMinistryQuery::create(),
                Scope::GROUP => GroupQuery::create(),
                default => null,
            };
            if ($query === null) {
                continue;
            }
            foreach ($query->filterById(array_values($typeIds), Criteria::IN)->select(['Id', 'Name'])->find() as $row) {
                $names[$type . ':' . (int) $row['Id']] = (string) $row['Name'];
            }
        }

        return $names;
    }

    public static function ownerName(string $owner): string
    {
        if ($owner === PortalCapability::OWNER_CORE) {
            return 'ChurchCRM';
        }

        return PluginManager::getPluginMetadata($owner)?->getName() ?? $owner;
    }

    /**
     * Why a capability is off for everyone, naming the switch when it is a
     * known one, or null while it is on.
     */
    public static function statusLabel(string $status, ?PortalCapability $capability = null): ?string
    {
        return match ($status) {
            PortalAuthorizationService::STATUS_ON => null,
            Decision::OWNER_OFF => gettext('Off for everyone: its plugin is turned off'),
            default => self::offSwitch($capability)['label'] ?? gettext('Off for everyone: its feature is switched off'),
        };
    }

    /**
     * The root-relative address of the page that turns a capability back on, or
     * null while it is on or when no page is known.
     */
    public static function statusUrl(string $status, PortalCapability $capability): ?string
    {
        return match ($status) {
            PortalAuthorizationService::STATUS_ON => null,
            Decision::OWNER_OFF => '/plugins/management',
            default => self::offSwitch($capability)['url'] ?? null,
        };
    }

    /**
     * @return array{label: string, url: string}|null
     */
    private static function offSwitch(?PortalCapability $capability): ?array
    {
        if ($capability === null) {
            return null;
        }
        if ($capability->featureSwitch !== null && !SystemConfig::getBooleanValue($capability->featureSwitch)) {
            return match ($capability->featureSwitch) {
                'bPortalShowVolunteer' => [
                    'label' => sprintf(gettext('Off for everyone: "%s" is switched off'), gettext('Show volunteering')),
                    'url' => '/admin/member-portal#portal-permissions',
                ],
                'bPortalShowDirectory' => [
                    'label' => sprintf(gettext('Off for everyone: "%s" is switched off'), gettext('Show the member directory')),
                    'url' => '/admin/member-portal#portal-directory',
                ],
                'bPortalShowGiving' => [
                    'label' => sprintf(gettext('Off for everyone: "%s" is switched off'), gettext('Show giving')),
                    'url' => '/admin/member-portal#portal-permissions',
                ],
                'bPortalShowExpenses' => [
                    'label' => sprintf(gettext('Off for everyone: "%s" is switched off'), gettext('Show My Expenses in the Member Portal')),
                    'url' => '/admin/finance/expenses',
                ],
                default => null,
            };
        }

        return match ($capability->key) {
            CorePortalCapabilities::VOLUNTEER_USE, CorePortalCapabilities::TEAM_MANAGE, CorePortalCapabilities::TEAM_SUBSTITUTES => [
                'label' => gettext('Off for everyone: Volunteer Management is not set to V2'),
                'url' => '/admin/system/feature-toggles',
            ],
            CorePortalCapabilities::CALENDAR_VIEW => [
                'label' => gettext('Off for everyone: no calendar is shared with members'),
                'url' => '/admin/member-portal#portal-calendars',
            ],
            default => null,
        };
    }

    public static function scopeTypeLabel(string $type): string
    {
        return match ($type) {
            Scope::NONE => gettext('Everywhere'),
            Scope::FAMILY => gettext('A family'),
            Scope::TEAM => gettext('A team'),
            Scope::MINISTRY => gettext('A ministry'),
            Scope::GROUP => gettext('A group'),
            default => $type,
        };
    }

    private static function isInEffect(PortalGrant $grant, DateTimeImmutable $now): bool
    {
        $endsAt = $grant->getEndsAt();

        return $endsAt === null || $endsAt->getTimestamp() > $now->getTimestamp();
    }

    /**
     * The last day a grant counts, inclusive: it ends at that day's last second.
     * Every given grant has one (design §8.6).
     *
     * @throws InvalidArgumentException for a missing or malformed date, or one in the past
     */
    private static function endOfDay(?string $endsOn): DateTimeImmutable
    {
        $endsOn = trim((string) $endsOn);
        if ($endsOn === '') {
            throw new InvalidArgumentException(gettext('Choose the last day of this permission.'));
        }
        $timezone = DateTimeUtils::getConfiguredTimezone();
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $endsOn, $timezone);
        if (!$day instanceof DateTimeImmutable || $day->format('Y-m-d') !== $endsOn) {
            throw new InvalidArgumentException(gettext('Dates must be written as YYYY-MM-DD.'));
        }
        if ($day < new DateTimeImmutable('today', $timezone)) {
            throw new InvalidArgumentException(gettext('The last day cannot be in the past.'));
        }

        return $day->setTime(23, 59, 59);
    }

    private static function auditDetail(PortalGrant $grant): string
    {
        $parts = [
            'grant=' . (int) $grant->getId(),
            'capability=' . $grant->getCapability(),
            'scope=' . $grant->getScopeType() . ':' . (int) $grant->getScopeId(),
        ];
        if ($grant->getEndsAt() !== null) {
            $parts[] = 'until=' . $grant->getEndsAt()->format('Y-m-d');
        }

        return implode('; ', $parts);
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone());
    }
}
