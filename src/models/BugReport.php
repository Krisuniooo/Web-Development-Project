<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

/** One bug report submitted for a managed server, with optional screenshot path and resolution status. */
final class BugReport
{
    public const STATUS_OPEN = 'open';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUSES = [self::STATUS_OPEN, self::STATUS_RESOLVED];

    public function __construct(
        private int $id,
        private int $serverId,
        private string $reporterPlatformId,
        private string $reporterName,
        private string $title,
        private string $description,
        private ?string $screenshotPath,
        private ?DateTimeImmutable $createdAt = null,
        private string $status = self::STATUS_OPEN,
        private ?string $platform = null,
        private ?string $serverName = null,
        private ?DateTimeImmutable $updatedAt = null,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getServerId(): int
    {
        return $this->serverId;
    }

    public function getReporterPlatformId(): string
    {
        return $this->reporterPlatformId;
    }

    public function getReporterName(): string
    {
        return $this->reporterName;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getScreenshotPath(): ?string
    {
        return $this->screenshotPath;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED;
    }

    public function getPlatform(): ?string
    {
        return $this->platform;
    }

    public function getServerName(): ?string
    {
        return $this->serverName;
    }

    public function getUpdatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
