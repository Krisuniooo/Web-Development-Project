<?php

declare(strict_types=1);

namespace App\Model;

final class Channel
{
    // as the channel_status type in the first migration; the bot skips a paused channel
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_PAUSED];
    // matches channels.timeout_seconds and escalation columns in 0005 and 0006 migrations
    public const DEFAULT_TIMEOUT_SECONDS = 600;
    public const DEFAULT_ESCALATION_AFTER = 0;
    public const DEFAULT_ESCALATION_WINDOW_MINUTES = 60;

    public function __construct(
        private int $id,
        private int $slot, // 1 | 2
        private string $platformChannelId,
        private string $name,
        private string $model, // basal-mini | basal-pico
        private string $language, // en | pl
        private string $status, // one of STATUSES
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private int $escalationAfter = self::DEFAULT_ESCALATION_AFTER,
        private int $escalationWindowMinutes = self::DEFAULT_ESCALATION_WINDOW_MINUTES,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getSlot(): int
    {
        return $this->slot;
    }

    public function getPlatformChannelId(): string
    {
        return $this->platformChannelId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPaused(): bool
    {
        return $this->status === self::STATUS_PAUSED;
    }

    public function getTimeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }

    public function getEscalationAfter(): int
    {
        return $this->escalationAfter;
    }

    public function getEscalationWindowMinutes(): int
    {
        return $this->escalationWindowMinutes;
    }
}
