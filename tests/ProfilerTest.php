<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Dev\Profiler;
use Lyn\Http\Request;
use Lyn\Http\Response;

/**
 * What the profiler keeps of a request: its file, and Studio's page, never get a password, token or key, whatever
 * shape the request, the answer or an error message has.
 */
final class ProfilerTest
{
    /** @var list<string> a test each */
    public const CASES = [
        'argumentsByPosition', 'bodiesThatDontParse', 'formsAndPages', 'secretsInUrlsHeadersAndErrors', 'answersThatAreNotJson',
        'whatIsNotSecretStays', 'entriesAndTheFile', 'columnsOfPlaceholders', 'valuesOfQueries',
    ];

    private const SECRET = 'hunter2-Zoë "x"';

    private string $dir = '';
    private Profiler $profiler;

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_prof_' . bin2hex(random_bytes(5));
        $this->profiler = new Profiler($this->dir);
        Auth::reset();
        Session::reset();
        try {
            $this->$name();
        } finally {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /**
     * Records a request and gives its entry back, after checking that no form of the secret is in the file.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function record(
        string $body = '',
        array $headers = [],
        string $uri = '/save',
        ?Response $response = null,
        ?string $error = null,
        array $queries = [],
        ?array $route = null,
        string $secret = self::SECRET,
    ): array {
        $this->profiler->clear();
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $request = new Request('POST', $uri, $query, $headers, $body, [], '127.0.0.1');
        $this->profiler->recordRequest($request, $response, 1.0, $queries, $route, $error);
        $file = (string) file_get_contents($this->dir . '/studio-profiler.json');
        $entry = $this->profiler->entries()[0];
        foreach ([$secret, substr($secret, 0, 7), rawurlencode($secret), urlencode($secret), trim((string) json_encode($secret), '"')] as $form) {
            Assert::notContains($form, $file, "{$uri} {$body}: the secret is in the profiler's file");
            Assert::notContains($form, print_r($entry, true), "{$uri} {$body}: the secret is in the entry");
        }
        return $entry;
    }

    private function argumentsByPosition(): void
    {
        $fn = 'Pf' . bin2hex(random_bytes(4)) . '_sign_in';
        eval("function {$fn}(string \$email, string \$password, array \$more = [], mixed ...\$tokens): void {}");
        $entry = $this->record((string) json_encode(['fn' => $fn, 'args' => ['a@example.com', self::SECRET, ['apiKey' => self::SECRET, 'city' => 'Oslo'], self::SECRET, self::SECRET]]), ['content-type' => 'application/json']);
        $mask = '••••••••';
        Assert::same(['a@example.com', $mask, ['apiKey' => $mask, 'city' => 'Oslo'], $mask, $mask], $entry['params']['rpc']['args']);
        // A batch, and a function that isn't loaded: which argument is the password isn't known
        $entry = $this->record((string) json_encode(['batch' => [['fn' => $fn, 'args' => ['a', self::SECRET]], ['fn' => 'App\none', 'args' => [self::SECRET, 7]]]]), ['content-type' => 'application/json']);
        Assert::same([['a', $mask], [$mask, 7]], array_column($entry['params']['rpc']['batch'], 'args'));
        // The same value where SQL binds it, and in an error
        $entry = $this->record(
            (string) json_encode(['fn' => $fn, 'args' => ['a', self::SECRET]]),
            ['content-type' => 'application/json'],
            error: 'PDOException: no account a with ' . self::SECRET,
            queries: [['connection' => 'default', 'sql' => "SELECT * FROM u WHERE x = ? /* " . self::SECRET . ' */', 'bindings' => [self::SECRET], 'durationMs' => 0.1, 'rows' => 0, 'time' => 0.0]],
        );
        Assert::same(["PDOException: no account a with {$mask}", [$mask], "SELECT * FROM u WHERE x = ? /* {$mask} */"], [$entry['error'], $entry['queries'][0]['bindings'], $entry['queries'][0]['sql']]);
    }

    private function bodiesThatDontParse(): void
    {
        $json = (string) json_encode(self::SECRET);
        foreach ([
            '{"email":"a@example.com","password":' . $json . '',
            '{"email":"a@example.com","password":' . substr($json, 0, -2),
            '{"email":"a@example.com","password" : ' . $json . ',}',
            '{"email":"a@example.com","user":{"api-key":' . $json . ',"x":',
            '{"email":"a@example.com","tokens":["one",' . $json . ',"two"],"x":',
            '{"email":"a@example.com","token":{"value":' . $json . '},"x":',
            '{"email":"a@example.com","fn":"App\\\\sign_in","args":["me",' . $json . ']',
            '{"email":"a@example.com","deep":' . str_repeat('[', 600) . '{"secret":' . $json . '}' . str_repeat(']', 600) . '}',
        ] as $body) {
            foreach (['application/json', 'text/plain', ''] as $type) {
                $entry = $this->record($body, ['content-type' => $type]);
                Assert::contains('a@example.com', $entry['params']['body'], 'the rest is there to see');
                Assert::same(null, $entry['params']['rpc']);
            }
        }
        // Cut off by the profiler itself, inside the secret and just after it
        foreach ([4080, 4090, 4096, 5000] as $at) {
            $entry = $this->record('{"note":"' . str_repeat('n', $at - 26) . '","password":' . $json, ['content-type' => 'application/json']);
            Assert::same(true, strlen($entry['params']['body']) < 4300);
        }
        // Bytes that aren't text
        $entry = $this->record("\xFF\xFE\x00 password=" . self::SECRET, ['content-type' => 'application/octet-stream'], secret: 'hunter2-Zo');
        Assert::same(true, is_string($entry['params']['body']));
    }

    private function formsAndPages(): void
    {
        $entry = $this->record('email=a%40example.com&user%5Bpassword%5D=' . urlencode(self::SECRET), ['content-type' => 'application/x-www-form-urlencoded']);
        Assert::same(['email' => 'a@example.com', 'user' => ['password' => '••••••••']], $entry['params']['body']);
        $entry = $this->record('email=a&api_key=' . urlencode(self::SECRET) . '&page=2');
        Assert::same('email=a&api_key=••••••••&page=2', $entry['params']['body'], 'a form that doesn\'t say it is one');
        $entry = $this->record('next=' . rawurlencode('/reset?token=' . self::SECRET) . '&page=/list?q=x', ['content-type' => 'application/x-www-form-urlencoded']);
        Assert::notContains(self::SECRET, (string) json_encode($entry), 'an address in a form, with a secret of its own');
        Assert::contains('q=x', (string) json_encode($entry, JSON_UNESCAPED_SLASHES));
        $entry = $this->record("--b\r\nContent-Disposition: form-data; name=\"email\"\r\n\r\na@example.com\r\n--b\r\nContent-Disposition: form-data; name=\"password\"\r\nContent-Type: text/plain\r\n\r\n" . self::SECRET . "\r\n--b--\r\n", ['content-type' => 'multipart/form-data; boundary=b']);
        Assert::contains("a@example.com\r\n--b", $entry['params']['body']);
        Assert::contains("••••••••\r\n--b--", $entry['params']['body']);
    }

    private function secretsInUrlsHeadersAndErrors(): void
    {
        $url = '/reset?token=' . rawurlencode(self::SECRET) . '&page=2';
        $entry = $this->record(uri: $url, headers: ['referer' => 'http://localhost' . $url, 'x-api-key' => self::SECRET, 'x-session-token' => self::SECRET, 'cookie' => 'a=' . self::SECRET, 'accept' => 'text/html;q=0.9'],
            response: new Response(302, ['Location' => '/next?access_token=' . rawurlencode(self::SECRET), 'Set-Cookie' => self::SECRET], ''), error: 'No reset for ' . self::SECRET);
        Assert::same(['/reset?token=••••••••&page=2', ['token' => '••••••••', 'page' => '2'], 'http://localhost/reset?token=••••••••&page=2', 'text/html;q=0.9', '/next?access_token=••••••••', 'No reset for ••••••••'],
            [$entry['uri'], $entry['params']['query'], $entry['headers']['referer'], $entry['headers']['accept'], $entry['response']['headers']['Location'], $entry['error']]);
        // A secret that is part of the path
        $entry = $this->record(uri: '/invite/' . rawurlencode(self::SECRET), route: ['pattern' => '/invite/{token}', 'params' => ['token' => self::SECRET]]);
        Assert::same(['/invite/••••••••', '/invite/••••••••', ['token' => '••••••••'], ['token' => '••••••••']], [$entry['uri'], $entry['path'], $entry['params']['route'], $entry['route']['params']]);
    }

    private function answersThatAreNotJson(): void
    {
        $json = (string) json_encode(['token' => self::SECRET, 'ok' => true]);
        Assert::same(['token' => '••••••••', 'ok' => true], $this->record(response: new Response(200, ['Content-Type' => 'text/plain'], $json))['response']['preview'], 'JSON under another type');
        $entry = $this->record(response: new Response(200, ['Content-Type' => 'application/json'], substr($json, 0, -8)));
        Assert::contains('"token":••••••••', $entry['response']['preview'], 'cut-off JSON');
        $entry = $this->record(response: new Response(200, ['Content-Type' => 'text/html'], '<form><input type="hidden" name="csrf_token" value="' . htmlspecialchars(self::SECRET) . '"><meta name="api-key" content="' . htmlspecialchars(self::SECRET) . '"><b>Hi</b>'));
        Assert::contains('name="csrf_token" value="••••••••"', $entry['response']['preview']);
        Assert::contains('<b>Hi</b>', $entry['response']['preview']);
        // Tokens and password hashes wherever they are
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl';
        Assert::same('key: •••••••• done', $this->record(response: new Response(200, [], "key: {$jwt} done"), secret: $jwt)['response']['preview']);
        $hash = password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]);
        Assert::same('x;••••••••;y', str_replace(' ', ';', $this->record(response: new Response(200, [], "x {$hash} y"), secret: $hash)['response']['preview']));
        // What the request sent as a secret, repeated in the answer
        $entry = $this->record('{"password":' . json_encode(self::SECRET) . '}', ['content-type' => 'application/json'], response: new Response(200, ['Content-Type' => 'text/plain'], str_repeat('.', 505) . self::SECRET));
        Assert::same(str_repeat('.', 505) . '••…', $entry['response']['preview'], 'cut between two characters');
        Assert::same(null, $this->record(response: new Response(204, [], ''))['response']['preview']);
    }

    private function whatIsNotSecretStays(): void
    {
        $entry = $this->record('{"className":"Card","page":7,"pwd":1,"note":"a password is needed","ssn":"123-45-6789"}', ['content-type' => 'application/json'], uri: '/a?className=x&n=1', response: new Response(200, ['Content-Type' => 'text/plain'], '1 + 1'),
            queries: [['connection' => 'default', 'sql' => 'SELECT 1 WHERE n = ?', 'bindings' => [1], 'durationMs' => 0.1, 'rows' => 0, 'time' => 0.0]]);
        Assert::same(['className' => 'Card', 'page' => 7, 'pwd' => '••••••••', 'note' => 'a password is needed', 'ssn' => '••••••••'], $entry['params']['body']);
        Assert::same(['/a?className=x&n=1', '1 + 1', [1]], [$entry['uri'], $entry['response']['preview'], $entry['queries'][0]['bindings']], 'a short secret isn\'t looked for everywhere');
        Assert::same("note: a = b\nplain text ☕", $this->record("note: a = b\nplain text ☕")['params']['body']);
    }

    private function entriesAndTheFile(): void
    {
        for ($i = 0; $i < 85; $i++) {
            $this->profiler->recordRequest(new Request('GET', "/p{$i}", [], [], '', [], '127.0.0.1'), new Response(200, [], 'x'), 1.0);
        }
        Assert::same([80, '/p84'], [count($this->profiler->entries()), $this->profiler->entries()[0]['uri']], 'the last 80');
        Assert::same('0600', substr(sprintf('%o', fileperms($this->dir . '/studio-profiler.json')), -4));
        file_put_contents($this->dir . '/studio-profiler.json', '{"cut off');
        Assert::same([], $this->profiler->entries());
        file_put_contents($this->dir . '/studio-profiler.json', '');
        Assert::same([], $this->profiler->entries());
        $this->profiler->recordRequest(new Request('GET', '/again', [], [], '', [], '127.0.0.1'), null, 1.0);
        Assert::same(['/again', 500], [$this->profiler->entries()[0]['uri'], $this->profiler->entries()[0]['status']]);

        // The compiler's times: none yet, some, and a file that was cut off
        Assert::same(null, $this->profiler->lastCompile());
        $this->profiler->recordCompile(1.234, 2, 3);
        Assert::same([1.23, 2, 3], array_slice(array_values($this->profiler->lastCompile() ?? []), 0, 3));
        foreach (['', '{"durat', '7'] as $broken) {
            file_put_contents($this->dir . '/studio-compile.json', $broken);
            Assert::same(null, $this->profiler->lastCompile(), "'{$broken}'");
        }

        // Where nothing can be written, requests still work: they just aren't recorded
        $file = $this->dir . '/a-file';
        file_put_contents($file, 'x');
        $nowhere = new Profiler($file);
        $nowhere->recordRequest(new Request('GET', '/lost', [], [], '', [], '127.0.0.1'), null, 1.0);
        $nowhere->recordCompile(1.0, 1, 1);
        Assert::same([[], null, 'x'], [$nowhere->entries(), $nowhere->lastCompile(), file_get_contents($file)]);
    }

    /** Which column each placeholder belongs to ('?' where the statement doesn't tell). */
    private function columnsOfPlaceholders(): void
    {
        $cases = [
            // A row's values are counted, not its placeholders
            ['INSERT INTO t (a, secret, b) VALUES (1, ?, ?)', 'secret b'],
            ["INSERT INTO t (a, secret, b) VALUES ('x, (?', ?, NULL), (?, 'it''s', ?)", 'secret a b'],
            ['INSERT INTO t (a, secret, b) VALUES (COALESCE(?, 1, 2), LOWER(?), ?)', 'a secret b'],
            ['INSERT INTO t (a, b, secret) VALUES (?, -1.5e3, ?),(?,?,?)', 'a secret a b secret'],
            ['INSERT INTO t (a, secret) VALUES (/* , ? */ 1, -- , ?' . "\n" . ' ?)', 'secret'],
            ['INSERT INTO t (a, tags, secret) VALUES (1, ARRAY[?, ?], ?)', 'tags tags secret'],
            ['INSERT INTO t (a, secret) VALUES (CASE WHEN ? THEN 1 ELSE 2 END, ?)', 'a secret'],
            ['INSERT INTO t (a, owner) VALUES (?, (SELECT id FROM u WHERE token = ?))', 'a owner+token'],
            // Names in quotes, with a schema, with signs in them
            ['INSERT INTO "my db"."my (t)" ("a, b", "secret"" (x)") VALUES (1, ?)', 'secret" (x)'],
            ['INSERT INTO `s`.`t` (`a`, `VALUES`, `secret`) VALUES (1, 2, ?)', 'secret'],
            ['INSERT INTO [dbo].[my t] ([a], [secret (x)]) OUTPUT inserted.id VALUES (1, ?)', 'secret (x)'],
            ["insert\n into\tt(a,secret)values(1,?)", 'secret'],
            ['INSERT INTO t ("ключ", пароль) VALUES (1, ?)', 'пароль'],
            // Every way to begin and to go on
            ['INSERT OR REPLACE INTO t (a, secret) VALUES (1, ?)', 'secret'],
            ['INSERT IGNORE INTO t (a, secret) VALUE (1, ?)', 'secret'],
            ['REPLACE INTO t (a, secret) VALUES (1, ?)', 'secret'],
            ['INSERT INTO t AS x (a, secret) OVERRIDING SYSTEM VALUE VALUES (1, ?)', 'secret'],
            ['INSERT INTO t (a, secret) VALUES (1, ?) ON CONFLICT (a) DO UPDATE SET b = ?, secret = excluded.secret, c = ? RETURNING id', 'secret b c'],
            ['INSERT INTO t (a, secret) VALUES (1, ?) ON DUPLICATE KEY UPDATE a = VALUES(a), secret = ?, b = ?', 'secret secret b'],
            ['INSERT INTO t SET a = ?, secret = ?', 'a secret'],
            ['INSERT INTO t (a, secret, b) SELECT 1, ?, ? FROM u WHERE id = ? UNION ALL SELECT ?, ?, 3', 'secret b id a secret'],
            ['INSERT INTO t (a, secret) (SELECT 1, ? FROM u WHERE id = ?)', 'secret id'],
            ['WITH u AS (SELECT id FROM v WHERE n = ?) INSERT INTO t (a, secret) SELECT id, ? FROM u', 'n secret'],
            ['INSERT INTO t (a, secret) WITH u AS (SELECT 1 WHERE n = ?) SELECT 1, ? FROM u', 'n secret'],
            ['INSERT INTO a (x, y) VALUES (?, ?); UPDATE b SET z = ?', 'x y z'],
            ['INSERT INTO t DEFAULT VALUES', ''],
            // The columns aren't told
            ['INSERT INTO t VALUES (1, ?, ?)', '? ?'],
            ['INSERT INTO t SELECT ?, ? FROM u WHERE id = ?', '? ? id'],
            ['INSERT INTO t (a) VALUES (?, ?)', 'a ?'],
            ['INSERT INTO t', ''],
            ['INSERT', ''],
            // Values that aren't an INSERT's
            ['MERGE INTO t USING (SELECT ? AS [a], ? AS [secret]) AS [s] ON (t.a = s.a) WHEN NOT MATCHED THEN INSERT ([a], [secret]) VALUES ([s].[a], ?);', 'a secret secret'],
            ['MERGE INTO t USING (VALUES (1, ?, ?), (?, ?, ?)) AS s (a, secret, b) ON t.a = s.a', 'secret b a secret b'],
            ['SELECT * FROM (VALUES (?, ?)) v', '? ?'],
            ['SELECT * FROM (VALUES ROW(?, 1), ROW(2, ?)) AS v (a, secret)', 'a+? secret+?'],
            // Comparisons
            ['SELECT * FROM t WHERE a = 1 AND "t"."secret" = ? OR b <> ? LIMIT ? OFFSET ?', 'secret b  '],
            ['SELECT * FROM t WHERE secret IN (?, ?) AND b NOT IN (?) AND c NOT LIKE ? AND ? < d', 'secret secret b c d'],
            ['SELECT * FROM t WHERE secret BETWEEN ? AND ? AND ? = b', 'secret secret b'],
            ['UPDATE t SET a = a + ?, secret = COALESCE(?, secret), b = CASE WHEN c = ? THEN ? ELSE b END WHERE LOWER(d) = ?', 'a secret b+c b d'],
            ['UPDATE t SET a = REPLACE(a, ?, ?), b = INSERT(b, 1, 2, ?), secret = ?', 'a a b secret'],
            ['SELECT * FROM t WHERE LOWER(?) = secret', 'secret'],
            ['SELECT * FROM t WHERE CAST(? AS TEXT) = secret', 'secret+TEXT'],
            ['SELECT ?, secret FROM t WHERE x->>\'a\' = ? AND data ?? \'k\' AND e = ?', ' x e'],
            // Texts and comments with question marks in them
            ["SELECT '?', \"a?\", `b?` FROM t WHERE a = \$\$ ? \$\$ AND b = \$x\$ ? \$\$ \$x\$ AND c = ? /* ? */ -- ?", 'c'],
            // All columns of the expression, on both sides
            ['SELECT * FROM t WHERE (secret, a) = (?, ?) AND b = ?', 'secret+a secret+a b'],
            ['SELECT * FROM t WHERE (a, secret) IN ((?, ?), (?, ?))', 'a+secret a+secret a+secret a+secret'],
            ['UPDATE t SET (secret, a) = ROW(?, ?), b = ?', 'secret+a secret+a b'],
            ["SELECT * FROM t WHERE COALESCE(secret, '') = ? AND ? = COALESCE(b, secret, 'x')", 'secret b+secret'],
            ['SELECT * FROM t WHERE ? = LOWER(t.secret) OR ? = b', 'secret b'],
            ['SELECT * FROM t WHERE secret || a = ? AND ? IN (b, secret)', 'secret+a b+secret'],
            ['SELECT * FROM t WHERE (a = ? OR secret = ?) AND NOT (secret = 1 AND a = 2) AND b = ?', 'a secret b'],
            ['SELECT * FROM t WHERE secret IS NOT DISTINCT FROM ? AND SUBSTRING(secret FROM ? FOR 2) = b', 'secret b+secret'],
            ['SELECT * FROM t WHERE ? = (SELECT secret FROM u WHERE id = ? LIMIT 1) AND a = ?::text', 'secret id a'],
            ['SELECT ARRAY[?], b FROM t WHERE secret && ARRAY[?] AND ARRAY[?, 1] = a AND secret = ANY(ARRAY[?])', ' secret a secret'],
            ['UPDATE t SET a = ARRAY[?], secret = ARRAY[b, ?]', 'a secret+b'],
            ['SELECT * FROM t WHERE CASE secret WHEN ? THEN 1 WHEN ? THEN ? ELSE ? END = b', 'b+secret b+secret b b'],
            ['SELECT * FROM t WHERE CASE ? WHEN 1 THEN 2 WHEN secret THEN a END = b', 'b+secret'],
            ['SELECT CASE WHEN secret = ? AND c = ? THEN b WHEN c = ? THEN ? END, CASE a WHEN 1 THEN 2 WHEN ? END FROM t', 'secret c c  a'],
            ['SELECT 1 WHERE ' . implode(' || ', array_map(static fn (int $i): string => "c{$i}", range(1, 60))) . ' = ?', implode('+', array_map(static fn (int $i): string => "c{$i}", range(1, 50))) . '+?'],
            // Every SELECT that an INSERT stores
            ['INSERT INTO t (a, secret) SELECT ?, ? UNION SELECT ?, ? INTERSECT SELECT ?, ?', 'a secret a secret a secret'],
            ['INSERT INTO t (a, secret) (SELECT ?, ?) UNION ALL ((SELECT ?, ?)) ORDER BY 1 LIMIT ?', 'a secret a secret '],
            ['INSERT INTO t (a, secret) SELECT u.*, ? FROM u', '?'],
            ['INSERT INTO t (a, secret) SELECT 1, 2 * ? FROM u ON CONFLICT (a) DO UPDATE SET b = ?', 'secret b'],
            ['INSERT INTO t (a, secret) (VALUES (?, ?))', 'a secret'],
            // A table made on the spot: where its values go isn't followed
            ['INSERT INTO t (a, secret) WITH u AS (SELECT ? AS x, ? AS y WHERE n = ?), v AS (SELECT 1) SELECT x, ? FROM u', '?+x ?+y n secret'],
            ['INSERT INTO t (a, secret) WITH u (x, secret) AS (VALUES (?, 1)) VALUES (?, ?)', 'x+secret+? a secret'],
            ['UPDATE t SET secret = v.x FROM (SELECT ? AS x FROM w WHERE n = ?) v WHERE t.id = ?', '?+x n id'],
            ['SELECT COUNT(*) FROM (SELECT * FROM t WHERE a = ? AND secret = ?) AS s JOIN unnest(?) AS token ON b = ?', 'a secret token+? b'],
            ['WITH secrets AS (INSERT INTO t (a, secret) VALUES (?, ?) RETURNING id), d AS (UPDATE t SET a = ?, secret = ? WHERE b = ?) SELECT 1', 'a secret a secret b'],
            ['MERGE INTO t USING (SELECT 1 AS b, ?) AS s ON (t.a = s.a) WHEN MATCHED THEN UPDATE SET c = ?', '? c'],
            // The key of a secret in JSON, and a function that says what it takes
            ["SELECT * FROM t WHERE data->>'secret' = ? AND data->>'a' = ? AND b = 'secret'", "data+'secret' data"],
            ["UPDATE t SET data = json_set(data, '$.secret', ?), b = ? WHERE kind = 'secret' AND c = ?", "data+'$.secret' b c"],
            ['SELECT set_secret(?, ?), LOWER(?)', 'set_secret set_secret '],
            ["SELECT '" . str_repeat('secret', 40) . "' || ?", ''],
            // Another name for a column
            ['WITH u AS (SELECT LOWER(secret) AS s, b AS c FROM t AS b) SELECT * FROM u WHERE s = ? AND C = ?', 's+secret C+b'],
            ['SELECT x AS y, CAST(b AS y) FROM (SELECT secret AS X FROM t) AS u WHERE y = ? AND b = ?', 'y+x+secret b'],
            ['SELECT ' . implode(', ', array_map(static fn (int $i): string => "c{$i} AS k", range(1, 60))) . ' WHERE k = ?', 'k+' . implode('+', array_map(static fn (int $i): string => "c{$i}", range(1, 49))) . '+?'],
            // A query of all columns: which one it gives isn't said
            ['SELECT 1 FROM t WHERE (SELECT * FROM u) = ? AND a = ?', '? a'],
            ['SELECT 1 FROM t WHERE ? IN (SELECT u.* FROM u) AND ? = (SELECT COUNT(*) FROM u)', '? '],
            ['SELECT 1 FROM t WHERE ? IN (SELECT a, * FROM u) OR ? IN (SELECT DISTINCT * FROM u) OR ? IN (TABLE u) OR 2 * ? = b', 'a+? ? ?+TABLE+u b'],
            // SQLite's numbers
            ['INSERT INTO t (a, secret, b, c) VALUES (?3, ?1, ?, ?1)', 'secret+c ? a b'],
            ['SELECT 1 WHERE a = ?3', '? ? a'],
            // What a function makes rows of
            ['UPDATE t SET secret = u.s FROM unnest(?, ?) AS u (id, s) WHERE t.id = u.id AND b = ?', 'id+s+? id+s+? b'],
            ['SELECT * FROM login(?, LOWER(?)) WHERE a = ?', '? ? a'],
            // Named ones
            ['INSERT INTO t (a, secret) VALUES (1, :v) ON CONFLICT DO UPDATE SET n = :n::int', ':v=secret :n=n'],
            [')) ] END , ? (', ''],
        ];
        foreach ($cases as [$sql, $expected]) {
            $got = array_map(static fn (array $p): string => ($p['name'] !== null ? ":{$p['name']}=" : '') . implode('+', $p['columns']), \Lyn\Dev\SqlPlaceholders::columns($sql));
            Assert::same($expected, implode(' ', $got), $sql);
        }

        // In MySQL \' doesn't end a text, elsewhere it does: the number of values tells which it is
        Assert::same([['b']], array_column(\Lyn\Dev\SqlPlaceholders::columns("INSERT INTO t (a, b) VALUES ('x\\', ?)", 1), 'columns'));
        Assert::same([['secret']], array_column(\Lyn\Dev\SqlPlaceholders::columns("INSERT INTO t (a, b, secret) VALUES ('x\\'?', 2, ?)", 1), 'columns'));
        foreach ([1, 2, 3] as $times) {
            Assert::same([['secret']], array_column(\Lyn\Dev\SqlPlaceholders::columns("UPDATE t SET a = '" . str_repeat("it\\'s ?", $times) . "', secret = ?", 1), 'columns'), "{$times} of \\'");
        }
        // Another number of values than placeholders: nothing is said
        Assert::same([['?'], ['?'], ['?']], array_column(\Lyn\Dev\SqlPlaceholders::columns('SELECT 1 WHERE a = ?', 3), 'columns'));
        // Both can be: a value has the columns of either
        Assert::same([['b', 'secret'], ['c']], array_column(\Lyn\Dev\SqlPlaceholders::columns("INSERT INTO t (a, secret, b) VALUES ('x\\',\\'', ?, 1) ON CONFLICT DO UPDATE SET c = ?", 2), 'columns'));
        Assert::same([['v', ['b']], ['v', ['secret']]], array_map(array_values(...), \Lyn\Dev\SqlPlaceholders::columns("INSERT INTO t (a, secret, b) VALUES ('x\\',\\'', :v, 1)")));
        // Words and brackets where they can't be: the statement is wrong, or was misread, and nothing is said
        set_error_handler(static fn (int $level, string $message): bool => throw new \ErrorException($message));
        foreach ([
            'SELECT CASE a ? THEN 1 SELECT ? ; ELSE 3 END', 'CASE 0 ? ELSE UPDATE THEN USING (THEN', 'SELECT CASE a WHEN 1 THEN ? SELECT ? END', 'SELECT CASE a WHEN ? THEN 1 FROM t', 'CASE [ ? ] THEN INSERT INSERT t (a) THEN',
            'SELECT 1 WHERE a = ?) OR b = ?', 'SELECT 1 WHERE a = (? ; b = ?', 'INSERT INTO t (a, b) VALUES (?, ?', 'INSERT INTO t (a, b) VALUES (? ; ?)', 'SELECT (CASE WHEN a = ?) FROM t',
        ] as $sql) {
            $marks = substr_count($sql, '?');
            Assert::same(array_fill(0, $marks, ['?']), array_column(\Lyn\Dev\SqlPlaceholders::columns($sql, $marks), 'columns'), $sql);
        }
        restore_error_handler();
        Assert::same([['?']], array_column(\Lyn\Dev\SqlPlaceholders::columns('SELECT 1 WHERE a = ?300000000', 1), 'columns'), 'no list of so many is made');
        // A text that doesn't end: it began somewhere else than it looks
        foreach (["SELECT 1 # it's\n WHERE a = ?", 'SELECT 1 WHERE $x$ = $y$ AND a = ?', 'UPDATE t SET b = "x, a = ?', 'UPDATE t SET `b = 1, a = ?'] as $sql) {
            Assert::same([['?']], array_column(\Lyn\Dev\SqlPlaceholders::columns($sql, 1), 'columns'), $sql);
        }
        // Many values, in long statements. (Under tests/coverage.php, phpdbg notes every step it runs: gigabytes for these, so
        // they are short there, and with Xdebug, which takes ten times as long.)
        $measured = PHP_SAPI !== 'phpdbg' && !extension_loaded('xdebug');
        // Fifty names that stand for fifty others each, in thousands of brackets
        $names = implode(', ', array_map(static fn (int $k): string => implode('+', array_map(static fn (int $c): string => "c{$k}x{$c}", range(1, 50))) . " AS k{$k}", range(1, 50)));
        $brackets = $measured ? 3000 : 60;
        $began = hrtime(true);
        $found = \Lyn\Dev\SqlPlaceholders::columns("SELECT {$names} WHERE " . implode('+', array_map(static fn (int $k): string => "k{$k}", range(1, 50))) . ' = ' . implode('+', array_map(static fn (int $i): string => "(b{$i} = ?)", range(1, $brackets))), $brackets);
        Assert::same($brackets, count($found));
        Assert::true(in_array('?', $found[$brackets - 1]['columns'], true), 'more names than are kept: not all are known');
        Assert::true(!$measured || hrtime(true) - $began < 1_500_000_000, 'and it took ' . round((hrtime(true) - $began) / 1e9, 1) . ' s');
        $rows = $measured ? 5_000 : 100;
        $many = \Lyn\Dev\SqlPlaceholders::columns('INSERT INTO t (a, secret) VALUES ' . implode(', ', array_fill(0, $rows, '(?, ?)')) . " -- '" . str_repeat('x', 50_000), 2 * $rows);
        Assert::same([2 * $rows, ['a'], ['secret']], [count($many), $many[2 * $rows - 2]['columns'], $many[2 * $rows - 1]['columns']]);
        foreach (["it''s ", "\\'"] as $part) {
            Assert::same([['secret']], array_column(\Lyn\Dev\SqlPlaceholders::columns("UPDATE t SET a = '" . str_repeat($part, 30_000) . "', secret = ?", 1), 'columns'));
        }
        // As many values as SQLite takes are read in a few megabytes: the request has its own work to do with the rest.
        $rows = $measured ? 16_383 : 100;
        memory_reset_peak_usage();
        $before = memory_get_usage();
        \Lyn\Dev\SqlPlaceholders::columns('INSERT INTO t (a, secret) VALUES ' . rtrim(str_repeat('(?,?),', $rows), ','), 2 * $rows);
        $used = memory_get_peak_usage() - $before;
        Assert::true(!$measured || $used < 24 * 1024 * 1024, "{$used} bytes");
        // Brackets that nobody closes: nothing is known then
        $length = $measured ? 190_000 : 600;
        foreach (['(' => '(', 'VALUES (' => '(', 'CASE ' => 'CASE ', 'x' => '[x'] as $start => $part) {
            Assert::same([['?']], array_column(\Lyn\Dev\SqlPlaceholders::columns($start . str_repeat($part, $measured ? intdiv($length, strlen($part)) : 600) . ' ?', 1), 'columns'), $part);
        }
        // Nor do these take long: a request waits for them
        $names = implode(',', array_map(static fn (int $i): string => "b{$i}=?", range(1, $measured ? 20_000 : 200)));
        foreach ([
            '(' => '', 'CASE ' => '', '[x' => '', '? ' => '', '? a ' => '', ':a' => '', 'INSERT(' => '', 'INSERT(a ' => '', 'REPLACE(a,' => '', 'INSERT INTO t OUTPUT a ' => '', '$a ' => '', '(?)' => '', 'a=?1 OR ' => '',
            'VALUES (?),' => '', '(VALUES (?)) AS s (a) ' => '', 'CASE a WHEN ? END ' => '', 'UNION SELECT ?, ? ' => 'INSERT INTO t (a, b) SELECT 1, 2 ', '?,' => str_repeat('a = (', 490), 'b' => str_repeat('? ', $measured ? 40_000 : 100),
        ] as $part => $start) {
            self::soon($start . str_repeat($part, intdiv($length, strlen($part))), $measured);
        }
        self::soon(implode('', array_map(static fn (int $i): string => "a{$i} = (", range(1, 490))) . $names, $measured);
        self::soon(implode(' ', array_map(static fn (int $i): string => "\$a{$i}\$", range(1, $measured ? 20_000 : 200))), $measured);
        Assert::same([['a'], ['secret']], array_column(\Lyn\Dev\SqlPlaceholders::columns('INSERT INTO t (a, secret) VALUES (? END], ?)', 2), 'columns'));
        Assert::same([['?']], array_column(\Lyn\Dev\SqlPlaceholders::columns("UPDATE t SET a = '" . str_repeat('x', 200_000) . "', secret = ?", 1), 'columns'));
    }

    private static function soon(string $sql, bool $measured): void
    {
        // The time of the processor: that of the clock depends on what else the computer does
        $used = static function (): float {
            $u = getrusage();
            return $u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec'] + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1e6;
        };
        $since = $used();
        \Lyn\Dev\SqlPlaceholders::columns($sql, substr_count($sql, '?'));
        $took = $used() - $since;
        Assert::true(!$measured || $took < 1.0, substr($sql, 0, 40) . " took {$took} s");
    }

    /** The values that Studio gets to see. */
    private function valuesOfQueries(): void
    {
        $values = function (string $sql, array $bindings): array {
            $entry = $this->record(queries: [['connection' => 'default', 'sql' => $sql, 'bindings' => $bindings, 'durationMs' => 0.1, 'rows' => 0, 'time' => 0.0]]);
            return $entry['queries'][0]['bindings'];
        };
        $mask = '••••••••';
        Assert::same([$mask, 'shown'], $values('INSERT INTO t (a, secret, b) VALUES (1, ?, ?)', [self::SECRET, 'shown']));
        Assert::same(['a', $mask, 'b', 'c', $mask], $values("INSERT INTO `t` (`a`, `password`, `b`) VALUES (?, ?, ?), (?, ?, 'x')", ['a', self::SECRET, 'b', 'c', self::SECRET]));
        // Without a list of columns nothing tells which is the password: no text stays
        Assert::same([7, $mask, $mask], $values('INSERT INTO users VALUES (?, ?, ?)', [7, 'Ann', self::SECRET]));
        Assert::same([':v' => $mask, ':n' => 'shown'], $values('INSERT INTO t (secret, n) VALUES (:v, :n)', [':v' => self::SECRET, ':n' => 'shown']));
        Assert::same(['v' => $mask, 'n' => 'shown'], $values('UPDATE t SET secret = :v WHERE n = :n', ['v' => self::SECRET, 'n' => 'shown']));
        Assert::same([$mask, 3], $values('SELECT 1', [self::SECRET, 3]), 'values without a placeholder');
        Assert::same([$mask, 'shown'], $values('INSERT INTO t (a, secret) VALUES (?2, ?1)', [self::SECRET, 'shown']), 'by number');
        Assert::same([1 => $mask, 0 => 'shown'], $values('INSERT INTO t (a, secret) VALUES (?, ?)', [1 => self::SECRET, 0 => 'shown']), 'PDO goes by the keys');
        Assert::same([5 => $mask], $values('SELECT * FROM t WHERE a = ?', [5 => 'Ann']), 'a value for a place that isn\'t there');
        Assert::same([$mask, $mask], $values('INSERT INTO t (a, secret) VALUES (@a, $b)', ['Ann', self::SECRET]), 'names, and values without one');
        Assert::same(['v' => 'Ann'], $values('SELECT :v', ['v' => 'Ann']), 'no column');
        Assert::same(['v' => $mask], $values('SELECT CASE secret :v THEN 1 SELECT 2 ; ELSE 3 END', ['v' => self::SECRET]), 'a statement that is wrong');
        Assert::same(['v' => $mask], $values("INSERT INTO t (secret, a) VALUES (:v, 'it", ['v' => self::SECRET]), "a statement that can't be read");
        Assert::same([$mask, 'shown'], $values("SELECT * FROM t WHERE COALESCE(token, '') = ? AND b = ?", [self::SECRET, 'shown']));

        // A long statement is kept in part, and says so; a secret in it is taken out before that
        $sql = fn (string $sql): string => $this->record('{"password":' . json_encode(self::SECRET) . '}', ['content-type' => 'application/json'],
            queries: [['connection' => 'default', 'sql' => $sql, 'bindings' => [], 'durationMs' => 0.1, 'rows' => 0, 'time' => 0.0]])['queries'][0]['sql'];
        $x = static fn (int $times): string => str_repeat('x', $times);
        $note = '… (cut at 100,000 characters)';
        foreach ([
            'as long as it may be' => ['é' . $x(99_999), 'é' . $x(99_999)],
            'one more' => ['é' . $x(100_000), 'é' . $x(99_999) . $note],
            'four bytes each' => [str_repeat('😀', 300_000), str_repeat('😀', 100_000) . $note],
            'a secret at the end' => [$x(99_990) . self::SECRET . "\xFFyz", $x(99_990) . $mask . "\u{FFFD}y{$note}"],
        ] as $what => [$long, $kept]) {
            Assert::true($sql($long) === $kept, $what); // (not same(): it would print them)
        }
    }
}
