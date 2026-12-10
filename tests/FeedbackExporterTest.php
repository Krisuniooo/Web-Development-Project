<?php

declare(strict_types=1);

namespace Tests;

use App\Moderation\FeedbackExporter;

/** Turning the decisions moderators marked as wrong into entries for the test sets of the models. */
final class FeedbackExporterTest extends TestCase
{
    public function testDeduplicateCountsRepeatsPerLanguageAndSkipsBlankText(): void
    {
        $rows = FeedbackExporter::deduplicate([
            ['id' => 10, 'text' => "  this boss killed me\0 ", 'category' => 'harassment', 'level' => 'balanced', 'model' => 'basal-mini', 'score' => 0.81, 'language' => 'en'],
            ['id' => 9, 'text' => 'this boss killed me', 'category' => 'harassment', 'level' => 'balanced', 'model' => 'basal-mini', 'score' => 0.79, 'language' => 'en'],
            ['id' => 8, 'text' => 'this boss killed me', 'category' => 'harassment', 'level' => 'balanced', 'model' => 'basal-mini', 'score' => 0.77, 'language' => 'pl'],
            ['id' => 7, 'text' => "   \x00  ", 'category' => 'profanity', 'level' => 'strict', 'model' => 'basal-mini', 'score' => 0.71, 'language' => 'en'],
        ]);

        $this->assertSame(2, count($rows));
        $this->assertSame('en', $rows[0]['language']);
        $this->assertSame('this boss killed me', $rows[0]['text']);
        $this->assertSame(2, $rows[0]['occurrences']);
        $this->assertSame('pl', $rows[1]['language']);
        $this->assertSame(1, $rows[1]['occurrences']);
    }

    public function testPhpSnippetEscapesSpecialCharactersAndParsesBackCleanly(): void
    {
        $snippet = FeedbackExporter::toPhpSnippet([
            ['id' => 42, 'text' => "it's a \$100 \\win\nsecond line", 'category' => 'profanity', 'level' => 'balanced', 'model' => 'basal-mini', 'score' => 0.78, 'language' => 'en'],
            ['id' => 41, 'text' => "it's a \$100 \\win\nsecond line", 'category' => 'profanity', 'level' => 'balanced', 'model' => 'basal-mini', 'score' => 0.76, 'language' => 'en'],
        ]);

        $this->assertSame(true, str_contains($snippet, 'event #42 | en | basal-mini | wrong: profanity (balanced, score 0.78) | x2'));
        $parsed = eval("return [\n" . $snippet . "];");
        $this->assertSame([['text' => "it's a \$100 \\win\nsecond line", 'breaks' => []]], $parsed);
    }

    public function testJsonLinesExportsValidObjectsAndEmptyInputReturnsEmptyString(): void
    {
        $this->assertSame('', FeedbackExporter::toPhpSnippet([]));
        $this->assertSame('', FeedbackExporter::toJsonLines([]));

        $jsonl = FeedbackExporter::toJsonLines([
            ['id' => 5, 'text' => 'zabiłem bossa w grze', 'category' => 'harassment', 'level' => 'strict', 'model' => 'basal-mini', 'score' => 0.74, 'language' => 'pl'],
        ]);
        $decoded = json_decode(trim($jsonl), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(5, $decoded['eventId']);
        $this->assertSame('pl', $decoded['language']);
        $this->assertSame('zabiłem bossa w grze', $decoded['text']);
        $this->assertSame([], $decoded['breaks']);
        $this->assertSame('harassment', $decoded['wrongCategory']);
        $this->assertSame(1, $decoded['occurrences']);
    }
}
