<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

/** One staff permission the registry knows. */
final readonly class PermissionDefinition
{
    public const ORDINARY = 'ordinary';
    public const SENSITIVE = 'sensitive';

    public function __construct(
        public string $key,
        public ?string $module,
        public string $sensitivity,
        public string $since,
    ) {
    }
}
