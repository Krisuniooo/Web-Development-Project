<?php

declare(strict_types=1);

namespace App;

use Throwable;

/**
 * The logs, which Docker keeps: line() writes to the standard output of the processes in bin/, such as the bot;
 * error() writes to the PHP error log of the web app and its services.
 */
final class Log
{
    public static function line(string $message): void
    {
        echo date('Y-m-d H:i:s') . " $message\n";
    }

    /**
     * What failed and why, as "$context: reason". Only the first line of the reason: a database error can quote
     * a saved row on the lines after it, such as an email address or a chat message, which must not reach the log.
     */
    public static function error(string $context, Throwable $error): void
    {
        error_log($context . ': ' . strtok($error->getMessage(), "\n"));
    }

    /** An event kept for audit, such as a refused login, in the same log as error(). Always one line, so no part of it can pose as another entry. */
    public static function audit(string $message): void
    {
        error_log(str_replace(["\r", "\n"], ' ', $message));
    }
}
