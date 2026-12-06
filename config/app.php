<?php

declare(strict_types=1);

$env = static function (string $key): ?string {
    $value = getenv($key);

    if (!is_string($value)) {
        return null;
    }

    $trimmed = trim($value);

    return $trimmed !== '' ? $trimmed : null;
};

return [
    "name" => "ChatWarden",
    // the source code, linked on the pages and named to Discord by the bot
    "repository" => "https://github.com/Krisuniooo/Web-Development-Project",
    // who runs the service and where to write about it (privacy requests, legal notices);
    // configured via APP_OPERATOR and APP_CONTACT in .env; null shows a placeholder on /privacy and /terms
    "operator" => $env('APP_OPERATOR'),
    "contact" => $env('APP_CONTACT'),
];
