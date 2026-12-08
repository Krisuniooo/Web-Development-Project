<?php

declare(strict_types=1);

namespace Tests;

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
}
