<?php

declare(strict_types=1);

namespace Tests;

use App\Controller\AppController;

/** What every controller inherits: the origin check that guards every form sent by POST, and when cookies are kept off plain HTTP. */
final class AppControllerTest extends TestCase
{
    public function testFormFromThisSiteIsAccepted(): void
    {
        $this->assertSame(true, self::isSameOrigin(['HTTP_SEC_FETCH_SITE' => 'same-origin']));
    }

    public function testFormFromAnotherSiteIsRefusedEvenWithAMatchingOrigin(): void
    {
        $this->assertSame(false, self::isSameOrigin(['HTTP_SEC_FETCH_SITE' => 'cross-site']));
        $this->assertSame(false, self::isSameOrigin(['HTTP_SEC_FETCH_SITE' => 'same-site']));
        $this->assertSame(false, self::isSameOrigin([
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
            'HTTP_ORIGIN' => 'https://chatwarden.example',
            'HTTP_HOST' => 'chatwarden.example',
        ]));
    }

    public function testWithoutSecFetchSiteTheOriginMustMatchAppUrlIncludingScheme(): void
    {
        $appUrl = 'https://chatwarden.example';

        $this->assertSame(true, self::isSameOrigin(['HTTP_ORIGIN' => 'https://chatwarden.example'], $appUrl));
        $this->assertSame(true, self::isSameOrigin(['HTTP_ORIGIN' => 'https://chatwarden.example'], 'https://chatwarden.example:443/app'));
        $this->assertSame(true, self::isSameOrigin(['HTTP_ORIGIN' => 'http://localhost:8080'], 'http://localhost:8080'));
        // plain HTTP must not match an HTTPS site, and a forged Host header must not override APP_URL
        $this->assertSame(false, self::isSameOrigin(['HTTP_ORIGIN' => 'http://chatwarden.example'], $appUrl));
        $this->assertSame(false, self::isSameOrigin(['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_HOST' => 'evil.example'], $appUrl));
        $this->assertSame(false, self::isSameOrigin(['HTTP_ORIGIN' => 'https://chatwarden.example.evil.example'], $appUrl));
        $this->assertSame(false, self::isSameOrigin(['HTTP_ORIGIN' => 'https://chatwarden.example:8443'], $appUrl));
        $this->assertSame(false, self::isSameOrigin(['HTTP_ORIGIN' => 'null'], $appUrl));
    }

    public function testWithoutAppUrlTheOriginMustMatchHostAndScheme(): void
    {
        $this->assertSame(true, self::isSameOrigin(['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://chatwarden.example', 'HTTP_HOST' => 'chatwarden.example'], ''));
        $this->assertSame(false, self::isSameOrigin(['HTTPS' => 'on', 'HTTP_ORIGIN' => 'http://chatwarden.example', 'HTTP_HOST' => 'chatwarden.example'], ''));
        $this->assertSame(true, self::isSameOrigin(['HTTP_ORIGIN' => 'http://localhost:8080', 'HTTP_HOST' => 'localhost:8080'], ''));
        $this->assertSame(false, self::isSameOrigin(['HTTP_ORIGIN' => 'https://localhost:8080', 'HTTP_HOST' => 'localhost:8080'], ''));
    }

    public function testRequestWithNeitherHeaderIsRefused(): void
    {
        $this->assertSame(false, self::isSameOrigin([], 'https://chatwarden.example'));
        $this->assertSame(false, self::isSameOrigin(['HTTP_HOST' => 'chatwarden.example'], ''));
    }

    public function testNavigationAcceptsSameOriginSecFetchSiteOrRefererFallback(): void
    {
        $appUrl = 'https://chatwarden.example';

        $this->assertSame(true, self::isSameOriginNavigation(['HTTP_SEC_FETCH_SITE' => 'same-origin'], $appUrl));
        $this->assertSame(true, self::isSameOriginNavigation(['HTTP_REFERER' => 'https://chatwarden.example/app/servers'], $appUrl));
        $this->assertSame(true, self::isSameOriginNavigation(['HTTP_REFERER' => 'https://chatwarden.example:443/app/servers'], $appUrl));
        $this->assertSame(true, self::isSameOriginNavigation(['HTTP_REFERER' => 'http://localhost:8080/app/servers'], 'http://localhost:8080'));
    }

    public function testNavigationRefusesCrossSiteOrMismatchedReferer(): void
    {
        $appUrl = 'https://chatwarden.example';

        $this->assertSame(false, self::isSameOriginNavigation(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_REFERER' => 'https://chatwarden.example/app/servers'], $appUrl));
        $this->assertSame(false, self::isSameOriginNavigation(['HTTP_SEC_FETCH_SITE' => 'none', 'HTTP_REFERER' => 'https://chatwarden.example/app/servers'], $appUrl));
        $this->assertSame(false, self::isSameOriginNavigation(['HTTP_REFERER' => 'http://chatwarden.example/app/servers'], $appUrl));
        $this->assertSame(false, self::isSameOriginNavigation(['HTTP_REFERER' => 'https://chatwarden.example.evil.example/app/servers'], $appUrl));
        $this->assertSame(false, self::isSameOriginNavigation(['HTTP_REFERER' => 'https://evil.example@chatwarden.example/app/servers'], $appUrl));
        $this->assertSame(false, self::isSameOriginNavigation(['HTTP_REFERER' => 'https://chatwarden.example:8443/app/servers'], $appUrl));
        $this->assertSame(false, self::isSameOriginNavigation([], $appUrl));
    }

    public function testRequestOverHttpsKeepsCookiesOffPlainHttp(): void
    {
        $this->assertSame(true, self::isHttps(['HTTPS' => 'on'], 'http://localhost:8080'));
    }

    public function testHttpsOffHeaderStillCountsAsPlainHttp(): void
    {
        $this->assertSame(false, self::isHttps(['HTTPS' => 'off'], 'http://localhost:8080'));
        $this->assertSame(false, self::isHttps(['HTTPS' => 'OFF'], 'http://localhost:8080'));
        $this->assertSame(true, self::isHttps(['HTTPS' => 'off'], 'https://chatwarden.example'));
    }

    public function testHttpsAddressBehindAProxyKeepsCookiesOffPlainHttp(): void
    {
        // the proxy ends the encrypted connection, so PHP itself sees plain HTTP
        $this->assertSame(true, self::isHttps([], 'https://chatwarden.example'));
    }

    public function testPlainHttpSiteStillGetsItsCookies(): void
    {
        $this->assertSame(false, self::isHttps([], 'http://localhost:8080'));
        $this->assertSame(false, self::isHttps([], ''));
    }

    public function testCsrfTokenIsRandomAndStableWithinASession(): void
    {
        self::withCsrfContext([], [], [], function (): void {
            $controller = new ExposedController();
            $first = $controller->csrf();

            $this->assertSame(1, preg_match('/^[0-9a-f]{64}\z/', $first));
            $this->assertSame($first, $controller->csrf());

            $_SESSION = [];
            $second = $controller->csrf();

            $this->assertSame(1, preg_match('/^[0-9a-f]{64}\z/', $second));
            $this->assertSame(true, $first !== $second);
        });
    }

    public function testValidCsrfTokenIsAcceptedFromFormOrHeader(): void
    {
        $token = str_repeat('a', 64);

        self::withCsrfContext(['csrf' => $token], ['csrf' => $token], [], function (): void {
            $this->assertSame(true, (new ExposedController())->validCsrf());
        });

        self::withCsrfContext(['csrf' => $token], [], ['HTTP_X_CSRF_TOKEN' => $token], function (): void {
            $this->assertSame(true, (new ExposedController())->validCsrf());
        });
    }

    public function testMissingWrongOrNonStringCsrfTokenIsRefused(): void
    {
        $token = str_repeat('a', 64);
        $wrong = str_repeat('b', 64);

        // missing in both form and header
        self::withCsrfContext(['csrf' => $token], [], [], function (): void {
            $this->assertSame(false, (new ExposedController())->validCsrf());
        });

        // wrong token in form and in header
        self::withCsrfContext(['csrf' => $token], ['csrf' => $wrong], [], function (): void {
            $this->assertSame(false, (new ExposedController())->validCsrf());
        });
        self::withCsrfContext(['csrf' => $token], [], ['HTTP_X_CSRF_TOKEN' => $wrong], function (): void {
            $this->assertSame(false, (new ExposedController())->validCsrf());
        });

        // non-string form payload such as csrf[]=...
        self::withCsrfContext(['csrf' => $token], ['csrf' => [$token]], [], function (): void {
            $this->assertSame(false, (new ExposedController())->validCsrf());
        });

        // empty session must never match an empty token
        self::withCsrfContext([], ['csrf' => ''], [], function (): void {
            $this->assertSame(false, (new ExposedController())->validCsrf());
        });
    }

    private static function isSameOrigin(array $headers, string $appUrl = 'https://chatwarden.example'): bool
    {
        return self::withAppUrl(
            $appUrl,
            fn(): bool => self::withServer(
                ['HTTP_SEC_FETCH_SITE', 'HTTP_ORIGIN', 'HTTP_HOST', 'HTTPS'],
                $headers,
                fn(): bool => (new ExposedController())->sameOrigin(),
            ),
        );
    }

    private static function isSameOriginNavigation(array $headers, string $appUrl = 'https://chatwarden.example'): bool
    {
        return self::withAppUrl(
            $appUrl,
            fn(): bool => self::withServer(
                ['HTTP_SEC_FETCH_SITE', 'HTTP_REFERER', 'HTTP_HOST', 'HTTPS'],
                $headers,
                fn(): bool => (new ExposedController())->sameOriginNavigation(),
            ),
        );
    }

    /** Runs the check with this APP_URL, then puts the real one back. */
    private static function isHttps(array $server, string $appUrl): bool
    {
        return self::withAppUrl(
            $appUrl,
            fn(): bool => self::withServer(['HTTPS'], $server, fn(): bool => (new ExposedController())->https()),
        );
    }

    private static function withAppUrl(string $appUrl, callable $check): bool
    {
        $saved = getenv('APP_URL');
        putenv('APP_URL=' . $appUrl);

        try {
            return $check();
        } finally {
            putenv($saved === false ? 'APP_URL' : 'APP_URL=' . $saved);
        }
    }

    /** Runs the check with only these values under the keys, leaving $_SERVER as it was. */
    private static function withServer(array $keys, array $values, callable $check): bool
    {
        $saved = array_intersect_key($_SERVER, array_flip($keys));

        try {
            foreach ($keys as $key) {
                unset($_SERVER[$key]);
            }

            foreach ($values as $key => $value) {
                $_SERVER[$key] = $value;
            }

            return $check();
        } finally {
            foreach ($keys as $key) {
                unset($_SERVER[$key]);
            }

            foreach ($saved as $key => $value) {
                $_SERVER[$key] = $value;
            }
        }
    }

    /** Runs a CSRF check with controlled $_SESSION, $_POST and header values, restoring all three afterwards. */
    private static function withCsrfContext(array $session, array $post, array $server, callable $check): void
    {
        $hadSession = isset($_SESSION);
        $savedSession = $hadSession ? $_SESSION : null;
        $savedPost = $_POST;

        $_SESSION = $session;
        $_POST = $post;

        try {
            self::withServer(['HTTP_X_CSRF_TOKEN'], $server, static function () use ($check): bool {
                $check();

                return true;
            });
        } finally {
            $_POST = $savedPost;

            if ($hadSession) {
                $_SESSION = $savedSession;
            } else {
                unset($_SESSION);
            }
        }
    }
}

/** Opens the protected checks to the tests. */
final class ExposedController extends AppController
{
    public function sameOrigin(): bool
    {
        return $this->isSameOriginRequest();
    }

    public function sameOriginNavigation(): bool
    {
        return $this->isSameOriginNavigation();
    }

    public function https(): bool
    {
        return $this->isHttps();
    }

    public function csrf(): string
    {
        return $this->csrfToken();
    }

    public function validCsrf(): bool
    {
        return $this->hasValidCsrfToken();
    }
}
