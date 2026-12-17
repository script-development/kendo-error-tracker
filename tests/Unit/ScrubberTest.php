<?php

declare(strict_types = 1);

use ScriptDevelopment\KendoErrorTracker\Scrubber;

beforeEach(function(): void {
    $this->scrubber = new Scrubber;
});

it('redacts a JWT', function(): void {
    $jwt = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c';

    $out = $this->scrubber->scrub("token was {$jwt} and failed");

    expect($out)
        ->toContain('[REDACTED:jwt]')
        ->not->toContain($jwt);
});

it('redacts a Bearer token', function(): void {
    $out = $this->scrubber->scrub('Authorization: Bearer abc123DEF456ghi.jkl_mno-pqr=');

    expect($out)
        ->toContain('[REDACTED:bearer]')
        ->not->toContain('abc123DEF456ghi');
});

it('redacts a valid BSN', function(): void {
    // 111222333 passes the eleven-test checksum (a real BSN shape), unlike an
    // arbitrary 9-digit run.
    $out = $this->scrubber->scrub('citizen 111222333 reported');

    expect($out)
        ->toContain('[REDACTED:bsn]')
        ->not->toContain('111222333');
});

it('does not redact a 9-digit run that fails the eleven-test checksum', function(): void {
    // M-1: the KD-0885 fix over-redacted any 9+-digit run. 123456789 is
    // shaped like a BSN but fails the checksum, so it must now pass through
    // untouched — this is a legitimate order/invoice/timestamp-shaped ID.
    $clean = 'order 123456789 placed';

    expect($this->scrubber->scrub($clean))
        ->toBe($clean)
        ->not->toContain('[REDACTED:bsn]');
});

it('redacts a formatted BSN', function(string $formatted): void {
    // C-1: grouped forms with `.`, space, or `-` separators must redact.
    // 123.456.782 / 123 456 782 / 123-456-782 all pass the eleven-test checksum.
    $out = $this->scrubber->scrub("citizen {$formatted} reported");

    expect($out)
        ->toContain('[REDACTED:bsn]')
        ->not->toContain($formatted);
})->with([
    'dotted' => '123.456.782',
    'spaced' => '123 456 782',
    'dashed' => '123-456-782',
]);

it('does not redact a formatted 9-digit group that fails the checksum', function(): void {
    // M-1: the grouped form is validated too — a formatted-looking number that
    // fails the eleven-test (123.456.789) must not redact.
    $clean = 'ref 123.456.789 recorded';

    expect($this->scrubber->scrub($clean))
        ->toBe($clean)
        ->not->toContain('[REDACTED:bsn]');
});

it('redacts a valid BSN embedded in a longer numeric run', function(): void {
    // C-1: a real BSN hidden inside a longer digit string must not escape
    // because it borders other digits. 123456782 (valid) is embedded starting
    // at index 1 of the 10-digit run; the leading "9" is not part of the BSN
    // and is left untouched.
    $out = $this->scrubber->scrub('id 9123456782 here');

    expect($out)
        ->toBe('id 9[REDACTED:bsn] here')
        ->not->toContain('123456782');
});

it('does not redact a phone-number-shaped digit run with no valid BSN window', function(): void {
    // M-1: 0612345678 is a realistic Dutch mobile number. Neither of its two
    // possible 9-digit windows passes the eleven-test checksum, so — unlike
    // the KD-0885 bare-regex behavior — it must now pass through untouched.
    $clean = 'phone 0612345678 logged';

    expect($this->scrubber->scrub($clean))
        ->toBe($clean)
        ->not->toContain('[REDACTED:bsn]');
});

it('does not redact a 10-digit run containing no valid BSN window', function(): void {
    // M-1: neither 9-digit window of 1234567890 passes the eleven-test checksum.
    $clean = 'id 1234567890 here';

    expect($this->scrubber->scrub($clean))
        ->toBe($clean)
        ->not->toContain('[REDACTED:bsn]');
});

it('redacts an email address', function(): void {
    $out = $this->scrubber->scrub('contact jane.doe@example.com please');

    expect($out)
        ->toContain('[REDACTED:email]')
        ->not->toContain('jane.doe@example.com');
});

it('redacts an email with an IDN (unicode) domain', function(): void {
    // H-1: ASCII-only matching previously leaked unicode domains.
    $out = $this->scrubber->scrub('mail jan@müller.nl now');

    expect($out)
        ->toContain('[REDACTED:email]')
        ->not->toContain('jan@müller.nl');
});

it('redacts an email with a unicode local part', function(): void {
    // H-1: unicode local parts previously leaked.
    $out = $this->scrubber->scrub('from José@example.com today');

    expect($out)
        ->toContain('[REDACTED:email]')
        ->not->toContain('José@example.com');
});

it('redacts a database DSN password', function(): void {
    $out = $this->scrubber->scrub('connection failed: mysql://root:s3cr3tPass@127.0.0.1:3306/app');

    expect($out)
        ->toContain('mysql://root:[REDACTED:dsn-password]@')
        ->toContain('[REDACTED:ip]')
        ->not->toContain('s3cr3tPass');
});

it('redacts a DSN password regardless of scheme', function(): void {
    $out = $this->scrubber->scrub('redis://default:hunter2@cache.internal:6379/0');

    expect($out)
        ->toContain('redis://default:[REDACTED:dsn-password]@')
        ->not->toContain('hunter2');
});

it('redacts a DSN password when the username is empty', function(): void {
    $out = $this->scrubber->scrub('redis://:hunter2@localhost:6379/0');

    expect($out)
        ->toBe('redis://:[REDACTED:dsn-password]@localhost:6379/0')
        ->not->toContain('hunter2');
});

it('redacts a DSN password when the username is empty and the host is an IP', function(): void {
    $out = $this->scrubber->scrub('connection failed: redis://:hunter2@172.17.0.5:6379/0');

    expect($out)
        ->toContain('redis://:[REDACTED:dsn-password]@')
        ->toContain('[REDACTED:ip]')
        ->not->toContain('hunter2');
});

it('leaves a URL with an empty host and a port untouched when an @ follows the path', function(): void {
    $url = 'request to http://:8080/path?email=a@b.c failed';

    expect($this->scrubber->scrub($url))->toBe($url);
});

it('redacts the whole of a DSN password that carries an unencoded reserved character', function(string $input, string $expected): void {
    expect($this->scrubber->scrub($input))->toBe($expected);
})->with([
    'an @ in the password' => ['redis://:p@ssw0rd@cache:6379', 'redis://:[REDACTED:dsn-password]@cache:6379'],
    'two @ in the password' => ['redis://u:a@b@c@cache:6379', 'redis://u:[REDACTED:dsn-password]@cache:6379'],
    'a / in the password' => ['mysql://u:pa/ss@db/app', 'mysql://u:[REDACTED:dsn-password]@db/app'],
    'a # in the password' => ['mysql://u:pa#ss@db/app', 'mysql://u:[REDACTED:dsn-password]@db/app'],
    'a space in the password' => ['mysql://u:pa ss@db/app', 'mysql://u:[REDACTED:dsn-password]@db/app'],
    'a password that starts with digits' => ['mysql://u:123!x@db/app', 'mysql://u:[REDACTED:dsn-password]@db/app'],
]);

it('ends a DSN password at the @ that starts the host', function(string $input, string $expected): void {
    expect($this->scrubber->scrub($input))->toBe($expected);
})->with([
    'an @ later in the path' => ['mysql://u:pw@db/app/a@b', 'mysql://u:[REDACTED:dsn-password]@db/app/a@b'],
    'an email after a space' => ['mysql://u:pw@db failed for ops@x.nl', 'mysql://u:[REDACTED:dsn-password]@db failed for [REDACTED:email]'],
    'an email in the query' => ['mysql://u:pw@db/app?to=ops@x.nl', 'mysql://u:[REDACTED:dsn-password]@db/app?to=[REDACTED:email]'],
    'a host and path' => ['https://u:tok@github.com/org/repo.git', 'https://u:[REDACTED:dsn-password]@github.com/org/repo.git'],
]);

it('leaves a URL without a password untouched when an @ follows', function(string $input): void {
    expect($this->scrubber->scrub($input))->toBe($input);
})->with([
    'a port and an @ in the path' => ['see https://example.com:8443/@user/post'],
    'a port and an @ in the fragment' => ['see https://example.com:8443#@user'],
    'a port, a space and an @ later' => ['https://example.com:8443 is down, ask @ops'],
    'a port, a comma and an @ later' => ['https://example.com:8443, ask @ops'],
    'an @ in the path without a port' => ['see https://example.com/@user/post'],
    'a named port and an @ in the query' => ['see svc://cache:redis?owner=@ops'],
]);

it('redacts a Stripe-style live API key', function(): void {
    // Deliberately low-entropy placeholder (not a real key shape) so this
    // fixture doesn't trip secret-scanning push protection on the repo.
    $out = $this->scrubber->scrub('stripe call failed with key sk_live_FAKEFAKEFAKEFAKEFAKE01');

    expect($out)
        ->toContain('[REDACTED:api-key]')
        ->not->toContain('sk_live_FAKEFAKEFAKEFAKEFAKE01');
});

it('redacts an AWS access key id', function(): void {
    $out = $this->scrubber->scrub('credentials AKIAIOSFODNN7EXAMPLE rejected');

    expect($out)
        ->toContain('[REDACTED:api-key]')
        ->not->toContain('AKIAIOSFODNN7EXAMPLE');
});

it('redacts an IPv4 address', function(): void {
    $out = $this->scrubber->scrub('connection refused from 192.168.1.42');

    expect($out)
        ->toContain('[REDACTED:ip]')
        ->not->toContain('192.168.1.42');
});

it('does not redact an out-of-range octet as an IPv4 address', function(): void {
    $clean = 'value 999.999.999.999 is not an ip';

    expect($this->scrubber->scrub($clean))
        ->toBe($clean)
        ->not->toContain('[REDACTED:ip]');
});

it('redacts multiple patterns in one string', function(): void {
    $input = 'user alice@corp.nl bsn 456789017 token Bearer xyz789';

    $out = $this->scrubber->scrub($input);

    expect($out)
        ->toContain('[REDACTED:email]')
        ->toContain('[REDACTED:bsn]')
        ->toContain('[REDACTED:bearer]')
        ->not->toContain('alice@corp.nl')
        ->not->toContain('456789017')
        ->not->toContain('xyz789');
});

it('leaves non-matching strings unchanged', function(): void {
    $clean = 'Undefined array key "name" in App\Services\Foo at line 42';

    expect($this->scrubber->scrub($clean))->toBe($clean);
});

it('does not redact a digit run shorter than 9', function(): void {
    $out = $this->scrubber->scrub('order 12345678 placed');

    expect($out)
        ->toBe('order 12345678 placed')
        ->not->toContain('[REDACTED:bsn]');
});

it('documents the eyJ-header JWT scope boundary', function(): void {
    // H-2: JWT detection is intentionally scoped to the conventional `eyJ`
    // base64url header. A token without it is OUT of scope here (deferred), so
    // it is NOT redacted as a JWT. This test pins the documented boundary so a
    // future widening is a deliberate, test-visible change.
    $nonEyJ = 'abcdef.ghijkl.mnopqr';

    $out = $this->scrubber->scrub("token {$nonEyJ} present");

    expect($out)->not->toContain('[REDACTED:jwt]');
});

it('redacts bare reuse of a Bearer credential elsewhere in the string', function(): void {
    // H-2: the same credential appearing once prefixed with `Bearer` and again
    // unprefixed must be redacted in BOTH places.
    $out = $this->scrubber->scrub('Bearer abc123DEF456ghi789 then token=abc123DEF456ghi789 reused');

    expect($out)
        ->not->toContain('abc123DEF456ghi789')
        ->and(mb_substr_count($out, '[REDACTED:bearer]'))->toBe(2);
});

it('leaves other text intact when a short Bearer credential recurs in it', function(string $input, string $expected): void {
    expect($this->scrubber->scrub($input))->toBe($expected);
})->with([
    'null' => ['Bearer null; the user is null', '[REDACTED:bearer]; the user is null'],
    'test' => [
        'Bearer test in App\Tests\TestCase->testThing() at latest',
        '[REDACTED:bearer] in App\Tests\TestCase->testThing() at latest',
    ],
    'one character' => ['Bearer a and a marker', '[REDACTED:bearer] and a marker'],
    'fifteen characters' => ['Bearer abcdefghijklmno then abcdefghijklmno', '[REDACTED:bearer] then abcdefghijklmno'],
]);

it('redacts bare reuse of a Bearer credential from sixteen characters', function(): void {
    expect($this->scrubber->scrub('Bearer abcdefghijklmnop then abcdefghijklmnop'))
        ->toBe('[REDACTED:bearer] then [REDACTED:bearer]');
});

it('does not consume a URL path after a stray Bearer keyword', function(): void {
    // M-4: dropping `/` from the credential class and bounding whitespace keeps
    // `Bearer ` in front of a path from eating the path.
    $out = $this->scrubber->scrub('Bearer /api/v1/users/123 next');

    expect($out)
        ->toBe('Bearer /api/v1/users/123 next')
        ->not->toContain('[REDACTED:bearer]');
});

it('does not let a Bearer match span a newline', function(): void {
    // M-4: bounded horizontal whitespace ([ \t]+) must not cross a line break.
    $input = "header Bearer\nnot-a-token here";

    $out = $this->scrubber->scrub($input);

    expect($out)
        ->toBe($input)
        ->not->toContain('[REDACTED:bearer]');
});

it('redacts the whole of a Bearer credential that carries a pipe or a slash', function(string $input, string $expected): void {
    expect($this->scrubber->scrub($input))->toBe($expected);
})->with([
    'a Sanctum id|secret token' => [
        'Authorization: Bearer 12|FAKEfakeFAKEfakeFAKEfakeFAKEfakeFAKEfake rejected',
        'Authorization: [REDACTED:bearer] rejected',
    ],
    'a slash inside the credential' => ['Bearer abc/DEF123ghi+jkl= rejected', '[REDACTED:bearer] rejected'],
]);

it('documents that a Bearer keyword in front of a relative path redacts the path', function(): void {
    // Boundary: the credential may not start with `/` (an absolute path after
    // a stray Bearer stays intact), but a relative path reads as a credential.
    expect($this->scrubber->scrub('route Bearer users/123/edit failed'))->toBe('route [REDACTED:bearer] failed');
});

it('redacts a credential in a query string or a key=value pair', function(string $input, string $expected): void {
    expect($this->scrubber->scrub($input))->toBe($expected);
})->with([
    'a query-string auth key' => [
        'cURL error 28: Operation timed out for https://api.pro6pp.nl/v2/autocomplete/nl?authKey=FAKEfakeFAKEfake&postalCode=1234AB',
        'cURL error 28: Operation timed out for https://api.pro6pp.nl/v2/autocomplete/nl?authKey=[REDACTED:secret]&postalCode=1234AB',
    ],
    'a bare key parameter' => [
        'GET https://maps.example.com/geocode?address=Dam&key=AIzaFAKEfakeFAKEfake failed',
        'GET https://maps.example.com/geocode?address=Dam&key=[REDACTED:secret] failed',
    ],
    'password=' => ['login failed with password=hunter2 for the job', 'login failed with password=[REDACTED:secret] for the job'],
    'api_key=' => ['https://x.test/v1?api_key=FAKE123&page=2', 'https://x.test/v1?api_key=[REDACTED:secret]&page=2'],
    'an underscore-prefixed password' => ['DB_PASSWORD=s3cr3t not accepted', 'DB_PASSWORD=[REDACTED:secret] not accepted'],
    'an OAuth token and signature' => [
        '?oauth_token=FAKEtok&oauth_signature=FAKEsig',
        '?oauth_token=[REDACTED:secret]&oauth_signature=[REDACTED:secret]',
    ],
    'an id token' => ['id_token=FAKEidtoken', 'id_token=[REDACTED:secret]'],
    'an x api key' => ['x_api_key=FAKExkey', 'x_api_key=[REDACTED:secret]'],
    'a private key' => ['private_key=FAKEpk', 'private_key=[REDACTED:secret]'],
    'a prefixed secret' => ['stripe_secret=FAKEss', 'stripe_secret=[REDACTED:secret]'],
    'any case' => ['?ApiKey=FAKE1&Token=FAKE2', '?ApiKey=[REDACTED:secret]&Token=[REDACTED:secret]'],
]);

it('leaves key= prose and other parameters intact', function(string $input): void {
    expect($this->scrubber->scrub($input))->toBe($input);
})->with([
    'a foreign key' => ['Cannot add or update a child row: a foreign key=fk_orders_user fails'],
    'a duplicate entry' => ["Duplicate entry '42' for key=PRIMARY"],
    'a route key' => ['No query results for route key=slug'],
    'a Redis key' => ['WRONGTYPE Operation against Redis key=queues:default'],
    'an undefined array key' => ['Undefined array key=name in Foo.php'],
    'a cache key' => ['cache-key=users.42 missing'],
    'a lookup key' => ['lookup-key=postcode failed'],
    'an ordinary query string' => ['GET https://x.test/search?q=amsterdam&page=2&sort=name failed'],
    'a token count' => ['max_tokens=4096 exceeded'],
]);

it('does not re-redact a value another pattern already redacted', function(): void {
    expect($this->scrubber->scrub('token=[REDACTED:bearer] then password=[REDACTED:dsn-password]'))
        ->toBe('token=[REDACTED:bearer] then password=[REDACTED:dsn-password]');
});

it('documents that punctuation after a key=value credential is redacted with it', function(): void {
    // Boundary: the value runs to the next `&`, whitespace, `#` or quote, so a
    // password holding `,`, `)` or `;` is redacted whole, and punctuation that
    // follows it in prose goes too.
    expect($this->scrubber->scrub('(token=abc) failed, password=x;y retry'))
        ->toBe('(token=[REDACTED:secret] failed, password=[REDACTED:secret] retry');
});

it('scrubs a long run of name characters before an = in linear time', function(string $character): void {
    // KD-2384: the key name could start after every `_`, `.` or `-` of a run,
    // so each one rescanned the rest of the run: 40,000 underscores took seconds.
    $run = str_repeat($character, 100_000);

    $started = hrtime(true);
    $scrubbed = $this->scrubber->scrub($run . '=value and ' . $run . 'password=hunter2');
    $elapsedMs = (hrtime(true) - $started) / 1_000_000;

    expect($scrubbed)->toBe($run . '=value and ' . $run . 'password=[REDACTED:secret]')
        ->and($elapsedMs)->toBeLessThan(500);
})->with(['an underscore' => '_', 'a dot' => '.', 'a hyphen' => '-']);

it('redacts a credential whose name starts inside a run of separators', function(): void {
    expect($this->scrubber->scrub('x __-.db_password=s3cr3t and ..token=abc'))
        ->toBe('x __-.db_password=[REDACTED:secret] and ..token=[REDACTED:secret]');
});

it('withholds the whole value when a pattern fails on it', function(): void {
    // KD-2384: a failing pattern made preg_replace() return null, which a cast
    // turned into an empty message. A lowered backtrack limit makes it fail
    // the way a megabyte-long run does.
    $limit = \ini_get('pcre.backtrack_limit');
    $jit = \ini_get('pcre.jit');
    ini_set('pcre.backtrack_limit', '10');
    ini_set('pcre.jit', '0');

    try {
        $scrubbed = $this->scrubber->scrub(str_repeat('a', 1_000) . 'password=hunter2');
    } finally {
        ini_set('pcre.backtrack_limit', (string) $limit);
        ini_set('pcre.jit', (string) $jit);
    }

    expect($scrubbed)->toBe('[REDACTED:unscrubbable]');
});
