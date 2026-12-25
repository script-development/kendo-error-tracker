# kendo-error-tracker — kendo error-tracking client library

Distributable Laravel client library that reports scrubbed exceptions into kendo's error-tracking endpoint (KD-0771). Sister to `phpstan-warroom-rules` on the artifact side (standalone Composer package, public packagist, MIT, Pest/PHPStan/Pint) — but a **runtime library** (`type: library`, ServiceProvider auto-discovery), not a static-analysis extension.

## Stack

- **Language:** PHP 8.4+ (`private const string`, `readonly` classes, first-class callable syntax).
- **Framework:** Laravel package (`illuminate/* ^11–13`), ServiceProvider auto-registered via `extra.laravel.providers`.
- **Test:** Pest 4 over Orchestra Testbench (Feature tests boot a Laravel app; Unit tests are pure).
- **Static analysis:** PHPStan 2.x, level max, self-analysis on `src/`.
- **Format:** Pint (canonical war-room config).
- **Publish:** Auto-sync to public packagist.org via repository webhook (push-trigger; versioned releases on tag push via `release.yml`). First-time packagist submission is a manual user step.

## Server contract (KD-0771)

The client targets the kendo error-events ingestion endpoint shipped by KD-0771:

- **Route:** `POST {kendo_url}/api/projects/{project}/error-events`.
- **`{project}` route-key:** the project **id** (no `getRouteKeyName` override on the kendo `Project` model).
- **Auth:** Bearer — a kendo project token with the **Read & write** access level (kendo KD-1876/1877 replaced the `error-events:write` ability with access levels on 2026-10-05). The token acts as its creator and can read the whole project (KD-1908), so the README tells operators to mint it from a dedicated account.
- **Body:** `{environment, release?, exception_class, message, stack_trace, location?, previous_exceptions?, exception_code?, runtime?, framework?, memory_peak_bytes?, memory_limit_bytes?, context?, host?, user_hash?}` (KD-1934's, KD-1935's, KD-1936's and KD-2205's fields, documented in kendo's `site/docs/api/error-events.md`). `location` is `{file, line}`: a file of at most 255 characters and an integer line of at least 1, both required, or the whole event gets 422; the client leaves it out when PHP gives no file or a line below 1. `previous_exceptions` is a list of `{exception_class, message, stack_trace}`, at most 10, each entry within 255 / 65,535 / 131,072 characters, or the whole event gets 422. `context` is `{kind: route|job|command, name?, …}` with the fields of its kind; kendo drops the whole `context` when a route `pattern` looks like a URL. `host` is at most 255 characters. `user_hash` is HMAC-SHA256 of the user's id, keyed with `hash_hmac('sha256', 'kendo-error-tracker:user_hash', APP_KEY, true)`, as 64 lowercase hex characters; kendo silently drops any other shape and still answers 202. When the app registered a tenant resolver with `scopeUserHashUsing()` and it returns a key, the derivation's message is `'kendo-error-tracker:user_hash' . "\0" . <tenant key>` instead; a resolver that throws, or returns anything but `null`, an int or a non-empty string, sends no hash. The tenant key is never sent. Unknown keys are stripped server-side; no field carries a request body, header, URL or user id. Two config switches narrow what leaves: `send_messages` off sends `[REDACTED:message]` for the message and every cause's (database fingerprint included), and `send_user_hash` off leaves the `user_hash` key out and never calls the tenant resolver. Both default on, and both read like `sync`, so any value but `true`/`on`/`yes`/`1` turns them off.
- **Success:** `202 Accepted`, empty body. The client treats only `202` as success.
- **Failures:** `401` (missing, invalid, revoked or expired token), `403` (a Read token, a token linked to another project, or the Error Tracking feature off), `422` (validation), `429` (rate limit), `5xx`, timeout, unreachable — all swallowed.

## Architecture

| Class | Responsibility |
|---|---|
| `ErrorTracker` | Public surface. `report(\Throwable)`: builds the scrubbed/normalized payload synchronously, then sends inline (sync) or dispatches `ReportErrorJob` (async). Any `\PDOException` (including Laravel's `QueryException`, which extends it) gets a carrier-strip first — the message becomes `class [SQLSTATE x] [driver code y]`, dropping the SQL string and bound parameter values before the Scrubber even runs; an exception that repeats the text of a database cause (`ViewException`) gets it too. `send(array)`: the HTTP POST, swallow-on-failure. Reads config live from the `Config` repository. |
| `Scrubber` | Redacts JWT / Bearer / DSN password / query-string or `name=value` credential / API-key prefix / IPv4 / BSN (eleven-test validated) / email from a string. |
| `MemoryLimit` | Parses a `memory_limit` ini value (`128M`, `2G`, plain bytes) into bytes; `-1` and anything unparsable give null. |
| `PathNormalizer` | Exact `base_path()` prefix strip of every frame (mirrors `laravel/nightwatch`'s `Location::normalizeFile()`). |
| `Jobs\ReportErrorJob` | Async carrier for the already-scrubbed payload. `$tries = 1` (0 retries); `failed()` logs to `error_log`, never requeues. Dispatched on `queue_connection` when it is set, so a consumer can write the job row through a connection a rolled-back transaction does not take with it (LK-1662). |
| `RunningContext` | The jobs and console commands in flight, fed by the provider's queue and command listeners. A job that threw is kept against its exception (Laravel reports it after the job ended); the outermost console command lives as long as the process. |
| `Console\CheckCommand` | `error-tracker:check`, the release check an app opts into. Fails on what `ErrorTracker::missingSettings()` lists, the same list `send()` drops a report on. Unlike every other path it fails loudly, and it sends nothing and prints no value, so a wrong token still passes. |
| `ErrorTrackerServiceProvider` | Auto-discovered. Merges + publishes config; binds `ErrorTracker`, `PathNormalizer` (wired to the app's `base_path()`) and `RunningContext`, listens for the job and command events, and registers `error-tracker:check` in the console. |

**Swallow-on-failure is the load-bearing invariant.** `report()` is called from inside the consumer's exception handler — it must never throw and never block. Every path (payload build, dispatch, HTTP send) is wrapped; failures go to `error_log`.

**Scrubbing happens synchronously, before the queue boundary.** The serialized `ReportErrorJob` payload carries no raw PII even in async mode.

## Conventions

- **Namespace:** `ScriptDevelopment\KendoErrorTracker\` (PSR-4, `src/`).
- **Public API:** every class in `src/` is marked `@api` or `@internal`, and `tests/Unit/PublicApiTest.php` pins the public signatures (lokalekeuze builds its own reporter on `Scrubber`, `PathNormalizer` and `ReportErrorJob`). A change that reds that test is a breaking change; the README's Public API section lists the surface.
- **Config keys live in `config/error-tracker.php`** with `ERROR_TRACKER_*` env defaults. No `territory` key — the destination project is named in the route and bound to the token (KD-0771 D1/D2).

## Commands

| Command | Purpose |
|---|---|
| `composer test` | Run the Pest suite |
| `composer test:coverage` | The Pest suite with coverage, failing below 98 % — the test gate CI and the release workflow run |
| `composer phpstan` | Self-analysis (level max) on `src/` |
| `composer format` | Pint write |
| `composer format:check` | Pint check |

## Versioning

SemVer. Pre-1.0 (`0.x`): minor bumps are treated as breaking (Composer's `^0.x` caret locks at minor). `main` is always release-ready; PRs update `CHANGELOG.md` under `[Unreleased]`; a release PR moves it to a versioned heading and tags the merge commit (`v0.x.y`). Packagist's webhook picks up the tag; `release.yml` re-runs CI and creates the GitHub release.

## Out of scope

Client-side coalescing/debounce (server owns dedup + rate limit), per-project custom scrub rules (v1.5), a framework-agnostic core (Laravel-only), a JS/TS client (v1.5+), Sentry shim, phone numbers / session IDs as scrub patterns (no shape distinct enough to redact without a high false-positive rate), a `RequestException` message-body carrier-strip (raised as a "consider" in the KD-0887 discussion, referencing the war-room Nightwatch-egress recon — no concrete shape/threshold was specified, so it's deferred pending that follow-up rather than guessed at here).
