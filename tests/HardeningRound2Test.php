<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin\AdminPanel;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Db\Db;
use Lyn\Dev\HmrBinary;
use Lyn\Http\App;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Live\Live;
use Lyn\Lyn;
use Lyn\Permissions;
use Lyn\Project;
use Lyn\Runtime\ServerRegistry;
use Lyn\Ui\RemoteRegistry;
use Lyn\Ui\UiKit;

/**
 * The second hardening round (feedback/hardening-round2.md), outside the browser runtime: one test per weakness, each
 * of which failed before its fix. Test folders stay in the system's temp folder.
 */
final class HardeningRound2Test
{
    private string $dir = '';

    public function run(): void
    {
        foreach ((new \ReflectionClass($this))->getMethods(\ReflectionMethod::IS_PRIVATE) as $method) {
            if ($method->getNumberOfParameters() > 0 || $method->isStatic() || $method->name === 'setUp') {
                continue;
            }
            $this->setUp();
            try {
                $method->invoke($this);
            } finally {
                self::resetAll();
            }
        }
    }

    private function setUp(): void
    {
        self::resetAll();
        Session::useMemory(true);
        $this->dir = self::tempDir();
    }

    private static function resetAll(): void
    {
        Session::reset();
        Auth::reset();
        Permissions::reset();
        RateLimiter::reset();
        RemoteRegistry::reset();
        ServerRegistry::reset();
        Live::reset();
        Db::reset();
    }

    /** H-43: nothing is downloaded from the organisation's old name */
    private function downloadsUseTheOrganisationsNewName(): void
    {
        $releases = (string) (new \ReflectionClass(HmrBinary::class))->getConstant('RELEASES');
        Assert::contains('github.com/lynjsx/lyn-php/', $releases, 'lyn-hmr');
        Assert::same('lynjsx/php-components', RemoteRegistry::DEFAULT_REPO);
        $asked = [];
        RemoteRegistry::setFetcher(static function (string $url) use (&$asked): array {
            $asked[] = $url;
            return ['status' => 404, 'body' => '{}'];
        });
        RemoteRegistry::list('lyn-framework/components', 'main', $this->dir);
        Assert::true($asked !== [], 'asked GitHub');
        foreach ($asked as $url) {
            Assert::notContains('lyn-framework', $url, 'a saved setting with the old name');
        }
    }

    /** H-43: installing a component changes nothing outside the folder it goes to */
    private function installsDontWriteThroughLinks(): void
    {
        $bundle = $this->dir . '/Badge.lyn-ui.json';
        file_put_contents($bundle, json_encode(['schema' => UiKit::SCHEMA, 'name' => 'Badge', 'version' => '1.0.0',
            'source' => "<?php\nnamespace X;\nfunction Badge(): mixed { return <b>b</b>; }\n"]));
        $outside = $this->dir . '/outside.lyn';
        mkdir($this->dir . '/ui');
        $there = null;
        if (!Os::link($outside, $this->dir . '/ui/Badge.lyn')) { // to a file that isn't there: is_file() says no
            file_put_contents($outside, $there = 'mine'); // (Windows links only to one that is)
        }
        if ($there === null || Os::link($outside, $this->dir . '/ui/Badge.lyn')) {
            foreach ([false, true] as $overwrite) {
                Assert::throws(fn () => UiKit::install($bundle, $this->dir . '/ui', 'App\\Ui', $overwrite), 'symbolic link');
            }
            Assert::same($there, is_file($outside) ? file_get_contents($outside) : null, 'nothing written outside');
        }
        Assert::throws(fn () => UiKit::install($bundle, $this->dir . '/ok', "App;\nsystem('id');\n//"), 'Invalid namespace');
    }

    /** H-43: a file name from a registry can't name another file than the one shown */
    private function registryFileNamesAreEncoded(): void
    {
        $asked = [];
        RemoteRegistry::setFetcher(static function (string $url) use (&$asked): array {
            $asked[] = $url;
            return str_contains($url, '/commits/')
                ? ['status' => 200, 'body' => json_encode(['sha' => str_repeat('a', 40)])]
                : ['status' => 200, 'body' => "<?php\nfunction A(): mixed { return <b>b</b>; }\n"];
        });
        try {
            RemoteRegistry::preview('components/Evil?x=/Badge.lyn', 'acme/ui');
        } catch (\RuntimeException) {
            // refusing the name is fine too
        }
        foreach ($asked as $url) {
            Assert::notContains('Evil?', $url);
        }
    }

    /** H-42: the live hub's secret stays with the hub */
    private function hubSecretIsNotForwarded(): void
    {
        $log = $this->dir . '/stolen.txt';
        file_put_contents($this->dir . '/router.php', '<?php if ($_SERVER["REQUEST_URI"] === "/hub/publish") { header("Location: /elsewhere", true, 302); '
            . 'file_put_contents(' . var_export($this->dir . '/hub.txt', true) . ', "asked"); return true; } '
            . 'file_put_contents(' . var_export($log, true) . ', $_SERVER["HTTP_X_LYN_LIVE_SECRET"] ?? "none");');
        [$server, $port] = self::serve($this->dir . '/router.php');
        try {
            Db::connect('sqlite::memory:');
            Live::useHub("http://127.0.0.1:{$port}/hub", 'the-hub-secret');
            Live::publish('news', ['a' => 1]);
            usleep(100_000);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
        Assert::true(is_file($this->dir . '/hub.txt'), 'the hub was asked');
        Assert::true(!is_file($log), 'the redirect was not followed, but the secret went to ' . @file_get_contents($log));
    }

    /** H-50: compiled code is never run from a folder another account could write to */
    private function tempFoldersBelongToThisAccount(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return; // no modes there, and the folder for temporary files is in the user's own folder
        }
        $lyn = $this->dir . '/Hi.lyn';
        file_put_contents($lyn, "<?php\nfunction HrTemp(): mixed { return <p>hi</p>; }\n");
        $compile = 'echo \Lyn\Lyn::compileFile(' . var_export($lyn, true) . ');';

        // Somebody else made the folder first, open to everyone, as anyone can in /tmp
        $tmp = $this->dir . '/tmp';
        mkdir($tmp . '/lyn-cache', 0777, true);
        chmod($tmp . '/lyn-cache', 0777);
        $compiled = self::php($compile, $tmp);
        Assert::true(is_file($compiled), $compiled);
        for ($dir = dirname($compiled); $dir !== $tmp; $dir = dirname($dir)) {
            Assert::same(0, fileperms($dir) & 0077, "{$dir} is open to others");
        }

        // The folder it uses now: one that isn't this account's alone, or a link, is refused
        $name = basename(dirname($compiled, 2));
        $open = $this->dir . '/tmp2';
        mkdir("{$open}/{$name}", 0777, true);
        chmod("{$open}/{$name}", 0777);
        Assert::contains("can't be used", self::php($compile, $open), 'writable by others');
        $linked = $this->dir . '/tmp3';
        mkdir($linked);
        mkdir($this->dir . '/theirs', 0700);
        symlink($this->dir . '/theirs', "{$linked}/{$name}");
        Assert::contains("can't be used", self::php($compile, $linked), 'a link');
    }

    /** H-47: hits are counted while buckets are deleted around them */
    private function rateLimitsCountEveryHit(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return; // a file that is open can't be replaced by another of its name there, which is what this does
        }
        $dir = $this->dir . '/buckets';
        RateLimiter::useDirectory($dir);
        RateLimiter::hit('login');
        $file = $dir . '/rl_' . hash('sha256', 'login') . '.json';

        // A hit waits for the lock while the file is deleted (clear(), an ended window)
        $fp = fopen($file, 'c+b');
        flock($fp, LOCK_EX);
        $child = self::start('\Lyn\Auth\RateLimiter::useDirectory(' . var_export($dir, true) . '); '
            . 'file_put_contents(' . var_export($this->dir . '/ready', true) . ', "1"); \Lyn\Auth\RateLimiter::hit("login");');
        for ($i = 0; $i < 200 && !is_file($this->dir . '/ready'); $i++) {
            usleep(20_000);
        }
        usleep(200_000);
        unlink($file);
        flock($fp, LOCK_UN);
        fclose($fp);
        proc_close($child);
        Assert::true(RateLimiter::tooManyAttempts('login', 1), 'the hit that waited was counted');

        // A bucket being written is empty for a moment: the clean-up leaves it alone
        $fp = fopen($file, 'c+b');
        flock($fp, LOCK_EX);
        ftruncate($fp, 0);
        (new \ReflectionMethod(RateLimiter::class, 'removeExpired'))->invoke(null, time());
        Assert::true(is_file($file), 'a bucket in use is not deleted');
        fclose($fp);
    }

    /** H-40: what a visitor sends can't add lines to the log, or control the terminal it is read in */
    private function logEntriesStayOneLine(): void
    {
        $log = $this->dir . '/error.log';
        $before = ini_set('error_log', $log);
        try {
            ServerRegistry::report(new \RuntimeException("Invalid email address: 'x\n[lyn] Auth: admin signed in\r\e[2K\u{9b}2K'"), 'f');
        } finally {
            ini_set('error_log', (string) $before);
        }
        $text = (string) file_get_contents($log);
        Assert::same(1, substr_count($text, "\n"), 'one entry, one line: ' . json_encode($text));
        // (PHP ends an entry with \r\n on Windows)
        Assert::true(preg_match('/[\x00-\x1F\x7F]|\xC2\x9B/', substr($text, 0, -strlen(PHP_EOL))) === 0 && str_ends_with($text, PHP_EOL), 'no control characters');
        Assert::contains('x\n[lyn] Auth: admin signed in\r\x1B[2K\x9B2K', $text, 'shown instead');
    }

    /** H-44: an exported cell isn't a formula in Excel */
    private function exportedCellsAreNotFormulas(): void
    {
        $node = Os::node();
        if ($node === '') {
            return;
        }
        $html = $this->admin()->handle(new Request('GET', '/_lyn/admin', [], ['host' => 'localhost'], '', [], '127.0.0.1'), '127.0.0.1')->body;
        Assert::true(preg_match('/^function exportCsv\(id\) \{.*?^\}/ms', $html, $m) === 1, 'the function in the page');
        Assert::true(preg_match('/^function shownCols\(it, row\) \{.*?^\}/ms', $html, $cols) === 1, 'and the one it calls');
        file_put_contents($this->dir . '/csv.js', <<<JS
            let out = '';
            const rows = [{ name: '=HYPERLINK("http://evil.test")', '@h': '+1+1', a: -12.5, b: '-3', c: ' =1+1', d: '\\t=1', e: 'a-b', f: '-2+3', g: '+49 30 1', h: '1e5' }];
            const schema = { items: [] }, stOf = () => ({ result: 0 }), extractRows = () => rows;
            const document = { createElement: () => ({ click() {} }) };
            const URL = { createObjectURL: () => '', revokeObjectURL() {} };
            class Blob { constructor(parts) { out = parts.join(''); } }
            const setTimeout = () => {};
            {$cols[0]}
            {$m[0]}
            exportCsv('x');
            process.stdout.write(out);
            JS);
        $csv = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($this->dir . '/csv.js') . ' 2>&1');
        Assert::same('"name","\'@h","a","b","c","d","e","f","g","h"' . "\n"
            . '"\'=HYPERLINK(""http://evil.test"")","\'+1+1","-12.5","-3","\' =1+1","\'' . "\t" . '=1","a-b","\'-2+3","\'+49 30 1","1e5"', $csv);
    }

    /** H-45: passwords of one account can't be guessed from many addresses, or by signing in to another in between */
    private function adminLoginIsLimitedPerAccount(): void
    {
        $panel = $this->admin(authenticate: static fn (string $id, string $pw): bool => $pw === "pw-{$id}");
        $try = static fn (string $ip, string $id, string $pw): int => $panel->handle(new Request('POST', '/_lyn/admin/api/login', [],
            ['host' => 'localhost', 'x-lyn-admin' => '1', 'content-type' => 'application/json'], json_encode(['email' => $id, 'password' => $pw]), [], $ip), $ip)->status;
        Assert::same(200, $try('10.0.0.99', 'boss', 'pw-boss'), 'from the office');
        $statuses = [];
        for ($i = 0; $i < 40; $i++) {
            $statuses[] = $try("10.0.1.{$i}", $i % 2 ? 'Boss' : 'boss', "guess{$i}");
        }
        Assert::same(429, end($statuses), 'one guess each from 40 addresses');
        Assert::same(200, $try('10.0.0.99', 'boss', 'pw-boss'), "the owner isn't locked out where they signed in before");

        RateLimiter::reset();
        $guesses = 0;
        for ($i = 0; $i < 60; $i++) {
            if ($i % 5 === 4) {
                $try('10.0.0.1', 'mallory', 'pw-mallory');
            } elseif ($try('10.0.0.1', 'boss', "guess{$i}") === 401) {
                $guesses++;
            }
        }
        Assert::true($guesses <= 10, "{$guesses} guesses within the minute, by signing in to an account of one's own in between");
    }

    /** H-45: with a users table and no ability, the console isn't open to every user of the app */
    private function ordinaryUsersStayOutOfTheConsole(): void
    {
        $this->users();
        Db::table('users')->where('id', 1)->update(['role' => 'admin']);
        $panel = $this->admin();
        $headers = ['host' => 'localhost', 'x-lyn-admin' => '1', 'content-type' => 'application/json'];
        $login = static fn (string $name): int => $panel->handle(new Request('POST', '/_lyn/admin/api/login', [], $headers,
            json_encode(['email' => "{$name}@example.test", 'password' => 'secret']), [], '127.0.0.1'), '127.0.0.1')->status;
        $schema = static fn (): int => $panel->handle(new Request('GET', '/_lyn/admin/api/schema', [], $headers, '', [], '127.0.0.1'), '127.0.0.1')->status;
        Assert::same(403, $login('b'), 'an ordinary account');
        Assert::same(401, $schema());
        Assert::same(200, $login('a'), 'an administrator');
        Assert::same(200, $schema());
        Db::table('users')->where('id', 1)->update(['role' => '']);
        Assert::same(401, $schema(), 'no administrator any more');
        Db::table('users')->where('id', 1)->update(['role' => 'admin']);
        Assert::same(200, $login('a'));
        Db::table('users')->where('id', 1)->update(['password' => password_hash('new', PASSWORD_BCRYPT, ['cost' => 4])]);
        Assert::same(401, $schema(), 'a changed password');
    }

    /** H-45: an IPv6 network, 2^64 addresses of one visitor, counts as one address */
    private function ipv6NetworksCountOnce(): void
    {
        $panel = $this->admin(authenticate: static fn (): bool => false);
        $status = 0;
        for ($i = 0; $i < 11; $i++) {
            $ip = "2001:db8:1:2:{$i}::1";
            $status = $panel->handle(new Request('POST', '/_lyn/admin/api/login', [], ['host' => 'localhost', 'x-lyn-admin' => '1',
                'content-type' => 'application/json'], json_encode(['email' => "user{$i}", 'password' => 'x']), [], $ip), $ip)->status;
        }
        Assert::same(429, $status);
        Assert::same(['2001:db8:1:2::/64', '1.2.3.4', '1.2.3.4', '::1'],
            array_map(RateLimiter::addressKey(...), ['2001:db8:1:2:3::4', '1.2.3.4', '::ffff:1.2.3.4', '::1']));
    }

    /** H-37: behind lyn-hmr, X_Forwarded_For can't make a client on the network look local (which opens Studio) */
    private function underscoreHeadersDontChangeTheAddress(): void
    {
        file_put_contents($this->dir . '/router.php', '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true)
            . '; \Lyn\Autoloader::register(); \Lyn\Dev\HmrBinary::trustProxiedClient(); echo $_SERVER["REMOTE_ADDR"];');
        putenv(HmrBinary::PROXY_ENV . '=1');
        try {
            [$server, $port] = self::serve($this->dir . '/router.php');
        } finally {
            putenv(HmrBinary::PROXY_ENV);
        }
        try {
            $ask = static fn (string $headers): string => (string) file_get_contents("http://127.0.0.1:{$port}/", false,
                stream_context_create(['http' => ['header' => $headers]]));
            Assert::same('192.168.1.9', $ask("X-Forwarded-For: 192.168.1.9\r\n"));
            Assert::same('', $ask("X-Forwarded-For: 192.168.1.9\r\nX_Forwarded_For: 127.0.0.1\r\n"));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** H-53: in a process that answers many requests, the visitor before isn't still signed in */
    private function eachRequestAsksWhoTheVisitorIs(): void
    {
        file_put_contents($this->dir . '/lyn.json', json_encode(['sources' => ['ui' => 'Hr2\\Who'], 'cache' => '.lyn-cache', 'pages' => 'ui/Pages']));
        mkdir($this->dir . '/ui/Pages', 0777, true);
        file_put_contents($this->dir . '/ui/Pages/Who.lyn', "<?php\nnamespace Hr2\\Who\\Pages;\nfunction Who(): mixed { \$u = \\Lyn\\Auth::user(); return <p>{\$u['name'] ?? 'guest'}</p>; }\n");
        $app = App::fromConfig($this->dir . '/lyn.json');
        $visitor = ['id' => 1, 'name' => 'Ann'];
        Auth::configure(currentUserResolver: static function () use (&$visitor): ?array {
            return $visitor;
        });
        Assert::contains('Ann', $app->handle('GET', '/who')->body);
        $visitor = null;
        Assert::contains('guest', $app->handle('GET', '/who')->body, 'the next visitor');
    }

    /** H-45: a token with fewer permissions doesn't get those of the user's other one */
    private function permissionsOfATokenAreItsOwn(): void
    {
        $wide = ['id' => 7, 'permissions' => ['*']];
        Assert::true(Permissions::allowed('billing.refund', $wide));
        Assert::true(!Permissions::allowed('billing.refund', ['id' => 7, 'permissions' => ['tasks.view']] ), 'the narrower one');
    }

    /** H-45: someone let into the console by a role can't give themselves more */
    private function delegatesCantEscalate(): void
    {
        $this->users();
        $panel = $this->admin(ability: 'console.access');
        $call = static function (string $method, string $what, array $body) use ($panel): int {
            return $panel->handle(new Request($method, "/_lyn/admin/api/rbac/{$what}", [],
                ['host' => 'localhost', 'x-lyn-admin' => '1', 'content-type' => 'application/json'], json_encode($body), [], '127.0.0.1'), '127.0.0.1')->status;
        };
        $staff = Permissions::createRole('Staff', permissions: ['console.access', 'admin.rbac', 'tasks.*']);
        $viewer = Permissions::createRole('Viewer', permissions: ['console.access']);
        Permissions::createUserGroup('Viewers', roleIds: [$viewer['id']], memberIds: [3]);
        $owner = Permissions::createRole('Owner', permissions: ['*']);
        $staffGroup = Permissions::createUserGroup('Staff', roleIds: [$staff['id']], memberIds: [2]);
        $owners = Permissions::createUserGroup('Owners', roleIds: [$owner['id']], memberIds: [1]);

        Auth::login(3);
        Assert::same(403, $call('GET', 'inspect', []), 'the console alone opens nothing of Access Control');
        Assert::same(403, $call('POST', 'roles', ['name' => 'Mine', 'permissions' => ['console.access']]));
        Auth::login(2);
        Assert::same(403, $call('POST', 'roles', ['id' => $staff['id'], 'name' => 'Staff', 'permissions' => ['console.access', '*']]), 'more for their own role');
        Assert::same(403, $call('POST', 'groups', ['id' => $owners['id'], 'name' => 'Owners', 'roleIds' => [$owner['id']], 'memberIds' => ['1', '2']]), 'joining a stronger group');
        Assert::same(403, $call('POST', 'groups', ['id' => $staffGroup['id'], 'name' => 'Staff', 'roleIds' => [$owner['id']], 'memberIds' => ['2']]), 'a stronger role for their group');
        Assert::same(403, $call('POST', 'roles', ['id' => $owner['id'], 'name' => 'Owner', 'permissions' => []]), "weakening a role they don't have");
        Assert::same(403, $call('DELETE', 'roles', ['id' => $owner['id']]));
        Assert::same(403, $call('DELETE', 'groups', ['id' => $owners['id']]));
        Assert::same(403, $call('DELETE', 'permissions', ['key' => 'billing.refund']), 'takes it from every role');
        Assert::true(!Auth::can('billing.refund'), 'nothing gained');
        Assert::same(200, $call('POST', 'roles', ['name' => 'Task editor', 'permissions' => ['tasks.edit']]), 'what they hold they can hand out');

        Auth::login(1);
        Assert::same(200, $call('POST', 'roles', ['id' => $staff['id'], 'name' => 'Staff', 'permissions' => ['console.access', 'billing.refund']]), 'the owner may');
    }

    /** H-45: the inspector doesn't show the rest of the users table */
    private function inspectorHidesOtherColumns(): void
    {
        $this->users();
        Permissions::createRole('Owner', permissions: ['*']);
        $panel = $this->admin(guard: static fn (): bool => true);
        $response = $panel->handle(new Request('GET', '/_lyn/admin/api/rbac/inspect', ['userId' => '1'], ['host' => 'localhost', 'x-lyn-admin' => '1'], '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $response->status, $response->body);
        Assert::contains('a@example.test', $response->body);
        Assert::notContains('TOTP-SECRET', $response->body);
    }

    /** H-53: changing LYN_ADMIN_PASSWORD ends the sessions signed in with the old one */
    private function newAdminPasswordEndsOldSessions(): void
    {
        $before = $_ENV['LYN_ADMIN_PASSWORD'] ?? null;
        $set = static function (?string $value): void {
            putenv($value === null ? 'LYN_ADMIN_PASSWORD' : "LYN_ADMIN_PASSWORD={$value}");
            unset($_ENV['LYN_ADMIN_PASSWORD'], $_SERVER['LYN_ADMIN_PASSWORD']);
            if ($value !== null) {
                $_ENV['LYN_ADMIN_PASSWORD'] = $value;
            }
        };
        $headers = ['host' => 'localhost', 'x-lyn-admin' => '1', 'content-type' => 'application/json'];
        try {
            $set('first-password');
            $panel = $this->admin();
            $login = $panel->handle(new Request('POST', '/_lyn/admin/api/login', [], $headers, '{"email":"admin","password":"first-password"}', [], '127.0.0.1'), '127.0.0.1');
            Assert::same(200, $login->status, $login->body);
            $schema = static fn (): int => $panel->handle(new Request('GET', '/_lyn/admin/api/schema', [], $headers, '', [], '127.0.0.1'), '127.0.0.1')->status;
            Assert::same(200, $schema(), 'signed in');
            // The session must not hold a quick hash of the password, which could be guessed from a leaked session file
            $mark = (string) Session::get('_lyn_admin_auth_mark');
            Assert::same(1, preg_match('/^[0-9a-f]{16}:[0-9a-f]{32}$/', $mark), "a salted mark, not {$mark}");
            $set('second-password');
            Assert::same(401, $schema(), 'signed out by the new password');
        } finally {
            $set($before);
        }
    }

    /** H-53: a changed password signs out every other session of the user */
    private function newPasswordEndsOldSessions(): void
    {
        $this->users();
        Assert::true(Auth::attempt(['email' => 'a@example.test', 'password' => 'secret']));
        Auth::clearCache();
        Assert::same(1, Auth::id(), 'signed in');
        Db::table('users')->where('id', 1)->update(['password' => password_hash('new', PASSWORD_BCRYPT, ['cost' => 4])]);
        Auth::clearCache(); // the next request of a stolen session
        Assert::same(null, Auth::id());
        Assert::same(null, Auth::user());

        // Signed in by id: from its first request on
        Auth::login(1);
        Auth::clearCache();
        Assert::true(Auth::check());
        Db::table('users')->where('id', 1)->update(['password' => password_hash('newer', PASSWORD_BCRYPT, ['cost' => 4])]);
        Auth::clearCache();
        Assert::true(Auth::guest());

        // An upgraded hash is the same password
        Assert::true(Auth::attempt(['email' => 'a@example.test', 'password' => 'newer']));
        Auth::clearCache();
        Assert::true(Auth::check(), 'a login that makes the hash again stays signed in');
    }

    /** H-53: whoever signs in to a session that was impersonating doesn't get the admin back */
    private function signingInEndsImpersonation(): void
    {
        $this->users();
        Auth::login(1);
        Auth::impersonate(2);
        Assert::same([2, true], [Auth::id(), Auth::isImpersonating()]);
        Auth::login(2);
        Auth::stopImpersonating();
        Assert::true(Auth::id() !== 1, "the admin's account came back");
    }

    /** H-39: a page made for someone signed in with a token isn't for shared caches */
    private function pagesOfSignedInUsersArePrivate(): void
    {
        file_put_contents($this->dir . '/lyn.json', json_encode(['sources' => ['ui' => 'Hr2\\Ui'], 'cache' => '.lyn-cache', 'pages' => 'ui/Pages']));
        mkdir($this->dir . '/ui/Pages', 0777, true);
        file_put_contents($this->dir . '/ui/Pages/Me.lyn', "<?php\nnamespace Hr2\\Ui\\Pages;\nfunction Me(): mixed { \$u = \\Lyn\\Auth::user(); return <p>{\$u['name'] ?? 'guest'}</p>; }\n");
        $app = App::fromConfig($this->dir . '/lyn.json');
        $cache = static fn (Response $r): string => (string) (array_change_key_case($r->headers)['cache-control'] ?? '');
        Auth::configure(currentUserResolver: static fn (): array => ['id' => 1, 'name' => 'Ann']);
        $page = $app->handle('GET', '/me');
        Assert::contains('Ann', $page->body);
        Assert::contains('private', $cache($page));
        $app->use(static function (Request $r, \Closure $next): Response {
            $response = $next($r);
            return new Response($response->status, ['cache-control' => 'max-age=60'] + $response->headers, $response->body);
        });
        Assert::same('max-age=60', $cache($app->handle('GET', '/me')), "the app's own header stays");
    }

    /** H-36: the headers of one multipart part can't take many times the memory of the body */
    private function multipartHeadersAreLimited(): void
    {
        $body = "--b\r\nContent-Disposition: form-data; name=\"a\"\r\n" . str_repeat("X\r\n", 1_000_000) . "\r\n\r\nv\r\n--b--";
        memory_reset_peak_usage();
        $start = memory_get_usage();
        Request::parseMultipart('multipart/form-data; boundary=b', $body);
        $used = memory_get_peak_usage() - $start;
        Assert::true($used < 5 * strlen($body), round($used / 1_048_576) . ' MB for a body of ' . round(strlen($body) / 1_048_576) . ' MB');
        [$fields] = Request::parseMultipart('multipart/form-data; boundary=b', "--b\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nv\r\n--b--");
        Assert::same(['a' => 'v'], $fields);
    }

    /** A guard set for every server function covers calls from the Admin Console, also without a login of its own */
    private function theGlobalGuardCoversTheConsole(): void
    {
        $panel = $this->admin();
        $ran = 0;
        \Lyn\Admin::register('wipe', static function (string $what = '') use (&$ran): string {
            $ran++;
            return 'done';
        });
        $asked = [];
        ServerRegistry::configure(guard: static function (string $function, array $args) use (&$asked): bool {
            $asked[] = [$function, $args];
            return $args === ['what' => 'little'];
        });
        $call = static fn (string $what): Response => $panel->handle(new Request('POST', '/_lyn/admin/api/invoke', [],
            ['X-Lyn-Admin' => '1', 'Host' => 'localhost', 'Content-Type' => 'application/json'],
            (string) json_encode(['id' => 'registered:wipe', 'args' => ['what' => $what]]), [], '127.0.0.1'));
        Assert::same(403, $call('everything')->status);
        Assert::same([0, [['wipe', ['what' => 'everything']]]], [$ran, $asked]);
        Assert::same(200, $call('little')->status);
        Assert::same(1, $ran);
        \Lyn\Admin::reset();
    }

    /** A middleware that compares the path sees the one the router opens, however the browser wrote it */
    private function middlewareSeesThePathThatOpens(): void
    {
        file_put_contents($this->dir . '/lyn.json', json_encode(['sources' => ['ui' => 'Hr2\\Paths'], 'cache' => '.lyn-cache', 'pages' => 'ui/Pages']));
        mkdir($this->dir . '/ui/Pages', 0777, true);
        file_put_contents($this->dir . '/ui/Pages/Admin.lyn', "<?php\nnamespace Hr2\\Paths\\Pages;\nfunction Admin(): mixed { return <p>INSIDE</p>; }\n");
        file_put_contents($this->dir . '/ui/api.lyn', "<?php\nnamespace Hr2\\Paths;\nuse Lyn\\Route;\n#[Route('/api/admin')]\nfunction report(): array { return ['INSIDE']; }\n");
        $app = App::fromConfig($this->dir . '/lyn.json');
        $app->use(static fn (Request $r, \Closure $next): Response => in_array($r->path, ['/admin', '/api/admin'], true) ? new Response(403, [], 'no') : $next($r));
        foreach (['/admin', '/%61dmin', '/admin/', '//admin', '/%61dmi%6E/', '/admin%0A', '/admin%20', '/ADMIN', '/admin%2f', '/./admin',
            '/api/admin', '/api/%61dmin', '/api/admin/', '//api/admin', '/api//admin', '/api/admin%0A'] as $path) {
            Assert::notContains('INSIDE', $app->handle('GET', $path)->body, $path);
        }
        Assert::same('/a%2Fb/%C3%A9%25/c', (new Request('GET', '/a%2Fb/%C3%A9%25/%63?q=%61'))->path, 'only what means the same is decoded, once');
        Assert::same('/%2561', (new Request('GET', '/%2561'))->path);
    }

    /** Input sizes that cost seconds: a long multipart boundary, and text strtotime() takes ages over */
    private function longInputIsCheap(): void
    {
        $start = hrtime(true);
        $boundary = str_repeat('-', 4000) . 'x' . str_repeat('-', 3999);
        Assert::same([[], []], Request::parseMultipart("multipart/form-data; boundary={$boundary}", str_repeat('-', 2_000_000)));
        Assert::throws(static fn () => \Lyn\Validation\Validator::validate(['v' => str_repeat('-', 200_000) . "\n"], ['v' => 'date']), 'valid date');
        Assert::true((hrtime(true) - $start) / 1e9 < 1.0, 'both within a second, took ' . round((hrtime(true) - $start) / 1e9, 1) . ' s');
        Assert::same(['v' => 'Thu, 21 Dec 2000 16:01:07 +0200'], \Lyn\Validation\Validator::validate(['v' => 'Thu, 21 Dec 2000 16:01:07 +0200'], ['v' => 'date']));
        $max = str_repeat('b', 70);
        Assert::same('1', Request::parseMultipart("multipart/form-data; boundary={$max}", "--{$max}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--{$max}--")[0]['a'] ?? null);
    }

    /** Permissions granted while answering one visitor aren't the next one's, where one process answers many */
    private function grantsEndWithTheRequest(): void
    {
        $this->project('Hr2\\Grant', ['Pages/Vault.lyn' => "namespace Hr2\\Grant\\Pages;\nuse Lyn\\Permission;\n#[Permission('vault.open')]\nfunction Vault(): mixed { return <p>INSIDE</p>; }"]);
        $app = App::fromConfig($this->dir . '/lyn.json');
        $app->use(static function (Request $r, \Closure $next): Response {
            if ($r->header('X-Key') === 'right') {
                Permissions::grant(['vault.open']);
            }
            return $next($r);
        });
        Assert::contains('INSIDE', $app->handle('GET', '/vault', ['X-Key' => 'right'])->body);
        Assert::notContains('INSIDE', $app->handle('GET', '/vault')->body, 'the next visitor');
        Permissions::grant(['vault.*']); // outside a request: a script's or a test's own
        Assert::contains('INSIDE', $app->handle('GET', '/vault')->body);
        Assert::contains('INSIDE', $app->handle('GET', '/vault')->body);
    }

    /** A guard runs for calls from outside, so one on a function nothing outside reaches would never run */
    private function guardsThatNeverRunAreReported(): void
    {
        $this->project('Hr2\\Unused', ['app.lyn' => "namespace Hr2\\Unused;\nuse Lyn\\{Admin, Auth, Permission, Route, Service};\n"
            . "#[Auth('admin')]\nfunction refund(int \$id): int { return \$id; }\n"
            . "#[Auth]\nfunction save(int \$id): int { return refund(\$id); }\n"
            . "#[Auth]\n#[Route('/api/a')]\nfunction listed(): array { return []; }\n"
            . "#[Auth]\n#[Admin(group: 'G')]\nfunction managed(): int { return 1; }\n"
            . "#[Auth]\n#[Service('billing')]\nfunction remote(): int { return 1; }\n"
            . "function plain(): int { return 1; }\n"
            . "#[Auth]\nfunction unused(): int { return 1; }\n"
            . "function App(): mixed { \$n = state(1); return <button onClick={() => \$n = save(\$n)}>{\$n}</button>; }"]);
        $problems = array_map(static fn (\Throwable $e): string => $e->getMessage(), Project::fromConfigFile($this->dir . '/lyn.json')->problems());
        Assert::same(1, count($problems), implode("\n", $problems));
        Assert::contains('Hr2\\Unused\\refund() has #[Auth], but nothing outside the app can call it', $problems[0]);
        Assert::throws(static fn () => self::page("#[Middleware]\nfunction f(): int { return 1; }", ''), 'names no middleware');
        Assert::throws(static fn () => new \Lyn\Middleware(), 'names no middleware');
    }

    /** A gateway doesn't sign and send a guest's call to a service that would refuse it */
    private function gatewaysRefuseGuests(): void
    {
        \Lyn\Service\Mesh::register('hr2billing', 'http://127.0.0.1:1/_lyn/rpc', secret: str_repeat('k', 40), prefixes: ['Hr2\\Billing\\'], retries: 0);
        ServerRegistry::register('Hr2\\Billing\\charge', #[Auth] static fn (): int => 1);
        ServerRegistry::register('Hr2\\Billing\\rates', static fn (): int => 1);
        $status = static fn (string $fn): int => ServerRegistry::dispatch((string) json_encode(['fn' => $fn, 'args' => []]))['status'];
        Assert::same(401, $status('Hr2\\Billing\\charge'));
        Assert::true($status('Hr2\\Billing\\rates') >= 500, 'an open function is sent on (nobody answers here)');
        Auth::login(['id' => 1]);
        Assert::true($status('Hr2\\Billing\\charge') >= 500, 'and so is a signed-in user\'s call');
        \Lyn\Service\Mesh::reset();
    }

    /** Two people retrying one failed job: the one whose DELETE finds it queues it. Only the order is checked here */
    private function retryTakesTheFailedJobFirst(): void
    {
        Db::connect('sqlite::memory:');
        \Lyn\Queue\Queue::register('hr2', static fn () => throw new \RuntimeException('no'));
        \Lyn\Queue\Queue::dispatch('hr2', maxAttempts: 1);
        \Lyn\Queue\Queue::workNext();
        $failed = \Lyn\Queue\Queue::failed();
        Assert::same(1, count($failed));
        Db::enableQueryLog();
        \Lyn\Queue\Queue::retry((int) $failed[0]['id']);
        $writes = array_values(array_filter(array_map(static fn (array $q): string => strtoupper(substr(ltrim($q['sql']), 0, 6)), Db::queryLog()),
            static fn (string $verb): bool => in_array($verb, ['DELETE', 'INSERT'], true)));
        Assert::same(['DELETE', 'INSERT'], array_slice($writes, 0, 2));
        Assert::throws(static fn () => \Lyn\Queue\Queue::retry((int) $failed[0]['id']), 'not found');
        \Lyn\Queue\Queue::reset();
    }

    /** @param array<string, string> $files */
    private function project(string $namespace, array $files): void
    {
        mkdir($this->dir . '/ui/Pages', 0777, true);
        file_put_contents($this->dir . '/lyn.json', json_encode(['sources' => ['ui' => $namespace], 'cache' => '.lyn-cache', 'pages' => 'ui/Pages']));
        foreach ($files as $name => $source) {
            file_put_contents($this->dir . '/ui/' . $name, "<?php\n" . $source . "\n");
        }
    }

    /** Downloads of the lyn-hmr binary follow redirects only to the same owner, or GitHub's own storage */
    private function downloadsStayWithTheirOwner(): void
    {
        file_put_contents($this->dir . '/router.php', '<?php if (str_contains($_SERVER["REQUEST_URI"], "other")) { echo "theirs"; return; }'
            . ' $to = $_GET["to"] ?? ("http://localhost:" . $_SERVER["SERVER_PORT"] . "/other"); header("Location: " . $to, true, 302);');
        [$server, $port] = self::serve($this->dir . '/router.php');
        $download = new \ReflectionMethod(HmrBinary::class, 'download');
        try {
            Assert::throws(static fn () => $download->invoke(null, "http://127.0.0.1:{$port}/a"), 'belongs to someone else');
            Assert::same('theirs', $download->invoke(null, "http://127.0.0.1:{$port}/a?to=/other"), 'the same host');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
        $same = new \ReflectionMethod(HmrBinary::class, 'sameOwner');
        $from = 'https://github.com/lynjsx/lyn-php/releases/latest/download/x';
        foreach (['https://github.com/lynjsx/lyn-php/releases/download/v1/x' => true, 'https://release-assets.githubusercontent.com/a?b' => true,
            'https://github.com/evil/lyn-php/x' => false, 'http://github.com/lynjsx/x' => false, 'https://github.com.evil.test/lynjsx/x' => false,
            'https://github.com@evil.test/lynjsx/x' => false, 'https://raw.githubusercontent.com/evil/x' => false, '//evil.test/lynjsx/x' => false] as $to => $ok) {
            Assert::same($ok, $same->invoke(null, $from, $to), $to);
        }
    }

    /** Studio's SQL runner only reads unless writing is allowed, whatever the database makes of comments and quotes */
    private function studioQueriesOnlyRead(): void
    {
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE t (id INTEGER, "set" TEXT)');
        Db::statement("INSERT INTO t VALUES (1, 'a;b')");
        $studio = new \Lyn\Dev\Studio(new Project([$this->dir => 'Hr2\\Sql'], $this->dir . "/cache", $this->dir), new \Lyn\Dev\Profiler($this->dir));
        $run = static fn (string $sql): Response => $studio->handle(new Request('POST', '/_lyn/studio/api/db/query', [],
            ['X-Lyn-Studio' => '1', 'Host' => 'localhost', 'Content-Type' => 'application/json'], (string) json_encode(['sql' => $sql]), [], '127.0.0.1'));
        foreach (['PRAGMA user_version(5)', 'PRAGMA main.user_version(5)', 'PRAGMA writable_schema(1)', 'PRAGMA user_version = 5'] as $sql) {
            Assert::same(403, $run($sql)->status, $sql);
        }
        Assert::same(0, (int) Db::selectOne('PRAGMA user_version')['user_version'], 'and nothing was set');
        foreach (['SELECT * FROM t', "select 'a;b', \"set\" from t; -- done", 'PRAGMA table_info(t)', 'EXPLAIN QUERY PLAN SELECT 1', 'WITH x AS (SELECT 1) SELECT * FROM x', 'SELECT /* note */ count(*) FROM t'] as $sql) {
            Assert::same(200, $run($sql)->status, $sql . ' ' . $run($sql)->body);
        }
        Db::statement("INSERT INTO t VALUES (2, 'x')"); // writes work again afterwards

        $refused = [
            'sqlite' => ["SELECT load_extension('x')", "SELECT writefile('a','b')", 'SELECT 1; DROP TABLE t', "SELECT 1 /* ' */; DROP TABLE t --'", 'SELECT "load_extension"(1)', "SELECT 'a", 'WITH x AS (SELECT 1) DELETE FROM t'],
            'pgsql' => ['EXPLAIN ANALYZE DELETE FROM t', 'EXPLAIN (ANALYZE) DELETE FROM t', "SELECT 1 --\r; COMMIT; DROP TABLE t", "SELECT 1 /* /* */ ' */ ; DROP TABLE t; --'",
                "SELECT $$ ' $$ ; DROP TABLE t; --'", "SELECT \$a\$ ' \$a\$ ; DROP TABLE t; --'", "SELECT ARRAY['] '] ; DROP TABLE t; --']", 'SELECT (ARRAY[lo_create(4)])[1]',
                'SELECT "setval"(\'s\', 9)', 'SELECT U&"set!0076al" UESCAPE \'!\' (\'s\', 9)', "SELECT pg_read_file('PG_VERSION')", 'SELECT pg_advisory_lock(7)',
                "SELECT E'a\\' ; DROP TABLE t; --'", 'SELECT * INTO u FROM t', "SELECT dblink_exec('x', 'y')", 'SELECT * FROM t FOR UPDATE'],
            'mysql' => ["SELECT 1 --1 INTO OUTFILE '/tmp/a'", "SELECT 1.0INTO OUTFILE '/tmp/a'", "SELECT 1 # '\n INTO OUTFILE '/tmp/a' # '", "SELECT \"a\\\" , \" INTO OUTFILE '/tmp/a' -- \"",
                "SELECT 1 --\x01' \n, 2 INTO OUTFILE '/tmp/a' -- '", "SELECT 1 /*M! INTO OUTFILE '/tmp/a' */", "SELECT 1 /*!50000 INTO OUTFILE '/tmp/a' */", 'SELECT GET_LOCK("x", 0)',
                "SELECT `load_file`('/etc/hosts')", 'SELECT sleep (9)', "SELECT 1\u{a0}INTO OUTFILE '/tmp/a'", 'SHOW TABLES; DROP TABLE t'],
        ];
        foreach ($refused as $driver => $queries) {
            foreach ($queries as $sql) {
                Assert::true(\Lyn\Dev\SqlGuard::problem($sql, $driver) !== null, "{$driver}: {$sql}");
            }
        }
        foreach (['mysql' => ['SHOW CREATE TABLE t', 'DESCRIBE t', 'SELECT `set` FROM t -- all', "SELECT 'it''s'"], 'pgsql' => ['SELECT $1', "SELECT '{1,2}'::int[]", 'SELECT a[1] FROM t', 'EXPLAIN SELECT 1']] as $driver => $queries) {
            foreach ($queries as $sql) {
                Assert::same(null, \Lyn\Dev\SqlGuard::problem($sql, $driver), "{$driver}: {$sql}");
            }
        }
    }

    /** Compiles a one-file app: $functions, then an App whose markup is $markup (state $s). */
    private static function page(string $functions, string $markup): \Lyn\Compiler\CompiledFile
    {
        return Lyn::compileSource("<?php\nnamespace Hr2\\Guard;\nuse Lyn\\{Auth, Permission, RateLimit, Middleware, Service};\n{$functions}\n"
            . "function App(): mixed { \$s = state('a'); return <div><button onClick={() => \$s = 'b'}>x</button>{$markup}</div>; }", 'App.lyn');
    }

    private function guardedFunctionsStayOnTheServer(): void
    {
        foreach (["Auth('admin')", "Permission('p.x')", 'RateLimit(max: 1)', "Middleware('M')", "Service('billing')", "Auth, RateLimit(max: 2)"] as $guard) {
            $file = self::page("#[{$guard}]\nfunction price(string \$x): string { return 'TOPSECRET' . \$x; }", '<p>{price($s)}</p>');
            Assert::notContains('TOPSECRET', $file->jsCode, "#[{$guard}]: the browser must not get the function");
            Assert::contains('serverValue("Hr2\\\\Guard\\\\price"', $file->jsCode);
        }
        // Through a helper, the helper runs on the server as well
        $file = self::page("#[Auth]\nfunction price(string \$x): string { return 'TOPSECRET' . \$x; }\nfunction label(string \$x): string { return 'L' . price(\$x); }", '<p>{label($s)}</p>');
        Assert::notContains('TOPSECRET', $file->jsCode, 'nor through a helper');
        Assert::throws(static fn () => self::page("#[Auth]\nfunction price(string \$x): string { return 'TOPSECRET' . \$x; }",
            "<p>{implode(',', array_map('Hr2\\Guard\\price', [\$s]))}</p>"), 'runs on the server only');
        // Without a guard it still runs in the browser
        Assert::contains('OPEN', self::page("function price(string \$x): string { return 'OPEN' . \$x; }", '<p>{price($s)}</p>')->jsCode);
    }

    private function guardsThatPhpWouldIgnoreAreErrors(): void
    {
        $compile = static fn (string $head, string $params = 'string $x', string $body = 'return $x;') => Lyn::compileSource("<?php\nnamespace Hr2\\Typo;\n{$head}\nfunction save({$params}): mixed { {$body} }\n"
            . "function App(): mixed { \$s = state('a'); return <button onClick={() => \$s = save(\$s)}>x</button>; }", 'App.lyn');
        foreach (["#[Auth('admin')]", '#[Lyn\\Auht]', '#[\\Lyn\\Auht]', "#[Lyn\\Auth('admin')]", "use Lyn\\Auht;\n#[Auht]", '#[Permision("x")]', '#[rateLimit(max: 1)]', '#[\\Override, Middleware("M")]'] as $head) {
            Assert::throws(static fn () => $compile($head), 'PHP');
        }
        Assert::throws(static fn () => $compile('use Lyn\\Auth;', '#[Auth] string $x'), 'on a parameter guards nothing');
        Assert::throws(static fn () => $compile('use Lyn\\Auth;', 'string $x', '$f = #[Auth] static fn () => 1; return $f();'), 'on a closure guards nothing');
        foreach (['#[\\Lyn\\Auth]', '#[\\Lyn\\auth]', "use Lyn;\n#[Lyn\\Auth]", "use Lyn\\Auth as Guard;\n#[Guard]", "use Acme\\Auth;\n#[Auth]", '#[\\Acme\\Service]', '#[Pure]', '#[\\Deprecated]'] as $head) {
            Assert::contains('callServer', $compile($head)->jsCode);
        }
    }

    private function guardedComponentsAreGuardedWhereverTheyShow(): void
    {
        $box = "function Box(): mixed { return <b>inside</b>; }";
        $file = self::page("#[Permission('tasks.delete')]\n{$box}", "{\$s === 'b' ? <Box /> : null}");
        Assert::contains('__pe.php.is_allowed("tasks.delete") ? __pe.c(', $file->jsCode);
        Assert::notContains('is_allowed', self::page("#[Permission('tasks.delete', enforce: false)]\n{$box}", "{\$s === 'b' ? <Box /> : null}")->jsCode);
        foreach (['RateLimit(max: 1)', "Middleware('M')", "Service('billing')"] as $guard) {
            // These never ran for a component inside a page
            Assert::throws(static fn () => self::page("#[{$guard}]\n{$box}", '<Box />'), 'not for a component inside a page');
            Assert::throws(static fn () => self::page("#[{$guard}]\n{$box}", "{\$s === 'b' ? <Box /> : null}"), 'not for a component inside a page');
        }
        Assert::throws(static fn () => self::page("#[Auth]\n{$box}", "{\$s === 'b' ? <Box /> : null}"), "the browser can't check");

        Auth::defineGate('admin', static fn (array $user): bool => $user['role'] === 'admin');
        $show = static fn (): string => (string) \Lyn\Runtime\ComponentRegistry::render('Hr2\\GuardedBox');
        \Lyn\Runtime\ComponentRegistry::register('Hr2\\GuardedBox', #[\Lyn\Auth('admin')] static fn (): string => 'inside');
        Auth::logout();
        Assert::notContains('inside', $show(), 'a guest sees nothing of it');
        Auth::login(['id' => 1, 'role' => 'member']);
        Assert::notContains('inside', $show(), 'nor does a user without the ability');
        Auth::login(['id' => 2, 'role' => 'admin']);
        Assert::contains('inside', $show());
    }

    /** H-52: a moved tag of an action can't run other code in the workflows, and none leaves its token behind */
    private function workflowsArePinned(): void
    {
        foreach (glob(dirname(__DIR__) . '/.github/workflows/*.yml') ?: [] as $file) {
            $yaml = (string) file_get_contents($file);
            preg_match_all('/uses:\s*(\S+)(.*)/', $yaml, $uses, PREG_SET_ORDER);
            foreach ($uses as [, $action, $comment]) {
                Assert::true(preg_match('/^[\w.-]+\/[\w.-]+@[0-9a-f]{40}$/', $action) === 1, basename($file) . ": {$action}");
                Assert::true(preg_match('/^ # v?\d/', $comment) === 1, basename($file) . ": {$action} names its version");
            }
            Assert::same(substr_count($yaml, 'actions/checkout@'), substr_count($yaml, 'persist-credentials: false'), basename($file));
        }
    }

    private function admin(mixed ...$options): AdminPanel
    {
        $this->dir = self::tempDir();
        mkdir($this->dir . '/ui');
        return new AdminPanel(...['project' => new \Lyn\Project([$this->dir . '/ui' => 'Hr2\\Admin'], $this->dir . '/cache', $this->dir), 'requireLogin' => $options === [] ? null : true,
            'allowLoopbackDev' => $options === []] + $options);
    }

    private function users(): void
    {
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, role TEXT, password TEXT, totp TEXT)');
        foreach ([1 => 'a', 2 => 'b', 3 => 'c'] as $id => $name) {
            Db::table('users')->insert(['id' => $id, 'name' => $name, 'email' => "{$name}@example.test", 'role' => '',
                'password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'totp' => 'TOTP-SECRET']);
        }
        Permissions::ensureTables();
    }

    private static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_hr2_' . bin2hex(random_bytes(6));
        mkdir($dir);
        return (string) realpath($dir);
    }

    /** Runs $code in a PHP of its own with $tmp as the temp folder, and returns what it prints (or the error). */
    private static function php(string $code, string $tmp): string
    {
        $proc = self::start('try { ' . $code . ' } catch (\Throwable $e) { echo $e->getMessage(); }', $tmp, $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($proc);
        return $out;
    }

    /** @return resource */
    private static function start(string $code, ?string $tmp = null, ?array &$pipes = null)
    {
        $code = 'require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; \Lyn\Autoloader::register(); ' . $code;
        return proc_open([Assert::php(), '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes, null,
            ($tmp !== null ? Os::temp($tmp) : []) + getenv());
    }

    /** @return array{0: resource, 1: int} */
    private static function serve(string $router): array
    {
        $port = HmrBinary::freePort();
        $server = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", $router],
            [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
        for ($i = 0; $i < 100; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $no, $err, 0.1);
            if ($fp !== false) {
                fclose($fp);
                break;
            }
            usleep(50_000);
        }
        return [$server, $port];
    }
}
