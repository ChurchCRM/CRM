<?php

namespace ChurchCRM\Exceptions;

/**
 * A guided create that must save nothing, carrying the field path the wizard shows the reason under.
 */
class CreateRefusedException extends \InvalidArgumentException
{
    public function __construct(public readonly string $path, string $message)
    {
        parent::__construct($message);
    }
}
