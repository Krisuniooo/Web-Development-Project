<?php

declare(strict_types=1);

namespace Tests;

use App\SettingsCheck;

/** Tests for .env configuration validation and swapped-value detection in SettingsCheck. */
final class SettingsCheckTest extends TestCase
{
    public function testValidConfigurationPassesWithNoFailuresOrWarnings(): void
    {
        $results = SettingsCheck::check($this->validEnv());

        foreach ($results as $item) {
            $this->assertSame(SettingsCheck::STATUS_OK, $item['status']);
        }
    }

    public function testDatabaseDetectsMissingVarsMismatchesAndPlaceholderPassword(): void
    {
        $missing = $this->validEnv(['DB_HOST' => '']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($missing, 'Database env')['status']);

        $badPort = $this->validEnv(['DB_PORT' => '99999']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($badPort, 'Database env')['status']);

        $mismatch = $this->validEnv(['POSTGRES_PASSWORD' => 'different']);
        $item = $this->find($mismatch, 'Database env');
        $this->assertSame(SettingsCheck::STATUS_FAIL, $item['status']);
        $this->assertSame(true, str_contains($item['message'], 'POSTGRES_PASSWORD != DB_PASSWORD'));

        $placeholder = $this->validEnv(['DB_PASSWORD' => 'change-me', 'POSTGRES_PASSWORD' => 'change-me']);
        $this->assertSame(SettingsCheck::STATUS_WARN, $this->find($placeholder, 'Database env')['status']);
    }

    public function testAppUrlRejectsTrailingSlashAndWarnsOnPlainHttpProduction(): void
    {
        $trailing = $this->validEnv(['APP_URL' => 'http://localhost:8080/']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($trailing, 'APP_URL')['status']);

        $badScheme = $this->validEnv(['APP_URL' => 'ftp://example.com']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($badScheme, 'APP_URL')['status']);

        $plainProd = $this->validEnv(['APP_URL' => 'http://chatwarden.example.com']);
        $this->assertSame(SettingsCheck::STATUS_WARN, $this->find($plainProd, 'APP_URL')['status']);

        $httpsProd = $this->validEnv(['APP_URL' => 'https://chatwarden.example.com']);
        $this->assertSame(SettingsCheck::STATUS_OK, $this->find($httpsProd, 'APP_URL')['status']);

        // Subpaths and embedded userinfo credentials are rejected
        $subpath = $this->validEnv(['APP_URL' => 'https://chatwarden.example.com/app']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($subpath, 'APP_URL')['status']);

        $withCreds = $this->validEnv(['APP_URL' => 'https://user:pass@chatwarden.example.com']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($withCreds, 'APP_URL')['status']);
    }

    public function testPublicAppUrlWithoutProductionOverlayWarns(): void
    {
        $withoutOverlay = $this->validEnv(['APP_URL' => 'https://chatwarden.example.com']);
        $item = $this->find($withoutOverlay, 'Compose overlay');
        $this->assertSame(SettingsCheck::STATUS_WARN, $item['status']);
        $this->assertSame(true, str_contains($item['message'], 'COMPOSE_FILE=docker-compose.yaml:docker-compose.prod.yaml'));

        $withOverlay = $this->validEnv([
            'APP_URL' => 'https://chatwarden.example.com',
            'COMPOSE_FILE' => 'docker-compose.yaml:docker-compose.prod.yaml',
        ]);
        $this->assertSame(SettingsCheck::STATUS_OK, $this->find($withOverlay, 'Compose overlay')['status']);

        // the local stack runs without the overlay, so it gets no line at all
        $local = array_filter(
            SettingsCheck::check($this->validEnv()),
            static fn (array $item): bool => $item['name'] === 'Compose overlay',
        );
        $this->assertSame([], $local);
    }

    public function testDiscordDetectsPublicKeySwapsMismatchedAppIdAndNeverLeaksSecrets(): void
    {
        $publicKey = str_repeat('ab', 32); // 64 hex chars
        $otherAppToken = base64_encode('999999999999999999') . '.GhIjKl.secretPart1234567890';

        // Public Key pasted into DISCORD_CLIENT_SECRET
        $pubInSecret = $this->validEnv(['DISCORD_CLIENT_SECRET' => $publicKey]);
        $item = $this->find($pubInSecret, 'Discord OAuth');
        $this->assertSame(SettingsCheck::STATUS_FAIL, $item['status']);
        $this->assertSame(true, str_contains($item['message'], 'Public Key'));
        $this->assertSame(false, str_contains($item['message'], $publicKey));

        // Bot token pasted into DISCORD_CLIENT_SECRET
        $tokenInSecret = $this->validEnv(['DISCORD_CLIENT_SECRET' => $otherAppToken]);
        $item = $this->find($tokenInSecret, 'Discord OAuth');
        $this->assertSame(SettingsCheck::STATUS_FAIL, $item['status']);
        $this->assertSame(true, str_contains($item['message'], 'Bot Token'));
        $this->assertSame(false, str_contains($item['message'], $otherAppToken));

        // Bot token belonging to another Discord application warns without exposing token text
        $wrongApp = $this->validEnv(['DISCORD_BOT_TOKEN' => $otherAppToken]);
        $item = $this->find($wrongApp, 'Discord Bot');
        $this->assertSame(SettingsCheck::STATUS_WARN, $item['status']);
        $this->assertSame(true, str_contains($item['message'], 'different Discord application'));
        $this->assertSame(false, str_contains($item['message'], $otherAppToken));
    }

    public function testTwitchRequiresAppKeyAndValidatesBotLogin(): void
    {
        // Twitch enabled without APP_KEY is a failure
        $noKey = $this->validEnv([
            'APP_KEY' => '',
            'TWITCH_CLIENT_ID' => 'tw-client-id',
            'TWITCH_CLIENT_SECRET' => 'tw-client-secret',
            'TWITCH_BOT_LOGIN' => 'chatwarden_bot',
        ]);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($noKey, 'APP_KEY')['status']);

        // URL or @mention in TWITCH_BOT_LOGIN fails cleanly
        $badLogin = $this->validEnv([
            'TWITCH_CLIENT_ID' => 'tw-client-id',
            'TWITCH_CLIENT_SECRET' => 'tw-client-secret',
            'TWITCH_BOT_LOGIN' => 'https://twitch.tv/chatwarden_bot',
        ]);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($badLogin, 'Twitch Bot')['status']);

        $validTwitch = $this->validEnv([
            'TWITCH_CLIENT_ID' => 'tw-client-id',
            'TWITCH_CLIENT_SECRET' => 'tw-client-secret',
            'TWITCH_BOT_LOGIN' => 'chatwarden_bot',
        ]);
        $this->assertSame(SettingsCheck::STATUS_OK, $this->find($validTwitch, 'Twitch OAuth')['status']);
        $this->assertSame(SettingsCheck::STATUS_OK, $this->find($validTwitch, 'Twitch Bot')['status']);
    }

    public function testSmtpValidatesOptionalConfigAndNeverLeaksPassword(): void
    {
        // Disabled by default when SMTP_HOST is empty
        $disabled = $this->find($this->validEnv(['SMTP_HOST' => '']), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_OK, $disabled['status']);
        $this->assertSame(true, str_contains($disabled['message'], 'Disabled'));

        // Local Mailpit config passes cleanly on http://localhost
        $mailpit = $this->find($this->validEnv([
            'SMTP_HOST' => 'mailpit',
            'SMTP_PORT' => '1025',
            'SMTP_FROM' => 'noreply@chatwarden.example',
            'SMTP_ENCRYPTION' => 'none',
        ]), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_OK, $mailpit['status']);

        // Mailpit with HTTPS or a production domain warns so emails are not silently trapped
        $mailpitHttps = $this->find($this->validEnv([
            'APP_URL' => 'https://chatwarden.example.com',
            'SMTP_HOST' => 'mailpit',
            'SMTP_PORT' => '1025',
            'SMTP_FROM' => 'noreply@chatwarden.example',
            'SMTP_ENCRYPTION' => 'none',
        ]), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_WARN, $mailpitHttps['status']);
        $this->assertSame(true, str_contains($mailpitHttps['message'], 'mailpit'));

        $mailpitHttpsLocal = $this->find($this->validEnv([
            'APP_URL' => 'https://localhost:8443',
            'SMTP_HOST' => 'mailpit',
            'SMTP_PORT' => '1025',
            'SMTP_FROM' => 'noreply@chatwarden.example',
            'SMTP_ENCRYPTION' => 'none',
        ]), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_WARN, $mailpitHttpsLocal['status']);

        // Bad port, sender email, and encryption mode fail
        $badPort = $this->validEnv(['SMTP_HOST' => 'mailpit', 'SMTP_PORT' => '99999']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($badPort, 'SMTP / Email')['status']);

        $badFrom = $this->validEnv(['SMTP_HOST' => 'mailpit', 'SMTP_FROM' => 'chatwarden@localhost']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($badFrom, 'SMTP / Email')['status']);

        $badEnc = $this->validEnv(['SMTP_HOST' => 'mailpit', 'SMTP_ENCRYPTION' => 'rot13']);
        $this->assertSame(SettingsCheck::STATUS_FAIL, $this->find($badEnc, 'SMTP / Email')['status']);

        // Half-configured credentials or plaintext auth to a remote host warn without leaking password
        $secret = 'super-secret-smtp-pass-999';
        $halfAuth = $this->find($this->validEnv([
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_PORT' => '587',
            'SMTP_PASSWORD' => $secret,
            'SMTP_ENCRYPTION' => 'starttls',
        ]), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_WARN, $halfAuth['status']);
        $this->assertSame(false, str_contains($halfAuth['message'], $secret));

        $plainRemote = $this->find($this->validEnv([
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_PORT' => '587',
            'SMTP_USERNAME' => 'mailer',
            'SMTP_PASSWORD' => $secret,
            'SMTP_ENCRYPTION' => 'none',
        ]), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_WARN, $plainRemote['status']);
        $this->assertSame(false, str_contains($plainRemote['message'], $secret));

        // Remote SMTP with encryption=none warns even without credentials, and warns on .example SMTP_FROM
        $plainNoAuth = $this->find($this->validEnv([
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_PORT' => '25',
            'SMTP_FROM' => 'noreply@chatwarden.example',
            'SMTP_ENCRYPTION' => 'none',
        ]), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_WARN, $plainNoAuth['status']);
        $this->assertSame(true, str_contains($plainNoAuth['message'], 'encryption') || str_contains($plainNoAuth['message'], 'SMTP_ENCRYPTION'));
        $this->assertSame(true, str_contains($plainNoAuth['message'], '.example'));

        // Half-set credentials must not mask mailpit-on-HTTPS or trailing whitespace warnings
        $maskedCheck = $this->find($this->validEnv([
            'APP_URL' => 'https://chatwarden.example.com',
            'SMTP_HOST' => 'mailpit',
            'SMTP_USERNAME' => 'only-user',
            'SMTP_PASSWORD' => '',
        ]), 'SMTP / Email');
        $this->assertSame(SettingsCheck::STATUS_WARN, $maskedCheck['status']);
        $this->assertSame(true, str_contains($maskedCheck['message'], 'mailpit'));

        // Trailing whitespace in database or SMTP credentials is caught without leaking the secret
        $wsDb = $this->find($this->validEnv([
            'DB_PASSWORD' => 'strong-secret-password ',
            'POSTGRES_PASSWORD' => 'strong-secret-password ',
        ]), 'Database env');
        $this->assertSame(SettingsCheck::STATUS_WARN, $wsDb['status']);
        $this->assertSame(true, str_contains($wsDb['message'], 'whitespace'));
        $this->assertSame(false, str_contains($wsDb['message'], 'strong-secret-password'));
    }

    /** @return array<string, string> */
    private function validEnv(array $overrides = []): array
    {
        $appId = '123456789012345678';

        return array_merge([
            'POSTGRES_DB' => 'app',
            'POSTGRES_USER' => 'app',
            'POSTGRES_PASSWORD' => 'strong-secret-password',
            'DB_HOST' => 'db',
            'DB_PORT' => '5432',
            'DB_NAME' => 'app',
            'DB_USERNAME' => 'app',
            'DB_PASSWORD' => 'strong-secret-password',
            'APP_URL' => 'http://localhost:8080',
            'APP_KEY' => base64_encode(str_repeat('k', 32)),
            'DISCORD_CLIENT_ID' => $appId,
            'DISCORD_CLIENT_SECRET' => 'discord-oauth-secret-value',
            'DISCORD_BOT_TOKEN' => base64_encode($appId) . '.AbCdEf.xyz1234567890',
            'TWITCH_CLIENT_ID' => '',
            'TWITCH_CLIENT_SECRET' => '',
            'TWITCH_BOT_LOGIN' => '',
        ], $overrides);
    }

    /**
     * @param array<string, string> $env
     * @return array{status: string, name: string, message: string}
     */
    private function find(array $env, string $name): array
    {
        foreach (SettingsCheck::check($env) as $item) {
            if ($item['name'] === $name) {
                return $item;
            }
        }

        $this->fail("No check named '$name' returned");
    }
}
