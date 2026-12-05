<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * Turns decisions marked wrong by moderators into clean dataset entries for bin/measure.php (PHP array rows
 * matching tests/models/<lang>.php) or JSON Lines for offline analysis, deduplicating repeated messages.
 */
final class FeedbackExporter
{
    /**
     * Strips stray control characters, skips empty texts, and deduplicates identical (language, text) pairs
     * while counting how many times the same false positive appeared.
     *
     * @param list<array{id: int, text: string, category: string, level: string, model: string, score: ?float, language: string}> $events
     * @return list<array{id: int, text: string, category: string, level: string, model: string, score: ?float, language: string, occurrences: int}>
     */
    public static function deduplicate(array $events): array
    {
        $byKey = [];

        foreach ($events as $event) {
            // keep tabs and newlines intact, strip other ASCII control bytes
            $cleaned = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $event['text']));

            if ($cleaned === '') {
                continue;
            }

            $key = $event['language'] . "\0" . $cleaned;

            if (isset($byKey[$key])) {
                $byKey[$key]['occurrences']++;
                continue;
            }

            $byKey[$key] = [
                'id' => $event['id'],
                'text' => $cleaned,
                'category' => $event['category'],
                'level' => $event['level'],
                'model' => $event['model'],
                'score' => $event['score'],
                'language' => $event['language'],
                'occurrences' => 1,
            ];
        }

        return array_values($byKey);
    }

    /**
     * Formats false positives as PHP array rows ready to review and paste into tests/models/<lang>.php.
     *
     * @param list<array{id: int, text: string, category: string, level: string, model: string, score: ?float, language: string}> $events
     */
    public static function toPhpSnippet(array $events): string
    {
        $rows = self::deduplicate($events);

        if ($rows === []) {
            return '';
        }

        $lines = [
            '// Review and anonymize any personal details before adding these to tests/models/<lang>.php',
        ];

        foreach ($rows as $row) {
            $score = $row['score'] === null ? 'n/a' : sprintf('%.2f', $row['score']);
            $times = $row['occurrences'] > 1 ? " | x{$row['occurrences']}" : '';
            $meta = self::singleLine(sprintf(
                'event #%d | %s | %s | wrong: %s (%s, score %s)%s',
                $row['id'],
                $row['language'],
                $row['model'],
                $row['category'],
                $row['level'],
                $score,
                $times,
            ));

            $lines[] = '    // ' . $meta;
            $lines[] = "    ['text' => " . var_export($row['text'], true) . ", 'breaks' => []],";
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Formats false positives as JSON Lines (one object per line) for scripts and spreadsheet analysis.
     *
     * @param list<array{id: int, text: string, category: string, level: string, model: string, score: ?float, language: string}> $events
     */
    public static function toJsonLines(array $events): string
    {
        $rows = self::deduplicate($events);

        if ($rows === []) {
            return '';
        }

        $lines = [];

        foreach ($rows as $row) {
            $lines[] = json_encode([
                'eventId' => $row['id'],
                'language' => $row['language'],
                'text' => $row['text'],
                'breaks' => [],
                'wrongCategory' => $row['category'],
                'level' => $row['level'],
                'model' => $row['model'],
                'score' => $row['score'],
                'occurrences' => $row['occurrences'],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return implode("\n", $lines) . "\n";
    }

    private static function singleLine(string $text): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $text));
    }
}
