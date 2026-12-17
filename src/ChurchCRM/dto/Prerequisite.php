<?php

namespace ChurchCRM\dto;

use ChurchCRM\Utils\MiscUtils;

class Prerequisite implements \JsonSerializable
{
    private string $name;
    private $testFunction;
    private ?bool $savedTestResult = null;

    public function __construct(
        string $name,
        callable $testFunction,
        private readonly bool $soft = false,
        private readonly ?string $warningMessage = null,
        private readonly ?string $docsAnchor = null,
        private readonly ?string $telemetryName = null,
    ) {
        $this->name = $name;
        $this->testFunction = $testFunction;
    }

    /** A soft prerequisite is reported when it fails but never blocks the app. */
    public function isSoft(): bool
    {
        return $this->soft;
    }

    public function isBlocking(): bool
    {
        return !$this->soft && !$this->isPrerequisiteMet();
    }

    public function isPrerequisiteMet(): ?bool
    {
        $callable = $this->testFunction;
        if ($this->savedTestResult === null) {
            $this->savedTestResult = (bool) $callable();
        }

        return $this->savedTestResult;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTelemetryName(): string
    {
        return $this->telemetryName ?? $this->name;
    }

    public function getWikiLink(): string
    {
        $anchor = $this->docsAnchor ?? MiscUtils::getGitHubWikiAnchorLink($this->name);

        return SystemURLs::attributed('https://docs.churchcrm.io/installation/system-requirements#' . $anchor, 'prerequisite');
    }

    public function getStatusText(): string
    {
        if ($this->isPrerequisiteMet()) {
            return gettext('Passed');
        }

        return $this->soft ? gettext('Warning') : gettext('Failed');
    }

    public function getWarningMessage(): ?string
    {
        return $this->warningMessage;
    }

    public function jsonSerialize(): array
    {
        return [
            'Name'      => $this->getName(),
            'WikiLink'  => $this->getWikiLink(),
            'Satisfied' => $this->isPrerequisiteMet(),
            'Soft'      => $this->soft,
            'WarningMessage' => $this->getWarningMessage(),
        ];
    }
}
