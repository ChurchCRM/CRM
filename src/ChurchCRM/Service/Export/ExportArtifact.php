<?php

namespace ChurchCRM\Service\Export;

final class ExportArtifact
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $filename,
        public readonly string $contentType,
    ) {
    }
}
