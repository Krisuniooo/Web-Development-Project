<?php

declare(strict_types=1);

namespace App\Mail;

use App\Config;
use App\HealthCache;
use RuntimeException;

/**
 * Minimal zero-dependency SMTP client for sending UTF-8 multipart (plain text + HTML) emails.
 * Talks directly to Mailpit in local Docker Compose (SMTP_HOST=mailpit, SMTP_PORT=1025, SMTP_ENCRYPTION=none)
 * and supports STARTTLS / SMTPS + AUTH PLAIN/LOGIN for real production SMTP providers.
 */
final class SmtpClient
{
    public const DEFAULT_PORT = 1025;
    public const DEFAULT_FROM = 'noreply@chatwarden.example';
    public const ENCRYPTIONS = ['none', 'starttls', 'smtps'];
    private const TIMEOUT_SECONDS = 10;
    private const MAX_EMAIL_LENGTH = 254;
    private const MAX_REPLY_LINES = 100;
    private const TLS_CRYPTO_METHODS = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    public function __construct(
        private string $host,
        private int $port,
        private string $fromEmail,
        private string $fromName,
        private string $username = '',
        private string $password = '',
        private string $encryption = 'none',
    ) {
        if ($host === '' || preg_match('/[\r\n\0\s]/', $host) === 1) {
            throw new RuntimeException('SMTP_HOST must be a non-empty hostname without whitespace');
        }

        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('SMTP_PORT must be between 1 and 65535');
        }

        if (!self::isValidEmail($fromEmail)) {
            throw new RuntimeException('SMTP_FROM must be a valid email address');
        }

        if (!in_array($encryption, self::ENCRYPTIONS, true)) {
            throw new RuntimeException('SMTP_ENCRYPTION must be one of: ' . implode(', ', self::ENCRYPTIONS));
        }
    }

    public static function isConfigured(): bool
    {
        $host = trim((string) getenv('SMTP_HOST'));
        $from = trim((string) getenv('SMTP_FROM')) ?: self::DEFAULT_FROM;

        return $host !== '' && self::isValidEmail($from);
    }

    public static function fromEnvironment(): self
    {
        $host = trim((string) getenv('SMTP_HOST'));
        $rawPort = trim((string) getenv('SMTP_PORT'));
        $port = $rawPort === ''
            ? self::DEFAULT_PORT
            : filter_var($rawPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        if (!is_int($port)) {
            throw new RuntimeException('SMTP_PORT must be an integer between 1 and 65535');
        }

        $fromEmail = trim((string) getenv('SMTP_FROM')) ?: self::DEFAULT_FROM;
        $fromName = trim((string) getenv('SMTP_FROM_NAME')) ?: (string) (Config::load('app')['name'] ?? 'ChatWarden');
        $username = trim((string) getenv('SMTP_USERNAME'));
        $password = (string) getenv('SMTP_PASSWORD');
        $encryption = strtolower(trim((string) getenv('SMTP_ENCRYPTION')) ?: 'none');

        return new self($host, $port, $fromEmail, $fromName, $username, $password, $encryption);
    }

    /** Strict email validation rejecting control characters, header injection and overly long addresses. */
    public static function isValidEmail(mixed $email): bool
    {
        return is_string($email)
            && $email !== ''
            && strlen($email) <= self::MAX_EMAIL_LENGTH
            && preg_match('/[\r\n\0<>]/', $email) !== 1
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Builds an RFC 5322 multipart/alternative MIME payload (UTF-8 plain text + HTML).
     * Pure helper so MIME encoding and header-injection protection can be unit tested directly.
     */
    public function buildMimeMessage(string $to, string $subject, string $textBody, string $htmlBody, ?string $boundary = null): string
    {
        if (!self::isValidEmail($to)) {
            throw new RuntimeException('Invalid recipient email address');
        }

        $cleanSubject = self::sanitizeHeader($subject);
        $cleanFromName = self::sanitizeHeader($this->fromName);
        $boundary ??= 'cw_' . bin2hex(random_bytes(12));
        $fromHeader = $cleanFromName !== ''
            ? sprintf('%s <%s>', self::formatDisplayName($cleanFromName), $this->fromEmail)
            : '<' . $this->fromEmail . '>';
        $domain = substr(strrchr($this->fromEmail, '@') ?: '@localhost', 1);
        $messageId = sprintf('<%s.%s@%s>', date('YmdHis'), bin2hex(random_bytes(8)), $domain);

        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s +0000'),
            'Message-ID: ' . $messageId,
            'From: ' . $fromHeader,
            'To: <' . $to . '>',
            'Subject: ' . self::encodeHeaderValue($cleanSubject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $parts = [
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode(self::normalizeNewlines($textBody)))),
            '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode(self::normalizeNewlines($htmlBody)))),
            '--' . $boundary . '--',
            '',
        ];

        return implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $parts);
    }

    /** Host and port summary for logs and diagnostics (never includes credentials). */
    public function endpoint(): string
    {
        return "{$this->host}:{$this->port}";
    }

    /**
     * Checks whether the SMTP server accepts connections, responds with a 220 greeting, and completes
     * TLS negotiation when STARTTLS or SMTPS is configured, then closes cleanly with QUIT.
     */
    public function isReachable(int $timeoutSeconds = 2): bool
    {
        $timeout = max(1, $timeoutSeconds);
        $target = ($this->encryption === 'smtps' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'crypto_method' => self::TLS_CRYPTO_METHODS,
            ],
        ]);

        $socket = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);

        if (!is_resource($socket)) {
            return false;
        }

        stream_set_timeout($socket, $timeout);

        try {
            $this->expect($socket, [220]);

            if ($this->encryption === 'starttls') {
                $this->command($socket, 'EHLO ' . $this->ehloHost(), [250]);
                $this->command($socket, 'STARTTLS', [220]);

                if (@stream_socket_enable_crypto($socket, true, self::TLS_CRYPTO_METHODS) !== true) {
                    return false;
                }
            }

            $this->write($socket, "QUIT\r\n");

            try {
                $this->readReply($socket);
            } catch (RuntimeException) {
            }

            return true;
        } catch (RuntimeException) {
            return false;
        } finally {
            fclose($socket);
        }
    }

    /**
     * Cached reachability probe for public health pages like /status, so repeated reloads do not
     * hammer the SMTP server or stall for 2 s per request when mail is down.
     *
     * @param (callable(): bool)|null $probe optional probe override for unit testing
     */
    public function isReachableCached(
        int $ttlSeconds = 60,
        int $timeoutSeconds = 2,
        ?string $cacheDir = null,
        ?callable $probe = null,
        ?int $now = null,
    ): bool {
        return HealthCache::remember(
            'smtp-health',
            strtolower($this->host) . ':' . $this->port . ':' . $this->encryption,
            $ttlSeconds,
            fn(): bool => $probe !== null ? (bool) $probe() : $this->isReachable($timeoutSeconds),
            $cacheDir,
            $now,
        );
    }

    /** Sends one email over SMTP; throws RuntimeException on connection, TLS, auth or delivery failure. */
    public function send(string $to, string $subject, string $textBody, string $htmlBody): void
    {
        $payload = $this->buildMimeMessage($to, $subject, $textBody, $htmlBody);
        $target = ($this->encryption === 'smtps' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'crypto_method' => self::TLS_CRYPTO_METHODS,
            ],
        ]);

        $socket = @stream_socket_client($target, $errno, $errstr, self::TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, $context);

        if (!is_resource($socket)) {
            throw new RuntimeException("Could not connect to SMTP server {$this->host}:{$this->port}: $errstr ($errno)");
        }

        stream_set_timeout($socket, self::TIMEOUT_SECONDS);

        try {
            $this->expect($socket, [220]);
            $ehloHost = $this->ehloHost();
            $this->command($socket, "EHLO $ehloHost", [250]);

            if ($this->encryption === 'starttls') {
                $this->command($socket, 'STARTTLS', [220]);

                if (@stream_socket_enable_crypto($socket, true, self::TLS_CRYPTO_METHODS) !== true) {
                    throw new RuntimeException('SMTP STARTTLS negotiation failed');
                }

                $this->command($socket, "EHLO $ehloHost", [250]);
            }

            if ($this->username !== '') {
                $this->authenticate($socket);
            }

            $this->command($socket, 'MAIL FROM:<' . $this->fromEmail . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);

            // RFC 5321 dot-stuffing so a leading dot on any line cannot terminate DATA early
            $stuffed = preg_replace('/^\./m', '..', $payload);
            $this->write($socket, $stuffed . "\r\n.\r\n");
            $this->expect($socket, [250]);

            $this->write($socket, "QUIT\r\n");
            // best-effort read of 221 Bye so the server sees a clean TCP close instead of RST
            try {
                $this->readReply($socket);
            } catch (RuntimeException) {
            }
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket */
    private function authenticate($socket): void
    {
        $plain = base64_encode("\0" . $this->username . "\0" . $this->password);
        $this->write($socket, "AUTH PLAIN $plain\r\n");
        [$code, $text] = $this->readReply($socket);

        if ($code === 235) {
            return;
        }

        // Only fall back to AUTH LOGIN when the server rejects the PLAIN mechanism (504),
        // never on invalid credentials (535) or unexpected replies.
        if ($code !== 504) {
            throw new RuntimeException("SMTP authentication failed ($code): $text");
        }

        $this->command($socket, 'AUTH LOGIN', [334]);
        $this->command($socket, base64_encode($this->username), [334]);
        $this->command($socket, base64_encode($this->password), [235]);
    }

    /**
     * @param resource $socket
     * @param list<int> $expected
     */
    private function command($socket, string $line, array $expected): string
    {
        $this->write($socket, $line . "\r\n");

        return $this->expect($socket, $expected);
    }

    /**
     * Writes all bytes to the SMTP stream in a loop so TLS streams (which cap single fwrite() calls at 8 KiB)
     * never fail on multi-part HTML payloads.
     *
     * @param resource $socket
     */
    public static function writeAll($socket, string $bytes): void
    {
        $total = strlen($bytes);
        $offset = 0;

        while ($offset < $total) {
            $chunk = $offset === 0 ? $bytes : substr($bytes, $offset);
            $written = @fwrite($socket, $chunk);

            if ($written === false || $written === 0) {
                $meta = stream_get_meta_data($socket);
                $reason = ($meta['timed_out'] ?? false) ? 'timed out' : 'connection closed';
                throw new RuntimeException("Failed to write to SMTP socket ($reason)");
            }

            $offset += $written;
        }
    }

    /** @param resource $socket */
    private function write($socket, string $bytes): void
    {
        self::writeAll($socket, $bytes);
    }

    /**
     * @param resource $socket
     * @param list<int> $expected
     */
    private function expect($socket, array $expected): string
    {
        [$code, $text] = $this->readReply($socket);

        if (!in_array($code, $expected, true)) {
            throw new RuntimeException("Unexpected SMTP reply $code: $text");
        }

        return $text;
    }

    /**
     * Reads a single-line or multi-line SMTP reply (e.g. "250-..." lines followed by "250 ..." or textless "250").
     * Bounded to MAX_REPLY_LINES so a malformed or hostile server cannot exhaust PHP memory.
     *
     * @param resource $socket
     * @return array{int, string}
     */
    public static function readReplyFrom($socket): array
    {
        $lines = [];
        $code = 0;

        while (true) {
            if (count($lines) >= self::MAX_REPLY_LINES) {
                throw new RuntimeException('SMTP reply exceeded maximum line limit');
            }

            $line = fgets($socket, 2048);

            if ($line === false) {
                $meta = stream_get_meta_data($socket);
                $reason = ($meta['timed_out'] ?? false) ? 'timed out' : 'connection closed';
                throw new RuntimeException("SMTP server $reason while reading reply");
            }

            $trimmed = rtrim($line, "\r\n");
            $lines[] = $trimmed;

            if (preg_match('/^(\d{3})(?:([ -]).*)?$/', $trimmed, $match) !== 1) {
                throw new RuntimeException('Malformed SMTP reply: ' . $trimmed);
            }

            $code = (int) $match[1];

            if (($match[2] ?? ' ') !== '-') {
                break;
            }
        }

        return [$code, implode(' | ', $lines)];
    }

    /**
     * @param resource $socket
     * @return array{int, string}
     */
    private function readReply($socket): array
    {
        return self::readReplyFrom($socket);
    }

    private static function sanitizeHeader(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new RuntimeException('Email header value must not contain line breaks or NUL bytes');
        }

        return trim($value);
    }

    /**
     * Formats an RFC 5322 From display-name phrase: encodes non-ASCII with RFC 2047 folding,
     * and quotes ASCII names containing RFC 5322 specials (such as commas, colons, or parentheses).
     */
    private static function formatDisplayName(string $value): string
    {
        if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
            return self::encodeHeaderValue($value);
        }

        if (preg_match('/[()<>@,;:\\\\".\[\]]/', $value) === 1) {
            return '"' . addcslashes($value, '\\"') . '"';
        }

        return $value;
    }

    /**
     * Encodes non-ASCII headers into RFC 2047 UTF-8 Base64 encoded-words of at most 68 chars each
     * (well inside RFC 2047's 75-char limit and RFC 5322's 78-char line limit), folded with "\r\n ".
     */
    private static function encodeHeaderValue(string $value): string
    {
        if (preg_match('/[^\x20-\x7E]/', $value) !== 1) {
            return $value;
        }

        // 42 raw UTF-8 bytes -> 56 Base64 chars -> 68 chars including "=?UTF-8?B?" and "?="
        $maxChunkBytes = 42;
        $words = [];
        $chunk = '';
        $length = mb_strlen($value, 'UTF-8');

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($value, $i, 1, 'UTF-8');

            if ($chunk !== '' && strlen($chunk) + strlen($char) > $maxChunkBytes) {
                $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
                $chunk = $char;
            } else {
                $chunk .= $char;
            }
        }

        if ($chunk !== '') {
            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
        }

        return implode("\r\n ", $words);
    }

    private static function normalizeNewlines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Derives a valid FQDN for EHLO instead of a bare Docker container ID (which strict MTAs reject with 504).
     */
    public function ehloHost(): string
    {
        $candidates = [
            trim((string) getenv('SMTP_HELO_DOMAIN')),
            substr(strrchr($this->fromEmail, '@') ?: '', 1),
            (string) (parse_url(trim((string) getenv('APP_URL')), PHP_URL_HOST) ?: ''),
            (string) gethostname(),
        ];

        foreach ($candidates as $candidate) {
            $clean = strtolower(trim($candidate, " \t\r\n."));

            if ($clean !== '' && str_contains($clean, '.') && preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $clean) === 1) {
                return $clean;
            }
        }

        return 'localhost';
    }
}
