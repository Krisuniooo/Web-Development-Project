<?php

declare(strict_types=1);

namespace App;

use App\Discord\DiscordClient;
use App\Mail\SmtpClient;
use RuntimeException;

/**
 * Pure configuration validator for bin/doctor.php: checks required .env variables and catches common setup mistakes
 * (such as trailing slashes on APP_URL, weak/invalid APP_KEY, mismatched POSTGRES_* vs DB_*, or Discord's Public Key
 * pasted into DISCORD_CLIENT_ID / DISCORD_CLIENT_SECRET). Never includes secret values in reported messages.
 */
final class SettingsCheck
{
    public const STATUS_OK = 'ok';
    public const STATUS_WARN = 'warn';
    public const STATUS_FAIL = 'fail';

    // 64 hex chars: the exact format of Discord's "Public Key" field often confused with Client Secret / Client ID
    private const HEX_64_PATTERN = '/^[0-9a-fA-F]{64}$/';
    // Twitch logins are 4-25 letters, digits, or underscores
    private const TWITCH_LOGIN_PATTERN = '/^[a-zA-Z0-9_]{4,25}$/';

    /**
     * Evaluates all environment settings and returns a list of check items.
     *
     * @param array<string, string|false> $env
     * @return list<array{status: string, name: string, message: string}>
     */
    public static function check(array $env): array
    {
        $results = [];
        self::checkDatabase($env, $results);
        self::checkAppUrl($env, $results);
        self::checkComposeOverlay($env, $results);
        self::checkAppKey($env, $results);
        self::checkDiscord($env, $results);
        self::checkTwitch($env, $results);
        self::checkSmtp($env, $results);

        return $results;
    }

    /**
     * Reads the relevant environment variables from the current process into an array for check().
     *
     * @return array<string, string|false>
     */
    public static function readEnvironment(): array
    {
        $keys = [
            'POSTGRES_DB', 'POSTGRES_USER', 'POSTGRES_PASSWORD',
            'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USERNAME', 'DB_PASSWORD',
            'APP_URL', 'APP_KEY', 'COMPOSE_FILE',
            'DISCORD_CLIENT_ID', 'DISCORD_CLIENT_SECRET', 'DISCORD_BOT_TOKEN',
            'TWITCH_CLIENT_ID', 'TWITCH_CLIENT_SECRET', 'TWITCH_BOT_LOGIN',
            'SMTP_HOST', 'SMTP_PORT', 'SMTP_FROM', 'SMTP_USERNAME', 'SMTP_PASSWORD', 'SMTP_ENCRYPTION',
        ];
        $env = [];

        foreach ($keys as $key) {
            $env[$key] = getenv($key);
        }

        return $env;
    }

    /** @param list<array{status: string, name: string, message: string}> $results */
    private static function checkDatabase(array $env, array &$results): void
    {
        $required = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USERNAME', 'DB_PASSWORD'];
        $missing = [];

        foreach ($required as $key) {
            if (self::value($env, $key) === '') {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            $results[] = self::item(self::STATUS_FAIL, 'Database env', 'Missing required variable(s): ' . implode(', ', $missing));
            return;
        }

        $port = filter_var(self::value($env, 'DB_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        if (!is_int($port)) {
            $results[] = self::item(self::STATUS_FAIL, 'Database env', 'DB_PORT must be an integer between 1 and 65535');
            return;
        }

        // catch POSTGRES_* vs DB_* drift in Docker Compose setups (compare raw values so trailing spaces are caught)
        $pairs = [
            ['POSTGRES_DB', 'DB_NAME'],
            ['POSTGRES_USER', 'DB_USERNAME'],
            ['POSTGRES_PASSWORD', 'DB_PASSWORD'],
        ];
        $mismatches = [];

        foreach ($pairs as [$pgKey, $dbKey]) {
            $pgValue = self::rawValue($env, $pgKey);

            if ($pgValue !== '' && $pgValue !== self::rawValue($env, $dbKey)) {
                $mismatches[] = "$pgKey != $dbKey";
            }
        }

        if ($mismatches !== []) {
            $results[] = self::item(self::STATUS_FAIL, 'Database env', 'Postgres and PHP settings do not match: ' . implode(', ', $mismatches));
            return;
        }

        $warnings = [];

        foreach (['DB_USERNAME', 'DB_PASSWORD', 'POSTGRES_USER', 'POSTGRES_PASSWORD'] as $key) {
            if (self::hasEdgeWhitespace($env, $key)) {
                $warnings[] = "$key has leading or trailing whitespace";
            }
        }

        if (self::value($env, 'DB_PASSWORD') === 'change-me') {
            $warnings[] = 'DB_PASSWORD is still the example placeholder; change it before deploying';
        }

        if ($warnings !== []) {
            $results[] = self::item(self::STATUS_WARN, 'Database env', implode('; ', $warnings));
            return;
        }

        $results[] = self::item(self::STATUS_OK, 'Database env', sprintf('Configured (%s:%d/%s)', self::value($env, 'DB_HOST'), $port, self::value($env, 'DB_NAME')));
    }

    /** @param list<array{status: string, name: string, message: string}> $results */
    private static function checkAppUrl(array $env, array &$results): void
    {
        $url = self::value($env, 'APP_URL');

        if ($url === '') {
            $results[] = self::item(self::STATUS_FAIL, 'APP_URL', 'APP_URL is empty (e.g. http://localhost:8080 or https://example.com)');
            return;
        }

        if (str_ends_with($url, '/')) {
            $results[] = self::item(self::STATUS_FAIL, 'APP_URL', 'APP_URL must not end with a trailing slash (breaks OAuth callback URLs)');
            return;
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        if (
            !is_array($parts)
            || !in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || ($parts['path'] ?? '') !== ''
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            $results[] = self::item(
                self::STATUS_FAIL,
                'APP_URL',
                'APP_URL must be a valid http:// or https:// base URL without credentials, path, query or fragment',
            );
            return;
        }

        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if ($scheme === 'http' && !$isLocal) {
            $results[] = self::item(self::STATUS_WARN, 'APP_URL', 'APP_URL uses plain http:// on a non-local host; use https:// in production so session cookies are Secure');
            return;
        }

        $results[] = self::item(self::STATUS_OK, 'APP_URL', $url);
    }

    /**
     * A public APP_URL needs docker-compose.prod.yaml, which keeps Nginx on 127.0.0.1 and the models off the server.
     * Without it Nginx is published on every address, past the firewall, since Docker writes its own rules.
     * The containers get COMPOSE_FILE from .env like every other variable.
     *
     * @param list<array{status: string, name: string, message: string}> $results
     */
    private static function checkComposeOverlay(array $env, array &$results): void
    {
        $parts = parse_url(self::value($env, 'APP_URL'));
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        // a local stack runs without the overlay, and a broken APP_URL has its own line
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return;
        }

        if (str_contains(self::value($env, 'COMPOSE_FILE'), 'docker-compose.prod.yaml')) {
            $results[] = self::item(self::STATUS_OK, 'Compose overlay', 'docker-compose.prod.yaml is in COMPOSE_FILE');
            return;
        }

        $results[] = self::item(
            self::STATUS_WARN,
            'Compose overlay',
            'APP_URL is public, but COMPOSE_FILE does not include docker-compose.prod.yaml: Nginx is published on every '
                . 'address past the firewall and the models run on this server. Run docker compose down, add '
                . 'COMPOSE_FILE=docker-compose.yaml:docker-compose.prod.yaml to .env, then docker compose up -d',
        );
    }

    /** @param list<array{status: string, name: string, message: string}> $results */
    private static function checkAppKey(array $env, array &$results): void
    {
        $appKey = self::value($env, 'APP_KEY');
        $twitchEnabled = self::value($env, 'TWITCH_CLIENT_ID') !== '' || self::value($env, 'TWITCH_CLIENT_SECRET') !== '';

        if ($appKey === '') {
            $results[] = self::item(
                $twitchEnabled ? self::STATUS_FAIL : self::STATUS_WARN,
                'APP_KEY',
                'APP_KEY is empty (generate with: openssl rand -base64 32' . ($twitchEnabled ? '; required for Twitch bot tokens)' : ')'),
            );
            return;
        }

        try {
            new Secrets($appKey);
        } catch (RuntimeException $error) {
            $results[] = self::item(self::STATUS_FAIL, 'APP_KEY', $error->getMessage());
            return;
        }

        $results[] = self::item(self::STATUS_OK, 'APP_KEY', 'Valid base64 key (>= 32 bytes)');
    }

    /** @param list<array{status: string, name: string, message: string}> $results */
    private static function checkDiscord(array $env, array &$results): void
    {
        $clientId = self::value($env, 'DISCORD_CLIENT_ID');
        $clientSecret = self::value($env, 'DISCORD_CLIENT_SECRET');
        $botToken = self::value($env, 'DISCORD_BOT_TOKEN');

        if ($clientId === '' && $clientSecret === '') {
            $results[] = self::item(self::STATUS_WARN, 'Discord OAuth', 'DISCORD_CLIENT_ID and DISCORD_CLIENT_SECRET are empty (Discord login is off)');
        } elseif ($clientId === '' || $clientSecret === '') {
            $missing = $clientId === '' ? 'DISCORD_CLIENT_ID' : 'DISCORD_CLIENT_SECRET';
            $results[] = self::item(self::STATUS_FAIL, 'Discord OAuth', "$missing is empty while the other Discord OAuth variable is set");
        } else {
            $oauthErrors = [];

            if (preg_match(self::HEX_64_PATTERN, $clientId) === 1) {
                $oauthErrors[] = 'DISCORD_CLIENT_ID looks like Discord\'s Public Key (64 hex chars), not the numeric Application ID';
            } elseif (self::looksLikeDiscordBotToken($clientId)) {
                $oauthErrors[] = 'DISCORD_CLIENT_ID looks like a Bot Token; move it to DISCORD_BOT_TOKEN';
            } elseif (!DiscordClient::isId($clientId)) {
                $oauthErrors[] = 'DISCORD_CLIENT_ID must be a numeric Discord snowflake (17-20 digits)';
            }

            if (preg_match(self::HEX_64_PATTERN, $clientSecret) === 1) {
                $oauthErrors[] = 'DISCORD_CLIENT_SECRET looks like Discord\'s Public Key (64 hex chars), not the OAuth2 Client Secret';
            } elseif (self::looksLikeDiscordBotToken($clientSecret)) {
                $oauthErrors[] = 'DISCORD_CLIENT_SECRET looks like a Bot Token, not the OAuth2 Client Secret';
            } elseif ($clientSecret === $clientId) {
                $oauthErrors[] = 'DISCORD_CLIENT_SECRET is identical to DISCORD_CLIENT_ID';
            } elseif (preg_match('/\s/', $clientSecret) === 1) {
                $oauthErrors[] = 'DISCORD_CLIENT_SECRET contains whitespace';
            }

            $results[] = $oauthErrors === []
                ? self::item(self::STATUS_OK, 'Discord OAuth', 'Client ID and secret look valid')
                : self::item(self::STATUS_FAIL, 'Discord OAuth', implode('; ', $oauthErrors));
        }

        if ($botToken === '') {
            $results[] = self::item(self::STATUS_WARN, 'Discord Bot', 'DISCORD_BOT_TOKEN is empty (Discord bot and panel channel checks will stay off)');
            return;
        }

        if (preg_match(self::HEX_64_PATTERN, $botToken) === 1) {
            $results[] = self::item(self::STATUS_FAIL, 'Discord Bot', 'DISCORD_BOT_TOKEN looks like Discord\'s Public Key (64 hex chars), not a Bot Token');
            return;
        }

        if ($botToken === $clientId || ($clientSecret !== '' && $botToken === $clientSecret)) {
            $results[] = self::item(self::STATUS_FAIL, 'Discord Bot', 'DISCORD_BOT_TOKEN matches DISCORD_CLIENT_ID or DISCORD_CLIENT_SECRET (copy Bot > Reset Token instead)');
            return;
        }

        if (preg_match('/\s/', $botToken) === 1) {
            $results[] = self::item(self::STATUS_FAIL, 'Discord Bot', 'DISCORD_BOT_TOKEN contains whitespace');
            return;
        }

        if (!self::looksLikeDiscordBotToken($botToken)) {
            $results[] = self::item(self::STATUS_WARN, 'Discord Bot', 'DISCORD_BOT_TOKEN does not match the usual 3-part Discord token shape (xxx.yyy.zzz)');
            return;
        }

        $tokenAppId = self::discordTokenAppId($botToken);

        if ($tokenAppId !== null && DiscordClient::isId($clientId) && $tokenAppId !== $clientId) {
            $results[] = self::item(self::STATUS_WARN, 'Discord Bot', 'DISCORD_BOT_TOKEN appears to belong to a different Discord application than DISCORD_CLIENT_ID');
            return;
        }

        $results[] = self::item(self::STATUS_OK, 'Discord Bot', 'Bot token format looks valid');
    }

    /** @param list<array{status: string, name: string, message: string}> $results */
    private static function checkTwitch(array $env, array &$results): void
    {
        $clientId = self::value($env, 'TWITCH_CLIENT_ID');
        $clientSecret = self::value($env, 'TWITCH_CLIENT_SECRET');
        $botLogin = self::value($env, 'TWITCH_BOT_LOGIN');

        if ($clientId === '' && $clientSecret === '' && $botLogin === '') {
            $results[] = self::item(self::STATUS_OK, 'Twitch', 'Disabled (optional)');
            return;
        }

        if ($clientId === '' || $clientSecret === '') {
            $missing = $clientId === '' ? 'TWITCH_CLIENT_ID' : 'TWITCH_CLIENT_SECRET';
            $results[] = self::item(self::STATUS_FAIL, 'Twitch OAuth', "$missing is empty while other Twitch settings are set");
        } elseif ($clientId === $clientSecret) {
            $results[] = self::item(self::STATUS_FAIL, 'Twitch OAuth', 'TWITCH_CLIENT_SECRET is identical to TWITCH_CLIENT_ID');
        } elseif (preg_match('/\s/', $clientId . $clientSecret) === 1) {
            $results[] = self::item(self::STATUS_FAIL, 'Twitch OAuth', 'TWITCH_CLIENT_ID or TWITCH_CLIENT_SECRET contains whitespace');
        } else {
            $results[] = self::item(self::STATUS_OK, 'Twitch OAuth', 'Client ID and secret look valid');
        }

        if ($botLogin === '') {
            $results[] = self::item(self::STATUS_WARN, 'Twitch Bot', 'TWITCH_BOT_LOGIN is empty (/auth/twitch/bot cannot authorize a bot account until set)');
        } elseif (preg_match(self::TWITCH_LOGIN_PATTERN, $botLogin) !== 1) {
            $results[] = self::item(self::STATUS_FAIL, 'Twitch Bot', 'TWITCH_BOT_LOGIN must be a plain username (4-25 letters, digits or underscores), not a URL or @mention');
        } else {
            $results[] = self::item(self::STATUS_OK, 'Twitch Bot', 'Bot login format looks valid');
        }
    }

    /** @param list<array{status: string, name: string, message: string}> $results */
    private static function checkSmtp(array $env, array &$results): void
    {
        $host = self::value($env, 'SMTP_HOST');

        if ($host === '') {
            $results[] = self::item(self::STATUS_OK, 'SMTP / Email', 'Disabled (optional; set SMTP_HOST=mailpit for local Mailpit)');
            return;
        }

        if (preg_match('/[\r\n\0\s]/', $host) === 1) {
            $results[] = self::item(self::STATUS_FAIL, 'SMTP / Email', 'SMTP_HOST must be a hostname without whitespace');
            return;
        }

        $rawPort = self::value($env, 'SMTP_PORT');
        $port = $rawPort === ''
            ? SmtpClient::DEFAULT_PORT
            : filter_var($rawPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        if (!is_int($port)) {
            $results[] = self::item(self::STATUS_FAIL, 'SMTP / Email', 'SMTP_PORT must be an integer between 1 and 65535');
            return;
        }

        $from = self::value($env, 'SMTP_FROM');
        $effectiveFrom = $from === '' ? SmtpClient::DEFAULT_FROM : $from;

        if (!SmtpClient::isValidEmail($effectiveFrom)) {
            $results[] = self::item(self::STATUS_FAIL, 'SMTP / Email', 'SMTP_FROM must be a valid email address');
            return;
        }

        $rawEncryption = self::value($env, 'SMTP_ENCRYPTION');
        $encryption = $rawEncryption === '' ? 'none' : strtolower($rawEncryption);

        if (!in_array($encryption, SmtpClient::ENCRYPTIONS, true)) {
            $results[] = self::item(self::STATUS_FAIL, 'SMTP / Email', 'SMTP_ENCRYPTION must be one of: ' . implode(', ', SmtpClient::ENCRYPTIONS));
            return;
        }

        $username = self::value($env, 'SMTP_USERNAME');
        $password = self::rawValue($env, 'SMTP_PASSWORD');
        $warnings = [];

        if (($username === '') !== ($password === '')) {
            $warnings[] = 'SMTP_USERNAME and SMTP_PASSWORD should both be set (or both left empty)';
        }

        foreach (['SMTP_USERNAME', 'SMTP_PASSWORD'] as $key) {
            if (self::hasEdgeWhitespace($env, $key)) {
                $warnings[] = "$key has leading or trailing whitespace";
            }
        }

        $isLocalHost = in_array(strtolower($host), ['mailpit', 'localhost', '127.0.0.1', '::1'], true);
        $appParts = parse_url(self::value($env, 'APP_URL'));
        $appScheme = is_array($appParts) ? strtolower((string) ($appParts['scheme'] ?? '')) : '';
        $appHost = is_array($appParts) ? strtolower((string) ($appParts['host'] ?? '')) : '';
        $appIsLocal = in_array($appHost, ['localhost', '127.0.0.1', '::1'], true);

        if (strtolower($host) === 'mailpit' && ($appScheme === 'https' || ($appHost !== '' && !$appIsLocal))) {
            $warnings[] = 'SMTP_HOST is set to "mailpit" while APP_URL uses HTTPS or a non-local host; emails will be captured in Mailpit instead of delivered';
        }

        if ($encryption === 'none' && !$isLocalHost) {
            $warnings[] = 'SMTP_ENCRYPTION is "none" on a remote host; use starttls or smtps so mail and credentials stay encrypted';
        }

        if (!$isLocalHost && ($from === '' || str_ends_with(strtolower($effectiveFrom), '.example'))) {
            $warnings[] = 'SMTP_FROM uses a placeholder .example address on a remote SMTP_HOST; set a verified sender address';
        }

        if ($warnings !== []) {
            $results[] = self::item(self::STATUS_WARN, 'SMTP / Email', implode('; ', $warnings));
            return;
        }

        $results[] = self::item(self::STATUS_OK, 'SMTP / Email', sprintf('Configured (%s:%d, encryption=%s)', $host, $port, $encryption));
    }

    private static function looksLikeDiscordBotToken(string $token): bool
    {
        $parts = explode('.', $token);

        return count($parts) === 3
            && $parts[0] !== '' && $parts[1] !== '' && $parts[2] !== ''
            && preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token) === 1;
    }

    /** Extracts the Discord application/bot snowflake encoded in the first segment of a standard Discord bot token. */
    private static function discordTokenAppId(string $token): ?string
    {
        $first = explode('.', $token, 2)[0];
        $padded = strtr($first, '-_', '+/');
        $remainder = strlen($padded) % 4;

        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        return is_string($decoded) && DiscordClient::isId($decoded) ? $decoded : null;
    }

    /** @param array<string, string|false> $env */
    private static function value(array $env, string $key): string
    {
        return trim(self::rawValue($env, $key));
    }

    /** @param array<string, string|false> $env */
    private static function rawValue(array $env, string $key): string
    {
        $raw = $env[$key] ?? '';

        return is_string($raw) ? $raw : '';
    }

    /** @param array<string, string|false> $env */
    private static function hasEdgeWhitespace(array $env, string $key): bool
    {
        $raw = self::rawValue($env, $key);

        return $raw !== '' && $raw !== trim($raw);
    }

    /** @return array{status: string, name: string, message: string} */
    private static function item(string $status, string $name, string $message): array
    {
        return ['status' => $status, 'name' => $name, 'message' => $message];
    }
}
