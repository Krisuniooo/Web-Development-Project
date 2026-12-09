<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\ReportSettingsStore;
use App\Service\ReportSettings;
use AssertionError;
use Closure;
use RuntimeException;

/** Saving the weekly report address: confirmation link, cooldown, and putting the old address back when SMTP fails. */
final class ReportSettingsTest extends TestCase
{
    private const APP_URL = 'https://chatwarden.example';
    private const CONFIRMED = ['email' => 'mod@example.com', 'language' => 'en', 'sentAt' => null, 'verifiedAt' => '2026-12-01 10:00'];
    private const PREVIOUS = ['email' => 'mod@example.com', 'language' => 'en', 'verifiedAt' => '2026-12-01 10:00'];

    public function testNewAddressGetsALinkWhoseHashAloneIsStoredAndTheCooldownIsClaimedFirst(): void
    {
        $store = self::store();
        $sent = [];
        $settings = new ReportSettings($store, static function (string $to, string $subject, string $text, string $html) use ($store, &$sent): void {
            $sent[] = ['to' => $to, 'text' => $text, 'claimsBefore' => count($store->calls['claim'] ?? [])];
        }, self::APP_URL);

        $this->assertSame(ReportSettings::VERIFICATION_SENT, $settings->save('discord', '200', 'new@example.com', 'pl'));

        $claim = $store->calls['claim'][0];
        $this->assertSame(['discord', '200', 'new@example.com', 'pl'], array_slice($claim, 0, 4));
        $this->assertSame(ReportSettings::VERIFY_COOLDOWN_SECONDS, $claim[5]);
        $this->assertSame(1, count($sent));
        $this->assertSame('new@example.com', $sent[0]['to']);
        // the cooldown is claimed before the email is sent, so two quick saves cannot both send one
        $this->assertSame(1, $sent[0]['claimsBefore']);

        // the link carries the token; the database gets only its SHA-256 hash
        $this->assertSame(1, preg_match('~/report/verify\?token=([0-9a-f]{64})~', $sent[0]['text'], $match));
        $this->assertSame(hash('sha256', $match[1]), $claim[4]);
        $this->assertSame(false, str_contains($claim[4], $match[1]));
    }

    public function testSameConfirmedAddressOnlyChangesTheLanguage(): void
    {
        $store = self::store(existing: self::CONFIRMED);
        $settings = new ReportSettings($store, self::failIfMailed(), self::APP_URL);

        // compared without regard to letter case, as email providers do
        $this->assertSame(ReportSettings::LANGUAGE_SAVED, $settings->save('discord', '200', 'MOD@example.com', 'pl'));
        $this->assertSame([['discord', '200', 'pl']], $store->calls['language']);
        $this->assertSame(false, isset($store->calls['claim']));
    }

    public function testSameAddressNotYetConfirmedGetsANewLink(): void
    {
        $store = self::store(existing: ['verifiedAt' => null] + self::CONFIRMED);
        $mailed = 0;
        $settings = new ReportSettings($store, static function () use (&$mailed): void {
            $mailed++;
        }, self::APP_URL);

        $this->assertSame(ReportSettings::VERIFICATION_SENT, $settings->save('discord', '200', 'mod@example.com', 'en'));
        $this->assertSame(1, $mailed);
        $this->assertSame(false, isset($store->calls['language']));
    }

    public function testEmptyAddressTurnsTheReportsOff(): void
    {
        $store = self::store();
        $settings = new ReportSettings($store, self::failIfMailed(), self::APP_URL);
        $this->assertSame(ReportSettings::DISABLED, $settings->save('twitch', '300', null, 'en'));
        $this->assertSame([['twitch', '300', 'en']], $store->calls['clear']);

        $missing = self::store(clearSaved: false);
        $this->assertSame(ReportSettings::FAILED, (new ReportSettings($missing, self::failIfMailed(), self::APP_URL))->save('twitch', '300', null, 'en'));
    }

    public function testInvalidAddressIsRejectedBeforeTheDatabase(): void
    {
        foreach (['not-an-email', "mod@example.com\r\nBcc: victim@example.com", str_repeat('a', 250) . '@example.com'] as $email) {
            $store = self::store();
            $settings = new ReportSettings($store, self::failIfMailed(), self::APP_URL);

            $this->assertSame(ReportSettings::INVALID_EMAIL, $settings->save('discord', '200', $email, 'en'));
            $this->assertSame([], $store->calls);
        }
    }

    public function testWithoutSmtpTheAddressWaitsUnconfirmedWithoutAToken(): void
    {
        $store = self::store();
        $settings = new ReportSettings($store, null, self::APP_URL);

        $this->assertSame(ReportSettings::PENDING_WITHOUT_SMTP, $settings->save('discord', '200', 'new@example.com', 'en'));
        $this->assertSame(null, $store->calls['claim'][0][4]);
    }

    public function testCooldownSendsNoEmail(): void
    {
        $store = self::store(claim: ['status' => 'rate_limited', 'previous' => null]);
        $settings = new ReportSettings($store, self::failIfMailed(), self::APP_URL);

        $this->assertSame(ReportSettings::RATE_LIMITED, $settings->save('discord', '200', 'new@example.com', 'en'));
    }

    public function testFailedEmailPutsThePreviousAddressBackAndThrows(): void
    {
        $store = self::store(existing: self::CONFIRMED);
        $settings = new ReportSettings($store, static function (): void {
            throw new RuntimeException('SMTP server refused the message');
        }, self::APP_URL);

        $this->assertThrows(RuntimeException::class, static fn() => $settings->save('discord', '200', 'new@example.com', 'en'));
        $this->assertSame([['discord', '200', 'mod@example.com', 'en', '2026-12-01 10:00']], $store->calls['restore']);
    }

    public function testMissingServerOrBadAppUrlFailsWithoutSendingAnything(): void
    {
        $unsaved = self::store(existing: null);
        $this->assertSame(ReportSettings::FAILED, (new ReportSettings($unsaved, self::failIfMailed(), self::APP_URL))->save('discord', '200', 'new@example.com', 'en'));
        $this->assertSame(false, isset($unsaved->calls['claim']));

        $missingClaim = self::store(claim: ['status' => 'missing', 'previous' => null]);
        $this->assertSame(ReportSettings::FAILED, (new ReportSettings($missingClaim, self::failIfMailed(), self::APP_URL))->save('discord', '200', 'new@example.com', 'en'));

        self::withoutErrorLog(function (): void {
            foreach (['', 'chatwarden.example', 'https://chatwarden.example/sub?x=1'] as $appUrl) {
                $store = self::store();
                $settings = new ReportSettings($store, self::failIfMailed(), $appUrl);

                // a link to nowhere is not sent, and the address and the cooldown stay as they were
                $this->assertSame(ReportSettings::FAILED, $settings->save('discord', '200', 'new@example.com', 'en'));
                $this->assertSame(false, isset($store->calls['claim']));
            }
        });
    }

    /**
     * A store that records every call by kind (clear, language, claim, restore; find is not recorded) and answers as given.
     *
     * @param array{email: ?string, language: string, sentAt: ?string, verifiedAt: ?string}|null $existing
     * @param array{status: string, previous: ?array{email: ?string, language: string, verifiedAt: ?string}}|null $claim
     */
    private static function store(?array $existing = ['email' => null, 'language' => 'en', 'sentAt' => null, 'verifiedAt' => null], ?array $claim = null, bool $clearSaved = true): ReportSettingsStore
    {
        $claim ??= ['status' => 'claimed', 'previous' => self::PREVIOUS];

        return new class ($existing, $claim, $clearSaved) implements ReportSettingsStore {
            /** @var array<string, list<list<mixed>>> */
            public array $calls = [];

            public function __construct(private ?array $existing, private array $claim, private bool $clearSaved)
            {
            }

            public function findReportSettings(string $platform, string $platformServerId): ?array
            {
                return $this->existing;
            }

            public function clearReportSettings(string $platform, string $platformServerId, string $language): bool
            {
                $this->calls['clear'][] = func_get_args();

                return $this->clearSaved;
            }

            public function updateReportLanguage(string $platform, string $platformServerId, string $language): bool
            {
                $this->calls['language'][] = func_get_args();

                return true;
            }

            public function claimPendingReportEmail(string $platform, string $platformServerId, string $email, string $language, ?string $tokenHash, int $cooldownSeconds): array
            {
                $this->calls['claim'][] = func_get_args();

                return $this->claim;
            }

            public function restoreReportEmailAfterFailure(string $platform, string $platformServerId, ?string $previousEmail, string $previousLanguage, ?string $previousVerifiedAt): void
            {
                $this->calls['restore'][] = func_get_args();
            }
        };
    }

    private static function failIfMailed(): Closure
    {
        return static function (): void {
            throw new AssertionError('no email should have been sent');
        };
    }

    /** Silences the expected error_log() line about APP_URL so bin/test.php output stays clean. */
    private static function withoutErrorLog(callable $test): void
    {
        $saved = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

        try {
            $test();
        } finally {
            if ($saved !== false) {
                ini_set('error_log', $saved);
            }
        }
    }
}
