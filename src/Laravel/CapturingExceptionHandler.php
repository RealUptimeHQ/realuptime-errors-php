<?php

declare(strict_types=1);

namespace RealUptime\Errors\Laravel;

use Illuminate\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use RealUptime\Errors\Client;

/**
 * Decorates Laravel's bound ExceptionHandlerContract: `report()` captures
 * to realuptime, then delegates to the original handler so every other
 * behavior (logging, Flare, Sentry, whatever else is bound) is completely
 * unaffected. `render()` and `renderForConsole()` pass straight through
 * unchanged; this class never decides what a response looks like, only
 * observes.
 *
 * Laravel fires JobFailed for a queue job's last attempt and then reports the
 * same exception here. The first of the two captures it.
 */
final class CapturingExceptionHandler implements ExceptionHandlerContract
{
    /** @var \WeakMap<\Throwable, true>|null */
    private static ?\WeakMap $failedJobs = null;

    public function __construct(private readonly ExceptionHandlerContract $inner)
    {
    }

    /** False when a job that $e already ended has reported it. */
    public static function firstJobToFail(\Throwable $e): bool
    {
        self::$failedJobs ??= new \WeakMap();
        $first = !isset(self::$failedJobs[$e]);
        self::$failedJobs[$e] = true;
        return $first;
    }

    /** At the start of new work: the same exception object is a new error there. */
    public static function forgetFailedJobs(): void
    {
        self::$failedJobs = null;
    }

    public function report(\Throwable $e): void
    {
        try {
            $client = Client::instance();
            if (isset(self::$failedJobs[$e])) {
                unset(self::$failedJobs[$e]);
            } elseif ($client !== null && $this->shouldReport($e)) {
                $client->captureException($e);
            }
        } catch (\Throwable) {
            // never let capture prevent the real handler from reporting
        }

        $this->inner->report($e);
    }

    public function shouldReport(\Throwable $e): bool
    {
        return $this->inner->shouldReport($e);
    }

    public function render($request, \Throwable $e)
    {
        return $this->inner->render($request, $e);
    }

    public function renderForConsole($output, \Throwable $e): void
    {
        $this->inner->renderForConsole($output, $e);
    }
}
