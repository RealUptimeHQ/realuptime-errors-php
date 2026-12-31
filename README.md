# realuptime/errors (PHP/Laravel SDK)

Error tracking SDK for PHP and Laravel, zero runtime dependencies beyond
`ext-json` and `ext-curl`: part of
[RealUptime Errors](https://realuptime.io/errors).

This is a **mirror**. Open issues here. Changes are made in our source
repository and published to this one after each merge.

The Free plan has 10,000 error events a month and needs no card:
[plans and prices](https://realuptime.io/pricing).

## Install

Installs from Packagist, which reads its versions from this repository's `vX.Y.Z` tags.

```bash
composer require realuptime/errors
```

## Usage

```php
\RealUptime\Errors\Client::init(
    dsn: 'https://realuptime.io/api/errors/v1/ingest/rue_...', // from your project's dashboard
    release: 'v2.4.1',
    environment: 'production',
);

try {
    riskyThing();
} catch (\Throwable $e) {
    \RealUptime\Errors\Client::instance()?->captureException($e);
}
```

### Laravel

The service provider auto-registers via Composer package discovery. Set
`REALUPTIME_ERRORS_DSN` in `.env` and every exception `report()` already
sees, plus every failed queue job, is captured automatically. See
`config/realuptime-errors.php` and `src/Laravel/` for the full
integration (exception handler decoration, the request-context
middleware, and the queue `JobFailed` hook).

### Workers that stay alive

A worker that handles many requests or jobs in one process (RoadRunner,
FrankenPHP worker mode, your own queue loop) calls
`\RealUptime\Errors\Client::instance()?->startScope()` at the start of each
one. Otherwise the user, tags, context and breadcrumbs of the last one are on
the next one's events. Tags and context set before the first call stay on
every event. Laravel's queue workers and Laravel Octane need no call. Each
fiber, and each Swoole or OpenSwoole coroutine, has its own scope. Set tags
for every request outside of coroutines, or in the coroutine that runs the
server, not in `onWorkerStart`.

A fiber or coroutine takes its copy of the scope around it when it first uses
the client, not when it starts. One that goes on after its request or job must
call `startScope()` and `setUser()` itself, first thing. Otherwise a
coroutine's events can lack the user, and a fiber's can carry the next job's.

## What this SDK actually does

- **Never throws out of a public method.** Every entry point catches
  everything; a broken SDK logs once to stderr (prefixed
  `[realuptime-errors]`) and goes quiet. An error tracker that crashes the
  app it watches is worse than none.
- **Scrubs PII by default, client-side**, before anything serializes:
  `Authorization`/`Proxy-Authorization`/`Cookie`/`Set-Cookie` headers are
  replaced whole; card-shaped digit runs (Luhn-checked), JWTs, prefixed API
  keys, and long hex/base64 runs are pattern-scrubbed anywhere they appear
  in the message, request context, or breadcrumbs. Opt one field back in
  with `allowFields: ['user.email']`; there is no global "disable
  scrubbing" switch, by design.
- **Never silently drops.** The in-memory buffer (200 events) evicts the
  oldest event when full, counts every eviction, and reports the count on
  the next successful batch, so drops show up on your dashboard instead of
  disappearing.
- **Zero runtime dependencies.** `composer.json`'s `require` is always
  `php`/`ext-json`/`ext-curl` and nothing else, checked by a test in this
  repo, not just claimed in prose.

## Version

This mirror tracks SDK_VERSION `0.1.4` in `src/WireContract.php`, the
string every event actually carries on the wire.

## Running the tests

The suite is in `tests/` (PHPUnit, installed by Composer as a dev dependency):

```bash
composer install
vendor/bin/phpunit
```

## License

MIT, see [LICENSE](./LICENSE).
