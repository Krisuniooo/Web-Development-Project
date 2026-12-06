<?php

declare(strict_types=1);

namespace Tests;

use App\Service\ServerAccess;
use PDO;
use RuntimeException;

/** Cached viewing checks vs fresh write-time checks against the platform. */
final class ServerAccessTest extends TestCase
{
    private const USER = ['platform' => 'discord', 'id' => '100'];
    private const SERVER = ['id' => '200', 'name' => 'Guild', 'iconUrl' => null];

    public function testViewingCheckReusesRecentAnswerForSamePlatformUserAndServer(): void
    {
        self::withSession(['servers' => [self::SERVER]], function (): void {
            $calls = 0;
            $access = self::access(function () use (&$calls): bool {
                $calls++;

                return true;
            });

            $this->assertSame(['id' => '200', 'name' => 'Guild'], $access->confirmedServer(self::USER, '200', fresh: false));
            $this->assertSame(['id' => '200', 'name' => 'Guild'], $access->confirmedServer(self::USER, '200', fresh: false));
            $this->assertSame(1, $calls);
        });
    }

    public function testFreshCheckBypassesCacheAndAsksThePlatformAnew(): void
    {
        self::withSession([
            'servers' => [self::SERVER],
            'accessCheck' => ['platform' => 'discord', 'userId' => '100', 'serverId' => '200', 'time' => time()],
        ], function (): void {
            $calls = 0;
            $access = self::access(function () use (&$calls): bool {
                $calls++;

                return false;
            });

            // viewing would trust the cache, but a fresh check asks the platform and immediately revokes access
            $this->assertSame(null, $access->confirmedServer(self::USER, '200', fresh: true));
            $this->assertSame(null, $access->lastFailure());
            $this->assertSame(1, $calls);
            $this->assertSame([], $_SESSION['servers']);
        });
    }

    public function testLostAccessRemovesTheServerAndClearsCachedLists(): void
    {
        self::withSession([
            'servers' => [self::SERVER, ['id' => '300', 'name' => 'Other', 'iconUrl' => null]],
            'managedServerId' => '200',
            'accessCheck' => ['platform' => 'discord', 'userId' => '100', 'serverId' => '200', 'time' => time()],
            'visibleChannels' => ['serverId' => '200', 'time' => time(), 'list' => []],
            'serverRoles' => ['serverId' => '200', 'time' => time(), 'list' => []],
        ], function (): void {
            $access = self::access(static fn(): bool => false);

            $this->assertSame(null, $access->confirmedServer(self::USER, '200', fresh: true));
            $this->assertSame([['id' => '300', 'name' => 'Other', 'iconUrl' => null]], $_SESSION['servers']);
            $this->assertSame(false, isset($_SESSION['managedServerId']));
            $this->assertSame(false, isset($_SESSION['accessCheck']));
            $this->assertSame(false, isset($_SESSION['visibleChannels']));
            $this->assertSame(false, isset($_SESSION['serverRoles']));
        });
    }

    public function testCacheDoesNotCarryAcrossPlatformsOrUsers(): void
    {
        self::withSession([
            'servers' => [self::SERVER],
            'accessCheck' => ['platform' => 'discord', 'userId' => '100', 'serverId' => '200', 'time' => time()],
        ], function (): void {
            $calls = 0;
            $access = self::access(function () use (&$calls): bool {
                $calls++;

                return true;
            });

            // same numeric user & server ID on another platform must not reuse Discord's cache entry
            $this->assertSame(['id' => '200', 'name' => 'Guild'], $access->confirmedServer(['platform' => 'twitch', 'id' => '100'], '200', fresh: false));
            $this->assertSame(1, $calls);
        });
    }

    public function testPlatformFailureDeniesAccessWithoutDroppingTheServer(): void
    {
        self::withSession([
            'servers' => [self::SERVER],
            'managedServerId' => '200',
            'accessCheck' => ['platform' => 'discord', 'userId' => '100', 'serverId' => '200', 'time' => time()],
        ], function (): void {
            self::withoutErrorLog(function (): void {
                $shouldFail = true;
                $access = self::access(static function () use (&$shouldFail): bool {
                    if ($shouldFail) {
                        throw new RuntimeException('Platform unreachable', 503);
                    }

                    return true;
                });

                $this->assertSame(null, $access->confirmedServer(self::USER, '200', fresh: true));
                $this->assertSame(ServerAccess::FAILURE_UNREACHABLE, $access->lastFailure());
                $this->assertSame([self::SERVER], $_SESSION['servers']);
                $this->assertSame('200', $_SESSION['managedServerId']);
                $this->assertSame(false, isset($_SESSION['accessCheck']));

                // a later successful check clears lastFailure()
                $shouldFail = false;
                $this->assertSame(['id' => '200', 'name' => 'Guild'], $access->confirmedServer(self::USER, '200', fresh: true));
                $this->assertSame(null, $access->lastFailure());
            });
        });
    }

    public function testUnauthorizedTwitchErrorExpiresTheSession(): void
    {
        self::withSession(['servers' => [self::SERVER]], function (): void {
            self::withoutErrorLog(function (): void {
                $access = self::access(static function (): bool {
                    throw new RuntimeException('Twitch rejected token', 401);
                });

                $this->assertSame(null, $access->confirmedServer(['platform' => 'twitch', 'id' => '100'], '200', fresh: true));
                $this->assertSame(ServerAccess::FAILURE_REVOKED, $access->lastFailure());
                $this->assertSame('revoked', $_SESSION['sessionEndedReason'] ?? null);
                $this->assertSame(true, is_int($_SESSION['expiresAt'] ?? null) && $_SESSION['expiresAt'] <= time());
            });
        });
    }

    private static function access(callable $check): ServerAccess
    {
        return new ServerAccess(
            static fn(): PDO => throw new RuntimeException('Database should not be opened in this test'),
            $check(...),
        );
    }

    private static function withSession(array $session, callable $test): void
    {
        $hadSession = isset($_SESSION);
        $saved = $hadSession ? $_SESSION : null;
        $_SESSION = $session;

        try {
            $test();
        } finally {
            if ($hadSession) {
                $_SESSION = $saved;
            } else {
                unset($_SESSION);
            }
        }
    }

    /** Silences expected error_log() lines during failure tests so bin/test.php output stays clean. */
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
