<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Http\App;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Runtime\Loader;
use Lyn\Runtime\ServerRegistry;

/**
 * JSON endpoints: #[Route] on plain functions, answered by Lyn\Routing\Endpoints through Http\App.
 */
final class EndpointTest
{
    private const SITE = [
        'lyn.json' => '{"sources": {"ui": "Ep\\\\Ui"}, "cache": "cache"}',
        'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Ep\Ui\Pages;
            function Index(): mixed { return <h1>Home</h1>; }
            PHP,
        'ui/Pages/Login.lyn' => <<<'PHP'
            <?php
            namespace Ep\Ui\Pages;
            function Login(): mixed { return <h1>Sign in</h1>; }
            PHP,
        'ui/Api/loans.lyn' => <<<'PHP'
            <?php
            namespace Ep\Ui\Api;

            use Lyn\Http\Response;
            use Lyn\Route;
            use Lyn\Runtime\RpcError;

            const LOANS = [1 => ['id' => 1, 'amount' => 5000.0], 2 => ['id' => 2, 'amount' => 12000.0]];

            #[Route('/api/health')]
            function health(): array { return ['ok' => true]; }

            #[Route('/api/loans')]
            function loans(float $min = 0, array $ids = []): array
            {
                return array_values(array_filter(LOANS, fn ($l) => $l['amount'] >= $min && ($ids === [] || in_array($l['id'], $ids))));
            }

            #[Route('/api/loans/{id}')]
            function loan(int $id): array
            {
                return LOANS[$id] ?? throw new RpcError('Loan not found', 404, data: ['id' => $id]);
            }

            #[Route('/api/loans/{id}/quote')]
            function quote(int $id, float $principal, int $months = 12): array
            {
                return ['id' => $id, 'monthly' => round($principal / $months, 2)];
            }

            #[Route('/api/loans', method: 'POST')]
            function applyForLoan(int $configId, float $amount, string $note = ''): Response
            {
                return Response::json(['configId' => $configId, 'amount' => $amount, 'note' => $note], 201, ['Location' => '/api/loans/3']);
            }

            #[Route('/api/loans/{id}', method: 'DELETE')]
            function cancelLoan(int $id): ?array { return null; }

            #[Route('/api/loans/{id}', method: 'patch')]
            function updateLoan(int $id, array $changes): array { return ['id' => $id] + $changes; }

            #[Route('/api/boom')]
            function boom(): array { throw new \RuntimeException('secret detail'); }

            #[Route('/login', method: 'POST')]
            function login(string $email): array { return ['email' => $email]; }
            PHP,
    ];

    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $app = new App($this->project(self::SITE));
            Assert::same([], self::messages($app->project()->check()), 'the site has no problems');
            $this->testTable($app);
            $this->testGet($app);
            $this->testBody($app);
            $this->testMethods($app);
            $this->testErrors($app);
            $this->testProblems();
            $this->testCompileErrors();
            $this->testList($app);
        } finally {
            Loader::use(null);
            ServerRegistry::reset();
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testTable(App $app): void
    {
        $routes = $app->project()->routes();
        $list = array_map(static fn ($e): string => "{$e->method} {$e->path} {$e->function}", $routes->endpoints());
        Assert::same([
            'GET /api/boom Ep\Ui\Api\boom',
            'GET /api/health Ep\Ui\Api\health',
            'GET /api/loans Ep\Ui\Api\loans',
            'POST /api/loans Ep\Ui\Api\applyForLoan',
            'POST /login Ep\Ui\Api\login',
            'DELETE /api/loans/{id} Ep\Ui\Api\cancelLoan',
            'GET /api/loans/{id} Ep\Ui\Api\loan',
            'PATCH /api/loans/{id} Ep\Ui\Api\updateLoan',
            'GET /api/loans/{id}/quote Ep\Ui\Api\quote',
        ], $list, 'endpoints in matching order: literal paths first');
        Assert::same(2, count($routes->all()), 'functions with #[Route] are not pages');
    }

    private function testGet(App $app): void
    {
        $health = $app->handle('GET', '/api/health');
        Assert::same(200, $health->status);
        Assert::same('{"ok":true}', $health->body);
        Assert::same('application/json; charset=utf-8', $health->headers['Content-Type']);
        Assert::same('no-store', $health->headers['Cache-Control']);

        Assert::same('{"id":2,"amount":12000.0}', $app->handle('GET', '/api/loans/2')->body, 'a {param} is converted to the parameter type');
        Assert::same(
            '[{"id":2,"amount":12000.0}]',
            $app->handle('GET', '/api/loans?min=6000')->body,
            'optional parameters from the query string',
        );
        Assert::same('[{"id":1,"amount":5000.0}]', $app->handle('GET', '/api/loans?ids[]=1&unrelated=x')->body, 'arrays from the query; other keys are ignored');
        Assert::same('{"id":1,"monthly":500.0}', $app->handle('GET', '/api/loans/1/quote?principal=6000')->body, 'required parameters from the query');

        $head = $app->handle('HEAD', '/api/health');
        Assert::same([200, ''], [$head->status, $head->body], 'HEAD is GET without a body');

        $page = $app->handle('GET', '/api/loans/abc');
        Assert::same(404, $page->status, 'a path value of the wrong type matches no endpoint');
        Assert::same(200, $app->handle('GET', '/login')->status, 'GET /login is still the page');
        Assert::contains('Sign in', $app->handle('GET', '/login')->body);
    }

    private function testBody(App $app): void
    {
        $json = ['content-type' => 'application/json'];
        $created = $app->handle('POST', '/api/loans', $json, '{"configId": 2, "amount": 5000}');
        Assert::same(201, $created->status, 'a returned Response is sent as it is');
        Assert::same('/api/loans/3', $created->headers['Location']);
        Assert::same('{"configId":2,"amount":5000.0,"note":""}', $created->body, 'body keys fill parameters by name, with type conversion');

        $patched = $app->handle('PATCH', '/api/loans/1', ['content-type' => 'application/merge-patch+json'], '{"changes": {"amount": 1}}');
        Assert::same('{"id":1,"amount":1}', $patched->body, 'path and body together; +json types count as JSON');

        $deleted = $app->handle('DELETE', '/api/loans/1');
        Assert::same([204, ''], [$deleted->status, $deleted->body], 'null is 204 No Content');

        Assert::same('{"email":"a@b.c"}', $app->handle('POST', '/login', $json, '{"email":"a@b.c"}')->body, 'POST to a page URL reaches the endpoint');
    }

    private function testMethods(App $app): void
    {
        $put = $app->handle('PUT', '/api/loans/1', ['content-type' => 'application/json'], '{}');
        Assert::same(405, $put->status);
        Assert::same('DELETE, GET, PATCH, HEAD', $put->headers['Allow'], 'Allow lists the methods the URL answers');
        $options = $app->handle('OPTIONS', '/api/loans');
        Assert::same([204, 'GET, POST, HEAD'], [$options->status, $options->headers['Allow']]);
        Assert::same('POST, GET, HEAD', $app->handle('DELETE', '/login')->headers['Allow'], 'a page at the URL adds GET');
        Assert::same(405, $app->handle('POST', '/')->status, 'pages still refuse POST');
    }

    private function testErrors(App $app): void
    {
        $json = ['content-type' => 'application/json'];
        $cases = [
            ['GET', '/api/loans/9', [], '', 404, '{"error":"Loan not found","data":{"id":9}}'],
            ['GET', '/api/loans/1/quote', [], '', 400, '{"error":"Missing query parameter \'principal\'"}'],
            ['GET', '/api/loans/1/quote?principal=lots', [], '', 400, '{"error":"Query parameter \'principal\' must be a number"}'],
            ['GET', '/api/loans/1/quote?principal=lots&months=x', [], '', 400, '{"error":"Query parameter \'principal\' must be a number. Query parameter \'months\' must be an integer"}'],
            ['GET', '/api/loans?ids=1', [], '', 400, '{"error":"Query parameter \'ids\' must be an array (name[]=a&name[]=b)"}'],
            ['POST', '/api/loans', [], '{"configId":1,"amount":1}', 415, '{"error":"Send the body as JSON, with Content-Type: application/json"}'],
            ['POST', '/api/loans', ['content-type' => 'application/x-www-form-urlencoded'], 'configId=1', 415, null],
            ['POST', '/api/loans', $json, '{"configId":1', 400, '{"error":"Invalid JSON in request body"}'],
            ['POST', '/api/loans', $json, '[1, 2]', 400, '{"error":"The body must be a JSON object whose keys are the parameters"}'],
            ['POST', '/api/loans', $json, '{"configId":1}', 400, '{"error":"Missing \"amount\" in the request body"}'],
            ['POST', '/api/loans', $json, '{}', 400, '{"error":"Missing \"configId\" and \"amount\" in the request body"}'],
            ['POST', '/api/loans', $json, '{"configId":"one","amount":1}', 400, '{"error":"POST /api/loans: argument #1 ($configId) must be of type int, string given"}'],
            ['POST', '/api/loans', $json, '{"configId":1,"amount":1,"admin":true}', 400, '{"error":"POST /api/loans: unknown argument \'admin\'"}'],
            ['PATCH', '/api/loans/1', $json, '{"id":2,"changes":{}}', 400, '{"error":"\"id\" comes from the path, not the request body"}'],
        ];
        foreach ($cases as [$method, $uri, $headers, $body, $status, $expected]) {
            $response = $app->handle($method, $uri, $headers, $body);
            Assert::same($status, $response->status, "{$method} {$uri} {$body}");
            if ($expected !== null) {
                Assert::same($expected, $response->body, "{$method} {$uri} {$body}");
            }
        }

        $logged = [];
        ServerRegistry::configure(debug: false, logger: static function (\Throwable $e, string $fn) use (&$logged): void {
            $logged[] = "{$fn}: {$e->getMessage()}";
        });
        $boom = $app->handle('GET', '/api/boom');
        Assert::same([500, '{"error":"Internal Server Error"}'], [$boom->status, $boom->body], 'no exception details without debug');
        Assert::same(['Ep\Ui\Api\boom: secret detail'], $logged, 'unexpected errors go to the logger');
        ServerRegistry::configure(debug: true, exceptionMapper: static fn (\Throwable $e) => new \Lyn\Runtime\RpcError('Mapped', 409));
        Assert::same([409, '{"error":"Mapped"}'], [$app->handle('GET', '/api/boom')->status, $app->handle('GET', '/api/boom')->body], 'the exception mapper applies');
        ServerRegistry::reset();
        ServerRegistry::configure(debug: true, logger: static fn () => null);
        Assert::contains('RuntimeException: secret detail (ui/Api/loans.lyn:', $app->handle('GET', '/api/boom')->body, 'debug shows the message, at its line in the .lyn file');
        ServerRegistry::reset();

        $big = $app->handle('POST', '/api/loans', $json + ['content-length' => (string) (ServerRegistry::maxBodyBytes() + 1)], '{}');
        Assert::same(413, $big->status);

        // Less of the body arrived than its Content-Length says: the connection ended on the way
        $cut = $app->handle('POST', '/api/loans', $json + ['content-length' => '3'], '{}');
        Assert::same([400, '{"error":"The request ended before its body was complete"}'], [$cut->status, $cut->body]);
        foreach ([
            [true, '10', null, 'application/x-www-form-urlencoded', 'amount=1'],
            [true, '1', 'Identity', null, ''],
            [false, '8', null, 'application/x-www-form-urlencoded', 'amount=1'],
            [false, null, null, 'application/json', '{}'],
            [false, '', null, 'application/json', '{}'],
            [false, '30', 'gzip', 'application/json', '{}'], // unpacked by the web server: another length
            [false, '900', null, 'Multipart/Form-Data; boundary=x', ''], // PHP reads these itself
        ] as [$expected, $length, $encoding, $type, $body]) {
            Assert::same($expected, \Lyn\Http\Request::isCutShort($length, $encoding, $type, $body), "{$length} {$encoding} {$type}");
        }
        Assert::same(['Content-Type' => 'text/plain'], array_intersect_key(Response::json([], 200, ['Content-Type' => 'text/plain'])->headers, ['Content-Type' => 1]), 'Response::json keeps given headers');
        $text = Response::text('pong', 202);
        Assert::same([202, 'text/plain; charset=utf-8', 'pong'], [$text->status, $text->headers['Content-Type'], $text->body]);
        $rss = Response::make('<rss/>', 'application/rss+xml', 200, ['Cache-Control' => 'max-age=60']);
        Assert::same(['application/rss+xml', 'max-age=60', '<rss/>'], [$rss->headers['Content-Type'], $rss->headers['Cache-Control'], $rss->body]);
    }

    private function testProblems(): void
    {
        $project = $this->project([
            'lyn.json' => '{"sources": {"ui": "Eq\\\\Ui"}, "cache": "cache"}',
            'ui/Pages/Orders.lyn' => "<?php\nnamespace Eq\\Ui\\Pages;\nfunction Orders(): mixed { return <p>x</p>; }\n",
            'ui/Api/a.lyn' => <<<'PHP'
                <?php
                namespace Eq\Ui\Api;
                use Lyn\Route;
                #[Route('/api/x/{id}')]
                function one(int $id): array { return []; }
                #[Route('/api/x/{key}')]
                function two(string $key): array { return []; }
                #[Route('/api/x/{key}', method: 'POST')]
                function three(string $key): array { return []; }
                #[Route('/orders')]
                function orders(): array { return []; }
                #[Route('/api/when')]
                function when(\DateTime $at): array { return []; }
                #[Route('/api/when', method: 'POST')]
                function setWhen(object $at): array { return []; }
                #[Route('/api/when/{at}', method: 'POST')]
                function setWhenPath(array $at): array { return []; }
                PHP,
        ]);
        $all = implode("\n", self::messages($project->check()));
        Assert::contains('two() and Eq\Ui\Api\one() (ui/Api/a.lyn) both answer GET /api/x/{key}', $all, 'two endpoints for one method and URL');
        Assert::notContains('three()', $all, 'another method at the same URL is fine');
        Assert::contains('orders() answers GET /orders, which is the URL of the page <Eq\Ui\Pages\Orders>', $all);
        Assert::contains('Eq\Ui\Api\when() answers GET /api/when, so $at comes from the query string, but it has type \DateTime', $all);
        Assert::contains('so $at comes from the JSON body, but it has type object. Use string, int, float, bool, array or mixed', $all);
        Assert::contains('so $at comes from the path, but it has type array', $all);
    }

    private function testCompileErrors(): void
    {
        $cases = [
            "#[Route('/x', method: 'POST')]\nfunction Page(): mixed { return <p>x</p>; }" => '<Page> is a page, and pages answer GET',
            "#[Route('/x', 'FETCH')]\nfunction f(): array { return []; }" => "A route's method is one of GET, POST, PUT, PATCH, DELETE, not 'FETCH'",
            "#[Route('/x/{id}')]\nfunction f(): array { return []; }" => 'Route /x/{id} has {id}, but f() has no parameter $id',
            "#[Route('/x', method: \$m)]\nfunction f(): array { return []; }" => 'Write the route as plain strings',
        ];
        foreach ($cases as $code => $expected) {
            try {
                \Lyn\Lyn::compileSource("<?php\nuse Lyn\\Route;\n{$code}\n");
                Assert::true(false, "expected a compile error: {$expected}");
            } catch (CompileError $e) {
                Assert::contains($expected, $e->getMessage());
                Assert::same(3, $e->sourceLine, 'the error points at the attribute');
            }
        }
        \Lyn\Lyn::compileSource("<?php\nuse Lyn\\Route;\n#[Route('/x', method: 'GET')]\nfunction P(): mixed { return <p>x</p>; }\n");
        \Lyn\Lyn::compileSource("<?php\nuse Lyn\\Route;\n#[Route(path: '/x/{id}', method: 'put',)]\nfunction f(int \$id, int \$n): array { return []; }\n");
    }

    private function testList(App $app): void
    {
        $list = \Lyn\Cli\Reports::list($app->project(), false);
        Assert::matches('~Endpoints \(9\)\n~', $list);
        Assert::matches('~\n  POST   /api/loans\s+Ep\\\\Ui\\\\Api\\\\applyForLoan\(\)  \{configId, amount, note\}\n~', $list, 'body keys');
        Assert::matches('~\n  GET    /api/loans/\{id\}/quote\s+Ep\\\\Ui\\\\Api\\\\quote\(\)  \?principal&months\n~', $list, 'query parameters');
        $json = json_decode(\Lyn\Cli\Reports::list($app->project(), true), true);
        Assert::same(['method' => 'GET', 'path' => '/api/loans/{id}/quote', 'function' => 'Ep\Ui\Api\quote', 'query' => ['principal', 'months'], 'file' => 'ui/Api/loans.lyn'], $json['endpoints'][8]);
    }

    /** @param array<string, string> $files */
    private function project(array $files): Project
    {
        $dir = sys_get_temp_dir() . '/lyn_endpoints_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->dirs[] = $dir;
        $dir = (string) realpath($dir);
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
        return Project::fromConfigFile("{$dir}/lyn.json");
    }

    /** @param list<CompileError> $problems @return list<string> */
    private static function messages(array $problems): array
    {
        return array_map(static fn (CompileError $e): string => $e->getMessage(), $problems);
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
