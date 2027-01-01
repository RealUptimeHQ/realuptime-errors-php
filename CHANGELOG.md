# Changelog

## 0.1.5 (2027-01-01)


### Bug Fixes

* **errors-php:** leave an uncaught exception a crash
* **errors:** deliver where a process ends without its exit hooks
* **errors:** hide a base64 secret whole wherever its first sign stands
* **errors:** hide a base64 secret with a plus sign whole
* **errors:** hide a dotted token whole, and never send an empty text from PHP
* **errors:** hide more secrets of well-known services before an error is sent
* **errors:** hide more secrets of well-known services before an error is sent
* **errors:** never hold a customer's app while a report is sent
* **errors:** never hold a customer's app while a report is sent
* **errors:** report crashes in Go, PHP, Python and Ruby once and leave them crashes
* **errors:** share one exit limit and keep early startup errors

## 0.1.4 (2026-12-31)


### Bug Fixes

* **errors:** cover upgraded connections, listeners and background coroutines with the request's scope
* **errors:** keep startup tags in coroutines, nested middleware's user, and later connection errors apart
* **errors:** keep user, tags, context and breadcrumbs per request and job in JavaScript, Go and PHP
* **errors:** keep user, tags, context and breadcrumbs per request and job in JavaScript, Go and PHP

## 0.1.3 (2026-12-30)


### Bug Fixes

* **errors:** one event that is too large no longer blocks the ones after it (REA-2348)
* **errors:** one event that is too large no longer blocks the ones after it (REA-2348)

## 0.1.2 (2026-12-23)


### Bug Fixes

* **errors:** scrub credential values in JSON, dict, colon and Authorization text (REA-2171)

## 0.1.1 (2026-11-13)


### Bug Fixes

* **errors:** scrub credential values in name=value text and query strings (REA-1260)

## Changelog

## 0.1.0

The first version. It was not published to Packagist; the first version there is 0.1.3.

### Features

* Error capture for PHP 8.1 and newer and Laravel, with no runtime dependencies beyond `ext-json` and `ext-curl`.
* Scrub-by-default for sensitive values before an event leaves the process, including the key-name denylist and the AWS access key, Stripe webhook secret and URL userinfo patterns.
* Laravel exception handler, service provider and request-context middleware.
* Bounded buffering with honest drop counters.
