<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\UserPasskey as BaseUserPasskey;

/**
 * Skeleton subclass for representing a row from the 'user_passkey_upk' table.
 *
 * A WebAuthn passkey a staff user added. Separate from member passkeys. The credential id is base64url text, looked up by its SHA-256 hash
 */
class UserPasskey extends BaseUserPasskey
{
}
