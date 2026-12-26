<?php

namespace ChurchCRM\Utils;

/**
 * The install's first account, handed from the setup wizard that collects it to the
 * bootstrap that creates the schema. Kept in Include/SetupOwner.php beside Config.php,
 * in the SystemIdentity pattern: a .php file that only returns the values, so a direct
 * web request prints nothing. The password travels as a bcrypt hash, never in plain
 * text, and the bootstrap deletes the file once the account exists.
 */
final class SetupOwner
{
    private static ?string $path = null;

    public static function store(string $firstName, string $lastName, string $email, string $userName, string $password): bool
    {
        $values = [
            'firstName'    => $firstName,
            'lastName'     => $lastName,
            'email'        => $email,
            'userName'     => $userName,
            'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
        ];

        return self::write($values);
    }

    /**
     * A database reset returns to the seeded login on purpose. This tells the next install so,
     * and replaces any account a failed install or failed delete left behind.
     */
    public static function allowSeededLogin(): bool
    {
        return self::write(['seededLogin' => true]);
    }

    public static function seededLoginAllowed(): bool
    {
        return is_file(self::path()) && ((@include self::path())['seededLogin'] ?? false) === true;
    }

    /** @return array{firstName: string, lastName: string, email: string, userName: string, passwordHash: string}|null */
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

    private static function write(array $values): bool
    {
        $contents = "<?php\n\nreturn " . var_export($values, true) . ";\n";

        return @file_put_contents(self::path(), $contents, LOCK_EX) === strlen($contents);
    }

    private static function path(): string
    {
        return self::$path ?? dirname(__DIR__, 2) . '/Include/SetupOwner.php';
    }
}
