<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Live\Live;
use Lyn\Live\MercureTransport;
use Lyn\Live\RedisTransport;
use Lyn\Project;

final class LiveTransportTest
{
    public function run(): void
    {
        try {
            $this->testRespCodecAndDsn();
            $this->testRedisTransport();
            $this->testMercureTransport();
            $this->testSseEndpointAndMercureHub();
        } finally {
            Live::reset();
        }
    }

    private function testRespCodecAndDsn(): void
    {
        Assert::same("*2\r\n\$4\r\nPING\r\n\$2\r\nhi\r\n", RedisTransport::encodeResp(['PING', 'hi']));

        $feed = static function (string $wire): mixed {
            $fp = fopen('php://memory', 'r+');
            fwrite($fp, $wire);
            rewind($fp);
            $val = RedisTransport::readResp($fp);
            fclose($fp);
            return $val;
        };

        Assert::same('OK', $feed("+OK\r\n"));
        Assert::same(42, $feed(":42\r\n"));
        Assert::same('hello', $feed("\$5\r\nhello\r\n"));
        Assert::same(null, $feed("\$-1\r\n"));
        Assert::same(['a', 7, null], $feed("*3\r\n\$1\r\na\r\n:7\r\n\$-1\r\n"));
        Assert::throws(static fn () => $feed("-ERR bad\r\n"), 'Redis error: ERR bad');

        $d1 = RedisTransport::parseDsn('redis://alice:p%40ss@cache.local:6380/3');
        Assert::same('tcp://cache.local:6380', $d1['target']);
        Assert::same('alice', $d1['user']);
        Assert::same('p@ss', $d1['pass']);
        Assert::same(3, $d1['db']);

        $d2 = RedisTransport::parseDsn('rediss://redis.cloud:6380');
        Assert::same('tls://redis.cloud:6380', $d2['target']);

        $d3 = RedisTransport::parseDsn('unix:///tmp/redis.sock');
        Assert::same('unix:///tmp/redis.sock', $d3['target']);
    }

    private function testRedisTransport(): void
    {
        $seq = 0;
        $zsets = [];
        $published = [];
        $commands = [];
        $fakeRedis = static function (array $cmd) use (&$seq, &$zsets, &$published, &$commands): mixed {
            $commands[] = $cmd;
            if ($cmd[0] === 'EVAL') {
                [, , , , $events, $topic, $json, , , $clock] = $cmd;
                $seq = max($seq + 1, (int) $clock);
                $zsets[$events][$seq] = $event = '{"id":' . $seq . ',' . substr($json, 1);
                $published[] = [$topic, $event];
                return $seq;
            }
            return match ($cmd[0]) {
                'GET' => $seq > 0 ? (string) $seq : null,
                'ZRANGEBYSCORE' => array_values(array_filter(
                    $zsets[$cmd[1]] ?? [],
                    static fn (string $_v, int $score): bool => $score > (int) ltrim($cmd[2], '('),
                    ARRAY_FILTER_USE_BOTH,
                )),
                default => null,
            };
        };

        $redis = (new RedisTransport('redis://127.0.0.1:6379', 'app:live', 100, 3600, 1.0, $fakeRedis))
            ->withHub('https://push.example.com', 'super-secret');

        Live::useTransport($redis);
        Assert::same($redis, Live::transport());
        Assert::same(0, Live::latestCursor());

        $before = (int) (microtime(true) * 1000);
        $id1 = Live::publish('orders', ['order' => 101], 'created', now: 1700000001);
        $id2 = Live::publish('chat', ['text' => 'hi'], 'msg', now: 1700000002);
        $id3 = Live::publish('orders', ['order' => 102], 'created', now: 1700000003);

        Assert::true($id1 >= $before && $id1 < $before + 60_000, "numbers follow the clock: {$id1}");
        Assert::true($id1 < $id2 && $id2 < $id3, 'and only go up');
        Assert::same($id3, Live::latestCursor());
        Assert::same(['EVAL', RedisTransport::PUBLISH, '3', 'app:live:seq', 'app:live:ch:orders', 'app:live:pubsub:orders',
            '{"channel":"orders","event":"created","payload":{"order":101},"createdAt":1700000001}', '100', '3600'], array_slice($commands[1], 0, 9),
            'an event is numbered, stored and announced in one step');
        Assert::same(3, count($published), 'PUBLISH called for every live event');
        Assert::same(['app:live:pubsub:orders', '{"id":' . $id1 . ',"channel":"orders","event":"created","payload":{"order":101},"createdAt":1700000001}'], $published[0]);

        $batch = Live::since(['orders'], afterId: $id1);
        Assert::same($id3, $batch['cursor']);
        Assert::same(1, count($batch['events']));
        Assert::same(['order' => 102], $batch['events'][0]['payload']);

        // Redis lost its data, and a page that is open asks for what came after the last event it saw
        [$seq, $zsets] = [0, []];
        usleep(5000);
        $id4 = Live::publish('orders', ['order' => 103], 'created');
        $batch = Live::since(['orders'], afterId: $id3);
        Assert::same([$id4, 1], [$batch['cursor'], count($batch['events'])], 'the next event is newer than what it saw');
        Assert::same('0', (static function () use (&$commands, $fakeRedis): string {
            (new RedisTransport('redis://127.0.0.1:6379', 'x', 10, -1, 1.0, $fakeRedis))->publish('a', 'b');
            return end($commands)[8];
        })(), 'no limit in time');

        $hub = Live::hubConnectionFor(['orders']);
        Assert::same('https://push.example.com', $hub['hub'] ?? null);
        Assert::true(is_string($hub['token'] ?? null) && str_contains($hub['token'], '.'));
        Assert::same(0, Live::prune());
    }

    private function testMercureTransport(): void
    {
        $jwt = MercureTransport::signJwt(['mercure' => ['subscribe' => ['t1']], 'exp' => 2000000000], 'k1');
        $claims = MercureTransport::verifyJwt($jwt, 'k1', now: 1999999000);
        Assert::same(['t1'], $claims['mercure']['subscribe'] ?? null, 'HS256 JWT verifies');
        Assert::same(null, MercureTransport::verifyJwt($jwt, 'wrong-key', now: 1999999000), 'bad key rejected');
        Assert::same(null, MercureTransport::verifyJwt($jwt, 'k1', now: 2000000010), 'expired JWT rejected');

        $sent = [];
        $mercure = new MercureTransport(
            hubUrl: 'https://hub.example.com/.well-known/mercure',
            publisherJwtKey: 'pub-secret',
            subscriberJwtKey: 'sub-secret',
            topicPrefix: 'https://app.test/live/',
            privateUpdates: true,
            httpSender: static function (string $url, array $headers, string $body) use (&$sent): array {
                $sent[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
                return ['status' => 200, 'body' => 'urn:uuid:123'];
            },
        );

        Live::useTransport($mercure);
        $before = (int) floor(microtime(true) * 1000) * 1000;
        $id = Live::publish('shifts', ['shiftId' => 9], 'updated', now: 1700001000);
        // Time-based ids (ms * 1000), so ids from different FPM workers still increase over time
        Assert::true($id >= $before && $id < $before + 60_000_000, 'Mercure cursor id is time-based');
        Assert::true(Live::publish('shifts', null, 'updated', now: 1700001000) > $id, 'ids increase within a process');
        array_pop($sent);
        Assert::same(1, count($sent));
        Assert::same('https://hub.example.com/.well-known/mercure', $sent[0]['url']);
        Assert::contains('Bearer ', $sent[0]['headers']['Authorization']);
        parse_str($sent[0]['body'], $form);
        Assert::same('https://app.test/live/shifts', $form['topic'] ?? null);
        Assert::same('on', $form['private'] ?? null);

        $pubToken = substr($sent[0]['headers']['Authorization'], 7);
        $pubClaims = MercureTransport::verifyJwt($pubToken, 'pub-secret', now: 1700001005);
        Assert::same(['https://app.test/live/shifts'], $pubClaims['mercure']['publish'] ?? null);

        $hub = Live::hubConnectionFor(['shifts', 'job:5']);
        Assert::contains('topic=https%3A%2F%2Fapp.test%2Flive%2Fshifts', $hub['hubUrl'] ?? '');
        Assert::contains('authorization=', $hub['hubUrl'] ?? '');
        $subClaims = MercureTransport::verifyJwt((string) $hub['token'], 'sub-secret');
        Assert::same(['https://app.test/live/shifts', 'https://app.test/live/job%3A5'], $subClaims['mercure']['subscribe'] ?? null);

        Assert::same(2, Live::prune(10, now: 1700001020));
    }

    private function testSseEndpointAndMercureHub(): void
    {
        $tmp = sys_get_temp_dir() . '/lyn_live_sse_' . bin2hex(random_bytes(4));
        mkdir($tmp . '/ui/Pages', 0777, true);
        file_put_contents($tmp . '/ui/Pages/Index.lyn', "<?php\nnamespace LiveSse\\Ui\\Pages;\nfunction Index(): mixed { return <p>ok</p>; }\n");

        try {
            $project = new Project([$tmp . '/ui' => 'LiveSse\\Ui'], $tmp . '/.lyn-cache', $tmp, pages: $tmp . '/ui/Pages');
            $app = new App($project);

            Live::reset();
            Live::channel('alerts', static fn (): bool => true);
            $mercure = new MercureTransport(
                hubUrl: 'https://hub.example.com/.well-known/mercure',
                publisherJwtKey: 'pub-key',
                subscriberJwtKey: 'sub-key',
                httpSender: static fn (): array => ['status' => 200, 'body' => 'ok'],
            );
            Live::useTransport($mercure);
            $alertId = Live::publish('alerts', ['msg' => 'Server warm'], 'alert');

            // JSON poll includes Mercure hubUrl
            $jsonRes = $app->handle('GET', '/_lyn/live?channels=alerts&since=0');
            Assert::same(200, $jsonRes->status);
            $decoded = json_decode($jsonRes->body, true);
            Assert::contains('.well-known/mercure?topic=', $decoded['hubUrl'] ?? '');

            // Native SSE mode via ?stream=1
            $sseRes = $app->handle('GET', '/_lyn/live?channels=alerts&since=0&stream=1');
            Assert::same(200, $sseRes->status);
            Assert::contains('text/event-stream', $sseRes->headers['Content-Type'] ?? '');
            Assert::contains("id: {$alertId}\ndata: ", $sseRes->body);
            Assert::contains('Server warm', $sseRes->body);

            // Last-Event-ID header resumes past that event with heartbeat comment
            $sseEmpty = $app->handle('GET', '/_lyn/live?channels=alerts', headers: [
                'accept' => 'text/event-stream',
                'last-event-id' => (string) $alertId,
            ]);
            Assert::same(200, $sseEmpty->status);
            Assert::contains(": cursor {$alertId}", $sseEmpty->body);
        } finally {
            self::rmdir($tmp);
        }
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir . '/' . $e;
            is_dir($p) ? self::rmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
