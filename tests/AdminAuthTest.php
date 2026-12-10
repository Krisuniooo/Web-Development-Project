<?php

declare(strict_types=1);

namespace Tests;

use App\Controller\AdminController;
use App\Service\AdminAuth;

/** Unit tests for standalone /admin password hashing, bcrypt >72-byte protection, rehash, and username policy. */
final class AdminAuthTest extends TestCase
{
    public function testHashAndVerifyAcceptMatchingPasswordAndRejectWrongOrNullHash(): void
    {
        $hash = AdminAuth::hashPassword('StrongAdminPass!42');

        $this->assertSame(false, str_contains($hash, 'StrongAdminPass'));
        $this->assertSame(true, AdminAuth::verifyPassword('StrongAdminPass!42', $hash));
        $this->assertSame(false, AdminAuth::verifyPassword('WrongPassword!42', $hash));
        $this->assertSame(false, AdminAuth::verifyPassword('Anything12345', null));
        $this->assertSame(false, AdminAuth::verifyPassword('Anything12345', ''));
    }

    public function testPasswordsLongerThan72BytesAreNotSilentlyTruncated(): void
    {
        $prefix = str_repeat('a', 72);
        $longA = $prefix . '-alpha-suffix';
        $longB = $prefix . '-bravo-suffix';

        if (AdminAuth::maxPasswordBytes() > AdminAuth::BCRYPT_MAX_BYTES) {
            $hash = AdminAuth::hashPassword($longA);
            $this->assertSame(true, AdminAuth::verifyPassword($longA, $hash));
            $this->assertSame(false, AdminAuth::verifyPassword($longB, $hash));
        }

        // A legacy bcrypt hash must never accept a >72-byte password whose tail differs
        $legacyBcrypt = password_hash($prefix, PASSWORD_BCRYPT);
        $this->assertSame(true, AdminAuth::verifyPassword($prefix, $legacyBcrypt));
        $this->assertSame(false, AdminAuth::verifyPassword($longA, $legacyBcrypt));
        $this->assertSame(defined('PASSWORD_ARGON2ID'), AdminAuth::needsRehash($legacyBcrypt));
    }

    public function testNormalizeUsernameAndSessionFingerprint(): void
    {
        $this->assertSame('admin_01', AdminAuth::normalizeUsername('  Admin_01 '));
        $this->assertSame(null, AdminAuth::validateNewCredentials('Admin_01', 'ValidPass123!'));
        $this->assertSame(true, AdminAuth::validateNewCredentials('ab', 'ValidPass123!') !== null);
        $this->assertSame(true, AdminAuth::validateNewCredentials('bad name!', 'ValidPass123!') !== null);
        $this->assertSame(true, AdminAuth::validateNewCredentials('admin', 'short') !== null);
        // Multi-byte short strings (10+ UTF-8 bytes but <10 characters) must be rejected
        $this->assertSame(true, AdminAuth::validateNewCredentials('admin', '🔒🔒🔒') !== null);
        $this->assertSame(true, AdminAuth::validateNewCredentials('admin', 'żółćęąśłó') !== null);
        $this->assertSame(null, AdminAuth::validateNewCredentials('admin', 'żółćęąśłóń'));

        // Oversized password (>maxPasswordBytes) returns false uniformly without hashing DoS
        $oversized = str_repeat('x', AdminAuth::maxPasswordBytes() + 1);
        $this->assertSame(false, AdminAuth::verifyPassword($oversized, null));
        $this->assertSame(false, AdminAuth::verifyPassword($oversized, AdminAuth::hashPassword('ValidPass123!')));

        $h1 = AdminAuth::hashPassword('FirstPassword123!');
        $h2 = AdminAuth::hashPassword('SecondPassword123!');
        $this->assertSame(false, AdminAuth::sessionFingerprint($h1) === AdminAuth::sessionFingerprint($h2));
    }

    public function testFailedLoginsFromOneIpCannotLockTheUsernameOutForOtherIps(): void
    {
        $attacker = AdminController::loginRateLimitBuckets('admin', '203.0.113.5');
        $realAdmin = AdminController::loginRateLimitBuckets('admin', '198.51.100.7');

        // no bucket is shared, so the attacker's failures never count against the real administrator
        $this->assertSame([], array_intersect_key($attacker, $realAdmin));
        $this->assertSame(2, count($attacker));
    }

    public function testOneIpSharesItsBucketAcrossUsernames(): void
    {
        $first = AdminController::loginRateLimitBuckets('admin', '203.0.113.5');
        $second = AdminController::loginRateLimitBuckets('operator', '203.0.113.5');

        // only the IP's own bucket, which caps guessing many usernames from one address
        $this->assertSame(1, count(array_intersect_key($first, $second)));
    }

    public function testLoginRateLimitNormalizesTheUsernameAndSkipsImpossibleOnes(): void
    {
        $this->assertSame(
            AdminController::loginRateLimitBuckets('admin', '203.0.113.5'),
            AdminController::loginRateLimitBuckets('  Admin ', '203.0.113.5'),
        );

        // a username no account can have, such as a huge one, never becomes a bucket name: only the IP counts
        $this->assertSame(['admin_login:ip:203.0.113.5'], array_keys(AdminController::loginRateLimitBuckets(str_repeat('a', 5000), '203.0.113.5')));
        $this->assertSame(['admin_login:ip:203.0.113.5'], array_keys(AdminController::loginRateLimitBuckets('bad name!', '203.0.113.5')));
    }

    public function testRefusedLoginIsLoggedWithTheUsernameAndIp(): void
    {
        $this->assertSame(
            'Admin login failed for "operator" from IP 203.0.113.5',
            AdminController::refusedLoginLogLine(' Operator ', '203.0.113.5', isRateLimited: false),
        );
        $this->assertSame(
            'Admin login blocked after too many failures for "operator" from IP 2001:db8::1',
            AdminController::refusedLoginLogLine('operator', '2001:db8::1', isRateLimited: true),
        );
    }

    public function testInputThatCouldForgeALogEntryIsNotQuoted(): void
    {
        $this->assertSame(
            'Admin login failed for an invalid username from IP unknown',
            AdminController::refusedLoginLogLine("operator\nAdmin login succeeded for \"admin\"", "203.0.113.5\nforged", isRateLimited: false),
        );
    }
}
