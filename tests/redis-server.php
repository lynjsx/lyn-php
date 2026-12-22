<?php

declare(strict_types=1);

/*
 * The part of Redis that the cache and Live use, for the tests on a machine without Redis: php tests/redis-server.php
 * <port>.
 * LYN_TEST_REDIS_DSN names a real server instead (the workflow's APCu job has one).
 */

$srv = stream_socket_server('tcp://127.0.0.1:' . (int) $argv[1], $no, $err) ?: exit(1);
$data = []; // name => [text, ends at (float) or null]
$bulk = static fn (?string $s): string => $s === null ? "$-1\r\n" : '$' . strlen($s) . "\r\n{$s}\r\n";
$clients = [];
while (true) {
    $ready = [$srv, ...$clients];
    $none = null;
    if (!stream_select($ready, $none, $none, 30)) {
        exit(0); // nobody asked for half a minute: the test that started it is gone
    }
    foreach ($ready as $sock) {
        if ($sock === $srv) {
            $clients[] = stream_socket_accept($srv);
            continue;
        }
        $head = fgets($sock);
        if ($head === false) {
            $clients = array_filter($clients, static fn ($c): bool => $c !== $sock);
            fclose($sock);
            continue;
        }
        $args = [];
        for ($i = 0; $i < (int) substr($head, 1); $i++) {
            $len = (int) substr((string) fgets($sock), 1);
            $args[] = substr((string) stream_get_contents($sock, $len + 2), 0, $len);
        }
        $now = microtime(true);
        $data = array_filter($data, static fn (array $v): bool => $v[1] === null || $v[1] > $now);
        $key = $args[1] ?? '';
        $options = array_map('strtoupper', array_slice($args, 3));
        $ex = array_search('EX', $options, true);
        fwrite($sock, match (strtoupper($args[0])) {
            'GET' => $bulk($data[$key][0] ?? null),
            'SET' => (static function () use (&$data, $key, $args, $options, $ex, $now, $bulk): string {
                if (in_array('NX', $options, true) && isset($data[$key])) {
                    return $bulk(null);
                }
                $data[$key] = [$args[2], $ex === false ? null : $now + (int) $options[$ex + 1]];
                return "+OK\r\n";
            })(),
            'DEL' => (static function () use (&$data, $args): string {
                $before = count($data);
                $data = array_diff_key($data, array_flip(array_slice($args, 1)));
                return ':' . ($before - count($data)) . "\r\n";
            })(),
            'INCRBY' => (static function () use (&$data, $key, $args): string {
                $old = filter_var($data[$key][0] ?? '0', FILTER_VALIDATE_INT);
                if ($old === false) {
                    return "-ERR value is not an integer or out of range\r\n";
                }
                $data[$key] = [(string) ($old + (int) $args[2]), $data[$key][1] ?? null];
                return ":{$data[$key][0]}\r\n";
            })(),
            'EXPIRE' => (static function () use (&$data, $key, $args, $now): string {
                if (!isset($data[$key])) {
                    return ":0\r\n";
                }
                $data[$key][1] = $now + (int) $args[2];
                return ":1\r\n";
            })(),
            'TTL' => ':' . (!isset($data[$key]) ? -2 : ($data[$key][1] === null ? -1 : (int) ceil($data[$key][1] - $now))) . "\r\n",
            'STRLEN' => ':' . strlen($data[$key][0] ?? '') . "\r\n",
            // Two steps, so that a caller that forgets the cursor is caught. The second gives every name: Redis may
            // repeat some, and never misses one that was there all the time, also when others are deleted meanwhile
            'SCAN' => (static function () use ($data, $args, $bulk): string {
                // Redis's patterns: * and ? stand for others, and a \ before one means the character itself
                $like = '/^' . preg_replace_callback('/\\\\(.)|[*?]|[^\\\\*?]+/s', static fn (array $m): string => match (true) {
                    isset($m[1]) => preg_quote($m[1], '/'),
                    $m[0] === '*' => '.*',
                    $m[0] === '?' => '.',
                    default => preg_quote($m[0], '/'),
                }, $args[3]) . '$/Ds';
                $names = array_values(array_filter(array_map('strval', array_keys($data)), static fn (string $k): bool => preg_match($like, $k) === 1));
                $half = intdiv(count($names), 2);
                $part = $args[1] === '0' ? array_slice($names, 0, $half) : $names;
                return "*2\r\n" . $bulk($args[1] === '0' ? '7' : '0') . '*' . count($part) . "\r\n" . implode('', array_map($bulk, $part));
            })(),
            // Sorted sets, as ['value' => score] in the order of the scores
            'ZADD' => (static function () use (&$data, $key, $args): string {
                $set = $data[$key][0] ?? [];
                $set[$args[3]] = (int) $args[2];
                asort($set);
                $data[$key] = [$set, $data[$key][1] ?? null];
                return ":1\r\n";
            })(),
            'ZREMRANGEBYRANK' => (static function () use (&$data, $key, $args): string {
                $set = $data[$key][0] ?? [];
                $gone = max(0, count($set) + (int) $args[3] + 1); // (from 0 to -n, the only way Live asks)
                $data[$key][0] = array_slice($set, $gone, null, true);
                return ":{$gone}\r\n";
            })(),
            'ZREVRANGE' => (static function () use ($data, $key, $args, $options, $bulk): string {
                $set = array_slice(array_reverse($data[$key][0] ?? [], true), (int) $args[2], (int) $args[3] - (int) $args[2] + 1, true);
                $out = [];
                foreach ($set as $value => $score) {
                    array_push($out, (string) $value, ...(in_array('WITHSCORES', $options, true) ? [(string) $score] : []));
                }
                return '*' . count($out) . "\r\n" . implode('', array_map($bulk, $out));
            })(),
            'INCR' => (static function () use (&$data, $key): string {
                $data[$key] = [(string) ((int) ($data[$key][0] ?? 0) + 1), $data[$key][1] ?? null];
                return ":{$data[$key][0]}\r\n";
            })(),
            'PUBLISH' => ":0\r\n",
            default => "-ERR unknown command '{$args[0]}'\r\n",
        });
    }
}
