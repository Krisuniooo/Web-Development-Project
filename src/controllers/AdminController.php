<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config;
use App\Database;
use App\Log;
use App\Model\BugReport;
use App\Repository\AdminUserRepository;
use App\Repository\BugReportRepository;
use App\Repository\RateLimitRepository;
use App\Service\AdminAuth;
use App\Service\ImageUpload;
use PDO;
use RuntimeException;

/**
 * Standalone /admin console completely separate from Discord/Twitch OAuth.
 * Authenticates staff against PostgreSQL admin_users (Argon2id/bcrypt + password_needs_rehash)
 * and shows only two views: submitted bug reports and wrong-decision moderation logs.
 */
final class AdminController extends AppController
{
    private const ADMIN_URL = '/admin';
    private const LOGIN_URL = '/admin/login';
    // failed logins allowed in LOGIN_WINDOW_SECONDS for one username from one IP, and for one IP across all usernames
    private const MAX_LOGIN_ATTEMPTS = 5;
    private const MAX_LOGIN_ATTEMPTS_PER_IP = 10;
    private const LOGIN_WINDOW_SECONDS = 60;
    private const USER_IP_BUCKET = 'admin_login:user_ip:';
    private const IP_BUCKET = 'admin_login:ip:';
    private const MAX_SESSION_SECONDS = 12 * 3600;
    private const LIST_LIMIT = 100;

    private ?PDO $pdo = null;
    /** @var array{id: int, username: string, fingerprint: string, startedAt: int}|null */
    private ?array $verifiedAdmin = null;
    private bool $adminChecked = false;

    public function loginForm(): void
    {
        if ($this->loggedInAdmin() !== null) {
            $this->redirect(self::ADMIN_URL);
        }

        header('Cache-Control: no-store');

        // the login form is sent by POST too, so it needs a CSRF token before anyone is logged in
        $this->startSession();
        $this->csrfToken();

        $error = $_SESSION['adminLoginError'] ?? null;
        unset($_SESSION['adminLoginError']);

        $this->render('admin/login', [
            'pageTitle' => $this->lang()->text('admin.login.title'),
            'loginError' => is_string($error) ? $error : null,
        ]);
    }

    public function login(): void
    {
        if (!$this->isSameOriginRequest()) {
            http_response_code(403);
            exit;
        }

        $this->startSession();

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            exit;
        }

        $username = AdminAuth::normalizeUsername((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $clientIp = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '';
        $rateLimitBuckets = self::loginRateLimitBuckets($username, $clientIp);

        try {
            $pdo = $this->database();
            $rateLimits = new RateLimitRepository($pdo);

            if ($this->isLoginRateLimited($rateLimits, $rateLimitBuckets)) {
                Log::audit(self::refusedLoginLogLine($username, $clientIp, isRateLimited: true));
                $_SESSION['adminLoginError'] = 'admin.login.rate_limit';
                $this->redirect(self::LOGIN_URL);
            }

            $repo = new AdminUserRepository($pdo);
            $account = $username !== '' ? $repo->findByUsername($username) : null;
        } catch (RuntimeException $exception) {
            Log::error('Admin login failed', $exception);
            $_SESSION['adminLoginError'] = 'admin.login.failed';
            $this->redirect(self::LOGIN_URL);
        }

        // always run verifyPassword (even on unknown username) so response time does not leak account existence
        if (!AdminAuth::verifyPassword($password, $account?->getPasswordHash()) || $account === null) {
            $this->recordFailedLogin($rateLimits, $rateLimitBuckets);
            Log::audit(self::refusedLoginLogLine($username, $clientIp, isRateLimited: false));
            $_SESSION['adminLoginError'] = 'admin.login.invalid';
            $this->redirect(self::LOGIN_URL);
        }

        // the typos before this login no longer count for this username and IP; the IP's own count stays
        try {
            foreach (array_keys($rateLimitBuckets) as $bucket) {
                if (str_starts_with($bucket, self::USER_IP_BUCKET)) {
                    $rateLimits->clearBucket($bucket);
                }
            }
        } catch (RuntimeException) {
        }

        $effectiveHash = $account->getPasswordHash();

        // transparently upgrade older hashes (e.g. bcrypt -> Argon2id or higher cost) on login
        if (AdminAuth::needsRehash($effectiveHash)) {
            $upgraded = AdminAuth::hashPassword($password);

            try {
                $repo->updatePasswordHash($account->getId(), $upgraded);
                $effectiveHash = $upgraded;
            } catch (RuntimeException $exception) {
                Log::error('Could not upgrade admin password hash', $exception);
            }
        }

        $now = time();

        // a new session ID, so one planted in the browser before the login is worthless,
        // and nothing of a panel login in the same browser carries over into the console
        session_regenerate_id(true);
        $_SESSION = [
            'admin' => [
                'id' => $account->getId(),
                'username' => $account->getUsername(),
                'fingerprint' => AdminAuth::sessionFingerprint($effectiveHash),
                'startedAt' => $now,
            ],
            'lastActivity' => $now,
        ];
        $this->csrfToken();

        $this->redirect(self::ADMIN_URL);
    }

    public function logout(): void
    {
        if (!$this->isSameOriginRequest()) {
            http_response_code(403);
            return;
        }

        if (isset($_COOKIE[session_name()])) {
            $this->startSession();

            if (!$this->hasValidCsrfToken()) {
                http_response_code(403);
                return;
            }

            $this->endSession();
        }

        $this->redirect(self::LOGIN_URL);
    }

    /** Two-tab admin console: bug reports (bug_report_overview) and flagged wrong decisions (wrong_decision_events). */
    public function dashboard(): void
    {
        $admin = $this->requireAdmin();
        header('Cache-Control: no-store');

        $tab = ($_GET['tab'] ?? 'bugs') === 'flagged' ? 'flagged' : 'bugs';

        $rawStatus = $_GET['status'] ?? null;
        $statusFilter = is_string($rawStatus) && in_array($rawStatus, BugReport::STATUSES, true) ? $rawStatus : null;

        $categories = array_keys(Config::load('channel-defaults')['rules']);
        $rawCategory = $_GET['category'] ?? null;
        $categoryFilter = is_string($rawCategory) && in_array($rawCategory, $categories, true) ? $rawCategory : null;

        $confirmDelete = filter_var($_GET['confirm_delete'] ?? null, FILTER_VALIDATE_INT);
        $confirmDeleteId = is_int($confirmDelete) && $confirmDelete > 0 ? $confirmDelete : null;

        $bugReports = null;
        $flaggedEvents = null;
        $bugCounts = ['all' => 0, 'open' => 0, 'resolved' => 0];
        $flaggedCount = 0;
        $filteredFlaggedCount = 0;

        try {
            $repo = new BugReportRepository($this->database());
            $bugCounts = $repo->countByStatus();
            $flaggedCount = $repo->countWrongDecisions();

            if ($tab === 'flagged') {
                $filteredFlaggedCount = $categoryFilter === null ? $flaggedCount : $repo->countWrongDecisions($categoryFilter);
                $flaggedEvents = $repo->findWrongDecisions($categoryFilter, self::LIST_LIMIT);
            } else {
                $bugReports = $repo->findAll($statusFilter, self::LIST_LIMIT);
            }
        } catch (RuntimeException $exception) {
            Log::error('Admin dashboard failed to load', $exception);
        }

        $notice = $_SESSION['adminNotice'] ?? null;
        unset($_SESSION['adminNotice']);

        $this->render('admin/dashboard', [
            'pageTitle' => $this->lang()->text('admin.title'),
            'admin' => $admin,
            'activeTab' => $tab,
            'statusFilter' => $statusFilter,
            'categoryFilter' => $categoryFilter,
            'confirmDeleteId' => $confirmDeleteId,
            'listLimit' => self::LIST_LIMIT,
            'categories' => $categories,
            'bugCounts' => $bugCounts,
            'flaggedCount' => $flaggedCount,
            'filteredFlaggedCount' => $filteredFlaggedCount,
            'bugReports' => $bugReports,
            'flaggedEvents' => $flaggedEvents,
            'notice' => is_array($notice) && is_string($notice['text'] ?? null)
                ? ['text' => $notice['text'], 'isError' => ($notice['isError'] ?? false) === true]
                : null,
        ]);
    }

    public function setBugStatus(): void
    {
        $this->requireAdminForm();

        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $status = (string) ($_POST['status'] ?? '');

        if (!is_int($id) || $id <= 0 || !in_array($status, BugReport::STATUSES, true)) {
            $this->adminNotice('admin.bugs.error.update', isError: true);
            $this->redirect($this->bugsReturnUrl());
        }

        try {
            $updated = (new BugReportRepository($this->database()))->updateStatus($id, $status);
            if ($updated) {
                $this->adminNotice($status === BugReport::STATUS_RESOLVED ? 'admin.bugs.resolved' : 'admin.bugs.reopened');
            } else {
                $this->adminNotice('admin.bugs.error.update', isError: true);
            }
        } catch (RuntimeException $exception) {
            Log::error('Admin could not update bug report status', $exception);
            $this->adminNotice('admin.bugs.error.update', isError: true);
        }

        $this->redirect($this->bugsReturnUrl());
    }

    public function deleteBug(): void
    {
        $this->requireAdminForm();

        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        if (!is_int($id) || $id <= 0) {
            $this->adminNotice('admin.bugs.error.delete', isError: true);
            $this->redirect($this->bugsReturnUrl());
        }

        try {
            $result = (new BugReportRepository($this->database()))->deleteById($id);

            if ($result['deleted']) {
                (new ImageUpload())->delete($result['screenshotPath']);
                $this->adminNotice('admin.bugs.deleted');
            } else {
                $this->adminNotice('admin.bugs.error.delete', isError: true);
            }
        } catch (RuntimeException $exception) {
            Log::error('Admin could not delete bug report', $exception);
            $this->adminNotice('admin.bugs.error.delete', isError: true);
        }

        $this->redirect($this->bugsReturnUrl());
    }

    /** Streams a stored bug-report screenshot exclusively to an authenticated /admin session (never cached). */
    public function screenshot(int $id): void
    {
        $this->requireAdmin();

        try {
            $report = $id < 1 ? null : (new BugReportRepository($this->database()))->findById($id);
        } catch (RuntimeException $exception) {
            Log::error('Admin could not read bug report screenshot', $exception);
            $this->notFound();
            return;
        }

        $file = $report === null ? null : (new ImageUpload())->resolveSafeFile($report->getScreenshotPath());

        if ($file === null) {
            $this->notFound();
            return;
        }

        session_write_close();

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // X-Content-Type-Options: nosniff is sent globally by docker/nginx/nginx.conf
        header('Content-Type: ' . $file['mime']);
        header('Content-Length: ' . (string) filesize($file['path']));
        header('Content-Disposition: inline');
        header('Cache-Control: no-store');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            readfile($file['path']);
        }
        exit;
    }

    /**
     * Validates the active admin session against both timeouts and the live admin_users row,
     * so deleting an admin or changing their password revokes active sessions immediately.
     *
     * @return array{id: int, username: string, fingerprint: string, startedAt: int}|null
     */
    private function loggedInAdmin(): ?array
    {
        if ($this->adminChecked) {
            return $this->verifiedAdmin;
        }

        $this->adminChecked = true;

        if (!isset($_COOKIE[session_name()])) {
            return null;
        }

        $this->startSession();
        $admin = $_SESSION['admin'] ?? null;

        if (
            !is_array($admin)
            || !is_int($admin['id'] ?? null)
            || !is_string($admin['username'] ?? null)
            || !is_string($admin['fingerprint'] ?? null)
            || !is_int($admin['startedAt'] ?? null)
        ) {
            return null;
        }

        $now = time();
        $lastActivity = $_SESSION['lastActivity'] ?? null;
        $isIdle = is_int($lastActivity) && $lastActivity < $now - (int) ini_get('session.gc_maxlifetime');
        $isExpired = $admin['startedAt'] < $now - self::MAX_SESSION_SECONDS;

        if ($isIdle || $isExpired) {
            $this->endSession();
            return null;
        }

        try {
            $live = (new AdminUserRepository($this->database()))->findById($admin['id']);
        } catch (RuntimeException $exception) {
            Log::error('Could not verify active admin session', $exception);
            return null;
        }

        if (
            $live === null
            || !hash_equals($admin['fingerprint'], AdminAuth::sessionFingerprint($live->getPasswordHash()))
        ) {
            $this->endSession();
            return null;
        }

        $_SESSION['lastActivity'] = $now;
        $this->verifiedAdmin = $admin;

        return $this->verifiedAdmin;
    }

    /**
     * Guards protected /admin GET routes:
     * - logged-in regular USER (Discord/Twitch) without an admin session -> 403 Forbidden
     * - unauthenticated guest -> 303 redirect to /admin/login
     *
     * @return array{id: int, username: string, fingerprint: string, startedAt: int}
     */
    private function requireAdmin(): array
    {
        $admin = $this->loggedInAdmin();

        if ($admin !== null) {
            return $admin;
        }

        if ($this->loggedInUser() !== null) {
            $this->forbidden();
            exit;
        }

        $this->redirect(self::LOGIN_URL);
    }

    /** @return array{id: int, username: string, fingerprint: string, startedAt: int} */
    private function requireAdminForm(): array
    {
        if (!$this->isSameOriginRequest()) {
            http_response_code(403);
            exit;
        }

        $admin = $this->loggedInAdmin();

        if ($admin === null) {
            if ($this->loggedInUser() !== null) {
                http_response_code(403);
                exit;
            }

            $this->redirect(self::LOGIN_URL);
        }

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            exit;
        }

        return $admin;
    }

    /**
     * Shows $text once on the next page of /admin. The panel and /admin share one PHP session,
     * so /admin keeps its notice apart from the panel's, and neither shows up on the other's page.
     */
    private function adminNotice(string $text, bool $isError = false): void
    {
        $_SESSION['adminNotice'] = ['text' => $text, 'isError' => $isError];
    }

    /**
     * The rate-limit buckets a failed login counts against, each with the most failures it allows in
     * LOGIN_WINDOW_SECONDS. A username counts only together with the IP the attempt came from, so someone guessing
     * from one address cannot lock the real administrator out of every other one; the IP alone caps guessing across
     * usernames. A username no account can have gets no bucket, so arbitrary input never becomes a bucket name.
     *
     * @return array<string, int> bucket => most failures allowed
     */
    public static function loginRateLimitBuckets(string $username, string $clientIp): array
    {
        $buckets = [];

        if (AdminAuth::isValidUsername($username)) {
            // the IP first: it never contains "|", so the two parts cannot run into each other
            $buckets[self::USER_IP_BUCKET . $clientIp . '|' . AdminAuth::normalizeUsername($username)] = self::MAX_LOGIN_ATTEMPTS;
        }

        if ($clientIp !== '') {
            $buckets[self::IP_BUCKET . $clientIp] = self::MAX_LOGIN_ATTEMPTS_PER_IP;
        }

        return $buckets;
    }

    /**
     * The audit line for a refused login: who tried and from where, never the password. A username no account
     * can have is not quoted, so any text typed into the form cannot fill the log.
     */
    public static function refusedLoginLogLine(string $username, string $clientIp, bool $isRateLimited): string
    {
        return sprintf(
            'Admin login %s for %s from IP %s',
            $isRateLimited ? 'blocked after too many failures' : 'failed',
            AdminAuth::isValidUsername($username) ? '"' . AdminAuth::normalizeUsername($username) . '"' : 'an invalid username',
            filter_var($clientIp, FILTER_VALIDATE_IP) !== false ? $clientIp : 'unknown',
        );
    }

    /** @param array<string, int> $buckets from loginRateLimitBuckets() */
    private function isLoginRateLimited(RateLimitRepository $rateLimits, array $buckets): bool
    {
        foreach ($buckets as $bucket => $maxFailures) {
            if ($rateLimits->isLimited($bucket, $maxFailures, self::LOGIN_WINDOW_SECONDS)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, int> $buckets from loginRateLimitBuckets() */
    private function recordFailedLogin(RateLimitRepository $rateLimits, array $buckets): void
    {
        try {
            foreach (array_keys($buckets) as $bucket) {
                $rateLimits->recordHit($bucket, self::LOGIN_WINDOW_SECONDS);
            }
        } catch (RuntimeException $exception) {
            Log::error('Could not record failed admin login hit', $exception);
        }
    }

    private function bugsReturnUrl(): string
    {
        $filter = (string) ($_POST['filter'] ?? '');

        return in_array($filter, BugReport::STATUSES, true)
            ? self::ADMIN_URL . '?tab=bugs&status=' . $filter
            : self::ADMIN_URL . '?tab=bugs';
    }

    private function database(): PDO
    {
        return $this->pdo ??= (new Database())->connect();
    }
}
