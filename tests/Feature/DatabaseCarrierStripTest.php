<?php

declare(strict_types = 1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Illuminate\View\ViewException;
use ScriptDevelopment\KendoErrorTracker\ErrorTracker;

beforeEach(function(): void {
    config()->set('error-tracker.kendo_url', 'https://kendo.test');
    config()->set('error-tracker.project', '7');
    config()->set('error-tracker.token', 'secret-token');
    config()->set('error-tracker.sync', true);
});

function duplicateEntry(): PDOException
{
    $exception = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Jan de Vries' for key 'PRIMARY'");
    $exception->errorInfo = ['23000', 1_062, "Duplicate entry 'Jan de Vries' for key 'PRIMARY'"];

    return $exception;
}

it('strips the SQL and bound values from a QueryException, keeping only the fingerprint', function(): void {
    // The emmie annexation gap (KD-0887 comment): a QueryException message
    // embeds the failing SQL WITH bound parameter values interpolated in, so
    // free-text care data (a client name) reaches the message string. That is
    // not a regex-able secret shape, so the Scrubber cannot catch it — the
    // carrier-strip must replace the whole message before the Scrubber runs.
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    $throwable = null;

    try {
        DB::insert('insert into missing_table (name) values (?)', ['Jan de Vries']);
    } catch (QueryException $exception) {
        $throwable = $exception;
    }

    expect($throwable)->toBeInstanceOf(QueryException::class);

    // Guard against a false-green: the care-data value and the SQL must be
    // present in the RAW message before the carrier-strip runs.
    expect($throwable->getMessage())
        ->toContain('Jan de Vries')
        ->toContain('missing_table');

    app(ErrorTracker::class)->report($throwable);

    Http::assertSent(function($request) use ($throwable): bool {
        $body = $request->data();

        expect($body['exception_class'])->toBe($throwable::class);
        expect($body['message'])
            ->toContain($throwable::class)
            ->not->toContain('Jan de Vries')
            ->not->toContain('missing_table')
            ->not->toContain('insert into');

        return true;
    });
});

it('strips a raw PDOException message the same way, not only Laravel\'s QueryException', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    $throwable = new PDOException("Duplicate entry 'Jan de Vries' for key 'PRIMARY'");
    $throwable->errorInfo = ['23000', 1_062, "Duplicate entry 'Jan de Vries' for key 'PRIMARY'"];

    app(ErrorTracker::class)->report($throwable);

    Http::assertSent(function($request): bool {
        $body = $request->data();

        expect($body['message'])
            ->toBe(PDOException::class . ' [SQLSTATE 23000] [driver code 1062]')
            ->not->toContain('Jan de Vries');

        return true;
    });
});

it('falls back to "unknown" when a PDOException carries no errorInfo', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    app(ErrorTracker::class)->report(new PDOException('some pdo failure'));

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])
            ->toBe(PDOException::class . ' [SQLSTATE unknown] [driver code unknown]');

        return true;
    });
});

it('does not carrier-strip a non-database exception', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    app(ErrorTracker::class)->report(new RuntimeException('plain failure, not a database error'));

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])->toBe('plain failure, not a database error');

        return true;
    });
});

it('strips a query failure inside a Blade view, whose ViewException repeats the message', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    $throwable = null;

    try {
        View::file(__DIR__ . '/../Fixtures/failing-query.blade.php')->render();
    } catch (ViewException $exception) {
        $throwable = $exception;
    }

    expect($throwable?->getMessage())->toContain('Jan de Vries')->toContain('missing_table');

    app(ErrorTracker::class)->report($throwable);

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])->toBe(ViewException::class . ' [SQLSTATE HY000] [driver code 1]')
            ->and($request->body())->not->toContain('Jan de Vries')->not->toContain('missing_table');

        return true;
    });
});

it('strips an exception that repeats the text of a database cause', function(string $message, Throwable $cause): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    app(ErrorTracker::class)->report(new RuntimeException($message, 0, $cause));

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])->toBe(RuntimeException::class . ' [SQLSTATE 23000] [driver code 1062]')
            ->and($request->body())->not->toContain('Jan de');

        return true;
    });
})->with([
    'the whole message' => fn(): array => [duplicateEntry()->getMessage(), duplicateEntry()],
    'the message among its own words' => fn(): array => ['Import failed: ' . duplicateEntry()->getMessage() . ' (row 3)', duplicateEntry()],
    'the message cut short' => fn(): array => ['Import failed: ' . mb_substr(duplicateEntry()->getMessage(), 0, 80) . '...', duplicateEntry()],
    'the message cut after its first word' => fn(): array => ['Import failed: SQLSTATE[23000]: Integrity...', duplicateEntry()],
    'only the driver\'s text' => fn(): array => ['Import failed: ' . duplicateEntry()->errorInfo[2], duplicateEntry()],
    'a cause further down' => fn(): array => [duplicateEntry()->getMessage(), new LogicException('save failed', 0, duplicateEntry())],
]);

it('strips a message without a SQLSTATE that a database cause carries too', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    app(ErrorTracker::class)->report(new RuntimeException('Failed: no row for Jan de Vries', 0, new PDOException('no row for Jan de Vries')));

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])->toBe(RuntimeException::class . ' [SQLSTATE unknown] [driver code unknown]');

        return true;
    });
});

it('strips a cause that repeats the text of its own database cause', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    $cause = new LogicException(duplicateEntry()->getMessage(), 0, duplicateEntry());

    app(ErrorTracker::class)->report(new RuntimeException('Import failed', 0, $cause));

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])->toBe('Import failed')
            ->and($request->data()['previous_exceptions'][0]['message'])->toBe(LogicException::class . ' [SQLSTATE 23000] [driver code 1062]')
            ->and($request->body())->not->toContain('Jan de Vries');

        return true;
    });
});

it('keeps an exception\'s own message over a database cause', function(PDOException $cause): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    app(ErrorTracker::class)->report(new RuntimeException('Import failed at row 3', 0, $cause));

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])->toBe('Import failed at row 3');

        return true;
    });
})->with([
    'with a message' => fn(): PDOException => duplicateEntry(),
    'with no message' => fn(): PDOException => new PDOException,
    'with an empty driver text' => function(): PDOException {
        $cause = duplicateEntry();
        $cause->errorInfo = ['HY000', 1, ''];

        return $cause;
    },
]);

it('keeps a message that names a SQLSTATE without repeating its database cause', function(string $message, PDOException $cause): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    app(ErrorTracker::class)->report(new RuntimeException($message, 0, $cause));

    Http::assertSent(function($request) use ($message): bool {
        expect($request->data()['message'])->toBe($message);

        return true;
    });
})->with([
    'the cause\'s own' => fn(): array => ['Import failed at row 3 with SQLSTATE[23000]', duplicateEntry()],
    'the cause\'s own, before other words' => fn(): array => ['SQLSTATE[23000] at row 3', duplicateEntry()],
    'another one' => fn(): array => ['The other service answered SQLSTATE[HY000]', duplicateEntry()],
    'one its cause lacks' => fn(): array => ['The other service answered SQLSTATE[HY000]', new PDOException('connection refused')],
]);

it('finds a database cause below the causes it sends', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    $cause = duplicateEntry();

    for ($i = 0; $i < 50; $i++) {
        $cause = new LogicException('wrapper', 0, $cause);
    }

    app(ErrorTracker::class)->report(new RuntimeException(duplicateEntry()->getMessage(), 0, $cause));

    Http::assertSent(function($request): bool {
        expect($request->body())->not->toContain('Jan de Vries');

        return true;
    });
});

it('reports an exception whose causes form a circle', function(): void {
    Http::fake(['kendo.test/*' => Http::response('', 202)]);

    $root = new LogicException('root');
    $top = new RuntimeException('top', 0, new LogicException('middle', 0, $root));
    (new ReflectionProperty(Exception::class, 'previous'))->setValue($root, $top->getPrevious());

    app(ErrorTracker::class)->report($top);

    Http::assertSent(function($request): bool {
        expect($request->data()['message'])->toBe('top');

        return true;
    });
});
