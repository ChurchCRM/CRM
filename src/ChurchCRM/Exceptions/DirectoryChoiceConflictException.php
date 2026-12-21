<?php

namespace ChurchCRM\Exceptions;

/**
 * Thrown when a directory choice no longer fits the person as stored: the form that sent it is out
 * of date. Nothing has changed. The code says why, so each form can word it for its reader.
 */
class DirectoryChoiceConflictException extends \RuntimeException
{
    /** The person is no longer in the family the form showed. */
    public const MOVED = 1;

    /** The family's addresses or home phone were sent for someone who is not its head of household now. */
    public const NOT_HEAD = 2;

    /** The wedding date was sent for someone who is not an adult head of household or spouse there now. */
    public const NOT_PARTNER = 3;

    /** The person's family changed, or the person was removed, while the choice was being saved. */
    public const CHANGED = 4;
}
