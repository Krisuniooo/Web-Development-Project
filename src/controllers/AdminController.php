<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config;
use App\Database;
use App\Model\BugReport;
use App\Repository\AdminUserRepository;
use App\Repository\BugReportRepository;
use App\Service\AdminAuth;
use App\Service\ImageUpload;
use PDO;
use RuntimeException;

/**
 * Standalone /admin console completely separate from Discord/Twitch OAuth.
 * Authenticates staff against PostgreSQL admin_users (password_hash / password_verify)
 * and shows only two views: submitted bug reports and wrong-decision moderation logs.
 */
final class AdminController extends AppController
{
    private const ADMIN_URL = '/admin';
    private const LOGIN_URL = '/admin/login';
    private const MAX_LOGIN_ATTEMPTS = 5;
    private const LOGIN_WINDOW_SECONDS = 60;

    private ?PDO $pdo = null;

    public function loginForm(): void
    {
        if ($this->loggedInAdmin() !== null) {
            $this->redirect(self::ADMIN_URL);
        }

        // issue a CSRF token for the login form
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

        if ($this->isLoginRateLimited()) {
            $_SESSION['adminLoginError'] = 'admin.login.rate_limit';
            $this->redirect(self::LOGIN_URL);
        }

        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        try {
            $repo = new AdminUserRepository($this->database());
            $account = $username !== '' ? $repo->findByUsername($username) : null;
        } catch (RuntimeException $exception) {
            error_log('Admin login failed: ' . $exception->getMessage());
            $_SESSION['adminLoginError'] = 'admin.login.failed';
            $this->redirect(self::LOGIN_URL);
        }

        // always run verifyPassword (even on unknown username) so response time does not leak account existence
        if (!AdminAuth::verifyPassword($password, $account?->getPasswordHash()) || $account === null) {
            $this->recordFailedLogin();
            $_SESSION['adminLoginError'] = 'admin.login.invalid';
            $this->redirect(self::LOGIN_URL);
        }

        // regenerate session ID and clear any prior regular-user session data
        session_regenerate_id(true);
        $_SESSION = [
            'admin' => [
                'id' => $account->getId(),
                'username' => $account->getUsername(),
                'role' => $account->getRole(),
            ],
            'lastActivity' => time(),
        ];
        $this->csrfToken();

        try {
            $repo->recordLogin($account->getId());
        } catch (RuntimeException $exception) {
            error_log('Could not record admin last_login_at: ' . $exception->getMessage());
        }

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
        $tab = ($_GET['tab'] ?? 'bugs') === 'flagged' ? 'flagged' : 'bugs';

        $rawStatus = $_GET['status'] ?? null;
        $statusFilter = is_string($rawStatus) && in_array($rawStatus, BugReport::STATUSES, true) ? $rawStatus : null;

        $categories = array_keys(Config::load('channel-defaults')['rules']);
        $rawCategory = $_GET['category'] ?? null;
        $categoryFilter = is_string($rawCategory) && in_array($rawCategory, $categories, true) ? $rawCategory : null;

        $bugReports = null;
        $flaggedEvents = null;
        $bugCounts = ['all' => 0, 'open' => 0, 'resolved' => 0];
        $flaggedCount = 0;

        try {
            $repo = new BugReportRepository($this->database());
            $bugCounts = $repo->countByStatus();
            $flaggedCount = $repo->countWrongDecisions();

            if ($tab === 'flagged') {
                $flaggedEvents = $repo->findWrongDecisions($categoryFilter);
            } else {
                $bugReports = $repo->findAll($statusFilter);
            }
        } catch (RuntimeException $exception) {
            error_log('Admin dashboard failed to load: ' . $exception->getMessage());
        }

        $notice = $_SESSION['adminNotice'] ?? null;
        unset($_SESSION['adminNotice']);

        $this->render('admin/dashboard', [
            'pageTitle' => $this->lang()->text('admin.title'),
            'admin' => $admin,
            'activeTab' => $tab,
            'statusFilter' => $statusFilter,
            'categoryFilter' => $categoryFilter,
            'categories' => $categories,
            'bugCounts' => $bugCounts,
            'flaggedCount' => $flaggedCount,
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
            $_SESSION['adminNotice'] = ['text' => 'admin.bugs.error.update', 'isError' => true];
            $this->redirect($this->bugsReturnUrl());
        }

        try {
            $updated = (new BugReportRepository($this->database()))->updateStatus($id, $status);
            $_SESSION['adminNotice'] = $updated
                ? ['text' => $status === BugReport::STATUS_RESOLVED ? 'admin.bugs.resolved' : 'admin.bugs.reopened', 'isError' => false]
                : ['text' => 'admin.bugs.error.update', 'isError' => true];
        } catch (RuntimeException $exception) {
            error_log('Admin could not update bug report status: ' . $exception->getMessage());
            $_SESSION['adminNotice'] = ['text' => 'admin.bugs.error.update', 'isError' => true];
        }

        $this->redirect($this->bugsReturnUrl());
    }

    public function deleteBug(): void
    {
        $this->requireAdminForm();

        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        if (!is_int($id) || $id <= 0) {
            $_SESSION['adminNotice'] = ['text' => 'admin.bugs.error.delete', 'isError' => true];
            $this->redirect($this->bugsReturnUrl());
        }

        try {
            $result = (new BugReportRepository($this->database()))->deleteById($id);

            if ($result['deleted']) {
                (new ImageUpload())->delete($result['screenshotPath']);
                $_SESSION['adminNotice'] = ['text' => 'admin.bugs.deleted', 'isError' => false];
            } else {
                $_SESSION['adminNotice'] = ['text' => 'admin.bugs.error.delete', 'isError' => true];
            }
        } catch (RuntimeException $exception) {
            error_log('Admin could not delete bug report: ' . $exception->getMessage());
            $_SESSION['adminNotice'] = ['text' => 'admin.bugs.error.delete', 'isError' => true];
        }

        $this->redirect($this->bugsReturnUrl());
    }

    /** Streams a stored bug-report screenshot exclusively to an authenticated /admin session. */
    public function screenshot(int $id): void
    {
        $this->requireAdmin();

        try {
            $report = $id < 1 ? null : (new BugReportRepository($this->database()))->findById($id);
        } catch (RuntimeException $exception) {
            error_log('Admin could not read bug report screenshot: ' . $exception->getMessage());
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
        header('Cache-Control: private, max-age=3600');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            readfile($file['path']);
        }
        exit;
    }

    /** @return array{id: int, username: string, role: string}|null */
    private function loggedInAdmin(): ?array
    {
        if (!isset($_COOKIE[session_name()])) {
            return null;
        }

        $this->startSession();
        $admin = $_SESSION['admin'] ?? null;

        if (
            !is_array($admin)
            || !is_int($admin['id'] ?? null)
            || !is_string($admin['username'] ?? null)
            || ($admin['role'] ?? null) !== 'admin'
        ) {
            return null;
        }

        $lastActivity = $_SESSION['lastActivity'] ?? null;

        if (is_int($lastActivity) && $lastActivity < time() - (int) ini_get('session.gc_maxlifetime')) {
            $this->endSession();
            return null;
        }

        $_SESSION['lastActivity'] = time();

        return $admin;
    }

    /**
     * Guards /admin GET routes:
     * - logged-in regular USER (Discord/Twitch) without an admin session -> 403 Forbidden
     * - unauthenticated guest -> 303 redirect to /admin/login
     *
     * @return array{id: int, username: string, role: string}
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

    /** @return array{id: int, username: string, role: string} */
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

    private function isLoginRateLimited(): bool
    {
        $cutoff = time() - self::LOGIN_WINDOW_SECONDS;
        $attempts = is_array($_SESSION['adminLoginAttempts'] ?? null) ? $_SESSION['adminLoginAttempts'] : [];
        $recent = array_values(array_filter($attempts, static fn(mixed $t): bool => is_int($t) && $t > $cutoff));
        $_SESSION['adminLoginAttempts'] = $recent;

        return count($recent) >= self::MAX_LOGIN_ATTEMPTS;
    }

    private function recordFailedLogin(): void
    {
        $attempts = is_array($_SESSION['adminLoginAttempts'] ?? null) ? $_SESSION['adminLoginAttempts'] : [];
        $attempts[] = time();
        $_SESSION['adminLoginAttempts'] = $attempts;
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
