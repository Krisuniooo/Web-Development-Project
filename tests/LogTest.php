<?php

declare(strict_types=1);

namespace Tests;

use App\Log;
use RuntimeException;

/** What the web app writes to its error log about a failure. */
final class LogTest extends TestCase
{
    public function testErrorLogsOnlyTheFirstLineOfTheReason(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chatwarden-log-');
        $saved = ini_set('error_log', $file);

        try {
            // how PostgreSQL reports a duplicate: the second line quotes the saved row
            Log::error('Panel could not save', new RuntimeException(
                "SQLSTATE[23505]: Unique violation: duplicate key value\nDETAIL:  Key (report_email)=(mod@example.com) already exists.",
            ));
            $logged = (string) file_get_contents($file);
        } finally {
            if ($saved !== false) {
                ini_set('error_log', $saved);
            }

            unlink($file);
        }

        $this->assertSame(true, str_contains($logged, 'Panel could not save: SQLSTATE[23505]: Unique violation: duplicate key value'));
        $this->assertSame(false, str_contains($logged, 'mod@example.com'));
    }
}
