<?php

namespace ChurchCRM\Exceptions;

/**
 * An administrator may not remove the Owner's staff passkey.
 * The message is the reason, ready to show.
 */
class StaffPasskeyOwnerProtectedException extends \RuntimeException
{
}
