<?php

namespace ChurchCRM\Exceptions;

final class ExpenseValidationException extends \InvalidArgumentException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct(gettext('Check the highlighted fields.'));
    }
}
