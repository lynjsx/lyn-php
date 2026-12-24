<?php

declare(strict_types=1);

namespace Lyn\Service;

use Closure;
use Lyn\Auth;
use Lyn\Config\Env;
use Lyn\Runtime\RpcError;
use Lyn\Service;
use ReflectionFunction;
use RuntimeException;

/**
 * Zero-dependency Microservice RPC Mesh for Lyn server functions.
 *
 *     // In gateway/app/boot.php
 *     Mesh::identify('gateway');
 *     Mesh::register(
 *         name: 'billing',
 *         url: 'http://127.0.0.1:8081/_lyn/rpc',
 *         secret: Env::require('INTERNAL_SERVICE_KEY'),
 *         prefixes: ['Billing\\'],
 *     );
 *
 *     // Call directly from PHP or transparently from browser event handlers via ServerRegistry!
 *     $receipt = Mesh::call('billing', 'Billing\\charge', [42, 99.50]);
 */
final class Mesh
{
    public const MAX_HOPS = 4;

    private static string $selfName = 'app';

    private static bool $isolated = false;

    private static int $currentHop = 0;

    /**
     * @var array<string, array{
     *     name: string,
     *     url: string,
     *     urls: list<string>,
     *     secret: ?string,
     *     prefixes: list<string>,
     *     timeoutSeconds: int,
     *     retries: int
     * }>
     */
    private static array $services = [];

    /** @var array<string, int> round-robin replica index per service */
    private static array $rrIndex = [];

    private static bool $envBooted = false;

    /**
     * Optional injectable HTTP transport for tests or custom clients:
     * fn(string $url, array $headers, string $body, int $timeoutSeconds): array{status: int, body: string}
     */
    private static ?Closure $transport = null;

    public static function identify(string $serviceName, bool $isolated = false): void
    {
        self::$selfName = trim($serviceName) !== '' ? trim($serviceName) : 'app';
        self::$isolated = $isolated;
    }

    public static function selfName(): string
    {
        return self::$selfName;
    }

    /** True when this process is running as a dedicated split service node (`LYN_SERVICE=<name>`). */
    public static function isIsolatedService(): bool
    {
        return self::$isolated;
    }

    public static function setCurrentHop(int $hop): void
    {
        self::$currentHop = max(0, $hop);
    }

    public static function currentHop(): int
    {
        return self::$currentHop;
    }

    /** Returns the configured `INTERNAL_SERVICE_KEY` from env, or null if not set. */
    public static function serviceSecret(): ?string
    {
        $secret = getenv('INTERNAL_SERVICE_KEY');
        if (!is_string($secret) || trim($secret) === '') {
            $secret = Env::get('INTERNAL_SERVICE_KEY');
        }
        return is_string($secret) && trim($secret) !== '' ? trim($secret) : null;
    }

    /**
     * Auto-configures the mesh from `LYN_SERVICE` and `LYN_SPLIT_SERVICES` environment variables.
     * Supports JSON (`{"billing":["http://127.0.0.1:8081/_lyn/rpc"]}`) or compact syntax
     * (`billing=http://127.0.0.1:8081/_lyn/rpc,http://127.0.0.1:8082/_lyn/rpc;reports=http://127.0.0.1:8083/_lyn/rpc`).
     * Idempotent and O(1) no-op when neither env var is set.
     */
    public static function bootFromEnv(): void
    {
        if (self::$envBooted) {
            return;
        }
        self::$envBooted = true;

        $self = getenv('LYN_SERVICE');
        if (!is_string($self) || trim($self) === '') {
            $self = Env::get('LYN_SERVICE');
        }
        if (is_string($self) && trim($self) !== '') {
            $cleanSelf = trim($self);
            $isIsolated = !in_array(strtolower($cleanSelf), ['app', 'gateway', 'primary'], true);
            self::identify($cleanSelf, isolated: $isIsolated);
        }

        $rawMap = getenv('LYN_SPLIT_SERVICES');
        if (!is_string($rawMap) || trim($rawMap) === '') {
            $rawMap = Env::get('LYN_SPLIT_SERVICES');
        }
        if (!is_string($rawMap) || trim($rawMap) === '') {
            return;
        }

        $secretStr = self::serviceSecret();

        $parsed = self::parseSplitMap(trim($rawMap));
        foreach ($parsed as $svcName => $urls) {
            if ($svcName === self::$selfName || $urls === []) {
                continue;
            }
            if (!isset(self::$services[$svcName])) {
                self::register($svcName, $urls, secret: $secretStr);
            }
        }
    }

    /**
     * Parses `LYN_SPLIT_SERVICES` from JSON or `name=url1,url2;name2=url3` format.
     *
     * @return array<string, list<string>>
     */
    public static function parseSplitMap(string $raw): array
    {
        $out = [];
        if (str_starts_with($raw, '{')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    $name = trim((string) $k);
                    if ($name === '') {
                        continue;
                    }
                    $list = is_array($v) ? $v : [$v];
                    $urls = array_values(array_filter(array_map(static fn (mixed $u): string => trim((string) $u), $list), static fn (string $u): bool => $u !== ''));
                    if ($urls !== []) {
                        $out[$name] = $urls;
                    }
                }
            }
            return $out;
        }

        foreach (explode(';', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '' || !str_contains($entry, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $entry, 2);
            $name = trim($k);
            if ($name === '') {
                continue;
            }
            $urls = array_values(array_filter(array_map('trim', explode(',', $v)), static fn (string $u): bool => $u !== ''));
            if ($urls !== []) {
                $out[$name] = $urls;
            }
        }
        return $out;
    }

    /**
     * Discovers all `#[Service('name')]` server functions in a Lyn `Project`.
     *
     * @return array<string, list<string>> service name => list of function FQNs
     */
    public static function discoverServices(\Lyn\Project $project): array
    {
        $project->boot();
        $found = [];
        foreach ($project->serverFunctions() as $key => $entry) {
            $fqn = is_array($entry) ? (string) ($entry['fqn'] ?? $key) : (string) $entry;
            \Lyn\Runtime\Loader::loadServerFunction($fqn);
            $norm = ltrim($fqn, '\\');
            if (!function_exists($norm)) {
                continue;
            }
            $ref = new ReflectionFunction($norm);
            $attrs = $ref->getAttributes(Service::class);
            if ($attrs === []) {
                continue;
            }
            /** @var Service $attr */
            $attr = $attrs[0]->newInstance();
            $found[$attr->name][] = $norm;
        }
        ksort($found);
        return $found;
    }

    /**
     * Registers a remote microservice endpoint (single URL or list of replica URLs for round-robin load balancing).
     *
     * @param string|list<string> $url
     * @param list<string> $prefixes PHP function/namespace prefixes routed to this service (e.g. ['Billing\\'])
     */
    public static function register(
        string $name,
        string|array $url,
        ?string $secret = null,
        array $prefixes = [],
        int $timeoutSeconds = 5,
        int $retries = 1,
    ): void {
        $urls = array_values(array_filter(
            array_map('trim', is_array($url) ? $url : [$url]),
            static fn (string $u): bool => $u !== '',
        ));
        if ($urls === []) {
            throw new \InvalidArgumentException("Microservice '{$name}' requires at least one URL");
        }
        foreach ($urls as $u) {
            if (preg_match('#^https?://#i', $u) !== 1) {
                throw new \InvalidArgumentException("Microservice '{$name}' URL must use http:// or https:// scheme");
            }
        }
        self::$services[$name] = [
            'name' => $name,
            'url' => $urls[0],
            'urls' => $urls,
            'secret' => $secret,
            'prefixes' => array_values($prefixes),
            'timeoutSeconds' => max(1, $timeoutSeconds),
            'retries' => max(0, min(5, $retries)),
        ];
    }

    public static function has(string $name): bool
    {
        return isset(self::$services[$name]);
    }

    /**
     * Returns the declared `#[Service('name')]` attribute on $functionName, if any (even if not registered remotely).
     */
    public static function declaredServiceFor(string $functionName): ?string
    {
        $norm = ltrim($functionName, '\\');
        if (!function_exists($norm)) {
            return null;
        }
        $ref = new ReflectionFunction($norm);
        $attrs = $ref->getAttributes(Service::class);
        if ($attrs === []) {
            return null;
        }
        /** @var Service $attr */
        $attr = $attrs[0]->newInstance();
        return $attr->name;
    }

    /**
     * The name of $functionName as it is declared, for guards: PHP matches function names in any case, so a
     * guard checking a prefix must not see the caller's spelling. When the function isn't loaded here, the
     * matching service prefix is given its registered spelling.
     */
    public static function canonicalName(string $functionName): string
    {
        $norm = ltrim($functionName, '\\');
        if (function_exists($norm)) {
            return (new ReflectionFunction($norm))->getName();
        }
        foreach (self::$services as $svc) {
            foreach ($svc['prefixes'] as $prefix) {
                $p = ltrim($prefix, '\\');
                if ($p !== '' && stripos($norm, $p) === 0) {
                    return $p . substr($norm, strlen($p));
                }
            }
        }
        return $norm;
    }

    /**
     * Resolves which registered microservice owns $functionName (by namespace prefix or #[Service] attribute).
     */
    public static function resolveServiceFor(string $functionName): ?string
    {
        $norm = ltrim($functionName, '\\');
        foreach (self::$services as $svc) {
            foreach ($svc['prefixes'] as $prefix) {
                $p = ltrim($prefix, '\\');
                if ($p !== '' && stripos($norm, $p) === 0) {
                    return $svc['name'];
                }
            }
        }
        $declared = self::declaredServiceFor($norm);
        if ($declared !== null && isset(self::$services[$declared])) {
            return $declared;
        }
        return null;
    }

    /**
     * Invokes a remote server function on $service over signed HTTP JSON-RPC.
     *
     * @param array<int|string, mixed> $args
     * @param array<string, mixed>|null $userOverride explicit user context to propagate (defaults to Auth::user())
     * @throws RpcError on remote 4xx/5xx or transport failure
     */
    public static function call(string $service, string $function, array $args = [], ?array $userOverride = null): mixed
    {
        if (!isset(self::$services[$service])) {
            throw new RpcError("Unknown microservice '{$service}'", 502);
        }
        if (self::$currentHop >= self::MAX_HOPS) {
            throw new RpcError("Microservice forwarding loop detected (max hops: " . self::MAX_HOPS . ')', 508);
        }
        $cfg = self::$services[$service];
        // With its own Ed25519 key (LYN_SERVICE_SIGNING_KEY) this process signs with that, and needs no shared
        // secret. Otherwise only INTERNAL_SERVICE_KEY (or the secret given to register()), never APP_KEY: the
        // service nodes check with that key, and user tokens signed with APP_KEY must not double as service calls
        $secret = ServiceAuth::hasSigningKey() ? null : ($cfg['secret'] ?? self::serviceSecret());
        if (!ServiceAuth::hasSigningKey() && ($secret === null || $secret === '')) {
            throw self::failure(
                $service,
                "Microservice '{$service}' has no signing secret: set INTERNAL_SERVICE_KEY (or LYN_SERVICE_SIGNING_KEY) or pass secret: to Mesh::register()",
                500,
            );
        }

        $user = $userOverride ?? (is_array(Auth::user()) ? Auth::user() : null);
        $body = json_encode(['fn' => $function, 'args' => $args], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Lyn-Rpc' => '1',
            'X-Lyn-Service' => self::$selfName,
            'X-Lyn-Hop' => (string) (self::$currentHop + 1),
        ];
        // The token names the target service and hashes this exact body, so it can't be replayed elsewhere
        // ...and carries the visitor's address, so the node's #[RateLimit] counts per visitor, not per gateway.
        // A token works once, so each attempt gets its own
        $sign = static fn (): string => 'Bearer ' . ServiceAuth::issue($service, $body, $user, $secret, self::$selfName, clientIp: \Lyn\Http\Request::clientIp());
        $urls = $cfg['urls'];
        $urlCount = count($urls);
        $startIdx = self::$rrIndex[$service] ?? 0;
        self::$rrIndex[$service] = $startIdx + 1;

        $attempts = max($cfg['retries'] + 1, $urlCount);
        $lastError = null;

        for ($try = 1; $try <= $attempts; $try++) {
            $targetUrl = $urls[($startIdx + $try - 1) % $urlCount];
            try {
                $resp = self::send($targetUrl, $headers + ['Authorization' => $sign()], $body, $cfg['timeoutSeconds']);
                $status = (int) $resp['status'];
                $decoded = json_decode($resp['body'], true);

                if ($status >= 500 && $try < $attempts) {
                    $lastError = new RpcError("Microservice '{$service}' returned HTTP {$status}", 502);
                    usleep(20000 * $try);
                    continue;
                }

                if (is_array($decoded) && ($decoded['ok'] ?? false) === true && array_key_exists('result', $decoded)) {
                    return $decoded['result'];
                }

                $errMsg = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
                    ? $decoded['error']
                    : "Microservice '{$service}' call to {$function}() failed (HTTP {$status})";
                $errStatus = $status >= 400 && $status <= 599 ? $status : 502;
                $errData = is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : null;
                throw new RpcError($errMsg, $errStatus, null, $errData);
            } catch (RpcError $e) {
                throw $e;
            } catch (\Throwable $e) {
                // The transport's message names the internal URL: only debug mode shows it to the browser
                $lastError = self::failure($service, "Microservice '{$service}' unreachable: {$e->getMessage()}", 502, $e);
                if ($try < $attempts) {
                    usleep(20000 * $try);
                    continue;
                }
            }
        }

        throw $lastError ?? new RpcError("Microservice '{$service}' call failed", 502);
    }

    /**
     * Lists registered services with secrets redacted (for Lyn Studio).
     *
     * @return list<array{name: string, url: string, prefixes: list<string>, timeoutSeconds: int, retries: int, signed: bool}>
     */
    public static function services(): array
    {
        $out = [];
        foreach (self::$services as $svc) {
            $hasSecret = ($svc['secret'] ?? '') !== '' || self::serviceSecret() !== null || ServiceAuth::hasSigningKey();
            $out[] = [
                'name' => $svc['name'],
                'url' => $svc['url'],
                'urls' => $svc['urls'],
                'replicas' => count($svc['urls']),
                'prefixes' => $svc['prefixes'],
                'timeoutSeconds' => $svc['timeoutSeconds'],
                'retries' => $svc['retries'],
                'signed' => $hasSecret,
            ];
        }
        return $out;
    }

    /**
     * Sets a custom HTTP transport (for tests or custom clients).
     *
     * @param (callable(string $url, array<string, string> $headers, string $body, int $timeoutSeconds): array{status: int, body: string})|null $transport
     */
    public static function setTransport(?callable $transport): void
    {
        self::$transport = $transport !== null ? Closure::fromCallable($transport) : null;
    }

    public static function reset(): void
    {
        self::$selfName = 'app';
        self::$isolated = false;
        self::$currentHop = 0;
        self::$services = [];
        self::$rrIndex = [];
        self::$envBooted = false;
        self::$transport = null;
    }

    /**
     * An error for a failed call: the details go to the log, and to the browser only in debug mode.
     */
    private static function failure(string $service, string $detail, int $status, ?\Throwable $previous = null): RpcError
    {
        if (\Lyn\Runtime\ServerRegistry::isDebug()) {
            return new RpcError(\Lyn\Dev\Mask::secrets($detail), $status, $previous);
        }
        \Lyn\Runtime\ErrorLog::write("[lyn] {$detail}");
        return new RpcError("Microservice '{$service}' is unavailable", $status, $previous);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function send(string $url, array $headers, string $body, int $timeoutSeconds): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($url, $headers, $body, $timeoutSeconds);
        }

        // Certificates checked, a timeout, and no redirects (which would take these headers elsewhere)
        $ctx = \Lyn\Http\Outbound::context('POST', $headers, $body, (float) $timeoutSeconds);

        $fp = @fopen($url, 'rb', false, $ctx);
        if ($fp === false) {
            throw new RuntimeException("HTTP POST to {$url} failed");
        }
        try {
            $raw = (string) stream_get_contents($fp);
            $meta = stream_get_meta_data($fp);
        } finally {
            fclose($fp);
        }
        $status = 200;
        $respHeaders = $meta['wrapper_data'] ?? [];
        if (is_array($respHeaders)) {
            foreach ($respHeaders as $line) {
                if (is_string($line) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
        }
        return ['status' => $status, 'body' => $raw];
    }
}
