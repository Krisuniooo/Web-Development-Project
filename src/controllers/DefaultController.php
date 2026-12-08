<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config;
use App\Database;
use App\Lang;
use App\Mail\SmtpClient;
use App\Moderation\MessageClassifier;
use App\Repository\ServerRepository;
use App\Repository\ServiceStatusRepository;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class DefaultController extends AppController
{
    public function index(): void
    {
        $this->render('home', [
            'pageTitle' => $this->lang()->text('home.title'),
            'models' => Config::load('models'),
            'chatMessages' => $this->loadChatMessages(),
            'eyeFrames' => $this->loadEyeFrames(),
            'platforms' => Config::load('platforms'),
            'howItWorks' => $this->loadHowItWorks(),
        ]);
    }

    /** For an error nobody caught: the page, or JSON for a request sent by a script. */
    public function serverError(): void
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';

        if (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html')) {
            $this->json(['error' => $this->lang()->text('servererror.text')], 500);
            return;
        }

        $this->render('errors/server-error', [
            'pageTitle' => $this->lang()->text('servererror.title'),
        ]);
    }

    public function privacy(): void
    {
        $this->renderLegal('privacy', 'legal.privacy', 'legal.privacy_description');
    }

    public function terms(): void
    {
        $this->renderLegal('terms', 'legal.terms', 'legal.terms_description');
    }

    /** Confirms ownership of a weekly-report recipient address from the single-use verification link. */
    public function verifyReportEmail(): void
    {
        header('Cache-Control: no-store');

        $token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
        $verified = null;

        if (preg_match('/^[0-9a-f]{64}$/', $token) === 1) {
            try {
                $verified = (new ServerRepository((new Database())->connect()))
                    ->verifyReportEmailByTokenHash(hash('sha256', $token));
            } catch (RuntimeException $exception) {
                error_log('Could not verify weekly report email: ' . strtok($exception->getMessage(), "\n"));
            }
        }

        if ($verified === null) {
            http_response_code(400);
        }

        $this->render('report-verify', [
            'pageTitle' => $this->lang()->text('report.verify_page.title'),
            'verified' => $verified,
        ]);
    }

    public function help(): void
    {
        $help = Config::load('help');
        $appName = Config::load('app')['name'];
        $fill = static fn(string $text): string => str_replace('{app}', $appName, $text);

        $sections = array_map(static fn(array $section): array => [
            'heading' => $fill($section['heading']),
            'blocks' => array_map(
                static fn(string|array $block): string|array => is_array($block) ? array_map($fill, $block) : $fill($block),
                $section['blocks'],
            ),
        ], $help[$this->lang()->code()]);

        $this->render('help', [
            'pageTitle' => $this->lang()->text('help.title'),
            'pageDescription' => $this->lang()->text('help.description'),
            'sections' => $sections,
            'platforms' => Config::load('platforms'),
        ]);
    }

    /** A legal page from config/legal/, in the page's language, with the name, operator and contact filled in. */
    private function renderLegal(string $document, string $titleKey, string $descriptionKey): void
    {
        $legal = Config::load("legal/$document");
        $app = Config::load('app');
        // a value not set yet stands out on the page instead of leaving a gap
        $missing = '[' . $this->lang()->text('legal.missing') . ']';
        $fill = fn(string $text): string => strtr($text, [
            '{app}' => $app['name'],
            '{operator}' => $app['operator'] ?? $missing,
            '{contact}' => $app['contact'] ?? $missing,
        ]);

        $sections = array_map(fn(array $section): array => [
            'heading' => $fill($section['heading']),
            // a block is a paragraph, or a list of points
            'blocks' => array_map(
                fn(string|array $block): string|array => is_array($block) ? array_map($fill, $block) : $fill($block),
                $section['blocks'],
            ),
        ], $legal[$this->lang()->code()]);

        $this->render('legal', [
            'pageTitle' => $this->lang()->text($titleKey),
            'pageDescription' => $this->lang()->text($descriptionKey),
            'updated' => $legal['updated'],
            'sections' => $sections,
            // for the header, which lists them
            'platforms' => Config::load('platforms'),
        ]);
    }

    public function status(): void
    {
        $platforms = Config::load('platforms');

        $this->render('status', [
            'pageTitle' => $this->lang()->text('status.title'),
            'pageDescription' => $this->lang()->text('status.lead'),
            'platforms' => $platforms,
            'status' => $this->serviceStatus($platforms),
        ]);
    }

    public function login(): void
    {
        if ($this->loggedInUser() !== null) {
            $this->redirect('/app');
        }

        $this->render('login', [
            'pageTitle' => $this->lang()->text('login.title'),
            'pageDescription' => $this->lang()->text('login.description'),
            'loginError' => $this->loginErrorKey(),
            // those with a login of their own
            'loginPlatforms' => array_values(array_filter(
                Config::load('platforms'),
                fn(array $platform): bool => isset($platform['authPath']),
            )),
        ]);
    }

    public function setLanguage(): void
    {
        // another site cannot change the visitor's language
        if (!$this->isSameOriginRequest()) {
            http_response_code(403);
            return;
        }

        Lang::remember($_POST['lang'] ?? null, $this->isHttps());

        $this->redirect($this->localPathOrHome($_POST['back'] ?? null));
    }

    private function loginErrorKey(): ?string
    {
        $errors = [
            'cancelled' => 'login.error.cancelled',
            'failed' => 'login.error.failed',
            'not_configured' => 'login.error.not_configured',
            'expired' => 'login.error.expired',
            'revoked' => 'login.error.revoked',
        ];
        $error = $_GET['error'] ?? null;

        return is_string($error) ? ($errors[$error] ?? null) : null;
    }

    private function localPathOrHome(mixed $path): string
    {
        // browsers read /\ and a slash after a tab or newline as another host
        $isLocal = is_string($path) && preg_match('~^/(?![/\\\\])[^\x00-\x1F\x7F]*\z~', $path) === 1;

        return $isLocal ? $path : '/';
    }

    private function loadChatMessages(): array
    {
        $messages = Config::load('chat-messages');

        return array_map(fn(array $message): array => isset($message['category'])
            ? [...$message, 'category' => $this->lang()->text($message['category'])]
            : $message, $messages[$this->lang()->code()]);
    }

    private function loadHowItWorks(): array
    {
        $howItWorks = Config::load('how-it-works');

        $translateName = fn(array $item): array => [...$item, 'name' => $this->lang()->text($item['name'])];

        $howItWorks['levels'] = array_map($translateName, $howItWorks['levels']);
        $howItWorks['limits'] = array_map(fn(array $limit): array => [
            ...$translateName($limit),
            'level' => $this->findLevelName($howItWorks['levels'], $limit['value']),
        ], $howItWorks['limits']);

        return $howItWorks;
    }

    private function findLevelName(array $levels, int $value): string
    {
        foreach ($levels as $level) {
            if ($value <= $level['max']) {
                return $level['name'];
            }
        }

        return '';
    }

    private function loadEyeFrames(): array
    {
        return array_map(fn(array $frame): array => [
            'duration' => $frame['duration'],
            'closed' => $frame['closed'] ?? false,
            'lines' => array_map('rtrim', file(Config::path('eye/' . $frame['file']))),
        ], Config::load('eye'));
    }

    /**
     * Live health of the database, platform bots and moderation models, without touching any session.
     *
     * @param list<array<string, mixed>> $platforms
     * @return array{
     *     isDatabaseReady: bool,
     *     isMailReady: ?bool,
     *     bots: list<array{name: string, slug: string, isConnected: ?bool}>,
     *     models: list<array{label: string, languages: list<string>, isReady: bool}>,
     *     checkedAt: DateTimeImmutable,
     * }
     */
    private function serviceStatus(array $platforms): array
    {
        $enabledPlatforms = array_values(array_filter(
            $platforms,
            fn(array $platform): bool => isset($platform['authPath']),
        ));
        $isDatabaseReady = false;
        $bots = [];

        try {
            $pdo = (new Database())->connect();
            $repository = new ServiceStatusRepository($pdo);

            foreach ($enabledPlatforms as $platform) {
                $bots[] = [
                    'name' => $platform['name'],
                    'slug' => $platform['slug'],
                    'isConnected' => $repository->isAlive(ServiceStatusRepository::bot($platform['slug'])),
                ];
            }

            $isDatabaseReady = true;
            // close the database connection before waiting on model and SMTP health checks
            $repository = null;
            $pdo = null;
        } catch (RuntimeException $exception) {
            error_log('Status page could not read the database: ' . strtok($exception->getMessage(), "\n"));
            $isDatabaseReady = false;
            $bots = [];

            foreach ($enabledPlatforms as $platform) {
                $bots[] = ['name' => $platform['name'], 'slug' => $platform['slug'], 'isConnected' => null];
            }
        }

        $isMailReady = null;

        if (SmtpClient::isConfigured()) {
            try {
                // cache for 60 s so repeated public /status visits do not flood the SMTP server
                $isMailReady = SmtpClient::fromEnvironment()->isReachableCached(60, 2);
            } catch (RuntimeException) {
                $isMailReady = false;
            }
        }

        $offers = array_column(Config::load('models'), null, 'slug');
        $models = [];

        foreach (array_keys(Config::load('moderation')) as $slug) {
            $classifier = new MessageClassifier($slug);
            $models[] = [
                'label' => $offers[$slug]['label'] ?? $slug,
                'languages' => $classifier->languages(),
                // cache for 30 s so unauthenticated /status refreshes cannot saturate PHP-FPM while a model starts
                'isReady' => $classifier->isReadyCached(30),
            ];
        }

        return [
            'isDatabaseReady' => $isDatabaseReady,
            'isMailReady' => $isMailReady,
            'bots' => $bots,
            'models' => $models,
            'checkedAt' => new DateTimeImmutable('now', new DateTimeZone('UTC')),
        ];
    }
}
