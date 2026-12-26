<?php

namespace ChurchCRM\Search;

class SearchResultGroup implements \JsonSerializable
{
    public function __construct(
        public string $groupName,
        public array $results,
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'text'     => $this->groupName,
            'children' => $this->results,
        ];
    }
}
