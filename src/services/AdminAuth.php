<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Password hashing, constant-time verification, automatic rehash detection, and credential policy
 * for standalone /admin accounts. Prefers Argon2id (no 72-byte bcrypt truncation limit) and falls back
 * to PASSWORD_DEFAULT with an explicit 72-byte ceiling when Argon2id is unavailable.
 */
final class AdminAuth
{
    public const MIN_USERNAME_LENGTH = 3;
    public const MAX_USERNAME_LENGTH = 64;
    public const MIN_PASSWORD_LENGTH = 10;
    public const MAX_PASSWORD_BYTES = 128;
    public const BCRYPT_MAX_BYTES = 72;

    private const USERNAME_PATTERN = '/^[a-z0-9._-]{3,64}$/';

    // Precomputed hashes matching PHP 8.3 defaults (Argon2id m=65536,t=4,p=1; bcrypt cost=12) so unknown usernames
    // run exactly one password_verify() per request instead of recomputing password_hash() + password_verify() (2x timing oracle).
    private const DUMMY_ARGON2ID_HASH = '$argon2id$v=19$m=65536,t=4,p=1$bHBxUDk2U0RLWXQ0Si9MSA$dPMT09BnqFkrMj/s/6O4r3zJsWyaFk2MK63467/TaTw';
    private const DUMMY_BCRYPT_HASH = '$2y$12$d2ibbAq6KBWbJnjusq87K.wluJhwy2fszx5dwMkIfdVEOcRoW0Ulu';

    public static function algorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function maxPasswordBytes(): int
    {
        return self::algorithm() === PASSWORD_BCRYPT ? self::BCRYPT_MAX_BYTES : self::MAX_PASSWORD_BYTES;
    }

    public static function normalizeUsername(string $username): string
    {
        return strtolower(trim($username));
    }

    public static function hashPassword(string $plainPassword): string
    {
        return password_hash($plainPassword, self::algorithm());
    }

    public static function verifyPassword(string $plainPassword, ?string $storedHash): bool
    {
        // Reject oversized payloads uniformly before hashing (no valid password can exceed maxPasswordBytes())
        if (strlen($plainPassword) > self::maxPasswordBytes()) {
            return false;
        }

        if ($storedHash === null || $storedHash === '') {
            password_verify($plainPassword, self::dummyHash());
            return false;
        }

        // Prevent bcrypt hashes from silently accepting passwords that differ only past byte 72
        if (str_starts_with($storedHash, '$2y$') && strlen($plainPassword) > self::BCRYPT_MAX_BYTES) {
            password_verify($plainPassword, self::dummyHash());
            return false;
        }

        return password_verify($plainPassword, $storedHash);
    }

    public static function needsRehash(string $storedHash): bool
    {
        return password_needs_rehash($storedHash, self::algorithm());
    }

    /** Short digest stored in the admin session so changing the password invalidates active sessions immediately. */
    public static function sessionFingerprint(string $passwordHash): string
    {
        return hash('sha256', $passwordHash);
    }

    public static function isValidUsername(string $username): bool
    {
        return preg_match(self::USERNAME_PATTERN, self::normalizeUsername($username)) === 1;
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

        $chars = mb_strlen($password, 'UTF-8');
        $bytes = strlen($password);
        $maxBytes = self::maxPasswordBytes();

        if ($chars < self::MIN_PASSWORD_LENGTH || $bytes > $maxBytes) {
            return sprintf(
                'Password must be at least %d characters and at most %d bytes.',
                self::MIN_PASSWORD_LENGTH,
                $maxBytes,
            );
        }

        return null;
    }

    private static function dummyHash(): string
    {
        return defined('PASSWORD_ARGON2ID') ? self::DUMMY_ARGON2ID_HASH : self::DUMMY_BCRYPT_HASH;
    }
}
