<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config;
use App\Discord\DiscordBotClient;
use App\Discord\DiscordChannels;
use App\Discord\DiscordClient;
use App\Discord\DiscordPermissions;
use App\Mail\SmtpClient;
use App\Model\Channel;
use App\Model\ChannelRule;
use App\Model\ModerationEvent;
use App\Moderation\MessageClassifier;
use App\Repository\BotAccountRepository;
use App\Repository\ChannelRepository;
use App\Repository\ModerationEventRepository;
use App\Repository\ServerRepository;
use App\Repository\ServiceStatusRepository;
use App\Service\ImageUpload;
use App\Service\ServerAccess;
use RuntimeException;
use Throwable;

/**
 * The pages of the panel. Each action prepares what its own section shows and hands it to renderSection(),
 * which adds what every section has in common.
 */
final class PanelController extends AbstractPanelController
{
    // viewing channels, deleting messages and timing out authors (no permanent ban permission requested)
    private const DISCORD_BOT_PERMISSIONS = DiscordPermissions::VIEW_CHANNEL
        | DiscordPermissions::MANAGE_MESSAGES
        | DiscordPermissions::MODERATE_MEMBERS;
    // what the owner is told after connecting a channel, by what Twitch said about making the bot a moderator:
    // the text and whether it is a warning, since the channel is connected either way
    private const MODERATOR_NOTICES = [
        'added' => ['connect.moderator_added', false],
        'already' => ['connect.moderator_already', false],
        'vip' => ['connect.moderator_vip', true],
        'failed' => ['connect.moderator_failed', true],
    ];
    private const LOG_PAGE_SIZE = 50;
    // in days; the first is the default
    private const OVERVIEW_PERIODS = [7, 30];
    private const TOP_AUTHORS = 5;
    // as many as the is-tone-* classes in css/panel.css
    private const AVATAR_TONES = 6;
    // how long a picture from Discord stays in the session
    private const AVATAR_SECONDS = 3600;
    // as long as authors are kept
    private const AUTHOR_HISTORY_DAYS = ModerationEventRepository::KEEP_CONTENT_DAYS;

    /** @var array{notice: mixed, savedChannelId: mixed, savedField: mixed}|null flash values taken before closing the session early */
    private ?array $flash = null;

    /** The only section open before a server is chosen. */
    public function servers(): void
    {
        $user = $this->requireLogin();
        $managedServer = $this->access()->managedServer($user);
        $accessFailure = $this->access()->lastFailure();

        if ($accessFailure === ServerAccess::FAILURE_REVOKED) {
            $this->endSession();
            $this->redirect('/login?error=revoked');
        }

        $platformUnreachable = $accessFailure === ServerAccess::FAILURE_UNREACHABLE;

        // avoid showing both the inline banner on /app/servers and a duplicate toast from the redirect
        if ($platformUnreachable && ($_SESSION['notice']['text'] ?? null) === 'access.platform_unreachable') {
            unset($_SESSION['notice']);
        }

        // read after the check above, which takes a server the user can no longer manage off the list
        $servers = $this->access()->servers();
        $idsWithBot = $this->access()->idsWithBot($user['platform'], array_column($servers, 'id'));

        $this->renderSection('servers', $user, $managedServer, [
            'servers' => $this->serverCards($user, $servers, $idsWithBot, $managedServer),
            'platformUnreachable' => $platformUnreachable,
            // logging in again reads the list anew
            'refreshPath' => $this->platform($user['platform'])['authPath'],
        ]);
    }

    /** Chooses the server the other sections are about. */
    public function manage(): void
    {
        if (!$this->isSameOriginRequest()) {
            http_response_code(403);
            return;
        }

        $user = $this->requireLogin();

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            return;
        }

        $this->access()->choose($user, $_POST['server'] ?? null);

        $this->redirect('/app');
    }

    /**
     * The first step of connecting a channel on a platform where no bot is invited, such as Twitch. Only the owner of
     * the channel may, since connecting makes the bot a moderator there, which only the owner can allow, so it is
     * always the user's own channel. It sends them on to the platform to agree, and connected() does the rest.
     *
     * A link, not a form: the way ends on the platform's consent, and browsers hold every redirect after a form to the
     * page's form-action, which allows only this site. Only a click on a page of this site starts it, so a link from
     * another site cannot connect anyone's channel.
     */
    public function connect(): void
    {
        $user = $this->requireLogin();

        // the browser says where the click came from; a link on another site, or an address typed in, is not this page
        if (!$this->isSameOriginNavigation()) {
            $this->redirect('/app/servers');
        }

        $platform = $this->platform($user['platform']);

        // only the user's own channel, from their list, which the platform still says is theirs
        $canConnect = $platform['connect'] === 'panel'
            && $this->access()->confirmedServer($user, $user['id']) !== null;

        if (!$canConnect) {
            if ($this->access()->lastFailure() === ServerAccess::FAILURE_REVOKED) {
                $this->endSession();
                $this->redirect('/login?error=revoked');
            }

            $notice = $this->access()->lastFailure() === ServerAccess::FAILURE_UNREACHABLE
                ? 'access.platform_unreachable'
                : 'servers.connect_error';
            $_SESSION['notice'] = ['text' => $notice, 'isError' => true];
            $this->redirect('/app/servers');
        }

        // without the bot's account there is nobody to make a moderator, and the channel would not be moderated
        if (!$this->isBotReady($user['platform'])) {
            $_SESSION['notice'] = ['text' => 'connect.no_bot', 'isError' => true];
            $this->redirect('/app/servers');
        }

        // what only this step can set, so the address of the next step does nothing for anyone else
        $_SESSION['pendingConnect'] = $user['id'];

        $this->redirect($platform['authPath'] . '/connect');
    }

    /**
     * The last step: the owner agreed and the bot was made a moderator, or the platform refused, which only changes
     * what the owner is told. The channel is connected with the default settings and chosen. One connected before
     * keeps the settings it had.
     */
    public function connected(): void
    {
        $user = $this->requireLogin();
        $result = $_SESSION['connectResult'] ?? null;
        unset($_SESSION['connectResult']);

        // left only by the platform's answer to the form above, for the user's own channel
        if (!is_array($result) || ($result['serverId'] ?? null) !== $user['id']) {
            $this->redirect('/app/servers');
        }

        $server = $this->access()->confirmedServer($user, $user['id']);
        $isConnected = false;

        if ($server !== null) {
            $defaults = $this->channelDefaults();
            // Polish only when the owner set it on the platform and the model has questions in it, as for a Discord server
            $language = $this->access()->serverLanguage($user, $server['id']) === 'pl'
                && in_array('pl', $this->modelLanguages($defaults['model']), true) ? 'pl' : 'en';

            try {
                $pdo = $this->database();
                $pdo->beginTransaction();

                try {
                    (new ServerRepository($pdo))->saveActive($user['platform'], $server['id'], $server['name']);
                    (new ChannelRepository($pdo))->createFirst(
                        $user['platform'],
                        $server['id'],
                        $server['id'],
                        $server['name'],
                        $defaults['model'],
                        $language,
                        $defaults['rules'],
                    );
                    $pdo->commit();
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    throw $error;
                }

                $isConnected = true;
            } catch (RuntimeException $exception) {
                error_log('Panel could not connect a server: ' . strtok($exception->getMessage(), "\n"));
            }
        }

        if (!$isConnected) {
            if ($this->access()->lastFailure() === ServerAccess::FAILURE_REVOKED) {
                $this->endSession();
                $this->redirect('/login?error=revoked');
            }

            $notice = $this->access()->lastFailure() === ServerAccess::FAILURE_UNREACHABLE
                ? 'access.platform_unreachable'
                : 'servers.connect_error';
            $_SESSION['notice'] = ['text' => $notice, 'isError' => true];
            $this->redirect('/app/servers');
        }

        $this->access()->choose($user, $server['id']);
        [$text, $isError] = self::MODERATOR_NOTICES[$result['moderator'] ?? ''] ?? self::MODERATOR_NOTICES['failed'];
        $_SESSION['notice'] = ['text' => $text, 'isError' => $isError];

        // the chat's page tells how to add the bot by hand, for when that is needed
        $this->redirect('/app/channels');
    }

    public function overview(): void
    {
        [$user, $managedServer] = $this->requireManagedServer();

        // read before overviewData(), which closes the database and session before waiting on model health checks
        $botName = $this->botName($user['platform']);
        $botIsModerator = $this->botIsModerator($user['platform'], $managedServer['id']);
        $reportSettings = $this->reportSettings($user['platform'], $managedServer['id']);
        $overview = $this->overviewData($user['platform'], $managedServer['id']);

        $this->renderSection('overview', $user, $managedServer, [
            'overview' => $overview,
            // a bot that must be made a moderator, as on Twitch, and is not one here, checks nothing on this server
            'botName' => $botName,
            'botIsModerator' => $botIsModerator,
            'reportSettings' => $reportSettings,
            'smtpConfigured' => SmtpClient::isConfigured(),
        ]);
    }

    public function channels(): void
    {
        [$user, $managedServer] = $this->requireManagedServer();

        $channelSlots = $this->channelSlots($user['platform'], $managedServer['id']);
        // only a platform whose bot is invited chooses channels here; a server that is its own only chat cannot move settings
        $canChooseChannel = $this->platform($user['platform'])['connect'] === 'invite';
        $canChange = $canChooseChannel && $channelSlots !== null && count($channelSlots) > 1;
        // on a platform whose channel is its own server (Twitch), only the owner can disconnect it, as only they can reconnect it
        $canDisconnect = $channelSlots !== null && ($canChooseChannel || $managedServer['id'] === $user['id']);
        // the slot whose channel is being changed, after "Change channel"; only a slot with a channel counts
        $changingSlot = filter_var($_GET['change'] ?? null, FILTER_VALIDATE_INT);
        $changingSlot = $canChange && is_int($changingSlot) && isset($channelSlots[$changingSlot]) ? $changingSlot : null;
        // the slot asking for confirmation before disconnecting; mutually exclusive with changing
        $disconnectingSlot = filter_var($_GET['disconnect'] ?? null, FILTER_VALIDATE_INT);
        $disconnectingSlot = $changingSlot === null && $canDisconnect && is_int($disconnectingSlot) && isset($channelSlots[$disconnectingSlot])
            ? $disconnectingSlot
            : null;

        $hasExemptions = $this->platform($user['platform'])['exemptions'];

        $this->renderSection('channels', $user, $managedServer, [
            'channelSlots' => $channelSlots,
            'canChange' => $canChange,
            'canDisconnect' => $canDisconnect,
            'isBotConnected' => $this->isBotConnected($user['platform']),
            'botName' => $this->botName($user['platform']),
            'botIsModerator' => $this->botIsModerator($user['platform'], $managedServer['id']),
            'changingSlot' => $changingSlot,
            'disconnectingSlot' => $disconnectingSlot,
            // Discord is asked only when the platform chooses channels here and there is a free slot or a change
            'channelChoice' => $canChooseChannel && $channelSlots !== null && (in_array(null, $channelSlots, true) || $changingSlot !== null)
                ? $this->channelChoice($managedServer['id'], $channelSlots)
                : null,
            'hasExemptions' => $hasExemptions,
            'exemptions' => $channelSlots === null || !$hasExemptions
                ? null
                : $this->exemptions($user['platform'], $managedServer['id']),
        ]);
    }

    public function models(): void
    {
        $this->requireManagedServer();
        // model selection lives inside each channel card now; keep the old link working
        $this->redirect('/app/channels');
    }

    public function limits(): void
    {
        [$user, $managedServer] = $this->requireManagedServer();

        $this->renderSection('limits', $user, $managedServer, [
            'limits' => $this->channelLimits($user['platform'], $managedServer['id']),
            'messageCheck' => $this->messageCheck($user['platform'], $managedServer['id']),
        ]);
    }

    public function logs(): void
    {
        [$user, $managedServer] = $this->requireManagedServer();

        $this->renderSection('logs', $user, $managedServer, [
            'log' => $this->moderationLog($user['platform'], $managedServer['id']),
        ]);
    }

    /** One event of the logs on its own page, to link to; only an event of the chosen server is shown. */
    public function logEvent(int $id): void
    {
        [$user, $managedServer] = $this->requireManagedServer();

        try {
            // the ids start at 1, so a smaller one is not looked up
            $found = $id < 1 ? null : (new ModerationEventRepository($this->database()))->findWithServer($id);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the event: ' . strtok($exception->getMessage(), "\n"));
            $this->renderSection('logs', $user, $managedServer, ['logEvent' => null], view: 'log-event');
            return;
        }

        if ($found === null) {
            $this->notFound();
            return;
        }

        // an event of someone else's server, or of another server of this user, which has to be chosen first
        if ($found['platform'] !== $user['platform'] || $found['platformServerId'] !== $managedServer['id']) {
            $this->forbidden();
            return;
        }

        $event = $found['event'];

        $this->renderSection(
            'logs',
            $user,
            $managedServer,
            [
                'logEvent' => [
                    'event' => $event,
                    'author' => $this->eventAuthor($user['platform'], $managedServer['id'], $event),
                    'historyDays' => self::AUTHOR_HISTORY_DAYS,
                ],
            ],
            view: 'log-event',
            pageTitle: sprintf($this->lang()->text('logs.event.title'), $event->getId()),
        );
    }

    /**
     * Shows a section inside the frame every section shares: the account, the navigation and what the last form did.
     *
     * @param array{platform: string, id: string, name: string, avatarUrl: ?string} $user
     * @param array{id: string, name: string}|null $managedServer null only on the list of servers, while none is chosen
     * @param array<string, mixed> $data what the section's own view shows
     * @param string|null $view the view in views/panel/, when it is not named like the section
     * @param string|null $pageTitle when it is not the name of the section
     */
    private function renderSection(
        string $section,
        array $user,
        ?array $managedServer,
        array $data,
        ?string $view = null,
        ?string $pageTitle = null,
    ): void {
        $navigation = Config::load('panel-navigation');
        // a text with a version for the account's platform, such as "channel" where Discord says "server", shows in it
        $this->lang()->usePlatform($user['platform']);

        // every section but the list of servers is about one server, so its link waits until one is chosen there
        foreach ($navigation as $key => $item) {
            $navigation[$key]['locked'] = $key !== 'servers' && $managedServer === null;
        }

        // what the last form did, shown once
        ['notice' => $notice, 'savedChannelId' => $savedChannelId, 'savedField' => $savedField] = $this->takeFlash();

        $this->render('panel', $data + [
            'pageTitle' => $pageTitle ?? $this->lang()->text($navigation[$section]['name']),
            'navigation' => $navigation,
            'activeSection' => $section,
            'sectionView' => $view ?? $section,
            'currentAccount' => $user,
            'currentPlatformName' => $this->platform($user['platform'])['name'],
            'managedServer' => $managedServer,
            'notice' => is_string($notice['text'] ?? null) ? ['text' => $notice['text'], 'isError' => ($notice['isError'] ?? false) === true] : null,
            'savedChannelId' => is_int($savedChannelId) ? $savedChannelId : null,
            'savedField' => is_string($savedField) ? $savedField : null,
            'maxUploadBytes' => ImageUpload::MAX_BYTES,
        ]);
    }

    /**
     * Each server with whether the bot is already there and whether it is the chosen one, and for a server without
     * the bot the link that invites it; on a platform without invites the link is null and the panel connects the server.
     *
     * @param array{platform: string, id: string} $user
     * @param list<string> $idsWithBot
     * @return list<array{id: string, name: string, initials: string, iconUrl: ?string, inviteUrl: ?string, hasBot: bool, canConnect: bool, isManaged: bool}>
     *     canConnect: where the panel connects servers, only the owner may
     */
    private function serverCards(array $user, array $servers, array $idsWithBot, ?array $managedServer): array
    {
        $connect = $this->platform($user['platform'])['connect'];
        $hasInvites = $connect === 'invite';
        $list = [];

        foreach ($servers as $server) {
            $iconUrl = $server['iconUrl'] ?? null;

            $list[] = [
                'id' => $server['id'],
                'name' => $server['name'],
                // shown instead of a missing icon
                'initials' => $this->initials($server['name']),
                'iconUrl' => is_string($iconUrl) ? $iconUrl : null,
                // only Discord has invites so far
                'inviteUrl' => !$hasInvites ? null : DiscordClient::AUTHORIZE_URL . '?' . http_build_query([
                    'client_id' => getenv('DISCORD_CLIENT_ID'),
                    'scope' => 'bot',
                    'permissions' => self::DISCORD_BOT_PERMISSIONS,
                    // the server is already chosen on Discord's page
                    'guild_id' => $server['id'],
                    'disable_guild_select' => 'true',
                ]),
                'hasBot' => in_array($server['id'], $idsWithBot, true),
                // connecting makes the bot a moderator, which only the owner of a channel can allow
                'canConnect' => $connect === 'panel' && $server['id'] === $user['id'],
                'isManaged' => $server['id'] === ($managedServer['id'] ?? null),
            ];
        }

        return $list;
    }

    /**
     * Whether the bot and the models work now, and what the bot did in the period chosen by ?days=.
     * An empty log alone cannot tell a clean chat from a stopped bot, so checked messages are counted next to actions.
     *
     * @return array{
     *     isBotConnected: ?bool,
     *     missingPermissions: list<array{name: string, permissions: list<string>}>,
     *     models: list<array{label: string, isReady: bool}>,
     *     days: int,
     *     periods: list<int>,
     *     stats: array{
     *         checked: int,
     *         acted: int,
     *         failed: int,
     *         actionsByDay: list<array{day: string, deleted: int, flagged: int}>,
     *         channels: list<array{channel: Channel, model: string, checked: int, acted: int}>,
     *         categories: array<string, int>,
     *         authors: list<array{id: string, name: string, events: int, category: string, avatarUrl: ?string, initials: string, tone: int}>,
     *     }|null,
     * }
     *     isBotConnected and stats: null when the database does not answer;
     *     models: those the channels use, or every model while the server has no channel
     */
    private function overviewData(string $platform, string $serverId): array
    {
        $days = filter_var($_GET['days'] ?? null, FILTER_VALIDATE_INT);
        $days = in_array($days, self::OVERVIEW_PERIODS, true) ? $days : self::OVERVIEW_PERIODS[0];
        $offers = array_column(Config::load('models'), null, 'slug');
        $models = $this->availableModels();
        $isBotConnected = null;
        $missingPermissions = [];
        $stats = null;

        try {
            $pdo = $this->database();
            $isBotConnected = (new ServiceStatusRepository($pdo))->isAlive(ServiceStatusRepository::bot($platform));

            $channelRepository = new ChannelRepository($pdo);
            $channels = $channelRepository->findForServer($platform, $serverId);
            $checks = $channelRepository->countChecksByChannel($platform, $serverId, $days);
            $events = new ModerationEventRepository($pdo);
            $summary = $events->summarize($platform, $serverId, $days);

            // a server without channels has no model of its own yet, so it sees them all
            if ($channels !== []) {
                $models = array_values(array_intersect($models, array_map(fn(Channel $channel): string => $channel->getModel(), $channels)));
            }

            $activeChannels = array_values(array_filter($channels, fn(Channel $channel): bool => !$channel->isPaused()));
            $missingById = $this->missingChannelPermissions($platform, $serverId, $activeChannels);

            foreach ($activeChannels as $channel) {
                $missing = $missingById[$channel->getPlatformChannelId()] ?? [];

                if ($missing !== []) {
                    $missingPermissions[] = ['name' => $channel->getName(), 'permissions' => $missing];
                }
            }

            $stats = [
                // the checks of channels that were replaced since are gone with them, so the total is that of the channels now
                'checked' => array_sum($checks),
                'acted' => $summary['acted'],
                'failed' => $summary['failed'],
                'actionsByDay' => $events->actionsByDay($platform, $serverId, $days),
                'channels' => array_map(fn(Channel $channel): array => [
                    'channel' => $channel,
                    'model' => $offers[$channel->getModel()]['label'] ?? $channel->getModel(),
                    'checked' => $checks[$channel->getId()] ?? 0,
                    'acted' => $summary['actedByChannel'][$channel->getId()] ?? 0,
                ], $channels),
                // every rule, even one nobody broke, so the list always looks the same
                'categories' => array_map(
                    fn(string $category): int => $summary['byCategory'][$category] ?? 0,
                    array_combine($this->ruleCategories(), $this->ruleCategories()),
                ),
                'authors' => $this->withAvatars($platform, $events->topAuthors($platform, $serverId, $days, self::TOP_AUTHORS)),
            ];
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the overview: ' . $exception->getMessage());
        }

        // all database queries and session writes for this page are done: release both before pinging the models,
        // so a slow or down model container does not block the user's other tabs or hold a database connection open
        $this->takeFlash();
        $this->csrfToken();
        session_write_close();
        $this->closeDatabase();

        return [
            'isBotConnected' => $isBotConnected,
            'missingPermissions' => $missingPermissions,
            'models' => array_map(fn(string $model): array => [
                'label' => $offers[$model]['label'] ?? $model,
                'isReady' => (new MessageClassifier($model))->isReadyCached(15),
            ], $models),
            'days' => $days,
            'periods' => self::OVERVIEW_PERIODS,
            'stats' => $stats,
        ];
    }

    /**
     * Reads and clears the one-time flash values from the session once per request, so a section that closes
     * the session early still renders any pending notice and removes it from the session.
     *
     * @return array{notice: mixed, savedChannelId: mixed, savedField: mixed}
     */
    private function takeFlash(): array
    {
        if ($this->flash === null) {
            $this->flash = [
                'notice' => $_SESSION['notice'] ?? null,
                'savedChannelId' => $_SESSION['savedChannelId'] ?? null,
                'savedField' => $_SESSION['savedField'] ?? null,
            ];
            unset($_SESSION['notice'], $_SESSION['savedChannelId'], $_SESSION['savedField']);
        }

        return $this->flash;
    }

    /**
     * Each channel of the chosen server with its rule for every category, or null for the channels when the database
     * does not answer; and the levels, actions, timeout durations and escalation choices.
     *
     * @return array{
     *     channels: list<array{channel: Channel, rules: array<string, ChannelRule>}>|null,
     *     levels: list<string>,
     *     actions: list<string>,
     *     timeoutDurations: list<int>,
     *     escalationThresholds: list<int>,
     *     escalationWindows: list<int>,
     * }
     */
    private function channelLimits(string $platform, string $serverId): array
    {
        $channels = [];

        try {
            $repository = new ChannelRepository($this->database());

            foreach ($repository->findForServer($platform, $serverId) as $channel) {
                $saved = $repository->findRules($channel->getId());
                $rules = [];

                foreach ($this->ruleCategories() as $category) {
                    // a category the channel has no rule for yet shows as off; saving adds the rule
                    $rules[$category] = $saved[$category]
                        ?? new ChannelRule($channel->getId(), $category, MessageClassifier::LEVEL_OFF, ChannelRule::ACTION_DELETE);
                }

                $channels[] = ['channel' => $channel, 'rules' => $rules];
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the rules: ' . $exception->getMessage());
            $channels = null;
        }

        return [
            'channels' => $channels,
            'levels' => $this->ruleLevels(),
            'actions' => self::RULE_ACTIONS,
            'timeoutDurations' => self::TIMEOUT_DURATIONS,
            'escalationThresholds' => self::ESCALATION_THRESHOLDS,
            'escalationWindows' => self::ESCALATION_WINDOWS,
        ];
    }

    /** Whether the platform's bot reported in recently, or null when the database does not answer. */
    private function isBotConnected(string $platform): ?bool
    {
        try {
            return (new ServiceStatusRepository($this->database()))->isAlive(ServiceStatusRepository::bot($platform));
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the bot status: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Missing Discord moderation permissions per connected channel, or empty when the platform does not use
     * per-channel permissions or Discord did not answer.
     *
     * @param list<Channel> $channels
     * @return array<string, list<string>> keyed by platform channel id
     */
    private function missingChannelPermissions(string $platform, string $serverId, array $channels): array
    {
        if ($channels === [] || $this->platform($platform)['connect'] !== 'invite') {
            return [];
        }

        try {
            return DiscordChannels::missingPermissions(
                array_map(fn(Channel $channel): string => $channel->getPlatformChannelId(), $channels),
                $this->access()->channelPermissions($serverId),
            );
        } catch (RuntimeException $exception) {
            error_log('Panel could not check Discord channel permissions: ' . strtok($exception->getMessage(), "\n"));

            return [];
        }
    }

    /** Whether the bot's account of the platform is authorized, so there is somebody to make a moderator. */
    private function isBotReady(string $platform): bool
    {
        try {
            return (new BotAccountRepository($this->database()))->findIdentity($platform) !== null;
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the bot account: ' . $exception->getMessage());

            return false;
        }
    }

    /**
     * The name of the bot's account when the bot is one that a moderator must be made of, such as on Twitch;
     * null on other platforms, and when it is not known.
     */
    private function botName(string $platform): ?string
    {
        if (!$this->platform($platform)['botIsAccount']) {
            return null;
        }

        try {
            return (new BotAccountRepository($this->database()))->findName($platform);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the name of the bot account: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Weekly email summary settings for the chosen server, or null when the database does not answer.
     *
     * @return array{email: ?string, language: string, sentAt: ?string, verifiedAt: ?string}|null
     */
    private function reportSettings(string $platform, string $serverId): ?array
    {
        try {
            return (new ServerRepository($this->database()))->findReportSettings($platform, $serverId);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read weekly report settings: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Whether the bot is a moderator of the server, as the bot last checked, where it is an account that must be made
     * one, such as on Twitch; null on other platforms, and while it is not known.
     */
    private function botIsModerator(string $platform, string $serverId): ?bool
    {
        if (!$this->platform($platform)['botIsAccount']) {
            return null;
        }

        try {
            return (new ServerRepository($this->database()))->findBotIsModerator($platform, $serverId);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read whether the bot is a moderator: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Whom the bot leaves alone on the chosen server: whether the owner and administrators, the roles that are exempt
     * and the roles that can still be added. Null when the database does not answer; the roles alone are null
     * when Discord does not, since only Discord knows their names.
     *
     * @return array{
     *     admins: bool,
     *     roles: array{
     *         exempt: list<array{id: string, name: ?string, color: ?string}>,
     *         choices: list<array{id: string, name: string, color: ?string}>,
     *     }|null,
     * }|null
     *     name: null for a role deleted on Discord since; color: as in CSS, or null for a role without one
     */
    private function exemptions(string $platform, string $serverId): ?array
    {
        try {
            $saved = (new ServerRepository($this->database()))->findExemptions($platform, $serverId);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the exemptions: ' . $exception->getMessage());
            $saved = null;
        }

        if ($saved === null) {
            return null;
        }

        try {
            $roles = $this->access()->roles($serverId);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the roles from Discord: ' . $exception->getMessage());

            return ['admins' => $saved['admins'], 'roles' => null];
        }

        $isExempt = fn(array $role): bool => in_array($role['id'], $saved['roleIds'], true);
        $exempt = array_values(array_filter($roles, $isExempt));

        // a role deleted on Discord has no name any more, but still shows, so it can be taken off the list
        foreach (array_diff($saved['roleIds'], array_column($roles, 'id')) as $deletedId) {
            $exempt[] = ['id' => $deletedId, 'name' => null, 'color' => null];
        }

        return [
            'admins' => $saved['admins'],
            'roles' => [
                'exempt' => $exempt,
                'choices' => array_values(array_filter($roles, fn(array $role): bool => !$isExempt($role))),
            ],
        ];
    }

    /**
     * One page of what the bot did on the chosen server, newest first, or null for the events when the database
     * does not answer. ?before=<id> shows the events older than that one, and ?channel=, ?category= and ?action=
     * narrow the list; a value that is not among the choices is ignored.
     *
     * @return array{
     *     events: list<ModerationEvent>|null,
     *     isNewest: bool,
     *     before: ?int,
     *     olderBefore: ?int,
     *     filters: array<string, string>,
     *     choices: array{channel: list<array{id: string, name: string}>, category: list<string>, action: list<string>},
     * }
     *     before: the current page's cursor, or null on the newest page;
     *     olderBefore: the id to ask for the next older page with, or null when there is none;
     *     filters: the chosen ones by name, as they go back into the links
     */
    private function moderationLog(string $platform, string $serverId): array
    {
        $before = filter_var($_GET['before'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $before = is_int($before) ? $before : null;
        $choices = ['channel' => [], 'category' => $this->ruleCategories(), 'action' => self::RULE_ACTIONS];
        $filters = [];
        $events = null;

        try {
            // the channels connected now; an event from a channel that was replaced shows only without this filter
            foreach ((new ChannelRepository($this->database()))->findForServer($platform, $serverId) as $channel) {
                $choices['channel'][] = ['id' => $channel->getPlatformChannelId(), 'name' => $channel->getName()];
            }

            $allowed = ['channel' => array_column($choices['channel'], 'id'), 'wrong' => ['1']] + $choices;

            foreach ($allowed as $name => $values) {
                if (in_array($_GET[$name] ?? null, $values, true)) {
                    $filters[$name] = $_GET[$name];
                }
            }

            // one more than a page tells whether there are older events
            $events = (new ModerationEventRepository($this->database()))->findForServer(
                $platform,
                $serverId,
                $before,
                self::LOG_PAGE_SIZE + 1,
                $filters['channel'] ?? null,
                $filters['category'] ?? null,
                $filters['action'] ?? null,
                isset($filters['wrong']),
            );
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the events: ' . $exception->getMessage());
        }

        $page = $events === null ? null : array_slice($events, 0, self::LOG_PAGE_SIZE);

        return [
            'events' => $page,
            'isNewest' => $before === null,
            'before' => $before,
            'olderBefore' => $events !== null && count($events) > self::LOG_PAGE_SIZE ? end($page)->getId() : null,
            'filters' => $filters,
            'choices' => $choices,
        ];
    }

    /**
     * Each place for a channel, with the channel there, the languages its model can use and the available models,
     * or null while it is free. Null instead of the list when the database does not answer.
     *
     * @return array<int, array{
     *     channel: Channel,
     *     languages: list<string>,
     *     modelLabel: string,
     *     modelSize: ?string,
     *     modelChoices: list<array{slug: string, label: string, size: ?string, isForLanguage: bool}>,
     *     missingPermissions: list<string>,
     * }|null>|null by slot
     */
    private function channelSlots(string $platform, string $serverId): ?array
    {
        try {
            $channels = (new ChannelRepository($this->database()))->findForServer($platform, $serverId);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the channels: ' . $exception->getMessage());

            return null;
        }

        $slots = array_fill_keys($this->channelSlotsOf($platform), null);
        $offers = array_column(Config::load('models'), null, 'slug');
        $availableModels = $this->availableModels();
        $missingByChannel = $this->missingChannelPermissions($platform, $serverId, $channels);

        foreach ($channels as $channel) {
            $slots[$channel->getSlot()] = [
                'channel' => $channel,
                'languages' => $this->modelLanguages($channel->getModel()),
                // a model the home page does not list still shows, under the name the database has
                'modelLabel' => $offers[$channel->getModel()]['label'] ?? $channel->getModel(),
                'modelSize' => $offers[$channel->getModel()]['size'] ?? null,
                'modelChoices' => array_map(fn(string $slug): array => [
                    'slug' => $slug,
                    'label' => $offers[$slug]['label'] ?? $slug,
                    'size' => $offers[$slug]['size'] ?? null,
                    'isForLanguage' => in_array($channel->getLanguage(), $this->modelLanguages($slug), true),
                ], $availableModels),
                'missingPermissions' => $missingByChannel[$channel->getPlatformChannelId()] ?? [],
            ];
        }

        return $slots;
    }

    /**
     * What a free slot or a change offers: the channels to choose from, or null when Discord does not answer,
     * the languages of the default model, and the language chosen at the start: that of a connected channel, or else the page's.
     *
     * @param array<int, array{channel: Channel}|null> $slots
     * @return array{channels: list<array{id: string, name: string}>|null, languages: list<string>, language: string}
     */
    private function channelChoice(string $serverId, array $slots): array
    {
        $connected = array_column(array_filter($slots), 'channel');
        $languages = $this->modelLanguages($this->channelDefaults()['model']);
        $language = $connected === [] ? $this->lang()->code() : $connected[0]->getLanguage();

        try {
            $channels = $this->access()->availableChannels($serverId, $connected);
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the channels from Discord: ' . $exception->getMessage());
            $channels = null;
        }

        return [
            'channels' => $channels,
            'languages' => $languages,
            'language' => in_array($language, $languages, true) ? $language : ($languages[0] ?? ''),
        ];
    }

    /**
     * Adds each author's picture from Discord, or initials for other platforms and when there is none. The bot stores
     * no pictures, so they are kept in the session for a while, an unknown user too. After any other failure the rest
     * is not asked for, so a Discord that does not answer delays the page only once.
     *
     * @param list<array{id: string, name: string, events: int, category: string}> $authors
     * @return list<array{id: string, name: string, events: int, category: string, avatarUrl: ?string, initials: string, tone: int}>
     */
    private function withAvatars(string $platform, array $authors): array
    {
        $canFetchDiscord = $platform === 'discord';
        $saved = is_array($_SESSION['authorAvatars'] ?? null) ? $_SESSION['authorAvatars'] : [];
        // only the pictures still fresh stay, so the session does not keep growing
        $saved = array_filter($saved, fn(mixed $entry): bool => is_int($entry['time'] ?? null) && $entry['time'] > time() - self::AVATAR_SECONDS);
        $isDiscordDown = false;

        foreach ($authors as $index => $author) {
            $cacheKey = $platform . ':' . $author['id'];

            if ($canFetchDiscord && !isset($saved[$cacheKey]) && !$isDiscordDown) {
                try {
                    $url = DiscordBotClient::fromEnvironment()->fetchAvatarUrl($author['id']);
                } catch (RuntimeException $exception) {
                    error_log('Panel could not read the picture of an author: ' . strtok($exception->getMessage(), "\n"));
                    $url = null;
                    // a user Discord does not know is an answer; anything else means Discord may not answer the rest either
                    $isDiscordDown = $exception->getCode() !== 404;
                }

                if (!$isDiscordDown) {
                    $saved[$cacheKey] = ['url' => $url, 'time' => time()];
                }
            }

            $url = $canFetchDiscord ? ($saved[$cacheKey]['url'] ?? null) : null;
            $authors[$index] += [
                'avatarUrl' => is_string($url) ? $url : null,
                'initials' => $this->initials($author['name']),
                // from the ID, so the same person keeps the same colour from page to page
                'tone' => crc32($author['id']) % self::AVATAR_TONES,
            ];
        }

        if ($canFetchDiscord) {
            $_SESSION['authorAvatars'] = $saved;
        }

        return $authors;
    }

    /**
     * The author of an event with their picture, a link to their profile and how often they broke the rules on this
     * server lately; null once bin/cleanup.php has removed the author from the event.
     *
     * @return array{id: string, name: string, events: int, category: string, avatarUrl: ?string, initials: string, tone: int, profileUrl: ?string}|null
     *     events and category: in the last AUTHOR_HISTORY_DAYS days, this event included
     */
    private function eventAuthor(string $platform, string $serverId, ModerationEvent $event): ?array
    {
        $id = $event->getAuthorPlatformId();

        if ($id === null) {
            return null;
        }

        try {
            $history = (new ModerationEventRepository($this->database()))
                ->topAuthors($platform, $serverId, self::AUTHOR_HISTORY_DAYS, 1, $id)[0] ?? null;
        } catch (RuntimeException $exception) {
            error_log('Panel could not read the author history: ' . strtok($exception->getMessage(), "\n"));
            $history = null;
        }
        $platforms = Config::load('platforms');
        $profileUrl = array_column($platforms, 'profileUrl', 'slug')[$platform] ?? null;

        return $this->withAvatars($platform, [[
            'id' => $id,
            'name' => (string) $event->getAuthorName(),
            // an event older than the period is not counted in it
            'events' => $history['events'] ?? 0,
            'category' => $history['category'] ?? $event->getCategory(),
        ]])[0] + ['profileUrl' => $profileUrl === null ? null : sprintf($profileUrl, $id)];
    }

    /** The first letters of the first two words of a name, as Discord shows a server without an icon. */
    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim(mb_scrub($name, 'UTF-8')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_slice($parts, 0, 2);

        return mb_strtoupper(implode('', array_map(fn(string $word): string => mb_substr($word, 0, 1, 'UTF-8'), $words)), 'UTF-8');
    }

    /**
     * The test box: the languages to choose from, with the first channel's language chosen at the start,
     * and the levels for the columns of the result.
     *
     * @return array{languages: list<string>, language: string, levels: list<string>, maxLength: int}
     */
    private function messageCheck(string $platform, string $serverId): array
    {
        try {
            $language = (new ChannelRepository($this->database()))->firstLanguage($platform, $serverId);
        } catch (RuntimeException $exception) {
            // the box still works, only with the page's language chosen
            error_log('Panel could not read the channel language: ' . $exception->getMessage());
            $language = null;
        }

        return [
            'languages' => $this->testClassifier()->languages(),
            'language' => $language ?? $this->lang()->code(),
            'levels' => MessageClassifier::LEVELS,
            'maxLength' => self::TEST_MAX_LENGTH,
        ];
    }
}
