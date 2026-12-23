<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin\AdminPanel;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Dev\PortInfo;
use Lyn\Dev\RemoteDemo;
use Lyn\Dev\Studio;
use Lyn\Queue\Queue;
use Lyn\Ui\RemoteRegistry;
use RuntimeException;
use stdClass;

require_once __DIR__ . '/SharedUiFixture.php';

/**
 * docs/studio-api.md is what every port implements, so it must say what lyn-php really sends: its `shapes` blocks are
 * read and compared with the answers of a running app, names and types.
 */
final class StudioApiDocTest
{
    public const CASES = [
        'theNotationIsReadStrictly', 'studioAnswersWhatTheDocumentSays', 'adminAnswersWhatTheDocumentSays', 'answersWithoutAnything', 'everyActionIsDocumented',
        'theTextsAndFeaturesAreTheDocumentedOnes', 'theDocumentedErrors', 'theDemosHeaders', 'theRulesAreThere',
    ];

    /** @var array<string, mixed>|null */
    private static ?array $shapes = null;

    public static function run(): void
    {
        foreach (self::CASES as $case) {
            self::case($case);
        }
    }

    public static function case(string $name): void
    {
        try {
            self::$name();
        } finally {
            SharedUiFixture::clear();
        }
    }

    private static function doc(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/docs/studio-api.md');
    }

    /** @return array<string, mixed> each answer the document describes, by its action */
    private static function shapes(): array
    {
        if (self::$shapes === null) {
            self::$shapes = [];
            preg_match_all('/^```shapes\n(.*?)^```$/ms', self::doc(), $blocks);
            Assert::true(count($blocks[1]) >= 3, 'the document has its shapes');
            foreach ($blocks[1] as $block) {
                foreach (preg_split('/^(?=[a-z][\w\/-]* = )/m', $block, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
                    [$action, $shape] = explode(' = ', $entry, 2);
                    Assert::true(!isset(self::$shapes[$action]), "{$action} is described once");
                    self::$shapes[$action] = self::parse($shape);
                }
            }
        }
        return self::$shapes;
    }

    /** `{name: string, tags?: [string]}` as data; see "How to read them" in the document. */
    private static function parse(string $text): array
    {
        preg_match_all('/"[^"]*"|<\w+>|\w+\??|[{}\[\]|:,]|\S/', $text, $tokens);
        $tokens = $tokens[0];
        $at = 0;
        $expect = static function (string $token) use (&$tokens, &$at): void {
            if (($tokens[$at] ?? null) !== $token) {
                throw new RuntimeException("Expected {$token} before: " . implode(' ', array_slice($tokens, $at, 8)));
            }
            $at++;
        };
        $union = static function () use (&$union, &$tokens, &$at, $expect): array {
            $any = [];
            do {
                $token = $tokens[$at++] ?? 'the end';
                if ($token === '[') {
                    $any[] = ['list' => $union()];
                    $expect(']');
                } elseif ($token === '{') {
                    $fields = [];
                    while (($tokens[$at] ?? '}') !== '}') {
                        $name = $tokens[$at++];
                        if (preg_match('/^(<\w+>|\w+\??)$/D', $name) !== 1 || isset($fields[$name])) {
                            throw new RuntimeException("Not a field's name, or one that is there twice: {$name}");
                        }
                        $expect(':');
                        $fields[$name] = $union();
                        if (($tokens[$at] ?? null) !== '}') {
                            $expect(',');
                        }
                    }
                    $expect('}');
                    $any[] = ['object' => $fields];
                } elseif ($token[0] === '"' || in_array($token, ['string', 'number', 'bool', 'null', 'any', 'true'], true)) {
                    $any[] = $token;
                } else {
                    throw new RuntimeException("Not a type: {$token}");
                }
            } while (($tokens[$at] ?? null) === '|' && $at++ >= 0);
            return $any;
        };
        $shape = $union();
        if (isset($tokens[$at])) {
            throw new RuntimeException('Left over: ' . implode(' ', array_slice($tokens, $at, 8)));
        }
        return $shape;
    }

    /**
     * What is different between a shape and an answer (null: nothing).
     *
     * @param list<mixed> $any the shapes it may have
     * @param array<string, true> $seen the documented fields an answer had, by their path
     */
    private static function problem(array $any, mixed $value, string $path, array &$seen): ?string
    {
        $problems = [];
        foreach ($any as $shape) {
            $here = [];
            $problem = self::problemWith($shape, $value, $path, $here);
            if ($problem === null) {
                $seen += $here;
                return null;
            }
            $problems[] = $problem;
        }
        // The one that says most: about a field inside, rather than "isn't null"
        usort($problems, static fn (string $a, string $b): int => strlen(explode(' ', $b)[0]) <=> strlen(explode(' ', $a)[0]));
        return $problems[0];
    }

    private static function problemWith(mixed $shape, mixed $value, string $path, array &$seen): ?string
    {
        $is = "{$path} is " . substr((string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 80);
        if (is_string($shape)) {
            $fits = match ($shape) {
                'string' => is_string($value),
                'number' => is_int($value) || is_float($value),
                'bool' => is_bool($value),
                'null' => $value === null,
                'true' => $value === true,
                'any' => true,
                default => $value === substr($shape, 1, -1),
            };
            return $fits ? null : "{$is}, not {$shape}";
        }
        if (isset($shape['list'])) {
            if (!is_array($value)) {
                return "{$is}, not a list";
            }
            foreach ($value as $i => $item) {
                $problem = self::problem($shape['list'], $item, "{$path}[{$i}]", $seen);
                if ($problem !== null) {
                    return $problem;
                }
            }
            return null;
        }
        $fields = $shape['object'];
        $other = null;
        foreach ($fields as $name => $types) {
            if ($name[0] === '<') {
                $other = $types;
            }
        }
        if ($value === [] && $other !== null) {
            $value = new stdClass(); // PHP's empty map
        }
        if (!$value instanceof stdClass) {
            return "{$is}, not an object";
        }
        foreach ($fields as $name => $types) {
            $plain = rtrim($name, '?');
            if ($name[0] === '<') {
                continue;
            }
            if (!property_exists($value, $plain)) {
                if ($plain === $name) {
                    return "{$path}.{$plain} is documented but isn't there";
                }
                continue;
            }
            $seen[preg_replace('/\[\d+\]/', '[]', "{$path}.{$plain}")] = true;
            $problem = self::problem($types, $value->$plain, "{$path}.{$plain}", $seen);
            if ($problem !== null) {
                return $problem;
            }
        }
        foreach (get_object_vars($value) as $name => $item) {
            if (isset($fields[$name]) || isset($fields[$name . '?'])) {
                continue;
            }
            if ($other === null) {
                return "{$path}.{$name} isn't in the document";
            }
            $problem = self::problem($other, $item, "{$path}.{$name}", $seen);
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    /** @return list<string> every field of a shape, by its path */
    private static function fields(array $any, string $path): array
    {
        $out = [];
        foreach ($any as $shape) {
            if (isset($shape['list'])) {
                array_push($out, ...self::fields($shape['list'], $path . '[]'));
            }
            foreach ($shape['object'] ?? [] as $name => $types) {
                if ($name[0] !== '<') {
                    $out[] = $path . '.' . rtrim($name, '?');
                    array_push($out, ...self::fields($types, $path . '.' . rtrim($name, '?')));
                }
            }
        }
        return $out;
    }

    /** @param array<string, true> $seen */
    private static function matches(string $action, mixed $answer, array &$seen = []): void
    {
        $shape = self::shapes()[$action] ?? null;
        Assert::true($shape !== null, "docs/studio-api.md describes the answer of {$action}");
        Assert::same(null, self::problem($shape, $answer, $action, $seen), "the answer of {$action} is what docs/studio-api.md says");
    }

    /**
     * Every documented field was in some answer: a field nothing ever sends is as wrong as one that is missing.
     *
     * @param array<string, true> $seen
     * @param list<string> $actions
     */
    private static function allSeen(array $seen, array $actions): void
    {
        $missing = [];
        foreach ($actions as $action) {
            foreach (self::fields(self::shapes()[$action], $action) as $field) {
                if (!isset($seen[$field])) {
                    $missing[$field] = true;
                }
            }
        }
        $missing = array_diff_key($missing, array_flip(SharedUiFixture::NOT_HERE['fields']));
        Assert::same([], array_keys($missing), 'documented fields that no answer had');
    }

    /** The test itself: a wrong document or answer is noticed. */
    private static function theNotationIsReadStrictly(): void
    {
        foreach (['{a: string' => 'Expected ,', '{a string}' => 'Expected :', '{a: text}' => 'Not a type: text', '[string' => 'Expected ]', '{a: string} b' => 'Left over: b',
            '{a: string, a: bool}' => "Not a field's name", '{1-2: string}' => 'Expected :', '' => 'Not a type', '{a: string b: bool}' => 'Expected ,'] as $wrong => $why) {
            Assert::throws(static fn (): array => self::parse($wrong), $why, $wrong);
        }
        $shape = self::parse('{id: number|string, kind: "a"|"b", tags?: [{n: number}], map: {<name>: bool}, ok: true}');
        $check = static function (string $json) use ($shape): ?string {
            $seen = [];
            return self::problem($shape, json_decode($json), 'x', $seen);
        };
        Assert::same(null, $check('{"id":1,"kind":"a","map":{"any":true},"ok":true}'));
        Assert::same(null, $check('{"id":"1","kind":"b","tags":[],"map":[],"ok":true}'), "PHP's empty map");
        foreach ([
            '{"id":"1","kind":"c","map":{},"ok":true}' => 'x.kind is "c"',
            '{"id":null,"kind":"a","map":{},"ok":true}' => 'x.id is null',
            '{"id":1,"kind":"a","map":{},"ok":false}' => 'x.ok is false, not true',
            '{"id":1,"kind":"a","map":{"a":1},"ok":true}' => 'x.map.a is 1, not bool',
            '{"id":1,"kind":"a","map":{},"ok":true,"more":1}' => "x.more isn't in the document",
            '{"id":1,"kind":"a","map":{}}' => "x.ok is documented but isn't there",
            '{"id":1,"kind":"a","map":{},"ok":true,"tags":[{"n":"5"}]}' => 'x.tags[0].n is "5", not number',
            '{"id":1,"kind":"a","map":{},"ok":true,"tags":{"n":5}}' => 'not a list',
            '[]' => 'not an object',
        ] as $json => $why) {
            Assert::contains($why, (string) $check($json));
        }
    }

    private static function studioAnswersWhatTheDocumentSays(): void
    {
        $f = new SharedUiFixture();
        try {
            $seen = [];
            foreach ($f->answers()['studio'] as $address => $answer) {
                self::matches(explode('?', $address)[0], $answer, $seen);
            }
            $ask = static function (string $action, ?array $body = null) use ($f, &$seen): mixed {
                $answer = SharedUiFixture::data($f->studio($action, $body), $action);
                self::matches(explode('?', $action)[0], $answer, $seen);
                return $answer;
            };
            $ask('impersonation/start', ['id' => 2]);
            $ask('impersonation');
            $ask('impersonation/stop', []);
            $ask('env/reveal', ['key' => 'APP_NAME']);
            $ask('db/query', ['sql' => 'SELECT * FROM users']);
            $ask('db/query', ['sql' => "UPDATE users SET role = 'viewer' WHERE id = 3", 'allowWrite' => true]);
            Db::statement('CREATE TABLE "order-items" (id INTEGER PRIMARY KEY, "naïve ""x""" TEXT)');
            $ask('db/tables');
            $ask('db/rows?table=order-items');
            $ask('migrations/run', []);
            $ask('migrations');
            $ask('migrations/rollback', []);
            Db::connect('sqlite::memory:', name: 'reports');
            $ask('db/connections');
            Assert::same(true, $ask('migrations?connection=reports')->runnable);
            $ask('db/tables?connection=reports');
            $ask('live/send', ['channel' => 'orders', 'payload' => '{"id": 2}']);
            $ask('live');
            $ask('schedules/run', ['id' => '0:clean-up']);
            $ask('schedules');
            $ask('mail/clear', []);
            $ask('mail');
            $failed = Queue::failed()[0]['id'];
            $ask('queue/retry', ['id' => $failed]);
            $ask('queue/work', []);
            $ask('queue/retry', ['all' => true]);
            $ask('queue/work', []);
            $ask('queue');
            $ask('queue/forget', ['id' => (string) Queue::failed()[0]['id']]);
            $ask('queue/forget', ['all' => true]);
            $ask('cache/forget', ['key' => 'cards.kept']);
            $ask('cache/flush', []);
            $ask('ui/add', ['name' => 'Pagination']);
            $ask('ui/remote/install', ['file' => 'components/Feedback/StatusBadge/component/StatusBadge.lyn', 'repo' => 'lynjsx/php-components', 'branch' => 'main']);
            Db::statement('CREATE TABLE books (id INTEGER PRIMARY KEY, title TEXT)');
            $ask('ui/crud', ['model' => 'Book', 'fields' => 'title:string']);
            $ask('ui/export', ['file' => 'ui/components/Card.lyn']);
            file_put_contents($f->dir . '/ui/components/Uses.lyn', "<?php\nnamespace {$f->ns}\\Ui\\Components;\nfunction Uses(): mixed { return <Card title=\"x\" />; }\n");
            $ask('ui/export', ['file' => 'ui/components/Uses.lyn']);
            $ask('ui/install', ['bundle' => (string) json_encode(['schema' => 'lyn-ui/v1', 'name' => 'Added',
                'source' => "<?php\nnamespace X;\nfunction Added(): mixed { return <b>1</b>; }\n"])]);
            // A library whose list has the wrong types, one without a list, and an empty one
            $sha = ['status' => 200, 'body' => (string) json_encode(['sha' => SharedUiFixture::COMMIT, 'tree' => [['type' => 'blob', 'path' => 'Loose.lyn'], ['type' => 'blob', 'path' => 'components/2026/Pill/component/Pill.lyn'], 7]])];
            $junk = ['components' => [['file' => 'A.lyn', 'name' => ['x'], 'version' => 2, 'description' => ['a' => 1], 'category' => 2026, 'author' => null, 'tags' => ['ok', ['no'], null, 5], 'website' => ['https://x.example'],
                'contributor' => ['name' => ['x'], 'website' => 'javascript:alert(1)', 'date' => 20261210], 'demo' => 1, 'docs' => '../../etc/passwd'], ['file' => ['B.lyn']], 'C.lyn', null]];
            set_error_handler(static fn (int $no, string $message): never => throw new \ErrorException($message));
            try {
                foreach ([
                    'A' => static fn (string $url): array => str_contains($url, 'registry.json') ? ['status' => 200, 'body' => (string) json_encode($junk)] : $sha,
                    'Pill,Loose' => static fn (string $url): array => str_contains($url, 'registry.json') ? ['status' => 404, 'body' => ''] : $sha,
                    '' => static fn (string $url): array => ['status' => 404, 'body' => ''],
                ] as $names => $fetcher) {
                    RemoteRegistry::setFetcher($fetcher);
                    $list = $ask('ui/remote?refresh=1');
                    Assert::same($names, implode(',', array_column($list->items, 'name')));
                    Assert::same($names === '', $list->commit === null);
                    if ($names === 'A') {
                        Assert::same(['2', '', '2026', 'lynjsx', null, '20261210', ['ok', '5'], null, null], array_values(array_diff_key(get_object_vars($list->items[0]), array_flip(['name', 'file', 'faq', 'image', 'imageUrl', 'kind', 'installed']))));
                    }
                }
            } finally {
                restore_error_handler();
                RemoteRegistry::setFetcher(SharedUiFixture::gitHub(...));
            }
            $ask('profiler/clear', []);
            // A request with everything the profiler can tell about one
            Session::reset();
            $f->app->handle('GET', '/nothing-here', ['Host' => 'localhost:8080', 'Authorization' => 'Bearer x']);
            set_error_handler(static fn (int $no, string $message): never => throw new \ErrorException($message));
            try {
                $f->app->handle('POST', '/_lyn/rpc', ['Host' => 'localhost:8080', 'X-Lyn-Rpc' => '1', 'Content-Type' => 'application/json'], '{"fn":["x"],"args":[]}');
            } finally {
                restore_error_handler();
            }
            Assert::same('batch', $ask('profiler')->entries[0]->route->handler, 'a call without a function name');
            // A table that can't be read: its module isn't there
            Db::reset();
            Db::connect('sqlite:' . $f->dir . '/broken.sqlite');
            Db::statement('CREATE TABLE broken (id INTEGER PRIMARY KEY)');
            Db::pdo()->exec('PRAGMA writable_schema = ON');
            Db::pdo()->exec("UPDATE sqlite_master SET sql = 'CREATE VIRTUAL TABLE broken USING nosuchmodule(id)', rootpage = 0 WHERE name = 'broken'");
            Db::reset();
            Db::connect('sqlite:' . $f->dir . '/broken.sqlite');
            Assert::same(null, $ask('db/tables')->tables[0]->rows);
            self::allSeen($seen, self::studioActions(true));
        } finally {
            $f->remove();
        }
    }

    private static function adminAnswersWhatTheDocumentSays(): void
    {
        $f = new SharedUiFixture();
        try {
            $seen = [];
            foreach ($f->answers()['admin'] as $address => $answer) {
                $action = explode('?', $address)[0];
                if ($action !== 'dev-login' && $action !== 'docs') {
                    self::matches($action, $answer, $seen);
                }
            }
            $ask = static function (string $action, array $body, string $method = 'POST') use ($f, &$seen): mixed {
                $answer = SharedUiFixture::data($f->admin($action, $body, $method), $action);
                self::matches($action, $answer, $seen);
                return $answer;
            };
            $ask('rbac/permissions', ['key' => 'cards.burn', 'label' => 'Burn cards']);
            $ask('rbac/permissions', ['key' => 'cards.burn'], 'DELETE');
            $role = $ask('rbac/roles', ['name' => 'Night shift', 'permissions' => ['cards.*']])->role;
            $group = $ask('rbac/groups', ['name' => 'Night', 'roleIds' => [$role->id], 'memberIds' => ['1', 'someone@else']])->group;
            $ask('rbac/groups', ['id' => $group->id], 'DELETE');
            $ask('rbac/roles', ['id' => (string) $role->id], 'DELETE');
            self::allSeen($seen, ['schema', 'rbac', 'rbac/permissions', 'rbac/roles', 'rbac/groups', 'rbac/inspect']);

            // What the bullet points under the schema say
            $schema = SharedUiFixture::data($f->admin('schema'), 'schema');
            $registered = array_values(array_filter($schema->items, static fn (stdClass $i): bool => $i->id === 'registered:rebuild'))[0];
            Assert::same(['admin_rpc', 'registered', '', ''], [$registered->kind, $registered->discovery, $registered->icon, $registered->description]);
            $sources = [];
            foreach ($schema->items as $item) {
                foreach ($item->params as $param) {
                    $sources[explode(':', $item->id)[0]][$param->source] = true;
                }
            }
            Assert::same(['arg' => true], $sources['rpc'] ?? null, 'a server function takes arguments');
            Assert::same(['query' => true, 'file' => true, 'body' => true], $sources['endpoint'] ?? null, 'an endpoint says where it takes each from');
            foreach ($schema->groups as $group) {
                Assert::true($group->types instanceof stdClass, "{$group->name}: types is a map");
                Assert::same($group->count, array_sum(get_object_vars($group->types)));
            }
        } finally {
            $f->remove();
        }
    }

    /** Without a database, a queue, .env, pages or migrations the answers have the same shape. */
    private static function answersWithoutAnything(): void
    {
        SharedUiFixture::clear();
        $dir = (string) realpath(sys_get_temp_dir()) . '/lyn_apidoc_' . bin2hex(random_bytes(5));
        mkdir($dir . '/ui', 0777, true);
        file_put_contents($dir . '/lyn.json', (string) json_encode(['sources' => ['ui' => 'Sd' . bin2hex(random_bytes(4))]]));
        try {
            $app = (new \Lyn\Http\App(\Lyn\Project::fromConfigFile($dir . '/lyn.json')))->hot();
            $call = ['Host' => 'localhost', 'X-Lyn-Studio' => '1'];
            foreach (['overview', 'routes', 'graph', 'services', 'middlewares', 'impersonation', 'db/connections', 'db/tables', 'migrations', 'queue', 'live', 'schedules', 'mail', 'cache', 'profiler',
                'ui/catalog', 'diagnostics'] as $action) {
                self::matches($action, SharedUiFixture::data($app->handle('GET', Studio::PREFIX . '/api/' . $action, $call), $action));
            }
            foreach (['schema', 'rbac'] as $action) {
                self::matches($action, SharedUiFixture::data($app->handle('GET', AdminPanel::PREFIX . '/api/' . $action, ['Host' => 'localhost', 'X-Lyn-Admin' => '1']), $action));
            }
            Db::connect('sqlite::memory:'); // a database with nothing in it
            foreach (['overview', 'db/connections', 'db/tables', 'migrations', 'queue', 'live', 'impersonation'] as $action) {
                self::matches($action, SharedUiFixture::data($app->handle('GET', Studio::PREFIX . '/api/' . $action, $call), $action));
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** @return list<string> the actions in lyn-php's code; $json: only those that answer JSON */
    private static function studioActions(bool $json = false): array
    {
        preg_match('/function handleApi.*?return match \(\$action\) \{(.*?)default =>/s', (string) file_get_contents(dirname(__DIR__) . '/src/Dev/Studio.php'), $m);
        preg_match_all("/^ {16}'([a-z\\/]+)' => /m", $m[1] ?? '', $actions);
        Assert::true(count($actions[1]) > 30, 'the actions are found in Studio.php');
        return array_values(array_filter($actions[1], static fn (string $a): bool => !$json || $a !== 'ui/remote/demo'));
    }

    private static function everyActionIsDocumented(): void
    {
        preg_match('/^### Actions\n(.*?)^### /ms', self::doc(), $section);
        preg_match_all('/^\| `([a-z\/]+)` \| (read|studio call|mutation|frame) \|/m', $section[1], $rows, PREG_SET_ORDER);
        $documented = array_column($rows, 2, 1);
        $code = self::studioActions();
        sort($code);
        $names = array_values(array_diff(array_keys($documented), SharedUiFixture::NOT_HERE['actions']));
        sort($names);
        Assert::same($code, $names, 'the table lists the actions there are');
        // What only other ports have: described, and unknown here
        $f = new SharedUiFixture();
        try {
            foreach (SharedUiFixture::NOT_HERE['actions'] as $action) {
                Assert::true(isset($documented[$action], self::shapes()[$action]), "{$action} is in the document");
                foreach ([null, []] as $body) {
                    $answer = $f->studio($action, $body);
                    Assert::same([404, '{"error":"Unknown studio endpoint"}'], [$answer->status, trim($answer->body)], "lyn-php has no {$action}");
                }
                unset($documented[$action]);
            }
        } finally {
            $f->remove();
        }
        $source = (string) file_get_contents(dirname(__DIR__) . '/src/Dev/Studio.php');
        foreach ($documented as $action => $guard) {
            preg_match("/^\\s+'" . preg_quote($action, '/') . "' => (.*)$/m", $source, $m);
            $has = str_contains($m[1], 'requireMutation') ? 'mutation' : (str_contains($m[1], 'requireStudioCall') ? 'studio call' : (str_contains($m[1], 'requireSameOriginFrame') ? 'frame' : 'read'));
            Assert::same($has, $guard, "the guard of {$action}");
            if ($guard !== 'frame') {
                Assert::true(isset(self::shapes()[$action]), "the answer of {$action} is described");
            }
        }
    }

    private static function theTextsAndFeaturesAreTheDocumentedOnes(): void
    {
        $doc = self::doc();
        preg_match('/Names \(tab\.section\):\n\s+`([^`]+)`/', $doc, $m);
        $features = preg_split('/\s+/', trim($m[1] ?? '')) ?: [];
        Assert::same(PortInfo::STUDIO_FEATURES, array_values(array_diff($features, SharedUiFixture::NOT_HERE['features'])), "Studio's features");
        Assert::same(SharedUiFixture::NOT_HERE['features'], array_values(array_diff($features, PortInfo::STUDIO_FEATURES)), 'and those of other ports');
        foreach (SharedUiFixture::NOT_HERE['text'] as $key) {
            Assert::contains("`{$key}`", $doc);
            Assert::true(!isset(PortInfo::studioText()[$key]), "lyn-php has no text {$key}");
        }
        preg_match('/^### `features` \(Admin\)\n\n`([^`]+)`/m', $doc, $m);
        Assert::same(PortInfo::ADMIN_FEATURES, preg_split('/\s+/', trim($m[1] ?? '')), "Admin's features");
        $keys = static function (string $from, string $to) use ($doc): array {
            $part = explode($to, explode($from, $doc, 2)[1] ?? '', 2)[0];
            preg_match_all('/^\| `(\w+)` \|/m', $part, $m);
            return $m[1];
        };
        Assert::same(array_keys(PortInfo::studioText()), $keys('| Key | Where | lyn-php |', 'The exact lyn-php texts'), 'the texts of Studio');
        Assert::same(array_keys(PortInfo::adminText()), $keys('| Key | Where | Kind |', '### `features` (Admin)'), 'the texts of Admin');
        foreach (PortInfo::studioText() as $key => $text) {
            preg_match('/^\| `' . $key . '` \| [^|]+ \| `(.*)` \|$/m', $doc, $m);
            $shown = array_map(trim(...), explode('...', $m[1] ?? 'not in the table'));
            foreach ($shown as $piece) {
                Assert::contains($piece, trim($text), "{$key} in the document");
            }
        }
        preg_match('/Section\s+ids, in this order: `([^`]+)`/', $doc, $m);
        Assert::same(array_column(PortInfo::adminDocs()['sections'], 'id'), explode(' ', $m[1] ?? ''), 'the sections of the Docs tab');
    }

    /** The "Refused with" column. */
    private static function theDocumentedErrors(): void
    {
        $f = new SharedUiFixture();
        try {
            foreach ([
                ['impersonation/start', [], 400], ['impersonation/start', ['id' => 999], 404], ['impersonation/start', ['id' => []], 422],
                ['env/reveal', ['key' => 'NOT_THERE'], 404], ['env/reveal', ['key' => ['a']], 422],
                ['db/rows?table=nope', null, 404], ['db/query', ['sql' => ' '], 400], ['db/query', ['sql' => 'DELETE FROM users'], 403],
                ['db/query', ['sql' => 'SELECT nope FROM users'], 500],
                ['db/query', ['sql' => 'DELETE FROM users', 'allowWrite' => 'yes'], 422],
                ['queue/retry', [], 400], ['queue/retry', ['id' => 99999], 404], ['queue/retry', ['id' => 'abc'], 422], ['queue/forget', [], 400], ['queue/forget', ['id' => 99999], 404],
                ['live/send', [], 400, 'A channel is required'], ['live/send', ['channel' => 'orders', 'payload' => '{oops'], 422, '"payload" isn\'t valid JSON'],
                ['live/send', ['channel' => 'orders', 'payload' => str_repeat(' ', 65537)], 422, '"payload" is longer than 64 KiB'],
                ['live/send', ['channel' => 'orders:{id}'], 422, '"orders:{id}" stands for many channels: write the name of one'],
                ['schedules/run', [], 400, 'An id is required'], ['schedules/run', ['id' => 'nope'], 404, 'No task has this id'],
                ['mail/message', null, 400, 'An id is required'], ['mail/message?id=nope', null, 404, 'This mail is no longer kept'],
                ['db/tables?connection=reports', null, 404, 'No connection is called "reports"'],
                ['queue/work', ['maxJobs' => 'many'], 422], ['cache/forget', [], 422], ['ui/remote/preview', null, 400],
                ['ui/remote/install', [], 400], ['ui/remote/install', ['file' => 'x.lyn', 'commit' => 'main'], 422], ['ui/add', [], 400], ['ui/crud', [], 400],
                ['ui/export', ['file' => '../x.lyn'], 400], ['ui/export', ['file' => 'ui/none.lyn'], 404], ['ui/install', [], 400], ['nothing', null, 404],
            ] as $try) {
                [$action, $body, $status] = $try;
                $answer = $f->studio($action, $body);
                Assert::same($status, $answer->status, "{$action} " . substr((string) json_encode($body), 0, 200) . ": {$answer->body}");
                $error = json_decode($answer->body)->error ?? null;
                Assert::true(is_string($error), "{$action} says why");
                if (isset($try[3])) {
                    // The same words in every port: those of the document
                    Assert::same($try[3], $error);
                    Assert::contains(str_starts_with($action, 'db/') ? (string) json_encode($error) : "`{$error}`", self::doc());
                }
            }
            $f->admin('dev-login', ['id' => 1]);
            foreach ([
                ['rbac/permissions', [], 'POST', 422], ['rbac/permissions', [], 'DELETE', 400], ['rbac/roles', ['name' => 'x', 'permissions' => 'all'], 'POST', 422],
                ['rbac/roles', [], 'DELETE', 400], ['rbac/roles', ['id' => 12345, 'name' => 'x'], 'POST', 422], ['rbac/groups', [], 'DELETE', 400], ['rbac/groups', ['name' => ''], 'POST', 422],
                ['rbac/inspect', null, 'GET', 400], ['rbac/inspect?userId=999', null, 'GET', 404],
            ] as [$action, $body, $method, $status]) {
                $answer = $f->admin($action, $body, $method);
                Assert::same($status, $answer->status, "{$method} {$action} " . json_encode($body) . ": {$answer->body}");
                $decoded = json_decode($answer->body);
                Assert::true($decoded->ok === false && is_string($decoded->error), "{$action} says why");
            }
            Db::reset();
            foreach (['db/rows?table=users' => null, 'db/query' => ['sql' => 'SELECT 1'], 'migrations/run' => [], 'migrations/rollback' => [], 'queue/work' => [], 'queue/retry' => ['id' => 1], 'queue/forget' => ['id' => 1]] as $action => $body) {
                Assert::same(400, $f->studio($action, $body)->status, "{$action} without a database");
            }
        } finally {
            $f->remove();
        }
    }

    private static function theDemosHeaders(): void
    {
        preg_match('/^### Remote demos\n(.*?)^### /ms', self::doc(), $section);
        $text = (string) preg_replace('/\s+/', ' ', $section[1] ?? '');
        foreach (RemoteDemo::HEADERS as $name => $value) {
            Assert::contains("`{$name}: {$value}`", $text);
        }
        $page = (string) file_get_contents(dirname(__DIR__) . '/src/Dev/ui/studio.html');
        Assert::contains('sandbox="allow-scripts" referrerpolicy="no-referrer"', $page);
        Assert::notContains('allow-same-origin', $page);
    }

    /** What the reviews asked the contract to say. */
    private static function theRulesAreThere(): void
    {
        $doc = (string) preg_replace('/\s+/', ' ', self::doc());
        foreach (['**Numbers are JSON numbers**', '**`website` is an `http:` or `https:` URL or `null`.**', '**Ids are numbers or texts**', 'runs code from a repository', "**Slugs are unique**", 'the kind `admin_rpc`', '**`overview` never fails because of the database.**', '**When unsure, hide.**', "counts as another site's**"] as $rule) {
            Assert::contains($rule, $doc);
        }
        foreach (['ui/Api', 'bootstrap.php', '"registered",', 'effectivePermissions, check'] as $old) {
            Assert::notContains($old, $doc);
        }
        $other = (string) file_get_contents(dirname(__DIR__) . '/docs/contributing-components.md');
        Assert::notContains('isolated sandbox', $other, "it isn't one");
        Assert::contains('code from a repository', $other);
    }
}
