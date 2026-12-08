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
}
