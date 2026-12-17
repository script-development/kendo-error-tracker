# Changelog

All notable changes to `script-development/kendo-error-tracker` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- **A long run of `_`, `.` or `-` before an `=` no longer holds the report for seconds (KD-2384).** The query-string credential pattern let a parameter name start after every one of those characters, so it rescanned the run from each: 40,000 underscores took seconds, inline in the failing request when the app reports synchronously. A name now starts only where its run starts; what is redacted is unchanged.
- **A value a pattern cannot scrub is sent as `[REDACTED:unscrubbable]` instead of empty (KD-2384).** When PCRE gave up on a pathological string (its backtrack or JIT stack limit, as on a megabyte-long run before an `=`), the cast of the failed result emptied the whole message.

## [0.2.4] — 2026-11-14

### Added

- **`ERROR_TRACKER_SEND_MESSAGES`, a switch to withhold every message.** Off, the message and every cause's message, a database exception's fingerprint included, are sent as `[REDACTED:message]`. A message is free text, and scrubbing does not catch a name or an address in it; consumers whose data posture allows none built their own payload to withhold it. On by default, so nothing changes until an app sets it.
- **`ERROR_TRACKER_SEND_USER_HASH`, a switch to send no `user_hash`.** Off, the key is never sent and the tenant resolver is never called. The hash links one user's reports, so it is personal data under the AVG. On by default.
- **`ERROR_TRACKER_QUEUE_CONNECTION`, the connection a queued report is dispatched on.** A report raised inside a database transaction was written through the app's default queue connection, so a rollback deleted it (LK-1662). An app can now name a queue connection that writes through a second connection onto the same database; the README's "Reports from inside a transaction" shows the setup. Unset, the default connection is used as before.

Both switches read like `ERROR_TRACKER_SYNC`: `true`, `on`, `yes` and `1` keep them on, and any other value turns them off, so a typo withholds rather than sends.

### Fixed

- **An anonymous class in a stack frame sent its path and compile counter.** A frame's class was copied verbatim, so a frame of an anonymous class sent `class@anonymous\0/abs/file.php:LINE$N`: the per-process counter split one error into a fingerprint per worker, and a class declared outside `base_path()` sent its absolute path. A frame's class, in the trace and in each cause's, now takes the form `exception_class` already had (WR-0798): the counter dropped, the file relative to `base_path()`, or its basename outside it. Consumer-visible: an error whose trace passes through an anonymous class may re-fingerprint once on upgrade.
- **An anonymous console command sent its path in `context.class`.** A command registered as an anonymous class sent its declaration file's absolute path and compile counter as the command context's `class`. It now takes the same form.

## [0.2.3] — 2026-11-06

### Added

- **`php artisan error-tracker:check`, a release check (EZ-0093).** It exits 1 and names each of `ERROR_TRACKER_KENDO_URL`, `ERROR_TRACKER_PROJECT` and `ERROR_TRACKER_TOKEN` that is blank, and exits 0 otherwise. It sends nothing and prints no value, so a wrong token or URL still passes. An app opts in by adding it to its release step; an app that doesn't add it runs nothing new. A release went live with an empty token and lost about 14 hours of reports, because a dropped report only writes to `error_log`, and only when an exception occurs.

### Changed

- **A setting that holds only whitespace now reads as blank (EZ-0093).** `send()` drops the report and logs `not configured`, the same decision the check makes. It used to POST: a whitespace token went out as a bare `Bearer`, which kendo can only answer with `401`, and a whitespace URL or project had nowhere valid to go. A report that was reaching kendo is unaffected.

## [0.2.2] — 2026-11-05

### Added

- **Where the exception was raised (KD-1873).** A report now carries `location`, the throwable's `getFile()` and `getLine()`. The file goes through the same path normalization and scrubbing as the trace and is cut to 255 characters. A fatal error's stack trace holds no frame but `{main}`, so kendo grouped every fatal error of one class together and showed `at {main}`. Once kendo ships KD-2205, it groups such an event by its exception class and this file, and shows the file and line. Other exceptions group as before. When PHP gives no file or a line below 1, as it does for some fatal errors, the key is left out and the report is still sent.

### Fixed

- **An oversized class name or stack trace lost the report (WR-2511).** The thrown exception's `exception_class` and `stack_trace` were sent uncut, while kendo answers 422 to a class over 255 characters or a trace over 131,072, and the client swallows the 422. Both are now cut to those limits after scrubbing, as each cause's already were (KD-1938 D3, amended). The message is still sent whole: kendo accepts any length and cuts it when it stores it.
- **Credentials in a query string or a `name=value` pair were sent (WR-2511).** A transport error from Guzzle 7 carries the request URL, query string included, so `?authKey=…`, `&key=…` or `api_key=…` reached kendo verbatim. The value after a parameter whose name ends in `password`, `secret`, `token`, `api_key`, `auth_key`, `private_key`, `signature` or a similar word, any prefix included (`DB_PASSWORD=`, `oauth_token=`), and after a bare `key` parameter of a query string, is now redacted as `[REDACTED:secret]`. Prose such as `foreign key=` or `Undefined array key=` is left alone, and a value another pattern already redacted is not matched again. JSON, header and URL-encoded forms are not covered; the README lists them.
- **A Sanctum token kept its secret (WR-2511).** The Bearer pattern stopped at `|` and `/`, so `Bearer 12|<secret>` sent the secret. A Bearer credential may now hold `|` and `/`, though not start with `/`, so `Bearer /api/v1/users/123` still keeps its path.
- **Argument values sent in the stack trace (WR-1497).** The trace was PHP's `getTraceAsString()`, which prints each frame's argument values unless `zend.exception_ignore_args` is on, and PHP's compiled-in default is off. A name passed as an argument is not a shape the scrubber can match. The trace is now built from `getTrace()` with every argument list empty, whatever the ini says. Where `zend.exception_ignore_args` was already on, the trace is unchanged except that an `include` or `require` frame no longer carries its (cut) file name.
- **Absolute paths in the message (WR-1499).** The message was scrubbed but not path-normalized, so a filesystem error such as `file_put_contents(/home/forge/…)` sent the OS username. The message, and each cause's message, now goes through the same path normalization as the trace.
- **DSN passwords with an unencoded `@`, `/`, `#` or space.** The scrubber ended a DSN password at the first `@`, `/`, `#` or space, so `redis://:p@ssw0rd@cache` sent `ssw0rd` and `mysql://u:pa/ss@db` sent the whole password. The password now runs to the `@` that starts the host. A URL with a port and an `@` later in its path, fragment or text is left as it was.
- **`ERROR_TRACKER_SYNC=off` or `no` turned sync mode on.** The flag was cast with `(bool)`, so any non-empty string other than `0` posted inline. It is now read as a boolean: `true`, `on`, `yes` and `1` post inline, anything else queues.
- **No ceiling on the timeouts.** `ERROR_TRACKER_TIMEOUT=5000`, a value meant as milliseconds, held a sync-mode request for 83 minutes. A connect or total timeout above 30 seconds now falls back to its default, as a value of 0 or below already did.
- **Bare reuse of a short Bearer credential.** After redacting `Bearer <credential>`, the scrubber also replaced every other occurrence of the credential, so `Bearer test` turned `testThing()` and `latest` into markers. Other occurrences are now replaced only for a credential of 16 characters or more.

### Documentation

- The README lists what is not scrubbed, IPv6 addresses among them (WR-0817), and now also IBANs, BSNs in other groupings, dates, phone numbers, URL-encoded email addresses and the credential forms the new pattern does not cover (WR-2511).
- **The token docs named an ability kendo deleted (WR-2511).** Kendo replaced token abilities with access levels on 2026-10-05 (KD-1876/1877). The README, `CLAUDE.md` and the config now ask for a **Read & write** project token, minted from a dedicated account, because the token can read the project as its creator (KD-1908). The failure table follows kendo's current status codes: a token linked to another project now gets `403`, not `422`.
- **The public API is declared (WR-2511).** Every class is marked `@api` or `@internal`, and the README lists the public surface: `ErrorTracker::report()` and `scopeUserHashUsing()`, `Scrubber`, `PathNormalizer`'s constructor and `normalize()`, and `ReportErrorJob`'s constructor and payload. `tests/Unit/PublicApiTest.php` pins their signatures, so a change that would break a consumer such as lokalekeuze's own reporter reds the suite.

### Tests

- **The `location` file scrub is pinned (WR-2511).** Removing the scrub left every test green; a test now reports from a path holding an email address and checks it is redacted.
- **The queued delivery job now runs in the suite (WR-0799).** Every test faked the bus, so `ReportErrorJob::handle()` and `failed()`, the path every async consumer runs, were never executed. A worker now runs the job off a database queue: it posts the same body as sync mode, the stored job carries no raw secret, rejected and unreachable sends are swallowed and logged, and `failed()` logs without throwing. The coverage gate rises from 95 % to 98 %.

## [0.2.1] — 2026-10-08

### Fixed

- **Users who share an id across tenants counted as one (KD-1978).** In an app with one database per tenant, ids restart per tenant, so user 42 of two tenants sent the same `user_hash`: kendo counted them as one affected user and could link their reports. An app can now register a resolver once with `app(ErrorTracker::class)->scopeUserHashUsing(fn (): int|string|null => …)` that returns its current tenant key. The tenant key goes into the hash's key, so the same id in two tenants gives two hashes; the tenant key is never sent. Without a resolver, or when it returns `null`, the hash is exactly v0.2.0's, so a single-tenant app's hashes do not change. A resolver that throws, or returns anything but an integer or a non-empty string, sends no hash; the report is still sent. The README's "Multi-tenant apps" section shows the registration.

## [0.2.0] — 2026-10-08

Upgrade: a `^0.1` constraint does not admit 0.2.0. Require `^0.2`.

### Added

- **Caused-by chain, exception code, runtime and memory (KD-1938).** A report now carries `previous_exceptions` (the `getPrevious()` chain, outermost cause first, at most 10), `exception_code`, `runtime` (`php` and its version), `framework` (`laravel` and the app's version), `memory_peak_bytes` and `memory_limit_bytes`, with the field names of kendo's error-events API. Every cause is scrubbed, path-normalized and database carrier-stripped like the thrown exception, and cut to the server's limits so one oversized cause cannot get the whole report rejected. A field the client cannot read is left out; the report is still sent.
- **Where the exception ran (KD-1939).** A report now carries a `context` with kendo's field names: a `route` (name, method, the pattern as declared, the controller action, and the response status an HTTP exception carries), a `job` (class, queue, attempt) or a `command` (name, class). The request URL, query string and headers are never sent. A queued job's own exception carries its job although Laravel reports it after the job ended; a later report carries none. A running job wins over the route, and the route over the command. A field the client cannot read is left out; the report is still sent. The package now also requires `illuminate/console` and `illuminate/routing`, which every Laravel app already has.
- **Host and affected users (KD-1940).** A report now carries `host`, the machine's name (`gethostname()`), scrubbed and cut to 255 characters. A report from a request whose default guard already holds a signed-in user also carries `user_hash`: the HMAC-SHA256 of the user's id, keyed with a key derived from the app's `APP_KEY` for this field only, so kendo counts affected users without receiving their ids. The client puts the user id in no field; an id your code writes into an exception message is sent as written, because scrubbing does not catch ids. A guest request, a job, a command, an app without `APP_KEY`, or an id that is not an integer or a non-empty string sends no hash. The client never asks a guard to look up a user, so reporting runs no session read or token query. Changing `APP_KEY` changes every hash. The README's "Affected users" section says exactly what is sent.

## [0.1.2] — 2026-10-01

### Added

- **API-key prefix and IPv4 scrubbing (KD-0887).** The Scrubber now redacts Stripe-style `sk_live_...` keys, AWS `AKIA...` access key IDs, and IPv4 addresses, in addition to the existing JWT / Bearer / BSN / email coverage.
- **Database DSN password scrubbing (KD-0887).** Any `scheme://user:pass@host` credential — not just a fixed list of DB scheme names — has its password redacted (`scheme://user:[REDACTED:dsn-password]@host`), closing the most severe gap named in the KD-0885 audit debrief.
- **`QueryException` / `PDOException` carrier-strip (KD-0887).** A `QueryException` message embeds the full SQL string with bound parameter values interpolated in — free-text data (a name, an address, a care-data note) that is not a regex-able secret shape and previously reached the payload unredacted on the most common database-error path (surfaced by the emmie annexation, which carries NEN 7510 / AVG care data). `ErrorTracker` now replaces any `PDOException`-family message with `class [SQLSTATE x] [driver code y]` before the Scrubber even runs, dropping the SQL and bindings entirely while preserving the fingerprint.
- **`PathNormalizer` username redaction fallback (KD-0887, M-3).** A stack frame whose path does not start with `base_path()` (vendor installed outside the app root, a globally-installed tool) previously leaked the absolute path verbatim, including the OS username. A secondary pass now redacts the username segment of any `/home/<user>/` or `/Users/<user>/` shape in those frames.

### Fixed

- **DSN password leaked when the username is empty (WR-1498).** The DSN rule required at least one username character, so the canonical Redis form `redis://:secret@host:6379/0` did not match and its password was sent unredacted. An empty username now matches (`redis://:[REDACTED:dsn-password]@host`); a URL with no userinfo is left untouched.
- **Anonymous exception class names leaked the install path (WR-0798).** `exception_class` was sent as the raw `$throwable::class`, and an anonymous class's name is `Parent@anonymous\0/abs/path/file.php:LINE$N` — the consumer's absolute filesystem path plus PHP's process-global compile counter, so the same exception also fingerprinted differently on every deploy (KD-0771 D6). The counter is now dropped and the declaration file takes the `PathNormalizer` pass (`Parent@anonymous\0app/Foo.php:LINE`); any other declaration file — outside `base_path()`, or a stream-wrapper URI such as `phar://` — keeps only its basename (`Parent@anonymous\0[REDACTED:path]/Foo.php:LINE`), so no absolute path is sent and the value does not depend on the install location. The result then takes the `Scrubber` pass, and the `PDOException` carrier message uses the same form. Named classes are sent unchanged. Consumer-visible: error groups for anonymous exception classes re-fingerprint once on upgrade.
- **BSN eleven-test (Dutch: elfproef) validation (KD-0887, M-1).** The KD-0885 fix widened the BSN pattern to any run of 9-or-more digits, which resolved the missed-detection leak but over-redacted legitimate 9+-digit IDs (order numbers, invoice IDs, timestamps) as `[REDACTED:bsn]`. BSN candidates — both grouped (`123.456.782`) and bare digit runs — are now validated against the eleven-test checksum before redaction, so only a number that is actually shaped like a real BSN redacts. A digit run is scanned for any contiguous 9-digit window that passes, so a real BSN embedded in a longer number is still caught without redacting the surrounding digits.

## [0.1.1] — 2026-06-29

### Fixed

- **Eager `Dispatcher` injection broke the never-throw invariant.** `ErrorTracker` took `Illuminate\Contracts\Bus\Dispatcher` as a constructor dependency, so resolving the service threw a `BindingResolutionException` *before* `report()`'s try/catch whenever the Bus deferred provider was unresolvable. Because `report()` runs inside the consumer's exception handler, that throw escaped the reportable callback and replaced the original error with `Target [Illuminate\Contracts\Bus\Dispatcher] is not instantiable` (observed in a Laravel 12 app). The bus is now resolved lazily from the container inside `report()`'s guard, so the failure is swallowed and the original error is preserved.

## [0.1.0] — 2026-06-08

Inaugural public release. The KD-0885 scrubber hardening below landed before
first publish, so `0.1.0` is the first version available on packagist and the
pre-hardening code was never distributed.

### Added

- Initial release of the kendo error-tracking client library.
- Auto-discovered `ErrorTrackerServiceProvider` binding the `ErrorTracker` service.
- Publishable `config/error-tracker.php` with `kendo_url`, `project`, `token`, `environment`, `release`, `sync` keys (env defaults `ERROR_TRACKER_*`).
- `ErrorTracker::report(\Throwable): void` — idempotent, swallow-on-failure; never throws, never blocks the caller.
- Async dispatch via `ReportErrorJob` (0 retries; failed posts log to PHP `error_log`, never requeue) with opt-in sync mode (`error-tracker.sync`).
- Scrubbing layer redacting JWT, `Bearer` tokens, BSN, and email addresses from the message and stack trace before send.
- Exact `base_path()` path normalization of each stack frame (mirrors `laravel/nightwatch`'s `Location::normalizeFile()`) for host-stable fingerprints.
- POST to `{kendo_url}/api/projects/{project}/error-events` with Bearer auth and the `{environment, release?, exception_class, message, stack_trace}` body; treats `202` as success and swallows every failure (timeout, `401`/`403`/`422`, `5xx`, unreachable host).

### Fixed

- **BSN scrub gaps (KD-0885, C-1):** the bare 9-digit pattern missed grouped forms (`123.456.782`, `123 456 782`, `123-456-782`) and BSNs embedded in a longer digit run (`0612345678`). The pattern now matches grouped separators and any run of 9-or-more digits. Tradeoff: increased over-redaction of legit 9+-digit IDs until the elfproef (11-proef) validator lands (v1.5).
- **Email IDN / unicode leak (KD-0885, H-1):** the ASCII-only email pattern leaked IDN domains (`jan@müller.nl`) and unicode local parts. The pattern now uses the `u` flag and `\p{L}\p{N}` classes. Quoted local parts with an internal space remain out of scope (documented).
- **Bearer credential reuse leak (KD-0885, H-2):** a credential redacted in a `Bearer <token>` value leaked again where the same value reappeared unprefixed (`token=<same>`). The Bearer scrub now captures the credential and redacts every bare reuse across the string. The `eyJ`-header requirement for JWT detection is documented as an explicit scope boundary.
- **Timeout disabled by zero/negative config (KD-0885, H-3):** `ErrorTracker::configFloat()` accepted `0`/negative numeric timeouts (Guzzle-infinite), so a hung kendo host could block the caller in sync mode. A non-positive numeric now floors to the default for both `connect_timeout` and `timeout`.
- **Bearer over-redaction (KD-0885, M-4):** the Bearer credential class included `/` and matched across newlines, so `Bearer /api/v1/users/123` ate the whole path. The class now drops `/` and bounds whitespace to horizontal characters.
