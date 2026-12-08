<?php

declare(strict_types=1);

namespace Tests;

use App\Mail\SmtpClient;
use RuntimeException;

/** Email validation, MIME encoding, UTF-8 header encoding and header-injection protection in SmtpClient. */
final class SmtpClientTest extends TestCase
{
    public function testEmailValidationAcceptsNormalAddressesAndRejectsInjection(): void
    {
        $this->assertSame(true, SmtpClient::isValidEmail('mod@example.com'));
        $this->assertSame(true, SmtpClient::isValidEmail('noreply@chatwarden.example'));
        $this->assertSame(false, SmtpClient::isValidEmail(''));
        $this->assertSame(false, SmtpClient::isValidEmail('not-an-email'));
        $this->assertSame(false, SmtpClient::isValidEmail('mod@localhost'));
        $this->assertSame(false, SmtpClient::isValidEmail("mod@example.com\r\nBcc: evil@example.com"));
        $this->assertSame(false, SmtpClient::isValidEmail("mod@example.com\nX-Evil: 1"));
        $this->assertSame(false, SmtpClient::isValidEmail('<mod@example.com>'));
        $this->assertSame(false, SmtpClient::isValidEmail(str_repeat('a', 250) . '@example.com'));
    }

    public function testBuildMimeMessageEncodesMultipartUtf8Cleanly(): void
    {
        $client = new SmtpClient('mailpit', 1025, 'noreply@chatwarden.example', 'ChatWarden');
        $mime = $client->buildMimeMessage(
            'admin@example.com',
            '[ChatWarden] Podsumowanie tygodnia — Zażółć',
            "Sprawdzono: 42\nZablokowano: 3",
            '<p>Sprawdzono: <strong>42</strong></p>',
            'test-boundary',
        );

        $this->assertSame(true, str_contains($mime, 'From: ChatWarden <noreply@chatwarden.example>'));
        $this->assertSame(true, str_contains($mime, 'To: <admin@example.com>'));
        $this->assertSame(true, str_contains($mime, 'Subject: =?UTF-8?B?'));
        $this->assertSame(true, str_contains($mime, 'Content-Type: multipart/alternative; boundary="test-boundary"'));
        $this->assertSame(true, str_contains($mime, 'Content-Type: text/plain; charset=UTF-8'));
        $this->assertSame(true, str_contains($mime, 'Content-Type: text/html; charset=UTF-8'));
        $this->assertSame(true, str_contains($mime, base64_encode("Sprawdzono: 42\nZablokowano: 3")));
        $this->assertSame(true, str_contains($mime, base64_encode('<p>Sprawdzono: <strong>42</strong></p>')));
    }

    public function testHeaderInjectionInSubjectOrFromNameIsRejected(): void
    {
        $client = new SmtpClient('mailpit', 1025, 'noreply@chatwarden.example', 'ChatWarden');

        $threwSubject = false;

        try {
            $client->buildMimeMessage('admin@example.com', "Hello\r\nBcc: spy@example.com", 'hi', '<p>hi</p>');
        } catch (RuntimeException) {
            $threwSubject = true;
        }

        $this->assertSame(true, $threwSubject);

        $badNameClient = new SmtpClient('mailpit', 1025, 'noreply@chatwarden.example', "Bad\nName");
        $threwName = false;

        try {
            $badNameClient->buildMimeMessage('admin@example.com', 'Hello', 'hi', '<p>hi</p>');
        } catch (RuntimeException) {
            $threwName = true;
        }

        $this->assertSame(true, $threwName);
    }

    public function testInvalidConstructorSettingsAreRejected(): void
    {
        $invalid = [
            fn(): SmtpClient => new SmtpClient('', 1025, 'noreply@chatwarden.example', 'CW'),
            fn(): SmtpClient => new SmtpClient('mailpit', 0, 'noreply@chatwarden.example', 'CW'),
            fn(): SmtpClient => new SmtpClient('mailpit', 1025, 'bad-email', 'CW'),
            fn(): SmtpClient => new SmtpClient('mailpit', 1025, 'noreply@chatwarden.example', 'CW', '', '', 'invalid'),
        ];

        foreach ($invalid as $factory) {
            $threw = false;

            try {
                $factory();
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertSame(true, $threw);
        }
    }

    public function testEndpointSummaryAndClosedPortReachability(): void
    {
        $client = new SmtpClient('127.0.0.1', 1, 'noreply@chatwarden.example', 'ChatWarden');
        $this->assertSame('127.0.0.1:1', $client->endpoint());
        $this->assertSame(false, $client->isReachable(1));
    }

    public function testReachabilityCacheReusesRecentProbeAndRefreshesAfterTtl(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cw-smtp-cache-' . bin2hex(random_bytes(6));
        mkdir($dir, 0750, true);

        try {
            $client = new SmtpClient('smtp.example.com', 587, 'noreply@chatwarden.example', 'ChatWarden', '', '', 'starttls');
            $calls = 0;
            $nextResult = true;
            $probe = static function () use (&$calls, &$nextResult): bool {
                $calls++;

                return $nextResult;
            };

            // Initial probe runs and caches true at t=1000
            $this->assertSame(true, $client->isReachableCached(60, 2, $dir, $probe, 1000));
            $this->assertSame(1, $calls);

            // Second call 30 s later uses cached value without calling probe again
            $nextResult = false;
            $this->assertSame(true, $client->isReachableCached(60, 2, $dir, $probe, 1030));
            $this->assertSame(1, $calls);

            // Call after TTL (t=1060) re-probes and caches false
            $this->assertSame(false, $client->isReachableCached(60, 2, $dir, $probe, 1060));
            $this->assertSame(2, $calls);

            // Different endpoint gets its own independent cache key
            $other = new SmtpClient('mailpit', 1025, 'noreply@chatwarden.example', 'ChatWarden');
            $nextResult = true;
            $this->assertSame(true, $other->isReachableCached(60, 2, $dir, $probe, 1060));
            $this->assertSame(3, $calls);
        } finally {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }
}
