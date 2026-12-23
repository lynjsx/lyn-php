<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Auth;
use Lyn\Context;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Throwable;

/**
 * Dev-only ring-buffer profiler stored in the project's cache directory so Lyn Studio can inspect
 * complete HTTP/RPC request details: params, headers, payload, route, context, active user,
 * response metadata, SQL queries with bindings, and exceptions.
 *
 * Sensitive headers (Cookie, Authorization, X-CSRF-Token) and sensitive payload keys (password,
 * token, secret, api_key, etc.) are automatically redacted before persistence. Server function arguments are
 * sent by position, so they are matched to the function's parameter names first. SQL bindings are redacted
 * when they go to a sensitive column, look like a password hash, or repeat a value redacted from the request.
 * What can't be parsed (cut-off JSON, a form, a page) is redacted as text, and a value redacted in one place is
 * redacted wherever else the entry repeats it: the URL, a header, an error message.
 */
final class Profiler
{
    private const MAX_ENTRIES = 80;
    private const MAX_BODY_CHARS = 4096;
    private const MAX_SQL_CHARS = 100_000;

    /** @var list<string> */
    private const REDACT_HEADERS = ['cookie', 'set-cookie', 'authorization', 'x-csrf-token', 'x-api-key', 'proxy-authorization'];

    /** @var list<string> */
    private const REDACT_KEYS = ['password', 'passwd', 'pwd', 'passphrase', 'secret', 'token', 'apikey', 'privatekey', 'credential', 'authorization', 'creditcard', 'cardnumber', 'cvv'];

    private const MASK = '••••••••';

    /** @var array<string, true> values redacted from the current request, to redact again in SQL bindings */
    private array $secrets = [];

    public function __construct(
        private readonly string $cacheDir,
    ) {
    }

    /**
     * Records a full HTTP/RPC request with all details, context, params, response metadata, and SQL queries.
     *
     * @param list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> $queries
     * @param array<string, mixed>|null $routeInfo
     */
    public function recordRequest(
        Request $request,
        ?Response $response,
        float $durationMs,
        array $queries = [],
        ?array $routeInfo = null,
        ?string $error = null,
    ): void {
        $status = $response?->status ?? 500;
        $totalSqlMs = 0.0;
        foreach ($queries as $q) {
            $totalSqlMs += (float) ($q['durationMs'] ?? 0);
        }

        $this->secrets = [];
        $this->collectSecrets($request->query);
        $this->collectSecrets($routeInfo['params'] ?? []);
        $parsedBody = $this->extractBody($request->body, (string) $request->header('content-type', ''));
        $rpc = null;
        if (is_array($parsedBody) && (isset($parsedBody['fn']) || isset($parsedBody['batch']))) {
            $parsedBody = $this->redactRpc($parsedBody);
            $rpc = $parsedBody;
        } elseif (is_string($parsedBody)) {
            $parsedBody = $this->redactText($parsedBody);
        }

        $userSnapshot = $this->captureUser();
        $contextSnapshot = self::sanitizeValue(Context::snapshot());

        $responseHeaders = $response !== null ? $this->redactHeaders($response->headers) : [];
        $responseBody = $response?->body ?? '';
        $responseSize = strlen($responseBody);
        $responsePreview = $this->extractResponsePreview($responseBody, $response?->headers['Content-Type'] ?? $response?->headers['content-type'] ?? '');

        $entry = [
            'id' => bin2hex(random_bytes(4)),
            'time' => date('H:i:s'),
            'timestamp' => microtime(true),
            'method' => $request->method,
            'uri' => $this->redactText($request->uri),
            'path' => $this->forget($request->path),
            'ip' => $request->ip,
            'status' => $status,
            'durationMs' => round($durationMs, 2),
            'memoryMb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'route' => $routeInfo === null ? null : self::sanitizeValue($routeInfo),
            'params' => [
                'query' => self::sanitizeValue($request->query),
                'route' => self::sanitizeValue($routeInfo['params'] ?? []),
                'body' => $parsedBody,
                'rpc' => $rpc,
            ],
            'headers' => $this->redactHeaders($request->headers),
            'context' => [
                'user' => $userSnapshot,
                'isImpersonating' => Auth::isImpersonating(),
                'values' => $contextSnapshot,
            ],
            'response' => [
                'status' => $status,
                'size' => $responseSize,
                'headers' => $responseHeaders,
                'preview' => $responsePreview,
            ],
            'queryCount' => count($queries),
            'totalSqlMs' => round($totalSqlMs, 2),
            'queries' => array_map(fn (array $q): array => $this->redactQuery($q), array_slice($queries, 0, 50)),
            'error' => $error === null ? null : $this->forget($error),
        ];

        $this->appendAtomic($entry);
    }

    /**
     * @param list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> $queries
     * @param array<string, mixed>|null $routeInfo
     */
    public function recordException(
        Throwable $e,
        Project $project,
        Request $request,
        float $durationMs,
        array $queries = [],
        ?array $routeInfo = null,
    ): void {
        $file = $project->sourceOfCompiled($e->getFile()) ?? $e->getFile();
        $msg = get_class($e) . ': ' . $e->getMessage() . " ({$file}:{$e->getLine()})";
        $this->recordRequest($request, null, $durationMs, $queries, $routeInfo, $msg);
    }

    /** @return list<array<string, mixed>> */
    public function entries(): array
    {
        $path = $this->filePath();
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    public function clear(): void
    {
        $path = $this->filePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** Records the latest compile run timing (in ms) and file count for Lyn Studio. */
    public function recordCompile(float $durationMs, int $compiledFiles, int $totalFiles): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        $path = $this->compileFilePath();
        $data = [
            'durationMs' => round($durationMs, 2),
            'compiledFiles' => $compiledFiles,
            'totalFiles' => $totalFiles,
            'time' => date('H:i:s'),
            'timestamp' => microtime(true),
        ];
        @file_put_contents(
            $path,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            LOCK_EX,
        );
        @chmod($path, 0600);
    }

    /** @return array{durationMs: float, compiledFiles: int, totalFiles: int, time: string, timestamp: float}|null */
    public function lastCompile(): ?array
    {
        $path = $this->compileFilePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @return array<string, mixed>|null */
    private function captureUser(): ?array
    {
        try {
            $u = Auth::userWithId();
            if (!is_array($u)) {
                return null;
            }
            $summary = [];
            foreach (['id', 'name', 'fullName', 'email', 'role', 'status'] as $k) {
                if (array_key_exists($k, $u)) {
                    $summary[$k] = $u[$k];
                }
            }
            return $summary !== [] ? $summary : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function extractBody(string $body, string $contentType): mixed
    {
        if (trim($body) === '') {
            return null;
        }
        if (str_contains(strtolower($contentType), 'json') || str_starts_with(ltrim($body), '{') || str_starts_with(ltrim($body), '[')) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $this->collectSecrets($decoded);
                return self::sanitizeValue($decoded);
            }
        }
        if (str_contains(strtolower($contentType), 'application/x-www-form-urlencoded')) {
            parse_str($body, $form);
            $this->collectSecrets($form);
            return self::sanitizeValue($form);
        }
        return strlen($body) > self::MAX_BODY_CHARS
            ? self::cut($body, self::MAX_BODY_CHARS) . '… (truncated)'
            : $body; // redacted as text by the caller
    }

    private function extractResponsePreview(string $body, string $contentType): mixed
    {
        if ($body === '') {
            return null;
        }
        if (str_contains(strtolower($contentType), 'json') || in_array(ltrim($body)[0] ?? '', ['{', '['], true)) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                return self::sanitizeValue($decoded);
            }
        }
        $body = $this->forget($body); // before the cut, which could leave half a secret
        return $this->redactText(strlen($body) > 512 ? self::cut($body, 512) . '…' : $body);
    }

    /** The first $bytes of a text, without half a character at the end. */
    private static function cut(string $text, int $bytes): string
    {
        return (string) preg_replace('/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})\z/', '', substr($text, 0, $bytes));
    }

    /** Takes out the values redacted elsewhere in this request (not ones so short that they are in every text). */
    private function forget(string $text): string
    {
        $replace = [];
        foreach (array_keys($this->secrets) as $secret) {
            $secret = (string) $secret;
            if (strlen($secret) >= 4) {
                $json = substr((string) json_encode($secret, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
                foreach ([$secret, rawurlencode($secret), urlencode($secret), $json, htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE)] as $form) {
                    $replace[$form] = self::MASK;
                }
            }
        }
        return strtr($text, $replace);
    }

    /**
     * Redacts the values of sensitive names in text that isn't parsed: JSON that is cut off or broken, a form or a
     * URL's query, the parts of a multipart body, the fields of a page; and tokens and password hashes anywhere.
     */
    private function redactText(string $text): string
    {
        $text = $this->forget($text);
        $mask = static fn (array $m): string => self::isSensitiveKey(rawurldecode($m['key'])) ? $m['before'] . self::MASK : $m[0];
        // "password": "abc, the end may be missing
        $text = preg_replace_callback('/(?<before>"(?<key>(?:[^"\\\\]|\\\\.)*+)"\s*:\s*)(?:"(?:[^"\\\\]|\\\\.)*+"?|[^\s,}\]"\[{]+)/s', $mask, $text);
        // "tokens": [... or "args": [...: where it ends isn't known, and arguments go by position. All that follows goes
        if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*+)"\s*:\s*[\[{]/s', (string) $text, $lists, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($lists[1] as $i => [$key]) {
                if ($key === 'args' || self::isSensitiveKey($key)) {
                    $text = substr((string) $text, 0, $lists[0][$i][1] + strlen($lists[0][$i][0])) . self::MASK;
                    break;
                }
            }
        }
        $text = $text === null ? null : preg_replace_callback('/(?<before>(?:^|[?&;\s])(?<key>[^=&?;\s"<>]{1,200})=)(?<value>[^&;\s"<>]+)/', static fn (array $m): string => self::isSensitiveKey(rawurldecode($m['key'])) || Mask::holdsSecret($m['value'])
            ? $m['before'] . self::MASK : $m[0], $text); // (next=/reset?token=abc is an address with a secret of its own)
        $text = $text === null ? null : preg_replace_callback('/(?<before>\bname="(?<key>[^"]*)"[^\r\n]*(?:\r?\n[^\r\n]+)*\r?\n\r?\n)(?:(?!\r?\n--).)+/s', $mask, $text);
        $text = $text === null ? null : preg_replace_callback('/(?<before>\bname="(?<key>[^"]*)"[^<>]*?\s(?:value|content)=")[^"]+/', $mask, $text);
        $text = $text === null ? null : preg_replace('/\$(?:2[abxy]|argon2id?)\$[^\s"\'<>&]+|\beyJ[\w-]+\.[\w-]+\.[\w-]*/', self::MASK, $text);
        return $text ?? self::MASK; // a pattern that gives up on a text says nothing about it
    }

    /**
     * Redacts the arguments of {"fn": ..., "args": [...]} (and each call of a batch) by the server function's
     * parameter names: the browser sends them by position, so their keys say nothing.
     *
     * @param array<int|string, mixed> $payload already sanitized
     * @return array<int|string, mixed>
     */
    private function redactRpc(array $payload): array
    {
        if (isset($payload['batch']) && is_array($payload['batch'])) {
            foreach ($payload['batch'] as $i => $call) {
                if (is_array($call)) {
                    $payload['batch'][$i] = $this->redactRpc($call);
                }
            }
            return $payload;
        }
        $fn = $payload['fn'] ?? null;
        $args = $payload['args'] ?? null;
        if (!is_string($fn) || !is_array($args) || !array_is_list($args)) {
            return $payload;
        }
        $names = self::parameterNames($fn);
        foreach ($args as $i => $value) {
            // A function that isn't loaded can't be matched by name: keep nothing that could be a secret
            $name = $names === null ? null : ($names[$i] ?? $names[count($names) - 1] ?? null);
            if ($names === null ? is_string($value) : ($name !== null && self::isSensitiveKey($name))) {
                $this->rememberSecret($value);
                $args[$i] = self::MASK;
            }
        }
        $payload['args'] = $args;
        return $payload;
    }

    /** @return list<string>|null the parameter names of server function $fn, or null if it isn't loaded */
    private static function parameterNames(string $fn): ?array
    {
        $norm = ltrim($fn, '\\');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $norm) !== 1 || !function_exists($norm)) {
            return null;
        }
        return array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionFunction($norm))->getParameters(),
        );
    }

    /**
     * Redacts a query's bindings that go to a sensitive column (`password = ?`, `:token`, an INSERT's columns), or to
     * one that the statement doesn't name (INSERT INTO users VALUES (?, ?)), look like a password hash, or repeat a
     * value redacted from the request.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function redactQuery(array $query): array
    {
        $sql = $query['sql'] ?? null;
        if (is_string($sql)) {
            $kept = Text::start($this->forget($sql), 4 * self::MAX_SQL_CHARS + 4)[0]; // (4 bytes at most for each, and one more: then it is cut here)
            $query['sql'] = Text::cut($kept, self::MAX_SQL_CHARS);
            if ($query['sql'] !== $kept) {
                $query['sql'] .= ' (cut at ' . number_format(self::MAX_SQL_CHARS) . ' characters)';
            }
        }
        $bindings = $query['bindings'] ?? null;
        if (!is_array($bindings) || $bindings === []) {
            return $query;
        }
        $positional = array_filter($bindings, is_int(...), ARRAY_FILTER_USE_KEY);
        $byName = $byPosition = [];
        foreach (SqlPlaceholders::columns((string) $sql, count($positional)) as ['name' => $name, 'columns' => $columns]) {
            if ($name === null) {
                $byPosition[] = $columns;
            } else {
                $byName[$name] ??= [];
                foreach ($columns as $column) {
                    $byName[$name][$column] = $column;
                }
            }
        }
        $unknown = [SqlPlaceholders::UNKNOWN];
        $known = []; // (thousands of values can have the same column, with a name of any length)
        $isSensitive = static function (string $column) use (&$known): bool {
            return $known[$column] ??= self::isSensitiveKey($column);
        };
        foreach ($bindings as $k => $value) {
            $name = is_string($k) ? ltrim($k, ':') : null;
            $columns = $name !== null ? [$name, ...array_values($byName[$name] ?? $unknown)] : ($byPosition[$k] ?? $unknown);
            $sensitive = array_filter($columns, $isSensitive) !== []
                // The column isn't known: keep nothing that could be a secret
                || (is_string($value) && in_array(SqlPlaceholders::UNKNOWN, $columns, true))
                || (is_scalar($value) && !is_bool($value) && (isset($this->secrets[(string) $value]) || preg_match('/^\$(2[abxy]|argon2i|argon2id)\$/', (string) $value) === 1));
            if ($sensitive) {
                $bindings[$k] = self::MASK;
            }
        }
        $query['bindings'] = $bindings;
        return $query;
    }

    /** Remembers the values under sensitive keys of a request body, to redact them again where SQL binds them. */
    private function collectSecrets(mixed $value, ?string $key = null, int $depth = 0): void
    {
        if ($depth > 6) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->collectSecrets($v, is_string($k) ? $k : $key, $depth + 1);
            }
            return;
        }
        if ($key !== null && self::isSensitiveKey($key)) {
            $this->rememberSecret($value);
        }
    }

    private function rememberSecret(mixed $value): void
    {
        if ((is_string($value) && $value !== '') || ((is_int($value) || is_float($value)) && strlen((string) $value) >= 4)) {
            $this->secrets[(string) $value] = true;
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function redactHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $secret = in_array(strtolower($k), self::REDACT_HEADERS, true) || self::isSensitiveKey((string) $k);
            $out[$k] = $secret ? self::MASK : $this->redactText($v); // Referer and Location have URLs
        }
        return $out;
    }

    private static function sanitizeValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return '…';
        }
        if (is_array($value)) {
            $out = [];
            $count = 0;
            foreach ($value as $k => $v) {
                if (++$count > 100) {
                    $out['…'] = '(' . (count($value) - 100) . ' more)';
                    break;
                }
                if (is_string($k) && self::isSensitiveKey($k)) {
                    $out[$k] = self::MASK;
                } else {
                    $out[$k] = self::sanitizeValue($v, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($value)) {
            $value = strlen($value) > 1024 ? self::cut($value, 1024) . '…' : $value;
            $masked = Mask::url($value); // (a field can be an address with a secret: next=/reset?token=abc)
            return $masked !== $value ? $masked : (Mask::holdsSecret($value) ? self::MASK : $value);
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        return get_debug_type($value);
    }

    public static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $key)); // apiKey, api_key, api-key
        foreach (self::REDACT_KEYS as $pat) {
            if (str_contains($lower, $pat)) {
                return true;
            }
        }
        return preg_match('/(?<![A-Za-z])ssn(?![a-z])/i', $key) === 1; // not className
    }

    /**
     * Atomically prepends an entry under an exclusive flock and enforces 0600 file permissions.
     *
     * @param array<string, mixed> $entry
     */
    private function appendAtomic(array $entry): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        $path = $this->filePath();
        $fp = @fopen($path, 'c+b');
        if ($fp === false) {
            return;
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $entries = is_array($decoded) ? array_values($decoded) : [];
            array_unshift($entries, $entry);
            if (count($entries) > self::MAX_ENTRIES) {
                $entries = array_slice($entries, 0, self::MAX_ENTRIES);
            }
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, (string) json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            fflush($fp);
            @chmod($path, 0600);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function filePath(): string
    {
        return rtrim($this->cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'studio-profiler.json';
    }

    private function compileFilePath(): string
    {
        return rtrim($this->cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'studio-compile.json';
    }
}
