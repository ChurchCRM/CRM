<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

/**
 * Who is asking. A portal member is never staff. Role keys are the built-in
 * roles they hold. Ministry ids are the coordinator's volunteer scopes.
 */
final readonly class AccessPrincipal
{
    /**
     * @param list<string> $roleKeys
     * @param list<int> $ministryIds
     * @param array<string, bool> $modules
     */
    public function __construct(
        public bool $portal,
        public bool $owner,
        public array $roleKeys,
        public array $ministryIds,
        public array $modules,
    ) {
    }
}
