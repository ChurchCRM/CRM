<?php

namespace ChurchCRM\Exceptions;

/**
 * Thrown when a directory choice names the family details of a family the person no longer
 * heads: the form that sent it is out of date. Nothing has changed.
 */
class DirectoryChoiceConflictException extends \RuntimeException
{
}
