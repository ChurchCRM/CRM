<?php

namespace ChurchCRM\dto;

class ListColumn
{
    public function __construct(
        public string $name,
        public string $displayFunction,
        public string $emptyOrUnassigned,
        public string $visible,
    ) {
    }
}
