<?php

namespace ChurchCRM\Authentication\Exceptions;

class PasswordChangeException extends \Exception
{
    public function __construct(public $AffectedPassword, $PasswordChangeProblem)
    {
        parent::__construct($PasswordChangeProblem);
    }
}
