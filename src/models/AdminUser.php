<?php

declare(strict_types=1);

namespace App\Model;

/** Standalone application administrator account stored in admin_users (independent of Discord/Twitch). */
final class AdminUser
{
    public function __construct(
        private int $id,
        private string $username,
        private string $passwordHash,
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
}
