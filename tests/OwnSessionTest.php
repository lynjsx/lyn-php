<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Dev\HmrBinary;
use Lyn\Lyn;

/**
 * Apps that call PHP's session_start() themselves, next to $_SESSION and Lyn\Auth\Session: the name and the options
 * they give count, their cookie has the same flags as Lyn's, and what one request stores the next one finds. Over real
 * HTTP (php -S, a new PHP request each time), as PHP has no session on the command line.
 */
final class OwnSessionTest
{
    /** @var list<string> */
    private array $dirs = [];

    /** @var list<resource> */
    private array $servers = [];

    public function run(): void
    {
        try {
            $this->testWhatTheCompilerAdds();
            $this->testASessionTheAppOpens();
            $this->testOneNameForTheWholeApp();
            $this->testASessionTheAppCloses();
            $this->testOpenClosedAndTooLate();
            $this->testAskingWhoIsSignedInAfterOutput();
            $this->testTheExamplesKeepVisitorsSignedIn();
        } finally {
            foreach ($this->servers as $server) {
                proc_terminate($server);
                proc_close($server);
            }
            array_map(self::rmDir(...), $this->dirs);
        }
    }

    /** Lyn starts the session in a function that uses $_SESSION; in one that calls session_start(), only the flags */
    private function testWhatTheCompilerAdds(): void
    {
        $start = ' \Lyn\Auth\Session::start();';
        $flags = ' \Lyn\Auth\Session::protectCookie();';
        foreach ([
            'reads it' => ['return $_SESSION["a"] ?? null;', $start],
            'reads it in a string' => ['return "{$_SESSION["a"]}";', $start],
            'uses no session' => ['return "session";', ''],
            'starts it' => ['session_start(); $_SESSION["a"] = 1;', $flags],
            'starts it with options' => ['session_start(["read_and_close" => true]); return $_SESSION;', $flags],
            'starts it under its own name' => ['session_name("x"); \session_start(); return $_SESSION;', $flags],
            'starts it when there is none' => ['if (session_status() === PHP_SESSION_NONE) @session_start(); return $_SESSION;', $flags],
            'in capitals' => ['SESSION_START(); return $_SESSION;', $flags],
            'with a comment in between' => ['session_start /* now */ (); return $_SESSION;', $flags],
            'starts it and leaves $_SESSION to others' => ['session_name("x"); session_start();', $flags],
            'starts it in a closure' => ['$open = function () { session_start(); }; $open(); return $_SESSION;', $flags],
            'uses it in a closure, too' => ['session_start(); return array_map(function ($k) { return $_SESSION[$k]; }, ["a"]);', $flags],
            // These don't start PHP's session
            'only names it' => ['session_name("x"); return $_SESSION;', $start],
            'only asks for its state' => ['return session_status() . session_id() . json_encode($_SESSION);', $start],
            'a method of that name' => ['$o = $_SESSION["o"]; $o->session_start(); $o?->session_start(); O::session_start(); return $o;', $start],
            'the name in a comment and a string' => ['/* session_start() */ return [$_SESSION, "session_start()", \'session_start\'];', $start],
            'the name without a call' => ['return [$_SESSION, session_start];', $start],
        ] as $case => [$body, $added]) {
            $source = "<?php\nnamespace Own;\n\nfunction f(): mixed\n{\n    {$body}\n    return null;\n}\n";
            $php = Lyn::compileSource($source)->phpCode;
            Assert::contains("function f(): mixed\n{" . $added . "\n    {$body}", $php, "a function that {$case}");
            Assert::same($added === '' ? 0 : 1, substr_count($php, '\Lyn\Auth\Session::'), "{$case}: once, at its start");
            token_get_all($php, TOKEN_PARSE); // throws when it isn't valid PHP
        }

        // Each function on its own, methods too; a declaration is not a call
        $php = Lyn::compileSource(<<<'PHP'
            <?php
            namespace Own;

            interface Opens { public function session_start(): void; }
            final class Cart implements Opens
            {
                public function session_start(): void { \session_name('x'); \session_start(); }
                public function add(int $id): void { $_SESSION['cart'][] = $id; }
                public function size(): int { return 0; }
            }
            PHP)->phpCode;
        Assert::contains('function session_start(): void { \Lyn\Auth\Session::protectCookie(); \session_name', $php);
        Assert::contains('function add(int $id): void { \Lyn\Auth\Session::start(); $_SESSION', $php);
        Assert::contains('function size(): int { return 0; }', $php);
        token_get_all($php, TOKEN_PARSE);
    }

    /**
     * An app with a session of its own: one function reads it without keeping it locked, another writes it. Lyn's own
     * start in front of them would open PHPSESSID, and the second function's data would never be found again.
     */
    private function testASessionTheAppOpens(): void
    {
        $dir = $this->app(['ui/Lib/session.lyn' => <<<'PHP'
            <?php
            namespace Own\Ui\Lib;

            function who(): ?string
            {
                if (session_status() === PHP_SESSION_NONE) {
                    session_name('shop');
                    session_start(['read_and_close' => true]);
                }
                return $_SESSION['who'] ?? null;
            }

            function signIn(string $who): bool
            {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                session_name('shop');
                session_start(['cookie_lifetime' => 2592000, 'cookie_samesite' => 'Strict']);
                session_regenerate_id(true);
                $_SESSION['who'] = $who;
                session_write_close();
                return true;
            }

            /** Whether the session is still open, and locked, after who() */
            function locked(): bool
            {
                who();
                return session_status() === PHP_SESSION_ACTIVE;
            }

            /** Opens a session only for a visitor who has one */
            function peek(): ?string
            {
                if (isset($_COOKIE['shop'])) {
                    session_name('shop');
                    session_start(['read_and_close' => true]);
                }
                return $_SESSION['who'] ?? null;
            }
            PHP, 'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Own\Ui\Pages;

            use function Own\Ui\Lib\{locked, peek, signIn, who};

            function visits(): int
            {
                $_SESSION['visits'] = ($_SESSION['visits'] ?? 0) + 1;
                return $_SESSION['visits'];
            }

            function Index(): mixed
            {
                $x = state('');
                return (
                    <p onClick={() => $x = who()} onInput={() => $x = signIn('ada')} onKeyup={() => $x = locked()}
                        onBlur={() => $x = peek()} onFocus={() => $x = visits()}>{$x}</p>
                );
            }
            PHP]);
        [$port, $log] = $this->serve($dir);

        [$result, $cookies] = $this->call($port, 'Own\Ui\Lib\peek', []);
        Assert::same([null, []], [$result, $cookies], 'a visitor the app opens no session for gets no cookie');

        $jar = [];
        [$result, $cookies] = $this->call($port, 'Own\Ui\Lib\signIn', ['ada'], $jar);
        Assert::same(true, $result);
        Assert::same(['shop'], array_keys($jar), "only the app's own cookie: " . implode(' | ', $cookies));
        Assert::matches('/Max-Age=2592000/i', $cookies[0], 'with the lifetime it gave');
        Assert::matches('/SameSite=Strict/i', $cookies[0], 'and its SameSite');
        Assert::matches('/HttpOnly/i', $cookies[0], 'HttpOnly, as it gave none');
        Assert::true(stripos($cookies[0], 'secure') === false, 'over plain HTTP not Secure: ' . $cookies[0]);

        foreach (['who', 'peek'] as $reader) {
            [$result, $cookies] = $this->call($port, "Own\\Ui\\Lib\\{$reader}", [], $jar);
            Assert::same('ada', $result, "{$reader}() finds what signIn() stored");
            Assert::same([], $cookies, 'and changes no cookie');
        }
        Assert::same(false, $this->call($port, 'Own\Ui\Lib\locked', [], $jar)[0], "the session isn't held open");

        // Behind HTTPS the cookie is Secure, as Lyn's own
        $secure = [];
        [, $cookies] = $this->call($port, 'Own\Ui\Lib\signIn', ['ada'], $secure, ['X-Forwarded-Proto: https']);
        Assert::matches('/;\s*secure/i', $cookies[0], 'Secure over HTTPS');

        // $_SESSION without a session_start() of its own still works, one call after the other
        $plain = [];
        foreach ([1, 2, 3] as $visit) {
            Assert::same($visit, $this->call($port, 'Own\Ui\Pages\visits', [], $plain)[0]);
        }
        Assert::notContains('session_start()', (string) file_get_contents($log), 'PHP has nothing to say about it');
        Assert::notContains('session_name()', (string) file_get_contents($log));
    }

    /** The name and the lifetime of the bootstrap file count for $_SESSION, Lyn\Auth\Session and session_start() */
    private function testOneNameForTheWholeApp(): void
    {
        $dir = $this->app(['bootstrap.php' => <<<'PHP'
            <?php
            session_name('shop');
            session_set_cookie_params(['lifetime' => 3600, 'path' => '/', 'samesite' => 'Strict']);
            PHP, 'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Own\Ui\Pages;

            use Lyn\Auth\Session;

            function plain(): int { return $_SESSION['n'] = ($_SESSION['n'] ?? 0) + 1; }
            function lyns(): int { Session::put('n', Session::get('n', 0) + 1); return Session::get('n'); }
            function own(): int { session_start(); return $_SESSION['n'] = ($_SESSION['n'] ?? 0) + 1; }

            function Index(): mixed
            {
                $n = state(0);
                return <p onClick={() => $n = plain()} onInput={() => $n = lyns()} onBlur={() => $n = own()}>{$n}</p>;
            }
            PHP]);
        [$port, $log] = $this->serve($dir);
        $functions = ['plain', 'lyns', 'own'];
        foreach ($functions as $first) {
            $jar = [];
            [$result, $cookies] = $this->call($port, "Own\\Ui\\Pages\\{$first}", [], $jar);
            Assert::same([1, ['shop']], [$result, array_keys($jar)], "{$first}() opens the app's session");
            Assert::matches('/Max-Age=3600/i', $cookies[0], "{$first}(): with the app's lifetime");
            Assert::matches('/SameSite=Strict/i', $cookies[0], "{$first}(): and its SameSite");
            Assert::matches('/HttpOnly/i', $cookies[0], "{$first}(): HttpOnly");
            foreach ($functions as $i => $next) {
                Assert::same($i + 2, $this->call($port, "Own\\Ui\\Pages\\{$next}", [], $jar)[0], "{$next}() shares the session {$first}() opened");
            }
        }
        Assert::notContains('session_', (string) file_get_contents($log), 'PHP has nothing to say about it');
    }

    /** What Lyn\Auth and Lyn\Auth\Session save after the app closed the session is kept: they open it for that moment */
    private function testASessionTheAppCloses(): void
    {
        $calls = '';
        foreach (['keep("a")', 'drop()', 'note()', 'say("a")', 'heard()', 'token()', 'valid("a")', 'enter(1)', 'leave()', 'me()', 'stays()', 'broken()'] as $call) {
            $calls .= "<p onClick={() => \$x = {$call}}>{\$x}</p>\n";
        }
        $dir = $this->app(['ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Own\Ui\Pages;

            use Lyn\Auth;
            use Lyn\Auth\Session;
            use Lyn\Route;

            /** Reads the session, then lets the visitor's other requests through */
            function readAndClose(): void { Session::get('note'); session_write_close(); }

            /** Closed again: another request of the visitor gets the session (its file isn't locked) */
            function isFree(): bool
            {
                $file = fopen(session_save_path() . '/sess_' . session_id(), 'r+');
                return session_status() === PHP_SESSION_NONE && flock($file, LOCK_EX | LOCK_NB);
            }

            function keep(string $note): bool { readAndClose(); Session::put('note', $note); return isFree(); }
            function drop(): bool { readAndClose(); Session::forget('note'); return isFree(); }
            function note(): ?string { return Session::get('note'); }
            function say(string $text): bool { readAndClose(); Session::flash('notice', $text); return isFree(); }
            function heard(): array { readAndClose(); return [Session::getFlash('notice'), isFree()]; }
            function token(): array { readAndClose(); return [Session::csrfToken(), isFree()]; }
            function valid(string $token): bool { return Session::verifyCsrf($token); }
            function enter(int $id): bool { readAndClose(); Auth::login(['id' => $id, 'name' => 'Ada']); return isFree(); }
            function leave(): bool { readAndClose(); Auth::logout(); return isFree(); }
            function stays(): bool { Session::put('note', 'open'); return !isFree(); }
            /** Where sessions are kept is gone: a sign-in writes several times */
            function broken(): ?int
            {
                ini_set('session.save_path', __DIR__ . '/gone');
                ini_set('display_errors', '0'); // (PHP's warnings: in the log only)
                Auth::login(7);
                Auth::logout();
                Auth::login(8);
                return Auth::id();
            }
            function me(): int|string|null { return Auth::id(); }

            #[Route('/late')]
            function late(): string
            {
                readAndClose();
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                echo 'some output, ';
                flush();
                try {
                    Session::put('note', 'late');
                } catch (\RuntimeException $e) {
                    echo $e->getMessage(), ' | still reads: ', Session::get('note'), ', ', Session::getFlash('notice');
                }
                exit;
            }

            function Index(): mixed
            {
                $x = state(null);
                return (
                    <div>
                        CALLS
                    </div>
                );
            }
            PHP]);
        $page = "{$dir}/ui/Pages/Index.lyn";
        file_put_contents($page, str_replace('CALLS', $calls, (string) file_get_contents($page)));
        [$port, $log] = $this->serve($dir);
        $jar = [];
        $ask = function (string $function, mixed ...$args) use ($port, &$jar): mixed {
            return $this->call($port, "Own\\Ui\\Pages\\{$function}", $args, $jar)[0];
        };

        Assert::same([true, 'milk'], [$ask('keep', 'milk'), $ask('note')], 'put() is kept, and the session is closed again');
        Assert::same([true, null], [$ask('drop'), $ask('note')], 'and so is forget()');

        Assert::same(true, $ask('say', 'Saved'), 'closed again after flash()');
        Assert::same([['Saved', true], [null, true]], [$ask('heard'), $ask('heard')], 'a flash message comes, once');
        [$token, $free] = $ask('token');
        Assert::same([true, true], [$free, $ask('valid', $token)], "a form's token counts when the form comes back");

        [$free, $cookies] = $this->call($port, 'Own\Ui\Pages\enter', [7], $jar);
        Assert::same([true, 7], [$free, $ask('me')], 'signing in lasts');
        Assert::same(1, count($cookies), 'one cookie for it: ' . implode(' | ', $cookies));
        $id = $jar['PHPSESSID'];
        Assert::same([true, null], [$ask('leave'), $ask('me')], 'and so does signing out');
        Assert::true($jar['PHPSESSID'] !== $id, 'with a new id');
        $old = ['PHPSESSID' => $id];
        Assert::same(null, $this->call($port, 'Own\Ui\Pages\me', [], $old)[0], 'the old one is worth nothing');

        Assert::same(true, $ask('stays'), 'a session the app left open stays open');

        // After output PHP can't open a session: an error, instead of something that looks saved
        $ask('keep', 'tea');
        $ask('say', 'Hello');
        [, , $text] = $this->get($port, '/late', $jar);
        Assert::contains("some output, The session can't be saved: it was closed, and output was sent since (at ", $text);
        Assert::contains('still reads: tea, Hello', $text, 'what it held can still be read');
        Assert::same('tea', $ask('note'), 'and is as it was');
        Assert::notContains('session_', (string) file_get_contents($log), 'PHP has nothing to say about it');

        // A session that PHP couldn't open wasn't closed by the app: the writes don't try again, each waiting for it
        Assert::same(8, $ask('broken'), 'what this request knows of');
        Assert::same(1, substr_count((string) file_get_contents($log), 'Failed to read session data'), (string) file_get_contents($log));
    }

    /** The same states one after the other in one process, with a session PHP itself opened (coverage counts these) */
    private function testOpenClosedAndTooLate(): void
    {
        $dir = $this->tempDir();
        file_put_contents("{$dir}/states.php", "<?php\nrequire " . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . ";\n" . <<<'PHP'
            \Lyn\Autoloader::register();
            use Lyn\Auth\Session;

            ini_set('session.save_path', __DIR__);
            $seen = [];
            session_start();
            $_SESSION = ['foo' => 'bar'];
            $id = session_id();
            Session::put('foo', Session::get('foo') . '!');
            $seen['open'] = $_SESSION;
            Session::regenerate();
            $seen['regenerated'] = [session_id() !== $id, count($_SESSION)];
            $id = session_id();
            Session::invalidate();
            $seen['invalidated'] = [session_id() !== $id, $_SESSION];

            // Closed: opened again before a write (here, on the command line, as Lyn's session in memory)
            Session::flash('notice', 'once');
            session_write_close();
            $seen['closed, flash'] = [Session::getFlash('notice'), Session::getFlash('notice')];
            Session::reset();
            session_start();
            Session::get('foo');
            session_write_close();
            Session::put('foo', 'again');
            $seen['closed, put'] = Session::get('foo');

            // Closed, and then output
            Session::reset();
            session_start();
            $_SESSION['foo'] = 'kept';
            Session::get('foo');
            session_write_close();
            echo json_encode($seen), "\n";
            flush();
            try {
                Session::put('foo', 'lost');
            } catch (\RuntimeException $e) {
                echo $e->getMessage(), "\n", Session::get('foo'), "\n";
            }
            PHP);
        $lines = explode("\n", trim((string) shell_exec(Assert::phpCommand() . ' ' . escapeshellarg("{$dir}/states.php") . ' 2>&1')));
        Assert::same([
            'open' => ['foo' => 'bar!'],
            'regenerated' => [true, 2],
            'invalidated' => [true, []],
            'closed, flash' => ['once', null],
            'closed, put' => 'again',
        ], json_decode($lines[0], true), implode("\n", $lines));
        Assert::matches("/^The session can't be saved: it was closed, and output was sent since \\(at .*states\\.php:\\d+\\)\\. Save before that, or close it later$/", $lines[1] ?? '');
        Assert::same('kept', $lines[2] ?? null, 'and what it held can still be read');
    }

    /**
     * Asking who is signed in writes to the session at times: which password it was signed in with, or that it was
     * changed since. When that can't be saved any more (closed, and output was sent), it still answers.
     */
    private function testAskingWhoIsSignedInAfterOutput(): void
    {
        $dir = $this->tempDir();
        file_put_contents("{$dir}/who.php", "<?php\nrequire " . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . ";\n" . <<<'PHP'
            \Lyn\Autoloader::register();
            use Lyn\Auth;
            use Lyn\Auth\Session;
            use Lyn\Db\Db;

            ini_set('session.save_path', __DIR__);
            Db::connect('sqlite::memory:');
            Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, password TEXT)');
            Db::statement("INSERT INTO users VALUES (7, 'Ada', 'first')");
            session_start();
            Auth::login($argv[1] === 'by id' ? 7 : ['id' => 7, 'name' => 'Ada', 'password' => 'first']);
            $id = session_id();
            session_write_close();
            Auth::clearCache();
            if ($argv[1] === 'changed since') {
                Db::statement("UPDATE users SET password = 'second'");
            }
            echo 'output';
            flush();
            echo ' ', json_encode([Auth::user()['name'] ?? null, Auth::id(), Auth::check()]);
            echo ' ', str_contains((string) file_get_contents(__DIR__ . "/sess_{$id}"), '_lyn_auth_id|i:7') ? 'saved: 7' : 'saved: nobody';
            PHP);
        foreach ([
            'by id' => 'output ["Ada",7,true] saved: 7',                   // its password's mark comes with the next request
            'with the user' => 'output ["Ada",7,true] saved: 7',
            'changed since' => 'output [null,null,false] saved: 7',        // refused here, and on every request to come
        ] as $case => $expected) {
            $got = trim((string) shell_exec(Assert::phpCommand() . ' ' . escapeshellarg("{$dir}/who.php") . ' ' . escapeshellarg($case) . ' 2>&1'));
            Assert::same($expected, $got, $case);
        }
    }

    /** Signing in to the coop and the forum lasts longer than the request that did it, for Studio's "sign in as" too */
    private function testTheExamplesKeepVisitorsSignedIn(): void
    {
        $dir = $this->example('coop');
        [$port] = $this->serve($dir, studio: true);
        $jar = [];
        [$status, $location] = $this->get($port, '/', $jar);
        Assert::same([302, '/login'], [$status, $location], 'nobody is signed in yet');
        [$result, $cookies] = $this->call($port, 'Coop\Ui\Lib\signIn', ['elena@coop.local', 'coop1234'], $jar);
        Assert::same('/', $result);
        Assert::same(['coop_session'], array_keys($jar), 'one cookie');
        Assert::matches('/HttpOnly.*SameSite=Lax/i', end($cookies));
        [$status, , $html] = $this->get($port, '/', $jar);
        Assert::same(200, $status, 'the next page knows who signed in');
        Assert::true(str_contains($html, 'Elena'), 'it is Elena');
        Assert::same('/login', $this->call($port, 'Coop\Ui\Lib\signOut', [], $jar)[0]);
        Assert::same([302, '/login'], array_slice($this->get($port, '/', $jar), 0, 2), 'and signing out ends it');

        // Studio's Auth page: it keeps who started it in Lyn's session, and the app's own code signs the member in
        $sessions = static fn (): int => (int) (new \PDO("sqlite:{$dir}/data/coop.sqlite"))->query('SELECT COUNT(*) FROM "sessions"')->fetchColumn();
        $before = $sessions();
        $jar = [];
        $state = $this->studio($port, 'start', $jar, ['email' => 'elena@coop.local']);
        Assert::same(['elena@coop.local', true], [$state['currentUser']['email'] ?? null, $state['isImpersonating']]);
        Assert::same($before + 1, $sessions(), "the app's store has one more session");
        [$status, , $html] = $this->get($port, '/', $jar);
        Assert::same(200, $status, 'the next page is hers');
        Assert::true(str_contains($html, 'Elena'), 'it is Elena');
        $state = $this->studio($port, 'stop', $jar);
        Assert::same([null, false], [$state['currentUser'], $state['isImpersonating']]);
        Assert::same($before, $sessions(), "stopping ends it in the app's store");
        Assert::same([302, '/login'], array_slice($this->get($port, '/', $jar), 0, 2));

        [$port] = $this->serve($this->example('forum'));
        $jar = [];
        [$status, , $html] = $this->get($port, '/', $jar);
        Assert::same([200, []], [$status, $jar], 'a visitor who only reads gets no cookie');
        Assert::true(str_contains($html, 'href="/login'), 'and is asked to sign in');
        [$result, $cookies] = $this->call($port, 'Forum\Ui\Lib\signIn', ['sam', 'agora-demo', '/t/new'], $jar);
        Assert::same('/t/new', $result);
        Assert::same(['agora_session'], array_keys($jar), 'one cookie');
        Assert::matches('/HttpOnly.*SameSite=Lax/i', end($cookies));
        [$status, , $html] = $this->get($port, '/bookmarks', $jar);
        Assert::same(200, $status, 'a page that needs an account opens');
        Assert::true(str_contains($html, 'Sam Delaney'), 'as sam');
        $this->call($port, 'Forum\Ui\Lib\signOut', [], $jar);
        [$status, $location] = $this->get($port, '/bookmarks', $jar);
        Assert::same([302, '/login?next=%2Fbookmarks'], [$status, $location], 'and signing out ends it');

        // The other two examples with accounts leave the cookie to Lyn, which scripts can't read
        foreach (['kanban', 'roster'] as $name) {
            [$port] = $this->serve($this->example($name));
            [$status, , , $cookies] = $this->get($port, '/', $jar);
            Assert::same(200, $status, $name);
            Assert::same(1, count($cookies), "{$name}: " . implode(' | ', $cookies));
            Assert::matches('/HttpOnly.*SameSite=Lax/i', $cookies[0], $name);
        }
    }

    /** @param array<string, string> $files */
    private function app(array $files): string
    {
        $dir = $this->tempDir();
        $config = ['sources' => ['ui' => 'Own\\Ui'], 'cache' => '.lyn-cache', 'pages' => 'ui/Pages'];
        if (isset($files['bootstrap.php'])) {
            $config['bootstrap'] = 'bootstrap.php';
        }
        foreach (['lyn.json' => (string) json_encode($config)] + $files as $name => $text) {
            @mkdir(dirname("{$dir}/{$name}"), 0777, true);
            file_put_contents("{$dir}/{$name}", $text);
        }
        return $dir;
    }

    /** A copy of an example, so that its cache and its data stay out of this folder */
    private function example(string $name): string
    {
        $dir = $this->tempDir();
        $from = dirname(__DIR__) . "/examples/{$name}";
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f): bool => !in_array($f->getFilename(), ['.lyn-cache', 'data', '.env'], true)
                || ($f->getFilename() === 'data' && dirname($f->getPathname()) !== $from),
        ));
        foreach ($files as $file) {
            $to = $dir . substr($file->getPathname(), strlen($from));
            @mkdir(dirname($to), 0777, true);
            copy($file->getPathname(), $to);
        }
        return $dir;
    }

    /**
     * Starts `php -S` for the app in $dir, as public/index.php runs it, or with Studio as `lyn serve` does.
     *
     * @return array{0: int, 1: string} the port and the file with what PHP and Lyn log
     */
    private function serve(string $dir, bool $studio = false): array
    {
        file_put_contents("{$dir}/server.php", "<?php\nrequire " . var_export(dirname(__DIR__) . '/src/Autoloader.php', true)
            . ";\n\\Lyn\\Autoloader::register();\n\\Lyn\\Http\\App::fromConfig(" . var_export("{$dir}/lyn.json", true) . ')' . ($studio ? '->studio()' : '') . "->run();\n");
        @mkdir("{$dir}/sessions");
        $port = HmrBinary::freePort();
        $log = "{$dir}/server.log";
        $env = array_filter(getenv(), static fn (string $k): bool => !in_array($k, ['APP_ENV', 'LYN_ENV', 'SESSION_SECURE_COOKIE'], true), ARRAY_FILTER_USE_KEY);
        foreach (['COOP', 'FORUM', 'KANBAN', 'ROSTER'] as $app) {
            $env["{$app}_DATA_DIR"] = "{$dir}/data";
        }
        @mkdir("{$dir}/data");
        // Of PHP's own settings, the least safe a server can have: before PHP 8.6 they are the defaults
        $server = proc_open(
            [Assert::php(), '-d', 'session.cookie_httponly=0', '-d', 'session.cookie_samesite=', '-d', 'session.use_strict_mode=0',
                '-d', "session.save_path={$dir}/sessions", '-d', 'error_log=', '-d', 'log_errors=1', '-S', "127.0.0.1:{$port}", "{$dir}/server.php"],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $dir,
            $env,
        );
        Assert::true(is_resource($server), 'php -S started');
        $this->servers[] = $server;
        for ($i = 0; $i < 200; $i++) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return [$port, $log];
            }
            usleep(50_000);
        }
        throw new \RuntimeException('php -S did not start: ' . file_get_contents($log));
    }

    /**
     * Calls a server function as the browser does.
     *
     * @param list<mixed> $args
     * @param array<string, string> $jar the visitor's cookies
     * @param list<string> $headers
     * @return array{0: mixed, 1: list<string>} its result and the cookies it set
     */
    private function call(int $port, string $function, array $args, array &$jar = [], array $headers = []): array
    {
        [$status, , $body, $cookies] = $this->request($port, 'POST', '/_lyn/rpc', $jar, [
            'Content-Type: application/json', 'X-Lyn-Rpc: 1', "Origin: http://127.0.0.1:{$port}", ...$headers,
        ], (string) json_encode(['fn' => $function, 'args' => $args]));
        $answer = json_decode($body, true);
        Assert::true($status === 200 && is_array($answer) && $answer['ok'] === true, "{$function}() answers {$status}: {$body}");
        return [$answer['result'], $cookies];
    }

    /**
     * Starts or stops "sign in as" on Studio's Auth page.
     *
     * @param array<string, string> $jar
     * @param array<string, string> $body
     * @return array<string, mixed>
     */
    private function studio(int $port, string $what, array &$jar, array $body = []): array
    {
        [$status, , $text] = $this->request($port, 'POST', "/_lyn/studio/api/impersonation/{$what}", $jar, [
            'Content-Type: application/json', 'X-Lyn-Studio: 1', "Origin: http://127.0.0.1:{$port}",
        ], (string) json_encode((object) $body));
        Assert::same(200, $status, $text);
        return json_decode($text, true);
    }

    /**
     * @param array<string, string> $jar
     * @return array{0: int, 1: string, 2: string, 3: list<string>} status, Location, body, cookies it set
     */
    private function get(int $port, string $path, array &$jar): array
    {
        return $this->request($port, 'GET', $path, $jar);
    }

    /**
     * @param array<string, string> $jar
     * @param list<string> $headers
     * @return array{0: int, 1: string, 2: string, 3: list<string>}
     */
    private function request(int $port, string $method, string $path, array &$jar, array $headers = [], string $body = ''): array
    {
        if ($jar !== []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn (string $k): string => "{$k}={$jar[$k]}", array_keys($jar)));
        }
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $body, 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0]]);
        $text = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
        [$status, $location, $cookies] = [0, '', []];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m) === 1) {
                $status = (int) $m[1];
            } elseif (preg_match('/^location:\s*(.*)$/i', $line, $m) === 1) {
                $location = trim($m[1]);
            } elseif (preg_match('/^set-cookie:\s*(([^=]+)=([^;]*).*)$/i', $line, $m) === 1) {
                $cookies[] = $m[1];
                $jar[$m[2]] = $m[3];
            }
        }
        return [$status, $location, $text, $cookies];
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_own_session_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $this->dirs[] = $dir;
        return (string) realpath($dir);
    }

    private static function rmDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $path = "{$dir}/{$entry}";
                is_dir($path) && !is_link($path) ? self::rmDir($path) : @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
