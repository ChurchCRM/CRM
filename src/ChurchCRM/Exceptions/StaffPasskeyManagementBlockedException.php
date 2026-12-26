<?php

namespace ChurchCRM\Exceptions;

/**
 * The account holder may not add or remove a passkey right now.
 * The message is the reason, ready to show.
 */
class StaffPasskeyManagementBlockedException extends \RuntimeException
{
}
