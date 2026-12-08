<?php

declare(strict_types=1);

namespace Tests;

use App\Service\AdminAuth;

/** Unit tests for standalone /admin password hashing, verification, and credential policy. */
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

    public function testValidateNewCredentialsEnforcesUsernameAndPasswordRules(): void
    {
        $this->assertSame(null, AdminAuth::validateNewCredentials('admin_01', 'ValidPass123!'));
        $this->assertSame(true, AdminAuth::validateNewCredentials('ab', 'ValidPass123!') !== null);
        $this->assertSame(true, AdminAuth::validateNewCredentials('bad name!', 'ValidPass123!') !== null);
        $this->assertSame(true, AdminAuth::validateNewCredentials('admin', 'short') !== null);
    }
}
