<?php

namespace ChurchCRM\Portal\Permissions;

use ChurchCRM\Authorization\Scope;

/**
 * One grant a rule gives: a capability on a scope, and the label the admin
 * pages show as its source (for example "Leader of Sunday Greeters").
 */
final readonly class PortalRuleGrant
{
    public Scope $scope;

    public function __construct(
        public string $capability,
        ?Scope $scope,
        public string $label,
    ) {
        $this->scope = $scope ?? Scope::none();
    }
}
