<?php

declare(strict_types=1);

namespace App\Moderation;

use Closure;
use CurlHandle;
use CurlMultiHandle;
use RuntimeException;
use Throwable;

/**
 * The HTTP requests the bot sends without waiting for them, such as questions to the model and deletions on Discord.
 * tick() moves them all on at once, caps outbound concurrency, dispatches any delayed retries whose wait has elapsed,
 * captures response headers (for HTTP 429 Retry-After handling) and hands each finished request to its callback.
 */
final class PendingRequests
{
    public const MAX_CONCURRENT = 16;
    public const MAX_DELAYED = 200;
    public const MAX_QUEUED = 200;

    private CurlMultiHandle $requests;

    /** @var array<int, Closure(CurlHandle, ?string, array<string, string>): void> by the id of the request */
    private array $whenDone = [];

    /** @var array<int, array<string, string>> lowercased response headers by the id of the request */
    private array $headers = [];

    /** @var list<array{request: CurlHandle, whenDone: Closure(CurlHandle, ?string, array<string, string>): void}> overflow waiting for a concurrency slot */
    private array $queued = [];

    /** @var list<array{sendAt: float, makeRequest: Closure(): CurlHandle, whenDone: Closure(CurlHandle, ?string, array<string, string>): void, onError: ?Closure(Throwable): void}> */
    private array $delayed = [];

    /** @var Closure(): float */
    private Closure $clock;

    /** @param (Closure(): float)|null $clock monotonic/wall timestamp in seconds (overrideable in tests) */
    public function __construct(?Closure $clock = null)
    {
        $this->requests = curl_multi_init();
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** @param Closure(CurlHandle, ?string, array<string, string>): void $whenDone gets the finished request, body and headers; must not throw */
    public function send(CurlHandle $request, Closure $whenDone): void
    {
        if (count($this->whenDone) >= self::MAX_CONCURRENT) {
            // keep the active CurlMultiHandle bounded during spam raids so we never blow past global API limits
            if (count($this->queued) >= self::MAX_QUEUED) {
                $dropped = array_shift($this->queued);
                ($dropped['whenDone'])($dropped['request'], null, []);
            }

            $this->queued[] = ['request' => $request, 'whenDone' => $whenDone];
            return;
        }

        $this->attach($request, $whenDone);
    }

    /**
     * Schedules a request to be built and sent after $delaySeconds without blocking the bot's event loop,
     * used for HTTP 429 Retry-After backoff. Bounded at MAX_DELAYED so raids cannot leak memory.
     *
     * @param Closure(): CurlHandle $makeRequest
     * @param Closure(CurlHandle, ?string, array<string, string>): void $whenDone
     * @param (Closure(Throwable): void)|null $onError called if $makeRequest throws when due or queue overflows
     */
    public function sendAfter(float $delaySeconds, Closure $makeRequest, Closure $whenDone, ?Closure $onError = null): void
    {
        if (count($this->delayed) >= self::MAX_DELAYED) {
            $dropped = array_shift($this->delayed);

            if ($dropped['onError'] !== null) {
                ($dropped['onError'])(new RuntimeException('Retry queue full'));
            }
        }

        $this->delayed[] = [
            'sendAt' => ($this->clock)() + max(0.0, $delaySeconds),
            'makeRequest' => $makeRequest,
            'whenDone' => $whenDone,
            'onError' => $onError,
        ];
    }

    /** Read only by the tests, which check that MAX_DELAYED holds and that a retry leaves the list once it is due. */
    public function delayedCount(): int
    {
        return count($this->delayed);
    }

    /** Moves the requests on and hands over the finished ones, never waiting. Returns whether any are still on the way. */
    public function tick(): bool
    {
        $this->dispatchQueued();
        $this->dispatchDue();
        curl_multi_exec($this->requests, $stillRunning);

        while (($finished = curl_multi_info_read($this->requests)) !== false) {
            $request = $finished['handle'];
            $id = spl_object_id($request);
            $whenDone = $this->whenDone[$id];
            $headers = $this->headers[$id] ?? [];
            unset($this->whenDone[$id], $this->headers[$id]);
            curl_multi_remove_handle($this->requests, $request);
            $whenDone($request, curl_multi_getcontent($request), $headers);
        }

        $this->dispatchQueued();

        return $this->whenDone !== [] || $this->queued !== [] || $this->delayed !== [];
    }

    /** @param Closure(CurlHandle, ?string, array<string, string>): void $whenDone */
    private function attach(CurlHandle $request, Closure $whenDone): void
    {
        $id = spl_object_id($request);
        $this->headers[$id] = [];

        curl_setopt($request, CURLOPT_HEADERFUNCTION, function (CurlHandle $handle, string $line) use ($id): int {
            $trimmed = trim($line);

            // reset captured headers on a new HTTP response status line (e.g. after redirects)
            if (str_starts_with($trimmed, 'HTTP/')) {
                $this->headers[$id] = [];
            } elseif (str_contains($trimmed, ':')) {
                [$name, $value] = explode(':', $trimmed, 2);
                $this->headers[$id][strtolower(trim($name))] = trim($value);
            }

            return strlen($line);
        });

        curl_multi_add_handle($this->requests, $request);
        $this->whenDone[$id] = $whenDone;
    }

    private function dispatchQueued(): void
    {
        while ($this->queued !== [] && count($this->whenDone) < self::MAX_CONCURRENT) {
            $next = array_shift($this->queued);
            $this->attach($next['request'], $next['whenDone']);
        }
    }

    /** Sends any delayed retries whose wait period has elapsed while concurrency slots are available. */
    private function dispatchDue(): void
    {
        if ($this->delayed === []) {
            return;
        }

        $now = ($this->clock)();
        $remaining = [];
        $due = [];

        foreach ($this->delayed as $item) {
            if ($item['sendAt'] <= $now && count($this->whenDone) + count($due) < self::MAX_CONCURRENT) {
                $due[] = $item;
            } else {
                $remaining[] = $item;
            }
        }

        $this->delayed = $remaining;

        foreach ($due as $item) {
            try {
                $request = ($item['makeRequest'])();
            } catch (Throwable $error) {
                if ($item['onError'] !== null) {
                    ($item['onError'])($error);
                }
                continue;
            }

            $this->send($request, $item['whenDone']);
        }
    }
}
