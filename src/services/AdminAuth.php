<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Password hashing, constant-time verification, and credential validation for standalone /admin accounts.
 */
final class AdminAuth
{
    public const MIN_USERNAME_LENGTH = 3;
    public const MAX_USERNAME_LENGTH = 64;
    public const MIN_PASSWORD_LENGTH = 10;
    public const MAX_PASSWORD_LENGTH = 128;

    private const USERNAME_PATTERN = '/^[a-zA-Z0-9._-]{3,64}$/';
    // Valid bcrypt dummy hash verified when a username is not found, keeping response timing consistent
    private const DUMMY_HASH = '$2y$10$abcdefghijklmnopqrstuvABCDEFGHIJKLMNOPQRSTUVWXYZ01234';

    public static function hashPassword(string $plainPassword): string
    {
        return password_hash($plainPassword, PASSWORD_DEFAULT);
    }

    public static function verifyPassword(string $plainPassword, ?string $storedHash): bool
    {
        if ($storedHash === null || $storedHash === '') {
            password_verify($plainPassword, self::DUMMY_HASH);
            return false;
        }

        return password_verify($plainPassword, $storedHash);
    }

    public static function isValidUsername(string $username): bool
    {
        return preg_match(self::USERNAME_PATTERN, $username) === 1;
    }

    /** Validates new admin credentials for CLI provisioning; returns null when valid or an error description. */
    public static function validateNewCredentials(string $username, string $password): ?string
    {
        if (!self::isValidUsername($username)) {
            return sprintf(
                'Username must be %d-%d characters using only letters, digits, dots, underscores, or hyphens.',
                self::MIN_USERNAME_LENGTH,
                self::MAX_USERNAME_LENGTH,
            );
        }

        $len = strlen($password);

        if ($len < self::MIN_PASSWORD_LENGTH || $len > self::MAX_PASSWORD_LENGTH) {
            return sprintf(
                'Password must be between %d and %d characters.',
                self::MIN_PASSWORD_LENGTH,
                self::MAX_PASSWORD_LENGTH,
            );
        }

        return null;
    }
}
