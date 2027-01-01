<?php

declare(strict_types=1);

namespace RealUptime\Errors;

/**
 * Delivery: batched, buffered, backed off, and incapable of crashing the
 * host app. Ported from errors-js/client.ts; same disciplines:
 *
 *   - Failures never throw out of the SDK. Everything is caught; the first
 *     failure of each kind logs ONCE and further ones are silent.
 *   - Transient failures (network, 5xx, unparseable body) back off
 *     exponentially and the events stay buffered.
 *   - `over_quota` responses stop delivery until the reset instant the
 *     server names.
 *   - `key_revoked` (403) disables the SDK for the process lifetime after
 *     one log line naming the fix.
 *   - `rate_limited` (429) is transient: back off and keep the events.
 *   - A batch that is too large (413, or over MAX_BATCH_BYTES before it is
 *     sent) is halved until it fits. An event that is too large on its own
 *     is dropped and counted, so the events behind it still arrive.
 *
 * PHP has no background thread. With `defer`, the default behind a web
 * server, enqueue() only buffers and a shutdown function sends once the
 * visitor has the whole response, or RequestEnd when the app ends its own
 * shutdown function with exit. Without it enqueue() sends, for at most
 * SEND_LIMIT_S, and backs off when nothing answers.
 */
final class Transport
{
    public const SEND_TIMEOUT_S = 10;
    /** The longest one capture, or the end of a request, waits in all. */
    public const SEND_LIMIT_S = 3;
    /** The same where PHP can't finish the response first. */
    public const UNFINISHED_LIMIT_S = 1;
    public const BACKOFF_START_S = 5;
    public const BACKOFF_MAX_S = 300;

    private EventBuffer $buffer;
    private string $endpoint;
    /** @var callable(string $method, string $url, string $body): array{status:int, body:string} */
    private $httpPost;
    /** @var callable(): float */
    private $now;
    /** @var callable(string $message): void */
    private $log;

    private float $backoffS = 0.0;
    private int $batchSize = WireContract::MAX_EVENTS_PER_BATCH;
    private float $nextAttemptAt = 0.0;
    private float $pausedUntil = 0.0;
    private bool $disabled = false;
    /** @var array<string, true> */
    private array $loggedKinds = [];
    private bool $defer = false;
    /** @var resource|null */
    private $lastResort = null;
    private float $deadline = 0.0;

    public function __construct(
        string $endpoint,
        ?callable $httpPost = null,
        ?callable $now = null,
        ?callable $log = null,
        bool $defer = false,
    ) {
        $this->buffer = new EventBuffer();
        $this->endpoint = $endpoint;
        $this->httpPost = $httpPost ?? [$this, 'curlPost'];
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->log = $log ?? self::printLine(...);
        if ($defer) {
            $this->defer();
        }
    }

    /** True where PHP ends with each request. */
    public static function endsWithRequest(): bool
    {
        return !in_array(PHP_SAPI, ['cli', 'phpdbg', 'embed'], true) && !isset($_SERVER['FRANKENPHP_WORKER']);
    }

    /** AWS Lambda (Bref) and Google Cloud Run stop the process as soon as the
     * visitor has the response, so nothing can be sent after it. */
    private static function stopsAfterResponse(): bool
    {
        return getenv('AWS_LAMBDA_FUNCTION_NAME') !== false || getenv('K_SERVICE') !== false;
    }

    /** STDERR exists on the command line only. */
    public static function printLine(string $message): void
    {
        if (defined('STDERR') && is_resource(STDERR)) {
            fwrite(STDERR, $message . "\n");
            return;
        }
        error_log($message);
    }

    /** From now on enqueue() only buffers, where something can be sent later. */
    public function defer(): void
    {
        if ($this->defer || self::stopsAfterResponse()) {
            return;
        }
        $this->defer = true;
        $this->lastResort ??= RequestEnd::call($this->finishRequest(...));
        // Registered again from inside, to run after those of the app.
        register_shutdown_function(function (): void {
            register_shutdown_function($this->finishRequest(...));
        });
    }

    private function finishRequest(): void
    {
        if (!$this->defer) {
            return;
        }
        $this->defer = false;
        if ($this->buffer->length() === 0) {
            return;
        }
        $this->flush($this->finishResponse() ? self::SEND_LIMIT_S : self::UNFINISHED_LIMIT_S);
    }

    /** Hands the visitor the response and frees the session for their next
     * request. False where the visitor has to wait for the end of PHP. */
    private function finishResponse(): bool
    {
        try {
            if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        } catch (\Throwable) {
            // a session handler of the app that fails
        }
        try {
            foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
                if (function_exists($finish)) {
                    ignore_user_abort(true);
                    $finish();
                    return true;
                }
            }
        } catch (\Throwable) {
            // the report still goes out
        }
        return !self::endsWithRequest();
    }

    /** @return array{status:int, body:string} */
    private function curlPost(string $url, string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => ''];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['content-type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => max(1, (int) (($this->deadline - microtime(true)) * 1000)),
        ]);
        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($errno !== 0 || $response === false) {
            throw new \RuntimeException('curl error ' . $errno);
        }
        return ['status' => $status, 'body' => (string) $response];
    }

    private function logOnce(string $kind, string $message): void
    {
        if (isset($this->loggedKinds[$kind])) {
            return;
        }
        $this->loggedKinds[$kind] = true;
        try {
            ($this->log)("[realuptime-errors] {$message}");
        } catch (\Throwable) {
            // never let logging crash the host app
        }
    }

    /** @param array<string, mixed> $event */
    public function enqueue(array $event): void
    {
        if ($this->disabled) {
            return;
        }
        $this->buffer->push($event);
        if (!$this->defer) {
            $this->flush(self::SEND_LIMIT_S);
        }
    }

    /** Sends what is due, for at most $limitS seconds in all. Never throws. */
    public function flush(float $limitS = self::SEND_TIMEOUT_S): void
    {
        $this->deadline = microtime(true) + $limitS;
        try {
            $this->deliver();
        } catch (\Throwable $failure) {
            $this->logOnce('internal', 'delivery failed internally: ' . $failure->getMessage());
        }
    }

    private function deliver(): void
    {
        while ($this->buffer->length() > 0) {
            $now = ($this->now)();
            if ($this->disabled || $now < $this->nextAttemptAt || $now < $this->pausedUntil) {
                return;
            }
            if (microtime(true) >= $this->deadline) {
                return;
            }

            $events = $this->buffer->peekBatch($this->batchSize);
            $droppedClient = $this->buffer->takeDropped();
            $batch = [
                'sdk' => WireContract::SDK_NAME . '/' . WireContract::SDK_VERSION,
                'droppedClient' => $droppedClient,
                'events' => $events,
            ];

            $payload = (string) json_encode($batch);
            if (strlen($payload) > WireContract::MAX_BATCH_BYTES) {
                $this->shrinkOrDrop(count($events), $droppedClient);
                continue;
            }

            try {
                $result = ($this->httpPost)($this->endpoint, $payload);
            } catch (\Throwable) {
                $this->buffer->restoreDropped($droppedClient);
                $this->backOff('network', 'cannot reach the ingest endpoint; buffering and retrying');
                return;
            }

            $status = $result['status'];
            $body = [];
            if ($result['body'] !== '') {
                $decoded = json_decode($result['body'], true);
                if (is_array($decoded)) {
                    $body = $decoded;
                }
            }

            if ($status >= 200 && $status < 300) {
                $this->buffer->commit(count($events));
                $this->batchSize = min($this->batchSize * 2, WireContract::MAX_EVENTS_PER_BATCH);
                $this->backoffS = 0.0;
                $this->nextAttemptAt = 0.0;
                if (($body['overQuota'] ?? false) === true) {
                    $resetsAt = $body['quota']['resetsAt'] ?? null;
                    $this->pauseUntil(is_string($resetsAt) ? $resetsAt : null);
                    $this->logOnce(
                        'over-quota',
                        'monthly event quota reached; pausing until the window resets. '
                        . 'Dropped events are counted and shown on your realuptime Errors dashboard.',
                    );
                    return;
                }
                continue;
            }

            $reason = $body['reason'] ?? null;

            if ($status === 403 && $reason === 'key_revoked') {
                $this->disabled = true;
                $this->logOnce(
                    'revoked',
                    "this project's ingest key was revoked; error reporting is disabled for this process. "
                    . 'Rotate the key in realuptime Errors settings and redeploy with the new DSN.',
                );
                return;
            }

            if ($status === 429 && $reason === 'over_quota') {
                $this->buffer->commit(count($events));
                $resetsAt = $body['resetsAt'] ?? null;
                $this->pauseUntil(is_string($resetsAt) ? $resetsAt : null);
                $this->logOnce(
                    'over-quota',
                    'monthly event quota reached; pausing until the window resets. '
                    . 'Dropped events are counted and shown on your realuptime Errors dashboard.',
                );
                return;
            }

            if ($status === 400) {
                $this->buffer->commit(count($events));
                $this->buffer->restoreDropped($droppedClient);
                $error = $body['error'] ?? 'no detail';
                $this->logOnce(
                    'malformed',
                    "the server refused a batch as malformed: {$error}. This is an SDK bug worth reporting.",
                );
                continue;
            }

            if ($status === 413) {
                $this->shrinkOrDrop(count($events), $droppedClient);
                continue;
            }

            $this->buffer->restoreDropped($droppedClient);
            $this->backOff('transient', "ingest endpoint answered {$status}; buffering and retrying");
            return;
        }
    }

    private function shrinkOrDrop(int $count, int $droppedClient): void
    {
        $this->buffer->restoreDropped($droppedClient);
        if ($count > 1) {
            $this->batchSize = intdiv($count, 2);
            return;
        }
        $this->buffer->commit($count);
        $this->buffer->restoreDropped(1);
        $this->logOnce(
            'oversize',
            'an event is too large for the ingest endpoint and was dropped; the events after it are still sent.',
        );
    }

    private function pauseUntil(?string $resetsAt): void
    {
        $parsed = null;
        if ($resetsAt !== null) {
            $ts = strtotime($resetsAt);
            $parsed = $ts !== false ? (float) $ts : null;
        }
        $this->pausedUntil = $parsed ?? (($this->now)() + 3600.0);
    }

    private function backOff(string $kind, string $message): void
    {
        $this->backoffS = $this->backoffS <= 0 ? self::BACKOFF_START_S : min($this->backoffS * 2, self::BACKOFF_MAX_S);
        $this->nextAttemptAt = ($this->now)() + $this->backoffS;
        $this->logOnce($kind, "{$message} (backing off).");
    }
}
