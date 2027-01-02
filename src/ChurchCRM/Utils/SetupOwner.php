<?php

namespace ChurchCRM\Utils;

/**
 * The install's first account, handed from the step that collects it to the bootstrap
 * that creates the schema: the setup wizard collects the Owner's name, email and
 * password, and a database reset hands over the account of the admin who ran it.
 * Kept in Include/SetupOwner.php beside Config.php, in the SystemIdentity pattern:
 * a .php file that only returns the values, so a direct web request prints nothing.
 * The password travels as a bcrypt hash, never in plain text. The bootstrap deletes
 * the file once the account exists, so the handover happens exactly once.
 */
final class SetupOwner
{
    /**
     * @param array{firstName?: string|null, lastName?: string|null, email?: string|null, userName?: string|null, passwordHash?: string|null} $owner
     */
    public static function store(array $owner): bool
    {
        $values = [
            'firstName'    => (string) ($owner['firstName'] ?? ''),
            'lastName'     => (string) ($owner['lastName'] ?? ''),
            'email'        => (string) ($owner['email'] ?? ''),
            'userName'     => (string) ($owner['userName'] ?? ''),
            'passwordHash' => (string) ($owner['passwordHash'] ?? ''),
        ];
        if ($values['userName'] === '' || $values['passwordHash'] === '') {
            return false;
        }
        $contents = "<?php\n\nreturn " . var_export($values, true) . ";\n";

        $stored = @file_put_contents(self::path(), $contents, LOCK_EX) !== false;
        if ($stored) {
            @chmod(self::path(), 0600);
        }

        return $stored;
    }

    public static function read(): ?array
    {
        if (!is_file(self::path())) {
            return null;
        }
        $values = @include self::path();
        if (!is_array($values) || empty($values['userName']) || empty($values['passwordHash'])) {
            return null;
        }

        return $values;
    }

    public static function clear(): void
    {
        if (is_file(self::path())) {
            @unlink(self::path());
        }
    }

    private static function path(): string
    {
        return dirname(__DIR__, 2) . '/Include/SetupOwner.php';
    }
}
