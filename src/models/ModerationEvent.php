<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final class ModerationEvent
{
    public function __construct(
        private ?int $id,
        private int $channelId,
        private string $platformChannelId,
        private string $channelName,
        private string $platformMessageId,
        // null, like the content, once bin/cleanup.php has removed them from an old event
        private ?string $authorPlatformId,
        private ?string $authorName,
        private string $category, // racism | harassment | profanity | scam
        private string $level, // relaxed | balanced | strict
        private string $model,
        private string $action, // flag | delete | timeout | ban
        private ?string $content = null,
        private ?float $score = null,
        private ?DateTimeImmutable $createdAt = null,
        // why the action did not happen, or null when it did
        private ?string $failure = null,
        // whether a moderator marked this decision as a false positive
        private bool $isWrong = false,
        // language used by the model when this event was recorded (nullable for legacy rows)
        private ?string $language = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannelId(): int
    {
        return $this->channelId;
    }

    public function getPlatformChannelId(): string
    {
        return $this->platformChannelId;
    }

    public function getChannelName(): string
    {
        return $this->channelName;
    }

    public function getPlatformMessageId(): string
    {
        return $this->platformMessageId;
    }

    public function getAuthorPlatformId(): ?string
    {
        return $this->authorPlatformId;
    }

    public function getAuthorName(): ?string
    {
        return $this->authorName;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function getLevel(): string
    {
        return $this->level;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function getScore(): ?float
    {
        return $this->score;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFailure(): ?string
    {
        return $this->failure;
    }

    public function isWrong(): bool
    {
        return $this->isWrong;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }
}
