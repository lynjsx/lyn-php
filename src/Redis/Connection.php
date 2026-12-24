<?php

declare(strict_types=1);

namespace Lyn\Redis;

use InvalidArgumentException;
use RuntimeException;

/**
 * A small Redis client in plain PHP (no ext-redis): one connection, opened when the first command is sent.
 *
 *     $redis = new Connection('redis://:secret@127.0.0.1:6379/2');
 *     $redis->cmd(['SET', 'greeting', 'hello', 'EX', '60']);
 *
 * `rediss://` (or `tls://`) encrypts the connection and checks the server's certificate and name.
 * Live's RedisTransport and the cache's RedisStore use it.
 */
final class Connection
{
    /** @var resource|null */
    private $socket = null;

    /** @param string $dsn `redis://[user:password@]host[:port][/database]`, `rediss://...` or `unix:///path/to/redis.sock` */
    public function __construct(
        private readonly string $dsn = 'redis://127.0.0.1:6379',
        private readonly float $timeout = 1.5,
    ) {
    }

    /**
     * Sends one command and gives its answer: a string, an int, a list, or null for a missing value.
     *
     * @param list<string> $args
     * @throws RuntimeException when the server can't be reached, or answers with an error
     */
    public function cmd(array $args): mixed
    {
        return $this->roundTrip($this->connect(), $args);
    }

    /**
     * Sends several commands at once and gives their answers in order. One that fails throws, and the connection is
     * opened anew for the next command.
     *
     * @param list<list<string>> $commands
     * @return list<mixed>
     */
    public function cmds(array $commands): array
    {
        $answers = [];
        foreach (array_chunk($commands, 100) as $some) { // (few enough that neither side waits for the other to read)
            $sock = $this->connect();
            $this->write($sock, implode('', array_map(self::encodeResp(...), $some)));
            foreach ($some as $_) {
                $answers[] = $this->read($sock);
            }
        }
        return $answers;
    }

    /** Encodes a Redis command array into a RESP2 wire payload. */
    public static function encodeResp(array $args): string
    {
        $out = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $str = (string) $arg;
            $out .= '$' . strlen($str) . "\r\n" . $str . "\r\n";
        }
        return $out;
    }

    /**
     * Reads one RESP2 reply from a stream resource.
     *
     * @param resource $stream
     */
    public static function readResp($stream): mixed
    {
        $line = fgets($stream);
        if ($line === false) {
            throw new RuntimeException('Redis connection closed unexpectedly');
        }
        $prefix = $line[0] ?? '';
        $body = rtrim(substr($line, 1), "\r\n");

        return match ($prefix) {
            '+' => $body,
            '-' => throw new RuntimeException('Redis error: ' . $body),
            ':' => (int) $body,
            '$' => self::readBulkString($stream, (int) $body),
            '*' => self::readArray($stream, (int) $body),
            default => throw new RuntimeException('Invalid RESP reply prefix: ' . $prefix),
        };
    }

    /**
     * @param resource $sock
     * @param list<string> $args
     */
    private function roundTrip($sock, array $args): mixed
    {
        $this->write($sock, self::encodeResp($args));
        return $this->read($sock);
    }

    /** @param resource $sock */
    private function write($sock, string $payload): void
    {
        $written = @fwrite($sock, $payload);
        if ($written === false || $written < strlen($payload)) {
            $this->close();
            throw new RuntimeException('Failed to write command to Redis');
        }
    }

    /**
     * Reads the reply of a command that was sent. Any failure closes the socket: after a timeout or a reply read
     * halfway, the rest of that reply is still on its way, and the next command on the same socket would read it as its
     * own answer.
     *
     * @param resource $sock
     */
    private function read($sock): mixed
    {
        try {
            return self::readResp($sock);
        } catch (\Throwable $e) {
            $timedOut = !empty(stream_get_meta_data($sock)['timed_out']);
            $this->close();
            if ($timedOut) {
                throw new RuntimeException('Redis read timed out', 0, $e);
            }
            throw $e;
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return resource */
    private function connect()
    {
        if (is_resource($this->socket) && !feof($this->socket)) {
            return $this->socket;
        }
        $parsed = $this->parseDsn($this->dsn);
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($parsed['target'], $errno, $errstr, $this->timeout);
        if (!is_resource($sock)) {
            throw new RuntimeException("Redis connection failed ({$parsed['target']}): {$errstr} ({$errno})");
        }
        stream_set_timeout($sock, (int) $this->timeout, (int) (($this->timeout - floor($this->timeout)) * 1_000_000));
        $this->socket = $sock;

        // roundTrip() closes the socket if AUTH or SELECT fails, so the next command reconnects instead of
        // running unauthenticated or against database 0
        if ($parsed['pass'] !== null && $parsed['pass'] !== '') {
            $authCmd = $parsed['user'] !== null && $parsed['user'] !== ''
                ? ['AUTH', $parsed['user'], $parsed['pass']]
                : ['AUTH', $parsed['pass']];
            $this->roundTrip($sock, $authCmd);
        }
        if ($parsed['db'] > 0) {
            $this->roundTrip($sock, ['SELECT', (string) $parsed['db']]);
        }
        return $sock;
    }

    /** @return array{target: string, user: ?string, pass: ?string, db: int} */
    public static function parseDsn(string $dsn): array
    {
        if (str_starts_with($dsn, 'unix://')) {
            return ['target' => $dsn, 'user' => null, 'pass' => null, 'db' => 0];
        }
        $parts = parse_url($dsn);
        if (!is_array($parts) || !isset($parts['host'])) {
            // (the address isn't repeated: it can hold a password)
            throw new InvalidArgumentException('Invalid Redis DSN: it looks like redis://user:password@host:6379/0, with /, @, : and % in the password written as %2F, %40, %3A and %25');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'redis'));
        $proto = ($scheme === 'rediss' || $scheme === 'tls') ? 'tls' : 'tcp';
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? 6379);
        $user = isset($parts['user']) && $parts['user'] !== '' ? rawurldecode((string) $parts['user']) : null;
        $pass = isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : null;
        $db = isset($parts['path']) ? (int) ltrim((string) $parts['path'], '/') : 0;

        return [
            'target' => "{$proto}://{$host}:{$port}",
            'user' => $user,
            'pass' => $pass,
            'db' => max(0, $db),
        ];
    }

    /** @param resource $stream */
    private static function readBulkString($stream, int $len): ?string
    {
        if ($len < 0) {
            return null;
        }
        $buf = '';
        $need = $len + 2; // trailing \r\n
        while (strlen($buf) < $need) {
            $chunk = fread($stream, $need - strlen($buf));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Unexpected EOF reading Redis bulk string');
            }
            $buf .= $chunk;
        }
        return substr($buf, 0, $len);
    }

    /**
     * @param resource $stream
     * @return list<mixed>|null
     */
    private static function readArray($stream, int $count): ?array
    {
        if ($count < 0) {
            return null;
        }
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = self::readResp($stream);
        }
        return $items;
    }
}
