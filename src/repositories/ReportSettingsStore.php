<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * Where the weekly report address of a server is kept: ServerRepository in the app, a fake in the unit tests,
 * so App\Service\ReportSettings can be tested without a database.
 */
interface ReportSettingsStore
{
    /** @return array{email: ?string, language: string, sentAt: ?string, verifiedAt: ?string}|null null when the server is not saved */
    public function findReportSettings(string $platform, string $platformServerId): ?array;

    public function clearReportSettings(string $platform, string $platformServerId, string $language): bool;

    public function updateReportLanguage(string $platform, string $platformServerId, string $language): bool;

    /**
     * Saves a new address waiting for confirmation, unless the server is still in its cooldown; a null token
     * leaves the address unconfirmed without any cooldown, for when no email can be sent.
     *
     * @return array{
     *     status: 'claimed'|'rate_limited'|'missing',
     *     previous: ?array{email: ?string, language: string, verifiedAt: ?string},
     * }
     */
    public function claimPendingReportEmail(
        string $platform,
        string $platformServerId,
        string $email,
        string $language,
        ?string $tokenHash,
        int $cooldownSeconds,
    ): array;

    public function restoreReportEmailAfterFailure(
        string $platform,
        string $platformServerId,
        ?string $previousEmail,
        string $previousLanguage,
        ?string $previousVerifiedAt,
    ): void;
}
