<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use Closure;

/** One staff permission the registry knows. */
final readonly class PermissionDefinition
{
    public const string ORDINARY = 'ordinary';
    public const string SENSITIVE = 'sensitive';

    /** @param Closure(): string $describe */
    public function __construct(
        public string $key,
        private Closure $describe,
        public ?string $module,
        public string $sensitivity,
        public string $since,
    ) {
    }

    public function description(): string
    {
        return ($this->describe)();
    }
}
