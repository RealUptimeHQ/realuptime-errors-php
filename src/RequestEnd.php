<?php

declare(strict_types=1);

namespace RealUptime\Errors;

/**
 * Calls back when PHP closes what a request left open. An `exit` inside a
 * shutdown function skips all later ones, and a fatal error skips the
 * destructors, but PHP closes an open stream after both.
 *
 * @internal
 */
final class RequestEnd
{
    private const SCHEME = 'realuptime-errors-end';

    /** @var resource|null */
    public $context;

    /** @return resource|null keep it: the call comes when it is released */
    public static function call(\Closure $callback)
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $context = stream_context_create([self::SCHEME => ['call' => $callback]]);
        return @fopen(self::SCHEME . '://request', 'r', false, $context) ?: null;
    }

    // phpcs:disable PSR1.Methods.CamelCapsMethodName -- PHP gives these names
    public function stream_open(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        $callback = stream_context_get_options($this->context)[self::SCHEME]['call'] ?? null;
        if ($callback instanceof \Closure) {
            $callback();
        }
    }
    // phpcs:enable
}
