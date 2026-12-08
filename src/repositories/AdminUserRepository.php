<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\AdminUser;
use App\Service\AdminAuth;
use DateTimeImmutable;
use PDO;

/** Persistence for standalone /admin accounts stored in admin_users (usernames normalized to lowercase). */
final class AdminUserRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function findById(int $id): ?AdminUser
    {
        $statement = $this->pdo->prepare(
            'SELECT id, username, password_hash, role, last_login_at, created_at
             FROM admin_users
             WHERE id = :id
             LIMIT 1',
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    public function findByUsername(string $username): ?AdminUser
    {
        $statement = $this->pdo->prepare(
            'SELECT id, username, password_hash, role, last_login_at, created_at
             FROM admin_users
             WHERE username = :username
             LIMIT 1',
        );
        $statement->execute(['username' => AdminAuth::normalizeUsername($username)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    /** Inserts a new admin account or updates the password hash of an existing one (case-insensitive username). */
    public function upsert(string $username, string $passwordHash): AdminUser
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO admin_users (username, password_hash, role)
             VALUES (:username, :password_hash, 'admin')
             ON CONFLICT (username) DO UPDATE SET password_hash = EXCLUDED.password_hash
             RETURNING id, username, password_hash, role, last_login_at, created_at",
        );
        $statement->execute([
            'username' => AdminAuth::normalizeUsername($username),
            'password_hash' => $passwordHash,
        ]);

        /** @var array<string, mixed> $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return self::hydrate($row);
    }

    public function updatePasswordHash(int $id, string $passwordHash): void
    {
        $statement = $this->pdo->prepare('UPDATE admin_users SET password_hash = :password_hash WHERE id = :id');
        $statement->execute([
            'id' => $id,
            'password_hash' => $passwordHash,
        ]);
    }

    public function recordLogin(int $id): void
    {
        $statement = $this->pdo->prepare('UPDATE admin_users SET last_login_at = now() WHERE id = :id');
        $statement->execute(['id' => $id]);
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): AdminUser
    {
        return new AdminUser(
            id: (int) $row['id'],
            username: (string) $row['username'],
            passwordHash: (string) $row['password_hash'],
            role: (string) $row['role'],
            lastLoginAt: is_string($row['last_login_at'] ?? null) ? new DateTimeImmutable($row['last_login_at']) : null,
            createdAt: is_string($row['created_at'] ?? null) ? new DateTimeImmutable($row['created_at']) : null,
        );
    }
}
