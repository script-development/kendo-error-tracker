<?php

declare(strict_types = 1);

namespace ScriptDevelopment\KendoErrorTracker;

use const FILTER_VALIDATE_BOOL;
use const PHP_VERSION;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PDOException;
use ScriptDevelopment\KendoErrorTracker\Jobs\ReportErrorJob;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

use function array_filter;
use function array_values;
use function count;
use function error_log;
use function filter_var;
use function gethostname;
use function hash_hmac;
use function implode;
use function ini_get;
use function is_int;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function mb_ltrim;
use function mb_rtrim;
use function mb_strlen;
use function mb_strpos;
use function mb_substr;
use function mb_trim;
use function memory_get_peak_usage;
use function method_exists;
use function preg_match;
use function preg_replace;
use function spl_object_id;
use function sprintf;
use function str_contains;

/**
 * The public client surface: report a Throwable into kendo's error tracker.
 *
 * Every path is swallow-on-failure (KD-0772): report() never throws and never
 * blocks the caller. Scrubbing + path normalization happen synchronously inside
 * report() so the payload is already safe before it crosses the queue boundary;
 * the actual HTTP POST runs inline (sync mode) or on the queue (async, default).
 *
 * The bus is resolved lazily from the container inside report() rather than
 * injected, because report() is called from the consumer's exception handler:
 * if the Bus deferred provider is unresolvable in that container state, an
 * eager constructor dependency would throw a BindingResolutionException at
 * resolve() time — outside report()'s try/catch — defeating the never-throw
 * invariant and masking the original error. Resolving it inside the guard keeps
 * the failure swallowed.
 *
 * @api Public API: consumers may use it. A change to it is a breaking change.
 */
final class ErrorTracker
{
    private const string ANONYMOUS = "@anonymous\0";

    /** The server answers 422 to an 11th `previous_exceptions` entry. */
    private const int MAX_PREVIOUS = 10;

    /** The server's limits on a string field, in characters. */
    private const int MAX_CLASS = 255;

    private const int MAX_MESSAGE = 65_535;

    private const int MAX_STACK_TRACE = 131_072;

    private const string USER_HASH_KEY = 'kendo-error-tracker:user_hash';

    /** Sent in place of every message when `send_messages` is off. */
    private const string WITHHELD_MESSAGE = '[REDACTED:message]';

    /** Longest connect or total timeout, in seconds, the config may set. */
    private const float TIMEOUT_CEILING = 30.0;

    /** @var (Closure(): mixed)|null */
    private ?Closure $userHashScope = null;

    /**
     * Resolve the tracker from the container; the constructor may change in
     * any release.
     *
     * @internal
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly Container $container,
        private readonly Scrubber $scrubber,
        private readonly PathNormalizer $pathNormalizer,
        private readonly Config $config,
        private readonly RunningContext $running = new RunningContext,
        /** @var (Closure(): (string|false))|null */
        private readonly ?Closure $hostname = null,
    ) {}

    /**
     * Scope user_hash to the app's tenant: register once, in a service
     * provider's boot(). The resolver returns the current tenant key, or null
     * when there is none. It runs at report time, only where a hash is sent,
     * and the tenant key goes into the hash's key, never into the report.
     * Return the tenant the app already resolved: the resolver runs inside
     * exception reporting, where a database or cache lookup can be what
     * failed, and nothing can cut a call short that never returns.
     *
     * @param Closure(): (int|string|null) $resolver
     */
    public function scopeUserHashUsing(Closure $resolver): void
    {
        $this->userHashScope = $resolver;
    }

    /**
     * Report an exception. Idempotent, swallow-on-failure: never throws, never
     * blocks. Building the payload is wrapped too — a failure here (or in
     * dispatch) is logged to the local PHP error_log and the caller continues.
     */
    public function report(Throwable $throwable): void
    {
        try {
            $payload = $this->buildPayload($throwable);

            if (filter_var($this->config->get('error-tracker.sync', false), FILTER_VALIDATE_BOOL)) {
                $this->send($payload);

                return;
            }

            $job = new ReportErrorJob($payload);
            $connection = $this->config->get('error-tracker.queue_connection');

            if (is_string($connection) && mb_trim($connection) !== '') {
                $job->onConnection(mb_trim($connection));
            }

            $this->container->make(Dispatcher::class)->dispatch($job);
        } catch (Throwable $e) {
            error_log(sprintf('[kendo-error-tracker] report failed: %s', $e->getMessage()));
        }
    }

    /**
     * Perform the HTTP POST. Called inline (sync mode) or from ReportErrorJob
     * (async mode). An explicit connect + total timeout (config-tunable, default
     * 2s / 5s) bounds the call so a hung kendo host never blocks the caller —
     * this is fire-and-forget telemetry. Every failure — timeout, 4xx, 5xx,
     * unreachable host — is caught and logged; only a 202 is treated as success.
     *
     * If any required key (kendo_url / project / token) is blank the call is
     * short-circuited with a distinct operator-facing log line and no POST is
     * attempted.
     *
     * ReportErrorJob calls it. Report through report(), or dispatch
     * ReportErrorJob.
     *
     * @internal
     *
     * @param array<string, mixed> $payload
     */
    public function send(array $payload): void
    {
        try {
            $kendoUrl = $this->configString('kendo_url');
            $project = $this->configString('project');
            $token = $this->configString('token');

            if ($this->missingSettings() !== []) {
                error_log('[kendo-error-tracker] not configured: missing kendo_url/project/token; report dropped');

                return;
            }

            $url = sprintf(
                '%s/api/projects/%s/error-events',
                mb_rtrim($kendoUrl, '/'),
                $project,
            );

            $response = $this->http
                ->withToken($token)
                ->connectTimeout($this->configFloat('connect_timeout', 2.0))
                ->timeout($this->configFloat('timeout', 5.0))
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);

            if ($response->status() !== 202) {
                error_log(sprintf(
                    '[kendo-error-tracker] send rejected: HTTP %d',
                    $response->status(),
                ));
            }
        } catch (Throwable $e) {
            error_log(sprintf('[kendo-error-tracker] send failed: %s', $e->getMessage()));
        }
    }

    /**
     * The settings send() cannot go without that are blank: missing, empty,
     * only whitespace or not a scalar. A wrong value is not blank. send() drops
     * a report on any of these, and error-tracker:check fails on the same list.
     *
     * @internal
     *
     * @return list<'kendo_url'|'project'|'token'>
     */
    public function missingSettings(): array
    {
        return array_values(array_filter(
            ['kendo_url', 'project', 'token'],
            fn(string $key): bool => mb_trim($this->configString($key)) === '',
        ));
    }

    /**
     * Build the scrubbed, path-normalized payload in the shape of kendo's
     * error-events body. The required four keys come from the thrown
     * exception; every optional key is read through optional(), so a key that
     * cannot be read is left out and the rest is still sent. Nulls are dropped.
     * The class and the trace are cut to the server's limits after scrubbing,
     * as each cause's are (KD-1938 D3): kendo answers 422 to either one over
     * its limit, and the report would be lost. The message is not cut: kendo
     * accepts any length and cuts it when it stores it.
     *
     * @return array<string, mixed>
     */
    private function buildPayload(Throwable $throwable): array
    {
        $release = $this->config->get('error-tracker.release');
        $context = $this->optional('context', fn(): ?array => $this->context($throwable));

        $payload = [
            'environment' => $this->configString('environment'),
            'release' => $release === null ? null : $this->configString('release'),
            'exception_class' => mb_substr($this->exceptionClass($throwable), 0, self::MAX_CLASS),
            'message' => $this->message($throwable),
            'stack_trace' => mb_substr($this->stackTrace($throwable), 0, self::MAX_STACK_TRACE),
            'location' => $this->optional('location', fn(): ?array => $this->location($throwable)),
            'previous_exceptions' => $this->optional('previous_exceptions', fn(): ?array => $this->previousExceptions($throwable)),
            'exception_code' => $this->optional('exception_code', fn(): string => $this->exceptionCode($throwable)),
            'runtime' => $this->optional('runtime', fn(): array => ['name' => 'php', 'version' => $this->clean(PHP_VERSION, self::MAX_CLASS)]),
            'framework' => $this->optional('framework', fn(): ?array => $this->framework()),
            'memory_peak_bytes' => $this->optional('memory_peak_bytes', static fn(): int => memory_get_peak_usage(true)),
            'memory_limit_bytes' => $this->optional('memory_limit_bytes', static fn(): ?int => MemoryLimit::toBytes(ini_get('memory_limit'))),
            'context' => $context,
            'host' => $this->optional('host', fn(): ?string => $this->host()),
            'user_hash' => ($context['kind'] ?? null) === 'route' && $this->switchedOn('send_user_hash')
                ? $this->optional('user_hash', fn(): ?string => $this->userHash())
                : null,
        ];

        return array_filter($payload, static fn(mixed $value): bool => $value !== null);
    }

    /**
     * Read one optional field. A read that throws leaves the field out
     * (null) instead of losing the whole report. The log line names the
     * exception class only: its message is unscrubbed free text.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T|null
     */
    private function optional(string $field, callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            error_log(sprintf('[kendo-error-tracker] %s left out: %s', $field, $e::class));

            return null;
        }
    }

    /**
     * Filesystem, include and permission errors carry absolute paths in the
     * message (WR-1499), so the message is path-normalized like the trace.
     * With `send_messages` off every message is the placeholder: a message is
     * free text, and no scrubber pattern matches a name or an address in it.
     */
    private function message(Throwable $throwable): string
    {
        if (!$this->switchedOn('send_messages')) {
            return self::WITHHELD_MESSAGE;
        }

        return $this->scrubber->scrub($this->pathNormalizer->normalize($this->safeMessage($throwable)));
    }

    private function stackTrace(Throwable $throwable): string
    {
        return $this->scrubber->scrub($this->pathNormalizer->normalize($this->traceWithoutArguments($throwable)));
    }

    /**
     * The trace in getTraceAsString()'s format, with every frame's argument
     * list left empty. getTraceAsString() prints argument values unless
     * zend.exception_ignore_args is on, and PHP's compiled-in default is off
     * (WR-1497); a name passed as an argument is not a shape the scrubber can
     * match. A frame's class takes className(), so an anonymous class's
     * frame carries no install path or compile counter.
     */
    private function traceWithoutArguments(Throwable $throwable): string
    {
        $lines = [];

        foreach ($throwable->getTrace() as $index => $frame) {
            $location = isset($frame['file'])
                ? sprintf('%s(%d)', $frame['file'], $frame['line'] ?? 0)
                : '[internal function]';

            $class = isset($frame['class']) ? $this->className($frame['class']) : '';

            $lines[] = sprintf('#%d %s: %s%s%s()', $index, $location, $class, $frame['type'] ?? '', $frame['function']);
        }

        $lines[] = sprintf('#%d {main}', count($lines));

        return implode("\n", $lines);
    }

    /**
     * The caused-by chain, outermost cause first, through the same pipeline as
     * the thrown exception. Causes past the tenth are dropped. Each string is
     * cut to the server's limit after scrubbing: one entry over a limit gets
     * the whole report a 422, and cutting before scrubbing could halve a
     * secret so that no pattern matches it.
     *
     * @return list<array{exception_class: string, message: string, stack_trace: string}>|null
     */
    private function previousExceptions(Throwable $throwable): ?array
    {
        $chain = [];

        for ($previous = $throwable->getPrevious(); $previous !== null && count($chain) < self::MAX_PREVIOUS; $previous = $previous->getPrevious()) {
            $chain[] = [
                'exception_class' => mb_substr($this->exceptionClass($previous), 0, self::MAX_CLASS),
                'message' => mb_substr($this->message($previous), 0, self::MAX_MESSAGE),
                'stack_trace' => mb_substr($this->stackTrace($previous), 0, self::MAX_STACK_TRACE),
            ];
        }

        return $chain === [] ? null : $chain;
    }

    /**
     * The code as a string: an int for most exceptions, a SQLSTATE string
     * such as `42S02` for a PDOException.
     */
    private function exceptionCode(Throwable $throwable): string
    {
        return $this->clean((string) $throwable->getCode(), self::MAX_CLASS);
    }

    /**
     * Where the throwable was raised, with the trace's path normalization.
     * Sent for every exception: kendo reads it only when the trace holds no
     * frame, as a fatal error's does. PHP reports some fatals at line 0, and
     * kendo answers 422 to a line below 1, which would lose the report, so
     * such a location is left out.
     *
     * @return array{file: string, line: int}|null
     */
    private function location(Throwable $throwable): ?array
    {
        $file = $throwable->getFile();
        $line = $throwable->getLine();

        if ($file === '' || $line < 1) {
            return null;
        }

        return ['file' => $this->clean($file, self::MAX_CLASS), 'line' => $line];
    }

    /**
     * @return array{name: string, version: string}|null
     */
    private function framework(): ?array
    {
        return $this->container instanceof Application
            ? ['name' => 'laravel', 'version' => $this->clean($this->container->version(), self::MAX_CLASS)]
            : null;
    }

    /**
     * Where the exception ran, as one kind: the job it failed or the job still
     * running, else the current route, else the running console command.
     * Null outside all three.
     *
     * @return array<string, int|string>|null
     */
    private function context(Throwable $throwable): ?array
    {
        $job = $this->running->job($throwable);

        if ($job instanceof Job) {
            return $this->contextOf('job', [
                'name' => static fn(): mixed => $job->resolveName(),
                'queue' => static fn(): mixed => $job->getQueue(),
                'attempt' => static fn(): mixed => $job->attempts() >= 1 ? $job->attempts() : null,
            ]);
        }

        $request = $this->container->make('request');
        $route = $request instanceof Request ? $request->route() : null;

        if ($request instanceof Request && $route instanceof Route) {
            return $this->contextOf('route', [
                'name' => static fn(): mixed => $route->getName(),
                'method' => static fn(): mixed => $request->getMethod(),
                'pattern' => static fn(): mixed => '/' . mb_ltrim($route->uri(), '/'),
                'action' => static fn(): mixed => $route->getAction('controller'),
                'response_status' => static fn(): mixed => self::responseStatus($throwable),
            ]);
        }

        $command = $this->running->command();

        if ($command !== null) {
            return $this->contextOf('command', [
                'name' => static fn(): string => $command,
                'class' => fn(): ?string => $this->commandClass($command),
            ]);
        }

        return null;
    }

    /**
     * Read each field of one context kind through optional(). A field that
     * cannot be read, or reads as anything but a non-empty string or an int,
     * is left out; the context is still sent. A string is scrubbed and cut,
     * never path-normalized: a route pattern such as `/home/{user}/` is not a
     * path.
     *
     * @param array<string, callable(): mixed> $reads
     *
     * @return array<string, int|string>
     */
    private function contextOf(string $kind, array $reads): array
    {
        $context = ['kind' => $kind];

        foreach ($reads as $field => $read) {
            $value = $this->optional('context.' . $field, $read);

            if (is_string($value) && $value !== '') {
                $context[$field] = $this->short($value);
            } elseif (is_int($value)) {
                $context[$field] = $value;
            }
        }

        return $context;
    }

    /**
     * The status an HTTP exception carries. Any other throwable has none, and
     * none is guessed: a status outside 100-599 would get the report a 422.
     */
    private static function responseStatus(Throwable $throwable): ?int
    {
        if (!$throwable instanceof HttpExceptionInterface) {
            return null;
        }

        $status = $throwable->getStatusCode();

        return $status >= 100 && $status <= 599 ? $status : null;
    }

    /**
     * The class registered under the command name, loading that one command,
     * in className()'s form: a command can be an anonymous class.
     */
    private function commandClass(string $name): ?string
    {
        $kernel = $this->container->make(ConsoleKernel::class);
        $command = method_exists($kernel, 'findCommand') ? $kernel->findCommand($name) : ($kernel->all()[$name] ?? null);

        return is_object($command) ? $this->className($command::class) : null;
    }

    /**
     * The name of the machine that ran the code, scrubbed and cut.
     */
    private function host(): ?string
    {
        $host = ($this->hostname ?? gethostname(...))();

        return is_string($host) && $host !== '' ? $this->short($host) : null;
    }

    /**
     * HMAC-SHA256 of the signed-in user's id, keyed with a key derived from
     * the app's key for this field only, so kendo can count users without
     * receiving their ids. Laravel signs URLs with the app's key itself; the
     * derived key keeps a hash from ever equalling a URL signature. Only a user the
     * default guard already holds is read: asking a guard that holds none runs
     * a session read or a token lookup inside exception reporting, while the
     * database may be what failed. No key, no user, or an id that is not an
     * int or a non-empty string sends no hash, and the tenant resolver is then
     * never called. buildPayload() asks only for a route context: a job or a
     * command runs for no signed-in user, and a queue worker's guard can still
     * hold the user an earlier job set.
     */
    private function userHash(): ?string
    {
        $key = $this->config->get('app.key');

        if (!is_string($key) || $key === '' || !$this->container->resolved('auth')) {
            return null;
        }

        $auth = $this->container->make('auth');

        if (!$auth instanceof AuthFactory || (method_exists($auth, 'hasResolvedGuards') && !$auth->hasResolvedGuards())) {
            return null;
        }

        $guard = $auth->guard();
        $id = $guard->hasUser() ? $guard->user()?->getAuthIdentifier() : null;

        if (!is_int($id) && (!is_string($id) || $id === '')) {
            return null;
        }

        $hashKey = $this->userHashKey($key);

        return $hashKey === null ? null : hash_hmac('sha256', (string) $id, $hashKey);
    }

    /**
     * The key user_hash is made with. Without a tenant key it is v0.2.0's key,
     * so a single-tenant app's hashes stay the same. A tenant key goes into the
     * derivation, so the same id in two tenants gives two hashes. A tenant key
     * that is not an int or a non-empty string sends no hash: the unscoped key
     * would merge users who share an id across tenants again.
     */
    private function userHashKey(string $appKey): ?string
    {
        $scope = $this->userHashScope === null ? null : ($this->userHashScope)();

        if ($scope === null) {
            return hash_hmac('sha256', self::USER_HASH_KEY, $appKey, true);
        }

        return is_int($scope) || (is_string($scope) && $scope !== '')
            ? hash_hmac('sha256', self::USER_HASH_KEY . "\0" . $scope, $appKey, true)
            : null;
    }

    /**
     * Path-normalize, scrub and cut a short string field.
     */
    private function clean(string $value, int $limit): string
    {
        return mb_substr($this->scrubber->scrub($this->pathNormalizer->normalize($value)), 0, $limit);
    }

    /**
     * Scrub and cut a short string that is not a path.
     */
    private function short(string $value): string
    {
        return mb_substr($this->scrubber->scrub($value), 0, self::MAX_CLASS);
    }

    /**
     * The reported class name. A named class is sent verbatim. An anonymous
     * class name (`Parent@anonymous\0/abs/path/file.php:LINE$N`) embeds the
     * consumer's absolute install path and `$N`, PHP's process-global compile
     * counter; both would leak the path and split one fingerprint per deploy
     * (KD-0771 D6, WR-0798). The counter is dropped. A declaration file under
     * the base path is sent relative to it; any other file (outside the base
     * path, or a stream-wrapper URI such as `phar://`) keeps only its basename,
     * so no install path leaves and the value is install-location independent.
     * A name that does not parse is cut to `Parent@anonymous`.
     */
    private function exceptionClass(Throwable $throwable): string
    {
        return $this->className($throwable::class);
    }

    /**
     * A class name as it is reported: exceptionClass() for a thrown class, and
     * the same for a trace frame's class, so an anonymous class in the trace
     * carries no install path or compile counter either.
     */
    private function className(string $class): string
    {
        $marker = mb_strpos($class, self::ANONYMOUS);

        if ($marker === false) {
            return $class;
        }

        $parent = mb_substr($class, 0, $marker) . '@anonymous';

        if (preg_match('/\A(.*):(\d+)(?:\$[0-9a-f]+)?\z/s', mb_substr($class, $marker + mb_strlen(self::ANONYMOUS)), $location) !== 1) {
            return $parent;
        }

        $file = $this->pathNormalizer->relativize($location[1])
            ?? '[REDACTED:path]/' . (string) preg_replace('#\A.*[/\\\]#s', '', $location[1]);

        return $this->scrubber->scrub(sprintf("%s\0%s:%s", $parent, $file, $location[2]));
    }

    /**
     * Resolve the message to send: a database-carrier strip for any
     * `PDOException` (including Laravel's `QueryException`, which extends
     * it), otherwise the exception's own message unchanged (still passed
     * through the Scrubber afterwards either way).
     *
     * A `QueryException` message embeds the full SQL string with bound
     * parameter values interpolated in — free-text data (a name, an address,
     * a care-data note) that is not a regex-able secret shape and would
     * otherwise leak on the most common database-error path. The fingerprint
     * (exception class + SQLSTATE + driver error code) survives; the bound
     * values do not. An exception that repeats a database cause's text, as
     * Laravel's `ViewException` does, is stripped the same way.
     */
    private function safeMessage(Throwable $throwable): string
    {
        $carrier = $throwable instanceof PDOException ? $throwable : $this->repeatedDatabaseCause($throwable);

        return $carrier === null
            ? $throwable->getMessage()
            : $this->databaseCarrierMessage($throwable, $carrier);
    }

    /**
     * The database exception among the causes whose text the message repeats,
     * whole or cut short. The whole chain is read, not only the causes that
     * are sent; reflection can close a chain into a circle, so each cause is
     * read once.
     */
    private function repeatedDatabaseCause(Throwable $throwable): ?PDOException
    {
        $message = $throwable->getMessage();
        $seen = [];

        for ($cause = $throwable->getPrevious(); $cause !== null && !isset($seen[spl_object_id($cause)]); $cause = $cause->getPrevious()) {
            $seen[spl_object_id($cause)] = true;

            if ($cause instanceof PDOException && $this->repeats($message, $cause)) {
                return $cause;
            }
        }

        return null;
    }

    /**
     * PDO opens its messages with `SQLSTATE[<code>]: <word>`, so the cause's own
     * opening also finds a copy that was cut short. The code alone is no copy.
     */
    private function repeats(string $message, PDOException $cause): bool
    {
        preg_match('/\ASQLSTATE\[\w+\]\W*\w+/', $cause->getMessage(), $opening);

        foreach ([$opening[0] ?? null, $cause->getMessage(), $cause->errorInfo[2] ?? null] as $text) {
            if (is_string($text) && $text !== '' && str_contains($message, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the class + SQLSTATE + driver-error-code fingerprint that
     * replaces a message holding a database exception's text. `errorInfo` is PDO's
     * `[SQLSTATE, driver code, driver message]` triple; `QueryException`
     * copies it from its wrapped PDOException. Either piece may be absent
     * (mocked/manually-constructed exceptions, or a previous exception that
     * was not itself a PDOException), so both fall back to "unknown".
     */
    private function databaseCarrierMessage(Throwable $throwable, PDOException $carrier): string
    {
        $errorInfo = $carrier->errorInfo;

        $sqlState = isset($errorInfo[0]) && is_scalar($errorInfo[0]) ? (string) $errorInfo[0] : 'unknown';
        $driverCode = isset($errorInfo[1]) && is_scalar($errorInfo[1]) ? (string) $errorInfo[1] : 'unknown';

        return sprintf('%s [SQLSTATE %s] [driver code %s]', $this->exceptionClass($throwable), $sqlState, $driverCode);
    }

    /**
     * A privacy switch that defaults to on. Read as a boolean like `sync`, so
     * any value but `true`, `on`, `yes` or `1` turns it off: a typo withholds
     * rather than sends.
     */
    private function switchedOn(string $key): bool
    {
        return filter_var($this->config->get('error-tracker.' . $key, true), FILTER_VALIDATE_BOOL);
    }

    /**
     * Read a string config value, narrowing the repository's mixed return.
     * Non-scalar / null values collapse to an empty string.
     */
    private function configString(string $key): string
    {
        $value = $this->config->get('error-tracker.' . $key);

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Read a float config value, narrowing the repository's mixed return.
     * Non-numeric / null values fall back to the supplied default.
     *
     * The coerced value is floored to positive-or-default (H-3): `is_numeric`
     * accepts `'0'` and negatives, but a non-positive Guzzle timeout means
     * "wait forever" — a hung kendo host would then block the caller in sync
     * mode, breaking the swallow-on-failure / never-block invariant. A
     * non-positive numeric therefore falls back to the supplied default.
     *
     * The value is also capped at TIMEOUT_CEILING seconds: a value given in
     * milliseconds (`5000`) would otherwise hold a sync-mode request for over
     * an hour. A value above the ceiling falls back to the default too.
     */
    private function configFloat(string $key, float $default): float
    {
        $value = $this->config->get('error-tracker.' . $key);

        if (!is_numeric($value)) {
            return $default;
        }

        $coerced = (float) $value;

        return $coerced > 0.0 && $coerced <= self::TIMEOUT_CEILING ? $coerced : $default;
    }
}
