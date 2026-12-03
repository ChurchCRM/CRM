<?php

namespace ChurchCRM\Exceptions;

/**
 * Thrown when two person records cannot be merged as asked; nothing has changed.
 */
class PersonMergeBlockedException extends \RuntimeException
{
}
