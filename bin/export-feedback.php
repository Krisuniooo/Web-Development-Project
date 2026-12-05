<?php

declare(strict_types=1);

use App\Database;
use App\Lang;
use App\Moderation\FeedbackExporter;
use App\Repository\ModerationEventRepository;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Exports moderation events marked as wrong decisions (false positives) whose text is still retained,
// formatted for tests/models/<lang>.php or JSON Lines. Always prints to stdout so real chat messages
// are reviewed and anonymized before committing them to the repository.
//
// Examples:
//   docker compose exec -T php php bin/export-feedback.php
//   docker compose exec -T php php bin/export-feedback.php pl --model=basal-mini
//   docker compose exec -T php php bin/export-feedback.php en --format=jsonl

$language = null;
$model = null;
$format = 'php';

foreach (array_slice($argv, 1) as $arg) {
    if (in_array($arg, Lang::SUPPORTED, true) && $language === null) {
        $language = $arg;
    } elseif (preg_match('/^--model=([a-z0-9._-]+)$/i', $arg, $match) === 1) {
        $model = $match[1];
    } elseif (preg_match('/^--format=(php|jsonl)$/', $arg, $match) === 1) {
        $format = $match[1];
    } else {
        fwrite(STDERR, "Usage: php bin/export-feedback.php [en|pl] [--model=<slug>] [--format=php|jsonl]\n");
        exit(1);
    }
}

try {
    $pdo = (new Database())->connect();
    $events = (new ModerationEventRepository($pdo))->findWrongWithContent($language, $model);
} catch (Throwable $error) {
    fwrite(STDERR, 'Could not read feedback from database: ' . strtok($error->getMessage(), "\n") . "\n");
    exit(1);
}

$output = $format === 'jsonl'
    ? FeedbackExporter::toJsonLines($events)
    : FeedbackExporter::toPhpSnippet($events);

if ($output === '') {
    fwrite(STDERR, "No wrong decisions with retained message content found.\n");
    exit(0);
}

echo $output;
