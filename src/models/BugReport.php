<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

/** One bug report submitted for a managed server, with an optional relative path to an uploaded screenshot. */
final class BugReport
{
    public function __construct(
        private int $id,
        private int $serverId,
        private string $reporterPlatformId,
        private string $reporterName,
        private string $title,
        private string $description,
        private ?string $screenshotPath,
        private ?DateTimeImmutable $createdAt = null,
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
}
