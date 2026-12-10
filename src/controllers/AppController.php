<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config;
use App\Lang;

abstract class AppController
{
    // any moment in the past, so the browser drops the cookie
    private const EXPIRED = 1;
    // random bytes in the CSRF token of a session: enough that no other site guesses it
    private const CSRF_BYTES = 32;

    private ?Lang $lang = null;
    // why loggedInUser() ended an existing session during this request ('expired' or 'revoked'), for /login?error=
    private ?string $sessionEndedReason = null;

    protected function lang(): Lang
    {
        return $this->lang ??= Lang::fromRequest();
    }

    /**
     * Whether the visitor reaches the site over HTTPS, so its cookies can be kept off plain HTTP.
     * Behind a proxy that ends the encrypted connection PHP sees plain HTTP, so the public address in APP_URL counts too.
     */
    protected function isHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';

        return ($https !== '' && strcasecmp((string) $https, 'off') !== 0)
            || str_starts_with(strtolower(trim((string) getenv('APP_URL'))), 'https://');
    }

    protected function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_start([
            'use_strict_mode' => true,
            'cookie_httponly' => true,
            // Strict would drop the cookie when Discord sends the browser back
            'cookie_samesite' => 'Lax',
            'cookie_secure' => $this->isHttps(),
        ]);
    }

    /**
     * The platform account the session holds. Looks at the session only if the browser already has one,
     * so other visitors get no cookie.
     *
     * @return array{platform: string, id: string, name: string, avatarUrl: ?string}|null
     */
    protected function loggedInUser(): ?array
    {
        if (!isset($_COOKIE[session_name()])) {
            return null;
        }

        $this->startSession();
        $user = $_SESSION['user'] ?? null;

        $isValid = is_array($user)
            && is_string($user['platform'] ?? null)
            && is_string($user['id'] ?? null)
            && is_string($user['name'] ?? null);

        if (!$isValid) {
            return null;
        }

        // ended here, since PHP's garbage collector removes old sessions only now and then;
        // a login that holds a platform's token also ends when the token does
        $lastActivity = $_SESSION['lastActivity'] ?? null;
        $expiresAt = $_SESSION['expiresAt'] ?? null;
        $isIdle = is_int($lastActivity) && $lastActivity < time() - (int) ini_get('session.gc_maxlifetime');

        if ($isIdle || (is_int($expiresAt) && $expiresAt <= time())) {
            $reason = $_SESSION['sessionEndedReason'] ?? null;
            $this->sessionEndedReason = $reason === 'revoked' ? 'revoked' : 'expired';
            $this->endSession();

            return null;
        }

        $_SESSION['lastActivity'] = time();

        return [
            'platform' => $user['platform'],
            'id' => $user['id'],
            'name' => $user['name'],
            // a session from before profile pictures has none
            'avatarUrl' => is_string($user['avatarUrl'] ?? null) ? $user['avatarUrl'] : null,
        ];
    }

    /**
     * The logged-in user; anyone else is sent to the login page (with ?error=expired or ?error=revoked when an
     * existing session ended rather than a first-time visit).
     *
     * @return array{platform: string, id: string, name: string, avatarUrl: ?string}
     */
    protected function requireLogin(): array
    {
        $user = $this->loggedInUser();

        if ($user === null) {
            $this->redirect($this->sessionEndedReason !== null ? '/login?error=' . $this->sessionEndedReason : '/login');
        }

        return $user;
    }

    /** Whether a form came from this site. Every change sent by POST is checked with it. */
    protected function isSameOriginRequest(): bool
    {
        $fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;

        if ($fetchSite !== null) {
            return $fetchSite === 'same-origin';
        }

        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        $expected = $this->expectedOrigin();

        // refuse a request with neither Sec-Fetch-Site nor a matching Origin (including "Origin: null")
        return is_string($origin) && $expected !== null && strtolower($origin) === $expected;
    }

    /**
     * Whether a link click came from this site, for a GET step that cannot be a POST form (such as one that redirects
     * to another site's consent screen under form-action 'self'). Trusts Sec-Fetch-Site when present, and falls back
     * to a same-origin Referer for older browsers or proxies that strip Sec-Fetch-Site.
     */
    protected function isSameOriginNavigation(): bool
    {
        $fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;

        if ($fetchSite !== null) {
            return $fetchSite === 'same-origin';
        }

        $referer = $_SERVER['HTTP_REFERER'] ?? null;
        $expected = $this->expectedOrigin();

        return is_string($referer) && $expected !== null && $this->urlOrigin($referer) === $expected;
    }

    /**
     * The active session's CSRF token, created once per login. Call only when a session is already active,
     * so public pages never set a session cookie for visitors who are not logged in.
     */
    protected function csrfToken(): string
    {
        if (!is_string($_SESSION['csrf'] ?? null) || $_SESSION['csrf'] === '') {
            $_SESSION['csrf'] = bin2hex(random_bytes(self::CSRF_BYTES));
        }

        return $_SESSION['csrf'];
    }

    /**
     * Whether the request carries the active session's CSRF token, either in the "csrf" form field
     * or in the X-CSRF-Token header (for JSON requests sent by Fetch).
     */
    protected function hasValidCsrfToken(?string $token = null): bool
    {
        $expected = $_SESSION['csrf'] ?? null;
        $provided = $token ?? ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);

        return is_string($expected) && $expected !== ''
            && is_string($provided) && $provided !== ''
            && hash_equals($expected, $provided);
    }

    /**
     * The scheme, host and non-default port of this site, as a browser writes it in Origin.
     * Prefers APP_URL so a forged Host header cannot match an attacker's Origin.
     */
    private function expectedOrigin(): ?string
    {
        $appUrl = trim((string) getenv('APP_URL'));

        if ($appUrl !== '') {
            $origin = $this->urlOrigin($appUrl);

            if ($origin !== null) {
                return $origin;
            }
        }

        $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));

        return $host === '' ? null : ($this->isHttps() ? 'https://' : 'http://') . $host;
    }

    /** The scheme, host and non-default port of an http(s) URL without credentials, or null when it is not one. */
    private function urlOrigin(string $url): ?string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $port = $parts['port'] ?? null;
        $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);

        return $scheme . '://' . $host . ($port !== null && !$isDefaultPort ? ':' . $port : '');
    }

    protected function endSession(): void
    {
        $this->startSession();
        $_SESSION = [];

        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => self::EXPIRED,
            'path' => $cookie['path'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'],
        ]);

        session_destroy();
    }

    /** Answers a request sent by the page's script; an error answer has its text in "error". */
    protected function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function notFound(): void
    {
        http_response_code(404);
        $this->render('errors/not-found', [
            'pageTitle' => $this->lang()->text('notfound.title'),
        ]);
    }

    /** For a logged-in visitor asking for something that belongs to a server they are not managing now. */
    public function forbidden(): void
    {
        http_response_code(403);
        $this->render('errors/forbidden', [
            'pageTitle' => $this->lang()->text('forbidden.title'),
        ]);
    }

    protected function redirect(string $location): never
    {
        header('Location: ' . $location, true, 303);
        exit;
    }

    /** Shows $text, a key of config/lang, once on the next page of the panel: as an error, or as a confirmation. */
    protected function notice(string $text, bool $isError = false): void
    {
        $_SESSION['notice'] = ['text' => $text, 'isError' => $isError];
    }

    protected function render(string $template, array $variables = []): void
    {
        $viewsPath = dirname(__DIR__, 2) . '/public/views';
        $templatePath = $viewsPath . '/' . $template . '.html.php';
        $layoutPath = $viewsPath . '/layout.html.php';

        if (!is_file($templatePath)) {
            throw new \RuntimeException('View not found: ' . $template);
        }

        // what every view has: $t for a text in the page's language and $e for any other value, both safe in HTML,
        // and $app with the settings of the app, such as the address of its repository
        $lang = $this->lang();
        $t = $lang->html(...);
        $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        // only when a session is active or was already closed after reading it, so public pages never set a session cookie
        $csrfToken = session_status() === PHP_SESSION_ACTIVE
            ? $this->csrfToken()
            : (is_string($_SESSION['csrf'] ?? null) ? $_SESSION['csrf'] : '');
        $app = Config::load('app');
        $currentPath = $_SERVER['REQUEST_URI'];

        extract($variables, EXTR_SKIP);

        ob_start();
        require $templatePath;
        $content = (string) ob_get_clean();

        require $layoutPath;
    }
}