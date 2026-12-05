<?php

declare(strict_types=1);

namespace App\Discord;

/** Which of a server's channels someone can moderate: the bot from GUILD_CREATE, the panel from the REST API. */
final class DiscordChannels
{
    private const TEXT = 0;
    private const CATEGORY = 4;

    public const PERM_VIEW = 'view';
    public const PERM_MANAGE_MESSAGES = 'manage_messages';
    public const PERM_MODERATE_MEMBERS = 'moderate_members';

    /**
     * The text channels the member can see, in the order of Discord's sidebar:
     * channels outside a category on top, then each category in turn.
     *
     * @param array $guild the server, with its roles
     * @param array $member a member, with the user and the role ids
     * @param array $channels the server's channels, with their permission overwrites
     * @return list<array{id: string, name: string}>
     */
    public static function visibleText(array $guild, array $member, array $channels): array
    {
        return array_map(
            static fn(array $channel): array => ['id' => $channel['id'], 'name' => $channel['name']],
            self::visibleTextWithPermissions($guild, $member, $channels),
        );
    }

    /**
     * Same visible text channels as visibleText(), enriched with whether the bot may delete messages in each channel
     * (Manage Messages, channel-level) and time out authors on the server (Moderate Members, server-level).
     *
     * @param array $guild the server, with its roles
     * @param array $member a member, with the user and the role ids
     * @param array $channels the server's channels, with their permission overwrites
     * @return list<array{id: string, name: string, canDelete: bool, canTimeout: bool}>
     */
    public static function visibleTextWithPermissions(array $guild, array $member, array $channels): array
    {
        $categoryPositions = [];
        $textChannels = [];

        foreach (array_filter($channels, 'is_array') as $channel) {
            if (($channel['type'] ?? null) === self::CATEGORY) {
                $categoryPositions[$channel['id'] ?? ''] = (int) ($channel['position'] ?? 0);
            } elseif (($channel['type'] ?? null) === self::TEXT && is_string($channel['id'] ?? null) && is_string($channel['name'] ?? null)) {
                $textChannels[] = $channel;
            }
        }

        $sortKey = fn(array $channel): array => [
            $categoryPositions[$channel['parent_id'] ?? ''] ?? -1,
            (int) ($channel['position'] ?? 0),
            (int) $channel['id'],
        ];
        usort($textChannels, fn(array $a, array $b): int => $sortKey($a) <=> $sortKey($b));

        // Moderate Members (Timeout) is a guild-wide Discord permission, not overridden per channel
        $canTimeout = (DiscordPermissions::inServer($guild, $member) & DiscordPermissions::MODERATE_MEMBERS) !== 0;
        $visible = [];

        foreach ($textChannels as $channel) {
            $permissions = DiscordPermissions::inChannel($guild, $member, $channel);

            if (($permissions & DiscordPermissions::VIEW_CHANNEL) !== 0) {
                $visible[] = [
                    'id' => $channel['id'],
                    'name' => $channel['name'],
                    'canDelete' => ($permissions & DiscordPermissions::MANAGE_MESSAGES) !== 0,
                    'canTimeout' => $canTimeout,
                ];
            }
        }

        return $visible;
    }

    /**
     * Which required moderation permissions are missing for each connected Discord channel.
     * Channels where the bot has all permissions are omitted from the returned map.
     *
     * @param list<string> $connectedChannelIds
     * @param list<array{id: string, name: string, canDelete: bool, canTimeout: bool}> $visibleWithPermissions
     * @return array<string, list<string>> keyed by platform channel id
     */
    public static function missingPermissions(array $connectedChannelIds, array $visibleWithPermissions): array
    {
        $byId = array_column($visibleWithPermissions, null, 'id');
        $missing = [];

        foreach ($connectedChannelIds as $channelId) {
            if (!isset($byId[$channelId])) {
                $missing[$channelId] = [self::PERM_VIEW];
                continue;
            }

            $list = [];

            if (!$byId[$channelId]['canDelete']) {
                $list[] = self::PERM_MANAGE_MESSAGES;
            }

            if (!$byId[$channelId]['canTimeout']) {
                $list[] = self::PERM_MODERATE_MEMBERS;
            }

            if ($list !== []) {
                $missing[$channelId] = $list;
            }
        }

        return $missing;
    }
}
