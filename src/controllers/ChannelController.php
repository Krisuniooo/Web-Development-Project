<?php

declare(strict_types=1);

namespace App\Controller;

use App\Lang;
use App\Mail\SmtpClient;
use App\Mail\WeeklyReport;
use App\Model\Channel;
use App\Model\ChannelRule;
use App\Discord\DiscordClient;
use App\Repository\ChannelRepository;
use App\Repository\ModerationEventRepository;
use App\Repository\ServerRepository;
use RuntimeException;

/**
 * The forms of the panel that change the channels of the chosen server, and whom the bot leaves alone on them.
 * Each one checks again that the form came from this site, that the user may manage the server and that the channel
 * it names belongs to it, then goes back to its section.
 */
final class ChannelController extends AbstractPanelController
{
    // back to the card of the exemptions, which is below the channels, so the page does not jump to its top
    private const EXEMPTIONS_URL = '/app/channels#exemptions';
    private const REPORT_URL = '/app';
    private const REPORT_OPEN_URL = '/app?report=1';
    // database-backed per-server cooldowns (cannot be bypassed by starting a new browser session)
    private const REPORT_COOLDOWN_SECONDS = 300;
    private const REPORT_VERIFY_COOLDOWN_SECONDS = 300;

    public function setLanguage(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $language = $_POST['language'] ?? null;
        $savedChannelId = null;

        try {
            $repository = new ChannelRepository($this->database());
            $channel = $this->postedChannel($repository, $user['platform'], $managedServer['id']);

            // only a language the channel's model has questions in
            if ($channel !== null && in_array($language, $this->modelLanguages($channel->getModel()), true)) {
                $repository->setLanguage($channel->getId(), $language);
                $savedChannelId = $channel->getId();
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not save the channel language: ' . $exception->getMessage());
        }

        if ($savedChannelId !== null) {
            // the channel's own button shows it, so no notice
            $_SESSION['savedChannelId'] = $savedChannelId;
            $_SESSION['savedField'] = 'language';
        } else {
            $_SESSION['notice'] = ['text' => 'channels.save_error', 'isError' => true];
        }

        $this->redirect('/app/channels');
    }

    /** Pauses a channel of the chosen server, or lets the bot moderate it again; its settings stay. */
    public function setStatus(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $status = $_POST['status'] ?? null;
        $isSaved = false;

        try {
            $repository = new ChannelRepository($this->database());
            $channel = $this->postedChannel($repository, $user['platform'], $managedServer['id']);

            // only a status the database knows
            if ($channel !== null && in_array($status, Channel::STATUSES, true)) {
                $repository->setStatus($channel->getId(), $status);
                $isSaved = true;
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not save the channel status: ' . $exception->getMessage());
        }

        $_SESSION['notice'] = $isSaved
            ? ['text' => $status === Channel::STATUS_PAUSED ? 'channels.paused' : 'channels.resumed', 'isError' => false]
            : ['text' => 'channels.status_error', 'isError' => true];

        $this->redirect('/app/channels');
    }

    /** Saves the model that checks one channel of the chosen server; its language and rules stay. */
    public function setModel(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $model = $_POST['model'] ?? null;
        $savedChannelId = null;

        try {
            $repository = new ChannelRepository($this->database());
            $channel = $this->postedChannel($repository, $user['platform'], $managedServer['id']);

            // only a model the bot has, and one with questions in the channel's language
            if (
                $channel !== null
                && in_array($model, $this->availableModels(), true)
                && in_array($channel->getLanguage(), $this->modelLanguages($model), true)
            ) {
                $repository->setModel($channel->getId(), $model);
                $savedChannelId = $channel->getId();
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not save the channel model: ' . $exception->getMessage());
        }

        if ($savedChannelId !== null) {
            // the channel's own button shows it, so no notice
            $_SESSION['savedChannelId'] = $savedChannelId;
            $_SESSION['savedField'] = 'model';
        } else {
            $_SESSION['notice'] = ['text' => 'models.save_error', 'isError' => true];
        }

        $this->redirect('/app/channels');
    }

    /** Connects a channel the bot can see to a free slot of the chosen server, with the default rules. */
    public function connect(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $slot = filter_var($_POST['slot'] ?? null, FILTER_VALIDATE_INT);
        $platformChannelId = $_POST['channel'] ?? null;
        $language = $_POST['language'] ?? null;
        $defaults = $this->channelDefaults();
        $isConnected = false;

        try {
            $repository = new ChannelRepository($this->database());
            $connected = $repository->findForServer($user['platform'], $managedServer['id']);
            $takenSlots = array_map(fn(Channel $channel): int => $channel->getSlot(), $connected);

            // only on a platform where channels are chosen here, in a free slot, with a language the model has questions in
            if (
                $this->platform($user['platform'])['connect'] === 'invite'
                && in_array($slot, $this->channelSlotsOf($user['platform']), true)
                && !in_array($slot, $takenSlots, true)
                && in_array($language, $this->modelLanguages($defaults['model']), true)
            ) {
                // only a channel the bot can see and that is not connected yet; its name comes from Discord, not from the form
                foreach ($this->access()->availableChannels($managedServer['id'], $connected) as $channel) {
                    if ($channel['id'] === $platformChannelId) {
                        $isConnected = $repository->add(
                            $user['platform'],
                            $managedServer['id'],
                            $slot,
                            $channel['id'],
                            $channel['name'],
                            $defaults['model'],
                            $language,
                            $defaults['rules'],
                        );
                        break;
                    }
                }
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not connect a channel: ' . $exception->getMessage());
        }

        $_SESSION['notice'] = $isConnected
            ? ['text' => 'channels.connected', 'isError' => false]
            : ['text' => 'channels.connect_error', 'isError' => true];

        $this->redirect('/app/channels');
    }

    /** Moves a slot of the chosen server to another channel the bot can see; the language, model, rules and status stay. */
    public function change(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $slot = filter_var($_POST['slot'] ?? null, FILTER_VALIDATE_INT);
        $platformChannelId = $_POST['channel'] ?? null;
        $isChanged = false;

        try {
            $repository = new ChannelRepository($this->database());
            // a server that is its own only chat has no other channel to move to
            $connected = count($this->channelSlotsOf($user['platform'])) > 1
                ? $repository->findForServer($user['platform'], $managedServer['id'])
                : [];

            foreach ($connected as $current) {
                if ($current->getSlot() !== $slot) {
                    continue;
                }

                // only a channel the bot can see and that is not connected yet; its name comes from Discord, not from the form
                foreach ($this->access()->availableChannels($managedServer['id'], $connected) as $channel) {
                    if ($channel['id'] === $platformChannelId) {
                        $repository->setPlatformChannel($current->getId(), $channel['id'], $channel['name']);
                        $isChanged = true;
                    }
                }
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not change a channel: ' . $exception->getMessage());
        }

        $_SESSION['notice'] = $isChanged
            ? ['text' => 'channels.changed', 'isError' => false]
            : ['text' => 'channels.change_error', 'isError' => true];

        $this->redirect('/app/channels');
    }

    /**
     * Disconnects a channel of the chosen server: on a platform with channel slots (Discord), frees the slot and
     * removes the channel's rules and logs; on a platform where the server is its own only chat (Twitch), only the
     * owner may disconnect it, marking the channel as removed so it can be reconnected later from the servers tab.
     */
    public function disconnect(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $isServerChat = $this->platform($user['platform'])['connect'] === 'panel';
        $isDisconnected = false;

        try {
            $repository = new ChannelRepository($this->database());
            $channel = $this->postedChannel($repository, $user['platform'], $managedServer['id']);

            if ($channel !== null && !$isServerChat) {
                $isDisconnected = $repository->delete($channel->getId());
            } elseif ($channel !== null && $isServerChat && $managedServer['id'] === $user['id']) {
                (new ServerRepository($this->database()))->markRemoved($user['platform'], $managedServer['id']);
                unset($_SESSION['managedServerId']);
                $isDisconnected = true;
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not disconnect a channel: ' . strtok($exception->getMessage(), "\n"));
        }

        $_SESSION['notice'] = $isDisconnected
            ? ['text' => 'channels.disconnected', 'isError' => false]
            : ['text' => 'channels.disconnect_error', 'isError' => true];

        $this->redirect($isDisconnected && $isServerChat ? '/app/servers' : '/app/channels');
    }

    public function saveRules(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $posted = is_array($_POST['rules'] ?? null) ? $_POST['rules'] : [];
        $postedTimeout = filter_var($_POST['timeoutSeconds'] ?? null, FILTER_VALIDATE_INT);
        $hasValidTimeout = !isset($_POST['timeoutSeconds'])
            || (is_int($postedTimeout) && in_array($postedTimeout, self::TIMEOUT_DURATIONS, true));
        $postedEscalation = filter_var($_POST['escalationAfter'] ?? null, FILTER_VALIDATE_INT);
        $hasValidEscalation = !isset($_POST['escalationAfter'])
            || (is_int($postedEscalation) && in_array($postedEscalation, self::ESCALATION_THRESHOLDS, true));
        $postedWindow = filter_var($_POST['escalationWindowMinutes'] ?? null, FILTER_VALIDATE_INT);
        $hasValidWindow = !isset($_POST['escalationWindowMinutes'])
            || (is_int($postedWindow) && in_array($postedWindow, self::ESCALATION_WINDOWS, true));
        $savedChannelId = null;

        try {
            $repository = new ChannelRepository($this->database());
            $channel = $this->postedChannel($repository, $user['platform'], $managedServer['id']);
            $rules = $channel === null || !$hasValidTimeout || !$hasValidEscalation || !$hasValidWindow
                ? null
                : $this->postedRules($channel->getId(), $posted);

            if ($rules !== null) {
                $repository->saveRules(
                    $rules,
                    is_int($postedTimeout) ? $postedTimeout : null,
                    is_int($postedEscalation) ? $postedEscalation : null,
                    is_int($postedWindow) ? $postedWindow : null,
                );
                $savedChannelId = $channel->getId();
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not save the rules: ' . $exception->getMessage());
        }

        if ($savedChannelId !== null) {
            // the channel's own button shows it, so no notice
            $_SESSION['savedChannelId'] = $savedChannelId;
        } else {
            $_SESSION['notice'] = ['text' => 'limits.save_error', 'isError' => true];
        }

        $this->redirect('/app/limits');
    }

    /** Turns on or off that the bot leaves the owner and administrators of the chosen server alone. */
    public function setAdminsExempt(): void
    {
        [$user, $managedServer] = $this->requireForm();

        // a checkbox, so it is sent only while ticked
        $isExempt = isset($_POST['exempt']);
        $isSaved = false;

        try {
            // only a platform whose servers have administrators to exempt
            if ($this->platform($user['platform'])['exemptions']) {
                (new ServerRepository($this->database()))->setAdminsExempt($user['platform'], $managedServer['id'], $isExempt);
                $isSaved = true;
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not save the exemption of administrators: ' . $exception->getMessage());
        }

        $_SESSION['notice'] = $isSaved
            ? ['text' => $isExempt ? 'exemptions.admins_on' : 'exemptions.admins_off', 'isError' => false]
            : ['text' => 'exemptions.save_error', 'isError' => true];

        $this->redirect(self::EXEMPTIONS_URL);
    }

    /** Adds a role of the chosen server to those the bot leaves alone, or takes one off the list. */
    public function setRoleExempt(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $roleId = $_POST['role'] ?? null;
        $isExempt = ($_POST['exempt'] ?? null) === '1';
        // only a platform whose servers have roles to exempt
        $hasRoles = $this->platform($user['platform'])['exemptions'];
        $isSaved = false;

        try {
            $repository = new ServerRepository($this->database());

            if (!$hasRoles) {
                // nothing is saved
            } elseif (!$isExempt && DiscordClient::isId($roleId)) {
                // Discord is not asked, so a role deleted there can still be taken off
                $repository->removeExemptRole($user['platform'], $managedServer['id'], $roleId);
                $isSaved = true;
            } elseif ($isExempt && in_array($roleId, array_column($this->access()->roles($managedServer['id']), 'id'), true)) {
                // only a role the server has now
                $repository->addExemptRole($user['platform'], $managedServer['id'], $roleId);
                $isSaved = true;
            }
        } catch (RuntimeException $exception) {
            error_log('Panel could not save an exempt role: ' . $exception->getMessage());
        }

        // the list shows the change itself, so only a failure gets a notice
        if (!$isSaved) {
            $_SESSION['notice'] = ['text' => 'exemptions.save_error', 'isError' => true];
        }

        $this->redirect(self::EXEMPTIONS_URL);
    }

    /** Marks or unmarks a moderation event of the chosen server as a wrong decision (false positive). */
    public function setEventFeedback(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $eventId = filter_var($_POST['event'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $wrong = $_POST['wrong'] ?? null;
        $isValid = is_int($eventId) && ($wrong === '1' || $wrong === '0');
        $isWrong = $wrong === '1';
        $isSaved = false;

        if ($isValid) {
            try {
                $isSaved = (new ModerationEventRepository($this->database()))->setWrong(
                    $eventId,
                    $user['platform'],
                    $managedServer['id'],
                    $isWrong,
                );
            } catch (RuntimeException $exception) {
                error_log('Panel could not save event feedback: ' . $exception->getMessage());
            }
        }

        $_SESSION['notice'] = $isSaved
            ? ['text' => $isWrong ? 'logs.feedback.marked' : 'logs.feedback.unmarked', 'isError' => false]
            : ['text' => 'logs.feedback.error', 'isError' => true];

        $this->redirect(self::safeLogsBack($_POST['back'] ?? null));
    }

    /**
     * Saves or clears weekly moderation summary email settings for the managed server.
     * Any new or changed address must be confirmed via a single-use verification link before reports can be sent.
     */
    public function saveReportSettings(): void
    {
        [$user, $managedServer] = $this->requireForm();

        $rawEmail = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $email = $rawEmail === '' ? null : $rawEmail;
        $language = is_string($_POST['language'] ?? null) && in_array($_POST['language'], Lang::SUPPORTED, true)
            ? $_POST['language']
            : $this->lang()->code();

        if ($email !== null && !SmtpClient::isValidEmail($email)) {
            $_SESSION['notice'] = ['text' => 'report.invalid_email', 'isError' => true];
            $this->redirect(self::REPORT_OPEN_URL);
        }

        try {
            $pdo = $this->database();
            $servers = new ServerRepository($pdo);

            if ($email === null) {
                $isSaved = $servers->clearReportSettings($user['platform'], $managedServer['id'], $language);
                $_SESSION['notice'] = $isSaved
                    ? ['text' => 'report.disabled', 'isError' => false]
                    : ['text' => 'report.save_error', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            $existing = $servers->findReportSettings($user['platform'], $managedServer['id']);

            if ($existing === null) {
                $_SESSION['notice'] = ['text' => 'report.save_error', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            // Keeping the same already-verified email only updates the preferred language
            if (
                $existing['email'] !== null
                && strcasecmp($existing['email'], $email) === 0
                && $existing['verifiedAt'] !== null
            ) {
                $isSaved = $servers->updateReportLanguage($user['platform'], $managedServer['id'], $language);
                $_SESSION['notice'] = $isSaved
                    ? ['text' => 'report.saved', 'isError' => false]
                    : ['text' => 'report.save_error', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            if (!SmtpClient::isConfigured()) {
                $claim = $servers->claimPendingReportEmail(
                    $user['platform'],
                    $managedServer['id'],
                    $email,
                    $language,
                    null,
                    self::REPORT_VERIFY_COOLDOWN_SECONDS,
                );
                $_SESSION['notice'] = $claim['status'] === 'claimed'
                    ? ['text' => 'report.pending_no_smtp', 'isError' => false]
                    : ['text' => 'report.save_error', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            $appUrl = trim((string) getenv('APP_URL'));

            if (!WeeklyReport::isValidAppUrl($appUrl)) {
                error_log('Panel could not send weekly report verification: APP_URL is missing or invalid');
                $_SESSION['notice'] = ['text' => 'report.save_error', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $mail = WeeklyReport::renderVerification($language, $appUrl, $token);

            // Atomically claim the cooldown slot BEFORE SMTP I/O so no DB transaction/row lock is held over the network
            $claim = $servers->claimPendingReportEmail(
                $user['platform'],
                $managedServer['id'],
                $email,
                $language,
                $tokenHash,
                self::REPORT_VERIFY_COOLDOWN_SECONDS,
            );

            if ($claim['status'] === 'rate_limited') {
                $_SESSION['notice'] = ['text' => 'report.verify_rate_limited', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            if ($claim['status'] !== 'claimed' || $claim['previous'] === null) {
                $_SESSION['notice'] = ['text' => 'report.save_error', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            try {
                SmtpClient::fromEnvironment()->send($email, $mail['subject'], $mail['text'], $mail['html']);
            } catch (RuntimeException $error) {
                // Restore previous verified email on SMTP failure while keeping report_verify_sent_at set
                $prev = $claim['previous'];
                $servers->restoreReportEmailAfterFailure(
                    $user['platform'],
                    $managedServer['id'],
                    $prev['email'],
                    $prev['language'],
                    $prev['verifiedAt'],
                );
                throw $error;
            }

            $_SESSION['notice'] = ['text' => 'report.verify_sent', 'isError' => false];
        } catch (RuntimeException $exception) {
            error_log('Panel could not save weekly report settings: ' . strtok($exception->getMessage(), "\n"));
            $_SESSION['notice'] = ['text' => 'report.save_error', 'isError' => true];
        }

        $this->redirect(self::REPORT_URL);
    }

    /** Sends an immediate 7-day test summary to the server's VERIFIED address (rate-limited per server in PostgreSQL). */
    public function sendReportNow(): void
    {
        [$user, $managedServer] = $this->requireForm();

        if (!SmtpClient::isConfigured()) {
            $_SESSION['notice'] = ['text' => 'report.not_configured', 'isError' => true];
            $this->redirect(self::REPORT_URL);
        }

        try {
            $pdo = $this->database();
            $servers = new ServerRepository($pdo);
            $settings = $servers->findReportSettings($user['platform'], $managedServer['id']);

            if ($settings === null || $settings['email'] === null) {
                $_SESSION['notice'] = ['text' => 'report.send_no_email', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            if ($settings['verifiedAt'] === null) {
                $_SESSION['notice'] = ['text' => 'report.send_unverified', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            $appUrl = trim((string) getenv('APP_URL'));

            if (!WeeklyReport::isValidAppUrl($appUrl)) {
                error_log('Panel could not send weekly report email: APP_URL is missing or invalid');
                $_SESSION['notice'] = ['text' => 'report.send_error', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            // Atomically claim the cooldown slot BEFORE SMTP I/O so concurrent sessions cannot multiply emails
            if (!$servers->claimManualReportSend($user['platform'], $managedServer['id'], self::REPORT_COOLDOWN_SECONDS)) {
                $_SESSION['notice'] = ['text' => 'report.send_rate_limited', 'isError' => true];
                $this->redirect(self::REPORT_URL);
            }

            $stats = WeeklyReport::collect($pdo, $user['platform'], $managedServer['id'], $managedServer['name']);
            $email = WeeklyReport::render($stats, $settings['language'], $appUrl);
            SmtpClient::fromEnvironment()->send($settings['email'], $email['subject'], $email['text'], $email['html']);
            $_SESSION['notice'] = ['text' => 'report.sent', 'isError' => false];
        } catch (RuntimeException $exception) {
            error_log('Panel could not send weekly report email: ' . strtok($exception->getMessage(), "\n"));
            $_SESSION['notice'] = ['text' => 'report.send_error', 'isError' => true];
        }

        $this->redirect(self::REPORT_URL);
    }

    /** Only returns back to the logs list or an event page on this site; any other value falls back to /app/logs. */
    public static function safeLogsBack(mixed $back): string
    {
        if (is_string($back) && preg_match('#^/app/logs(?:/\d+)?(?:\?[A-Za-z0-9._~=&%-]*)?\z#', $back) === 1) {
            return $back;
        }

        return '/app/logs';
    }

    /** The channel a form names in "channel", or null unless it is a channel of the chosen server: a form can change no other. */
    private function postedChannel(ChannelRepository $repository, string $platform, string $serverId): ?Channel
    {
        $id = filter_var($_POST['channel'] ?? null, FILTER_VALIDATE_INT);

        foreach ($repository->findForServer($platform, $serverId) as $channel) {
            if ($channel->getId() === $id) {
                return $channel;
            }
        }

        return null;
    }

    /**
     * The rules a form sent for a channel: every category with a known level and an action the bot performs.
     * Null when any of them is missing or unknown, so nothing is saved then.
     *
     * @return list<ChannelRule>|null
     */
    private function postedRules(int $channelId, array $posted): ?array
    {
        $rules = [];

        foreach ($this->ruleCategories() as $category) {
            $level = $posted[$category]['level'] ?? null;
            $action = $posted[$category]['action'] ?? null;

            if (!in_array($level, $this->ruleLevels(), true) || !in_array($action, self::RULE_ACTIONS, true)) {
                return null;
            }

            $rules[] = new ChannelRule($channelId, $category, $level, $action);
        }

        return $rules;
    }
}
