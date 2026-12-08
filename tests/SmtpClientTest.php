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

    public function testRfc2047SubjectFoldingFromQuotingEhloHostAndChunkedWrite(): void
    {
        $client = new SmtpClient('smtp.example.com', 587, 'noreply@chatwarden.example', 'ChatWarden, Support (Bot)');
        $subject = '[ChatWarden] Podsumowanie tygodnia — Bardzo Długa Nazwa Serwera Zażółć Gęślą Jaźń';
        $mime = $client->buildMimeMessage('mod@example.com', $subject, 'text', '<p>html</p>', 'b1');

        // ASCII display name containing RFC 5322 specials must be quoted
        $this->assertSame(true, str_contains($mime, 'From: "ChatWarden, Support (Bot)" <noreply@chatwarden.example>'));

        // Extract folded Subject header value and verify every RFC 2047 encoded-word is <= 75 chars
        $this->assertSame(1, preg_match('/^Subject: ([^\r\n]*(?:\r\n [^\r\n]*)*)\r\n/m', $mime, $match));
        $subjectValue = $match[1];
        $words = explode("\r\n ", $subjectValue);
        $this->assertSame(true, count($words) >= 2);

        foreach ($words as $word) {
            $this->assertSame(true, strlen($word) <= 75);
            $this->assertSame(1, preg_match('/^=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=$/', $word));
        }

        // Decoding all folded encoded-words must round-trip the exact UTF-8 subject
        $decoded = '';

        foreach ($words as $word) {
            $decoded .= (string) base64_decode(substr($word, 10, -2), true);
        }

        $this->assertSame($subject, $decoded);

        // EHLO hostname derives valid FQDN from sender domain instead of bare container ID
        $this->assertSame('chatwarden.example', $client->ehloHost());

        // writeAll() reliably writes >8 KiB payloads across socket chunk boundaries
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if (is_array($pair)) {
            [$writer, $reader] = $pair;
            stream_set_chunk_size($writer, 1024);
            stream_set_write_buffer($writer, 1024);
            $payload = str_repeat("0123456789ABCDEF\r\n", 1500); // 27 KB (> 8 KiB TLS chunk)

            // Spawn non-blocking read while writing via small pipe buffer? On Unix sockets 27 KB fits in kernel buffer
            SmtpClient::writeAll($writer, $payload);
            fclose($writer);
            $received = stream_get_contents($reader);
            fclose($reader);
            $this->assertSame($payload, $received);
        }
    }

    public function testReadReplyFromAcceptsTextlessRepliesAndCapsContinuationLines(): void
    {
        $textless = fopen('php://memory', 'r+');
        fwrite($textless, "250\r\n");
        rewind($textless);
        $this->assertSame([250, '250'], SmtpClient::readReplyFrom($textless));
        fclose($textless);

        $multi = fopen('php://memory', 'r+');
        fwrite($multi, "250-mail.example.com\r\n250-STARTTLS\r\n250\r\n");
        rewind($multi);
        $this->assertSame([250, '250-mail.example.com | 250-STARTTLS | 250'], SmtpClient::readReplyFrom($multi));
        fclose($multi);

        // Excessively long continuation replies are rejected instead of exhausting memory
        $flood = fopen('php://memory', 'r+');
        fwrite($flood, str_repeat("250-line\r\n", 120) . "250 ok\r\n");
        rewind($flood);
        $this->assertThrows(RuntimeException::class, static fn() => SmtpClient::readReplyFrom($flood));
        fclose($flood);
    }
}
