<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

/** Standalone application administrator account stored in admin_users (independent of Discord/Twitch). */
final class AdminUser
{
    public function __construct(
        private int $id,
        private string $username,
        private string $passwordHash,
        private string $role = 'admin',
        private ?DateTimeImmutable $lastLoginAt = null,
        private ?DateTimeImmutable $createdAt = null,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getLastLoginAt(): ?DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }
}
