<?php

declare(strict_types=1);

namespace App\Twitch;

use RuntimeException;

/**
 * Talks to Twitch for the user who logs in: who they are and which channels they may manage,
 * their own and those they moderate. On Twitch no bot can answer that, only the user's own token,
 * so the token is asked at login and again whenever the panel checks the access.
 * The same client also authorizes the bot's own account and keeps its token fresh,
 * makes the bot a moderator of a channel with its owner's token, and revokes the tokens the app no longer needs.
 */
final class TwitchClient
{
    // where users agree to log in and tokens are made and checked
    private const AUTH_URL = 'https://id.twitch.tv/oauth2';
    private const API_URL = 'https://api.twitch.tv/helix';
    // only the list of channels the user moderates; their own name and picture need no permission
    private const SCOPE = 'user:read:moderated_channels';
    // what the bot's account needs: to read chat, delete messages, time out authors (Twitch's timeout endpoint
    // uses moderator:manage:banned_users), and know where it is still a moderator
    private const BOT_SCOPE = 'user:read:chat moderator:manage:chat_messages moderator:manage:banned_users user:read:moderated_channels';
    // what the owner of a channel agrees to when connecting it: that the bot is made a moderator, once
    private const CONNECT_SCOPE = 'channel:manage:moderators';
    // Twitch keeps profile pictures here, and only a picture from here is shown
    private const PICTURE_URL = 'https://static-cdn.jtvnw.net/';
    // the most channels or users Twitch gives in one answer
    private const PAGE_SIZE = 100;
    // the most answers read for one list, so a login never takes long: 500 moderated channels
    private const MAX_PAGES = 5;
    private const TIMEOUT_SECONDS = 10;
    // revoking runs on the way out, such as at logout, so it waits less
    private const REVOKE_TIMEOUT_SECONDS = 3;
    private const OK = 200;
    // how Twitch answers a token that expired or was taken back, and the answers to adding a moderator
    private const UNAUTHORIZED = 401;
    private const NO_CONTENT = 204;
    private const BAD_REQUEST = 400;
    private const UNPROCESSABLE = 422;

    public function __construct(
        private string $clientId,
        private string $clientSecret,
        private string $redirectUri,
        private string $authUrl,
        private string $apiUrl,
        private ?string $authorizeUrl = null,
    ) {
    }

    /** The client with the settings from .env; Twitch's own addresses, or fake ones for tests. */
    public static function fromEnvironment(): self
    {
        return new self(
            (string) getenv('TWITCH_CLIENT_ID'),
            (string) getenv('TWITCH_CLIENT_SECRET'),
            rtrim((string) getenv('APP_URL'), '/') . '/auth/twitch/callback',
            getenv('TWITCH_AUTH_URL') ?: self::AUTH_URL,
            getenv('TWITCH_API_URL') ?: self::API_URL,
            getenv('TWITCH_AUTHORIZE_URL') ?: null,
        );
    }

    public static function isConfigured(): bool
    {
        return getenv('TWITCH_CLIENT_ID') && getenv('TWITCH_CLIENT_SECRET') && getenv('APP_URL');
    }

    /** Digits only, like every Twitch id, so it is safe in an address. */
    public static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^\d{1,20}$/', $id) === 1;
    }

    /** The address of a profile picture, or null unless it is one of Twitch's own, which is all the page may show. */
    public static function pictureUrl(mixed $url): ?string
    {
        $isFromTwitch = is_string($url)
            && str_starts_with($url, self::PICTURE_URL)
            && preg_match('~^[A-Za-z0-9:/._-]+\z~', $url) === 1;

        return $isFromTwitch ? $url : null;
    }

    /** Where the browser goes for the user to agree; $state comes back with them. */
    public function authorizeUrl(string $state): string
    {
        return $this->buildAuthorizeUrl($state, self::SCOPE, false);
    }

    /** Where the browser goes for the owner of a channel to agree that the bot is made a moderator of it. */
    public function connectAuthorizeUrl(string $state): string
    {
        return $this->buildAuthorizeUrl($state, self::CONNECT_SCOPE, false);
    }

    /**
     * Where the browser goes for the bot's own account to agree. Twitch asks again even of an account that agreed
     * before, and lets the person pick another account, since the bot is rarely the one logged in to Twitch.
     */
    public function botAuthorizeUrl(string $state): string
    {
        return $this->buildAuthorizeUrl($state, self::BOT_SCOPE, true);
    }

    /**
     * Trades the one-time code from the redirect for an access token.
     *
     * @return array{accessToken: string, refreshToken: ?string, expiresIn: int} expiresIn: in seconds, about four hours;
     *     the login forgets the refresh token, only the bot's account keeps it
     */
    public function exchangeCode(string $code): array
    {
        return $this->tokens([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
        ]);
    }

    /**
     * New tokens in place of the ones that are about to expire. Twitch may give another refresh token,
     * and then the old one stops working, so the new one must be kept.
     * Throws with the code 400 or 401 when Twitch no longer takes the refresh token, such as after the account took the access back.
     *
     * @return array{accessToken: string, refreshToken: string, expiresIn: int}
     */
    public function refresh(string $refreshToken): array
    {
        $tokens = $this->tokens(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);

        if ($tokens['refreshToken'] === null) {
            throw new RuntimeException('Twitch token response has no refresh token');
        }

        return ['refreshToken' => $tokens['refreshToken']] + $tokens;
    }

    /**
     * Whose token it is and what it allows. Twitch asks apps to do this when they start and every hour after,
     * and answers with the code 401 once the token no longer works.
     *
     * @return array{userId: string, login: string, scopes: list<string>}
     */
    public function validate(string $accessToken): array
    {
        $token = $this->request($this->authUrl . '/validate', [
            CURLOPT_HTTPHEADER => ['Authorization: OAuth ' . $accessToken],
        ]);
        $userId = $token['user_id'] ?? null;
        $login = $token['login'] ?? null;

        if (!self::isId($userId) || !is_string($login) || $login === '') {
            throw new RuntimeException('Twitch token validation has no user: it is not the token of a person');
        }

        return [
            'userId' => $userId,
            'login' => $login,
            'scopes' => array_values(array_filter(is_array($token['scopes'] ?? null) ? $token['scopes'] : [], 'is_string')),
        ];
    }

    /** @return array{id: string, name: string, avatarUrl: ?string} the user the token belongs to */
    public function fetchUser(string $accessToken): array
    {
        $user = $this->users($accessToken, [])[0] ?? null;

        if ($user === null) {
            throw new RuntimeException('Twitch user response has no id or name');
        }

        return ['id' => $user['id'], 'name' => $user['name'], 'avatarUrl' => $user['pictureUrl']];
    }

    /**
     * The channels the user may manage: their own first, then those they moderate, sorted by name.
     *
     * @param array{id: string, name: string, avatarUrl: ?string} $user from fetchUser()
     * @return list<array{id: string, name: string, iconUrl: ?string}>
     */
    public function fetchManagedChannels(string $accessToken, array $user): array
    {
        $moderated = $this->moderatedChannels($accessToken, $user['id']);
        usort($moderated, fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        // the list of moderated channels has no pictures, so they are asked for by id, as many at once as Twitch allows
        $pictures = [];

        foreach (array_chunk(array_column($moderated, 'id'), self::PAGE_SIZE) as $ids) {
            foreach ($this->users($accessToken, $ids) as $owner) {
                $pictures[$owner['id']] = $owner['pictureUrl'];
            }
        }

        $channels = [['id' => $user['id'], 'name' => $user['name'], 'iconUrl' => $user['avatarUrl']]];

        foreach ($moderated as $channel) {
            $channels[] = $channel + ['iconUrl' => $pictures[$channel['id']] ?? null];
        }

        return $channels;
    }

    /**
     * Makes a user a moderator of the channel. Only the owner's own token can, so the caller gets it for this one
     * call and forgets it. Twitch answers some refusals the caller can act on, and those come back as words:
     * "added", "already" (nothing to do), "vip" (the role must go first) and "failed" for any other reason.
     *
     * @return 'added'|'already'|'vip'|'failed'
     * @throws RuntimeException when Twitch does not answer or turns the token down
     */
    public function addModerator(string $ownerToken, string $channelId, string $userId): string
    {
        [$status, $body] = $this->send(
            $this->apiUrl . '/moderation/moderators?' . http_build_query(['broadcaster_id' => $channelId, 'user_id' => $userId]),
            [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => '',
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $ownerToken, 'Client-Id: ' . $this->clientId],
            ],
        );

        if ($status === self::UNAUTHORIZED) {
            throw new RuntimeException('Twitch turned the owner\'s token down: HTTP ' . self::UNAUTHORIZED, self::UNAUTHORIZED);
        }

        $result = self::moderatorResult($status, $body);

        if ($result === 'failed') {
            // Twitch's own words, such as that the user is banned in the channel; they quote no message
            $reason = json_decode($body, true)['message'] ?? '';
            error_log("Twitch did not make the bot a moderator of channel $channelId: HTTP $status " . (is_string($reason) ? $reason : ''));
        }

        return $result;
    }

    /**
     * What Twitch's answer to adding a moderator means. The words are Twitch's and may change, so anything
     * not recognized is a plain failure, which the panel answers by telling the owner to add the bot by hand.
     *
     * @return 'added'|'already'|'vip'|'failed'
     */
    public static function moderatorResult(int $status, string $body): string
    {
        $reason = json_decode($body, true)['message'] ?? '';
        $message = is_string($reason) ? strtolower($reason) : '';

        return match (true) {
            $status === self::NO_CONTENT => 'added',
            $status === self::BAD_REQUEST && str_contains($message, 'already') => 'already',
            $status === self::UNPROCESSABLE && str_contains($message, 'vip') => 'vip',
            default => 'failed',
        };
    }

    /**
     * Whether the user may manage the channel now: it is their own, or they still moderate it.
     * Throws when Twitch does not answer, and with the code 401 when the token no longer works.
     */
    public function canManageChannel(string $accessToken, string $userId, string $channelId): bool
    {
        if ($userId === $channelId) {
            // nobody loses their own channel, but a banned or deleted account loses its token
            return $this->validate($accessToken)['userId'] === $userId;
        }

        return in_array($channelId, array_column($this->moderatedChannels($accessToken, $userId), 'id'), true);
    }

    /** The language the channel's owner set for the stream, such as "pl", or null when Twitch names none. */
    public function fetchChannelLanguage(string $accessToken, string $channelId): ?string
    {
        $response = $this->api('/channels?' . http_build_query(['broadcaster_id' => $channelId]), $accessToken);
        $language = $response['data'][0]['broadcaster_language'] ?? null;

        return is_string($language) && $language !== '' ? $language : null;
    }

    /**
     * Makes an access token the app has no more use for stop working at once, instead of in a few hours. Never throws:
     * a token Twitch does not know is already as good as revoked, and one that could not be revoked still expires,
     * so a failure only goes to the log.
     */
    public function revoke(string $accessToken): void
    {
        try {
            [$status] = $this->send($this->authUrl . '/revoke', [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['client_id' => $this->clientId, 'token' => $accessToken]),
                CURLOPT_TIMEOUT => self::REVOKE_TIMEOUT_SECONDS,
            ]);
        } catch (RuntimeException $error) {
            error_log('Twitch did not revoke a token: ' . $error->getMessage());

            return;
        }

        // 400 is Twitch's answer to a token it does not know, such as one that expired
        if ($status !== self::OK && $status !== self::BAD_REQUEST) {
            error_log("Twitch did not revoke a token: HTTP $status");
        }
    }

    public static function isUnauthorized(RuntimeException $error): bool
    {
        return $error->getCode() === self::UNAUTHORIZED;
    }

    /**
     * The channels the user moderates, without their own, which Twitch leaves out of this list.
     *
     * @return list<array{id: string, name: string}>
     */
    private function moderatedChannels(string $accessToken, string $userId): array
    {
        $channels = [];
        $query = ['user_id' => $userId, 'first' => self::PAGE_SIZE];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->api('/moderation/channels?' . http_build_query($query), $accessToken);

            foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $channel) {
                $id = $channel['broadcaster_id'] ?? null;
                $name = $channel['broadcaster_name'] ?? null;

                if (self::isId($id) && is_string($name) && $name !== '') {
                    $channels[] = ['id' => $id, 'name' => $name];
                }
            }

            // Twitch says where the next part of the list starts, until there is none
            $cursor = $response['pagination']['cursor'] ?? null;

            if (!is_string($cursor) || $cursor === '') {
                break;
            }

            $query['after'] = $cursor;
        }

        return $channels;
    }

    /**
     * The users with these ids, or the token's own user when there are none.
     *
     * @param list<string> $ids at most PAGE_SIZE
     * @return list<array{id: string, name: string, pictureUrl: ?string}>
     */
    private function users(string $accessToken, array $ids): array
    {
        // Twitch wants the same parameter once for each id: id=1&id=2
        $query = implode('&', array_map(fn(string $id): string => 'id=' . rawurlencode($id), $ids));
        $response = $this->api('/users' . ($query === '' ? '' : '?' . $query), $accessToken);
        $users = [];

        foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $user) {
            $id = $user['id'] ?? null;
            // the name as its owner writes it, with capitals
            $name = $user['display_name'] ?? $user['login'] ?? null;

            if (self::isId($id) && is_string($name) && $name !== '') {
                $users[] = ['id' => $id, 'name' => $name, 'pictureUrl' => self::pictureUrl($user['profile_image_url'] ?? null)];
            }
        }

        return $users;
    }

    private function api(string $path, string $accessToken): array
    {
        return $this->request($this->apiUrl . $path, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Client-Id: ' . $this->clientId],
        ]);
    }

    private function buildAuthorizeUrl(string $state, string $scope, bool $forceVerify): string
    {
        $base = $this->authorizeUrl ?? ($this->authUrl . '/authorize');

        return $base . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'scope' => $scope,
            'redirect_uri' => $this->redirectUri,
            'state' => $state,
        ] + ($forceVerify ? ['force_verify' => 'true'] : []));
    }

    /** Asks the token endpoint, which wants the client's secret with every grant. */
    private function tokens(array $grant): array
    {
        $response = $this->request($this->authUrl . '/token', [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($grant + [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ]),
        ]);

        $accessToken = $response['access_token'] ?? null;
        $refreshToken = $response['refresh_token'] ?? null;
        $expiresIn = $response['expires_in'] ?? null;

        if (!is_string($accessToken) || $accessToken === '' || !is_int($expiresIn) || $expiresIn <= 0) {
            throw new RuntimeException('Twitch token response has no access token or no lifetime');
        }

        return [
            'accessToken' => $accessToken,
            'refreshToken' => is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            'expiresIn' => $expiresIn,
        ];
    }

    /** Asks Twitch for an answer that is JSON with the status 200, and throws with the status as the code for any other. */
    private function request(string $url, array $options): array
    {
        [$status, $body] = $this->send($url, $options);
        $data = json_decode($body, true);

        if ($status !== self::OK || !is_array($data)) {
            // the status is also the code, for a caller that tells an expired token from the rest
            throw new RuntimeException('Twitch request to ' . strtok($url, '?') . " failed: HTTP $status", $status);
        }

        return $data;
    }

    /**
     * Sends the request and gives back whatever Twitch answered.
     *
     * @return array{int, string} the status and the body
     */
    private function send(string $url, array $options): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, $options + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
        ]);

        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        if ($body === false) {
            // without the query, which can hold ids; tokens travel in headers and in the body, never in the address
            throw new RuntimeException('Twitch request to ' . strtok($url, '?') . ' failed: ' . curl_error($curl));
        }

        return [$status, $body];
    }
}
