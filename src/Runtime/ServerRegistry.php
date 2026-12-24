<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use Closure;
use JsonException;
use LogicException;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Throwable;

/**
 * Server functions: plain functions that event handlers call. The compiler registers exactly the functions
 * handlers call, and this class serves them over HTTP (POST /_lyn/rpc by default).
 *
 * Requests are only accepted from the page's own origin: they must be POST, Content-Type: application/json,
 * carry the X-Lyn-Rpc header (which cross-site forms cannot send) and, when the browser sends Origin or
 * Sec-Fetch-Site, come from the same origin. Arguments are checked against the function's parameter types.
 * Errors are logged; the browser only sees their message in debug mode or when an RpcError is thrown.
 *
 * Every registered function is callable by anyone who can load the page. Check permissions inside the
 * function, or for all of them at once with ServerRegistry::configure(guard: ...).
 */
final class ServerRegistry
{
    public const HEADER = 'X-Lyn-Rpc';

    /** The most calls one batched request may make. */
    public const MAX_BATCH = 100;

    /** Parameter types a browser can send as JSON. */
    private const JSON_TYPES = ['int', 'float', 'string', 'bool', 'array', 'mixed', 'null', 'false', 'true'];

    /** @var array<string, Closure> lowercase name => function */
    private static array $functions = [];

    /** @var array<string, string> lowercase name => declared name */
    private static array $names = [];

    private static bool $debug = false;
    private static int $maxBodyBytes = 1048576;
    private static ?Closure $guard = null;
    private static ?Closure $logger = null;
    private static ?Closure $exceptionMapper = null;

    /**
     * @param bool|null $debug send exception messages to the browser (never enable in production)
     * @param int|null $maxBodyBytes largest accepted request body
     * @param (callable(string $function, array $args): bool)|null $guard return false to refuse a call (403);
     *        may also throw RpcError. Pass a guard of null with $resetGuard to remove it.
     * @param (callable(Throwable $error, string $function): void)|null $logger where unexpected errors go
     *        (default: error_log)
     * @param (callable(Throwable $error): ?RpcError)|null $exceptionMapper turns framework exceptions (not
     *        authorized, validation failed, ...) into responses meant for the user; return null to treat the
     *        exception as an unexpected error
     */
    public static function configure(
        ?bool $debug = null,
        ?int $maxBodyBytes = null,
        ?callable $guard = null,
        ?callable $logger = null,
        bool $resetGuard = false,
        ?callable $exceptionMapper = null,
    ): void {
        if ($debug !== null) {
            self::$debug = $debug;
        }
        if ($maxBodyBytes !== null) {
            if ($maxBodyBytes < 1) {
                throw new LogicException('maxBodyBytes must be positive');
            }
            self::$maxBodyBytes = $maxBodyBytes;
        }
        if ($guard !== null || $resetGuard) {
            self::$guard = $guard === null ? null : Closure::fromCallable($guard);
        }
        if ($logger !== null) {
            self::$logger = Closure::fromCallable($logger);
        }
        if ($exceptionMapper !== null) {
            self::$exceptionMapper = Closure::fromCallable($exceptionMapper);
        }
    }

    /**
     * Asks the guard of configure() whether $function may be called with $args.
     *
     * @internal
     * @param array<int|string, mixed> $args
     * @throws RpcError 403 when it may not
     */
    public static function checkGuard(string $function, array $args): void
    {
        if (self::$guard !== null && (self::$guard)($function, $args) === false) {
            throw new RpcError('Forbidden', 403);
        }
    }

    public static function maxBodyBytes(): int
    {
        return self::$maxBodyBytes;
    }

    /** Debug mode, which sends exception messages to the browser: never in production, whatever was configured. */
    public static function isDebug(): bool
    {
        return self::$debug && !\Lyn\Config\Env::isProduction();
    }

    /** Clears registered functions and configuration (for tests). */
    public static function reset(): void
    {
        self::$functions = [];
        self::$names = [];
        self::$debug = false;
        self::$maxBodyBytes = 1048576;
        self::$guard = null;
        self::$logger = null;
        self::$exceptionMapper = null;
    }

    /**
     * @throws LogicException when a parameter can't be received from the browser
     */
    public static function register(string $name, callable $fn): void
    {
        $closure = Closure::fromCallable($fn);
        $ref = new ReflectionFunction($closure);
        foreach ($ref->getParameters() as $param) {
            if ($param->isPassedByReference()) {
                throw new LogicException("Server function {$name}(): parameter \${$param->getName()} is passed by reference, which the browser can't do");
            }
            $bad = self::unsupportedType($param);
            if ($bad !== null) {
                throw new LogicException(
                    "Server function {$name}(): parameter \${$param->getName()} has type {$bad}, which the browser can't send."
                    . ' Use int, float, string, bool, array or mixed'
                );
            }
        }
        $name = ltrim($name, '\\');
        $lower = strtolower($name);
        self::$functions[$lower] = $closure;
        self::$names[$lower] = $name;
    }

    public static function has(string $name): bool
    {
        return isset(self::$functions[strtolower(ltrim($name, '\\'))]);
    }

    /**
     * Calls a server function with browser-supplied arguments after checking them against its signature.
     *
     * @param array<int|string, mixed> $args a list (positional) or a map (named)
     * @throws RpcError 404 for unknown functions, 400 for bad arguments
     */
    public static function invoke(string $name, array $args = []): mixed
    {
        $lower = strtolower($name);
        if (!isset(self::$functions[$lower])) {
            throw new RpcError("Unknown server function '{$name}'", 404);
        }
        $fn = self::$functions[$lower];
        $declared = self::$names[$lower];
        $ref = new ReflectionFunction($fn);
        // #[RateLimit], #[Auth] and #[Middleware] wrap the call itself: middleware runs around it and sees its error
        return \Lyn\Http\Attributes::callForRpc(
            $ref,
            $args,
            static fn (): mixed => $fn(...self::bindArguments("{$declared}()", $ref, $args)),
            (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
        );
    }

    /**
     * Handles an HTTP request: transport checks, then dispatch.
     *
     * @return array{status: int, headers: array<string, string>, body: array<string, mixed>}
     */
    public static function handle(RpcRequest $request): array
    {
        $refuse = static fn (int $status, string $error, array $headers = []): array => [
            'status' => $status,
            'headers' => $headers,
            'body' => ['ok' => false, 'error' => $error],
        ];

        if ($request->method !== 'POST') {
            return $refuse(405, 'Server functions must be called with POST', ['Allow' => 'POST']);
        }
        $contentType = strtolower(trim(explode(';', (string) $request->header('content-type'))[0]));
        if ($contentType !== 'application/json') {
            return $refuse(415, 'Server functions require Content-Type: application/json');
        }
        if ($request->header(self::HEADER) !== '1') {
            return $refuse(403, 'Missing ' . self::HEADER . ' header');
        }
        $site = $request->header('sec-fetch-site');
        if ($site !== null && !in_array(strtolower($site), ['same-origin', 'none'], true)) {
            return $refuse(403, 'Cross-site calls to server functions are not allowed');
        }
        // `Origin: null` comes from sandboxed frames, file:// pages and data: URLs, never from the app's own
        // pages, so it counts as cross-origin like any other origin that isn't this host
        $origin = $request->header('origin');
        if ($origin !== null) {
            $originHost = self::hostOf($origin);
            $host = strtolower((string) $request->header('host'));
            if ($originHost === null || $host === '' || $originHost !== self::normalizeHost($host, $origin)) {
                return $refuse(403, 'Cross-origin calls to server functions are not allowed');
            }
        }
        $length = $request->header('content-length');
        if (strlen($request->body) > self::$maxBodyBytes || ($length !== null && (int) $length > self::$maxBodyBytes)) {
            return $refuse(413, 'Request body is too large');
        }
        if (\Lyn\Http\Request::isCutShort($length, $request->header('content-encoding'), $request->header('content-type'), $request->body)) {
            return $refuse(400, 'The request ended before its body was complete');
        }

        // Propagate microservice hop counter and enforce INTERNAL_SERVICE_KEY Bearer auth on isolated split workers
        $prevHop = \Lyn\Service\Mesh::currentHop();
        $hopHeader = $request->header('x-lyn-hop');
        $incomingHop = $hopHeader !== null && is_numeric($hopHeader) ? max(0, (int) $hopHeader) : 0;
        \Lyn\Service\Mesh::setCurrentHop($incomingHop);

        // An isolated node takes calls only from the gateway, signed with INTERNAL_SERVICE_KEY (or, with
        // LYN_SERVICE_PUBLIC_KEYS, by a listed caller's Ed25519 key) for this service and this exact body. Without
        // either it refuses every call rather than run them unauthenticated.
        $propagatedUserSet = false;
        $meshClientSet = false;
        if (\Lyn\Service\Mesh::isIsolatedService()) {
            $authHeader = $request->header('authorization') ?? '';
            $bearer = preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $bm) === 1 ? $bm[1] : null;
            try {
                $claims = \Lyn\Service\ServiceAuth::check($bearer, $request->body, \Lyn\Service\Mesh::serviceSecret());
            } catch (RpcError $e) {
                \Lyn\Service\Mesh::setCurrentHop($prevHop);
                if ($e->status === 500) {
                    ErrorLog::write('[lyn] Service node \'' . \Lyn\Service\Mesh::selfName() . '\' refuses every call: ' . $e->getMessage());
                }
                return $refuse($e->status, $e->getMessage());
            }
            if (isset($claims['user']) && is_array($claims['user'])) {
                \Lyn\Auth::setPropagatedUser($claims['user']);
                $propagatedUserSet = true;
            }
            // The visitor the gateway called for: rate limits here count per visitor, not per gateway
            if (isset($claims['ip']) && is_string($claims['ip'])) {
                \Lyn\Http\Request::meshClient($claims['ip']);
                $meshClientSet = true;
            }
        }

        try {
            $result = self::dispatch($request->body);
            $result['headers'] ??= [];
            return $result;
        } finally {
            \Lyn\Service\Mesh::setCurrentHop($prevHop);
            if ($propagatedUserSet) {
                \Lyn\Auth::clearPropagatedUser();
            }
            if ($meshClientSet) {
                \Lyn\Http\Request::meshClient(null);
            }
        }
    }

    /**
     * Decodes {"fn": name, "args": [...] or {...}} and calls the function, or {"batch": [{"fn": ..., "args": ...},
     * ...]} and calls each (markup that updates in the browser asks for the values it needs in one request): the
     * response then lists each call's own response body (with its status when it failed). No transport checks:
     * use handle() for HTTP requests.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function dispatch(string $rawBody): array
    {
        try {
            $payload = \Lyn\Http\Request::decodeJson($rawBody, JSON_BIGINT_AS_STRING);
        } catch (RpcError $e) {
            return self::error(400, $e->getMessage());
        }
        if (is_array($payload) && array_key_exists('batch', $payload)) {
            $calls = $payload['batch'];
            if (!is_array($calls) || !array_is_list($calls) || $calls === [] || count($calls) > self::MAX_BATCH) {
                return self::error(400, 'Invalid request: "batch" must be a list of 1 to ' . self::MAX_BATCH . ' calls');
            }
            $results = [];
            foreach ($calls as $call) {
                $response = self::call($call);
                $results[] = $response['body']['ok'] ? $response['body'] : $response['body'] + ['status' => $response['status']];
            }
            return ['status' => 200, 'body' => ['ok' => true, 'results' => $results]];
        }
        return self::call($payload);
    }

    /**
     * Calls the function {"fn": name, "args": ...} names.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function call(mixed $payload): array
    {
        if (!is_array($payload) || !isset($payload['fn']) || !is_string($payload['fn'])) {
            return self::error(400, 'Invalid request: expected {"fn": "...", "args": [...]}');
        }
        $name = $payload['fn'];
        $args = $payload['args'] ?? [];
        if (!is_array($args)) {
            return self::error(400, 'Invalid request: "args" must be an array or an object');
        }
        $unknown = self::error(404, "Unknown server function '" . substr($name, 0, 100) . "'");
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $name)) {
            return $unknown;
        }
        if (!self::has($name)) {
            try {
                // Only functions some event handler calls are loaded and registered here
                Loader::loadServerFunction($name);
            } catch (Throwable $e) {
                self::log($e, $name);
                return self::error(500, self::isDebug() ? self::details($e, false) : "Server function {$name}() failed");
            }
        }

        // Microservice mesh routing: forward to remote service when registered for another node
        // (works even when the gateway and split service workers share the exact same repo!)
        $remoteService = \Lyn\Service\Mesh::resolveServiceFor($name);
        if ($remoteService !== null && $remoteService !== \Lyn\Service\Mesh::selfName()) {
            // The guard and the remote node get the declared name, not the caller's spelling (names match in
            // any case, so a guard checking for Admin\ must not be passed admin\...)
            $declared = self::$names[strtolower($name)] ?? \Lyn\Service\Mesh::canonicalName($name);
            try {
                self::checkGuard($declared, $args);
                if (self::has($name)) {
                    \Lyn\Http\Attributes::refuseGuest(new ReflectionFunction(self::$functions[strtolower($name)]));
                }
                $result = \Lyn\Service\Mesh::call($remoteService, $declared, $args);
                return ['status' => 200, 'body' => ['ok' => true, 'result' => $result]];
            } catch (RpcError $e) {
                return self::rpcErrorResponse($e);
            }
        }

        if (!self::has($name)) {
            return $unknown;
        }

        // Isolated split service node: only execute functions owned by this service
        if (\Lyn\Service\Mesh::isIsolatedService()) {
            $owner = \Lyn\Service\Mesh::declaredServiceFor($name);
            if ($owner !== \Lyn\Service\Mesh::selfName()) {
                return self::error(403, "Function '{$name}' is not served by service '" . \Lyn\Service\Mesh::selfName() . "'");
            }
        }

        try {
            self::checkGuard(self::$names[strtolower($name)], $args);
            $result = self::invoke($name, $args);
        } catch (RpcError $e) {
            return self::rpcErrorResponse($e);
        } catch (Throwable $e) {
            $mapped = self::$exceptionMapper !== null ? (self::$exceptionMapper)($e) : null;
            if ($mapped instanceof RpcError) {
                return self::rpcErrorResponse($mapped);
            }
            self::log($e, $name);
            return self::error(500, self::isDebug()
                ? self::details($e)
                : "Server function {$name}() failed");
        }

        try {
            // Bad UTF-8 becomes U+FFFD, as the response encodes it (#24), and NAN and INF null, as JSON.stringify
            // writes them; what still fails is a resource or recursion
            try {
                json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
            } catch (JsonException $e) {
                if ($e->getCode() !== JSON_ERROR_INF_OR_NAN) {
                    throw $e;
                }
                $result = Json::finite($result);
                json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
            }
        } catch (JsonException $e) {
            self::log($e, $name);
            return self::error(500, self::isDebug()
                ? "The return value of {$name}() can't be encoded as JSON: {$e->getMessage()}"
                : "Server function {$name}() failed");
        }

        return ['status' => 200, 'body' => ['ok' => true, 'result' => $result]];
    }

    /**
     * Binds request values to a function's parameters by name, checking their types the way server function
     * arguments are checked. For Lyn's JSON endpoints.
     *
     * @internal
     * @param array<string, mixed> $args parameter name => value
     * @return list<mixed>
     * @throws RpcError 400 for missing, unknown or mistyped arguments
     */
    public static function bindNamed(string $label, ReflectionFunction $ref, array $args): array
    {
        return self::bindArguments($label, $ref, $args);
    }

    /**
     * The RpcError the exception mapper turns an exception into, if any. For Lyn's JSON endpoints.
     *
     * @internal
     */
    public static function mapException(Throwable $e): ?RpcError
    {
        $mapped = self::$exceptionMapper !== null ? (self::$exceptionMapper)($e) : null;
        return $mapped instanceof RpcError ? $mapped : null;
    }

    /**
     * Where an exception was thrown, for debug messages: the .lyn file and line (compiled files keep the
     * source's line numbers), not the file in the compile cache.
     *
     * @internal
     */
    public static function location(Throwable $e): string
    {
        return (\Lyn\Lyn::sourceOfCompiled($e->getFile()) ?? basename($e->getFile())) . ':' . $e->getLine();
    }

    /**
     * What an unexpected error tells in debug mode: its class and message, without passwords and keys, and where.
     *
     * @internal
     */
    public static function details(Throwable $e, bool $where = true): string
    {
        return get_class($e) . ': ' . \Lyn\Dev\Mask::secrets($e->getMessage()) . ($where ? ' (' . self::location($e) . ')' : '');
    }

    /**
     * Sends an unexpected error to the configured logger (or PHP's error log). For Lyn's JSON endpoints.
     *
     * @internal
     */
    public static function report(Throwable $e, string $function): void
    {
        if (self::$logger !== null) {
            (self::$logger)($e, $function);
            return;
        }
        ErrorLog::write("[lyn] {$function}() threw " . get_class($e) . ": {$e->getMessage()} in " . self::fileOf($e));
    }

    /** Where in full, for the log: the .lyn file when there is one. */
    private static function fileOf(Throwable $e): string
    {
        return (\Lyn\Lyn::sourceOfCompiled($e->getFile()) ?? $e->getFile()) . ':' . $e->getLine();
    }

    /**
     * Encodes a handle()/dispatch() result as the HTTP response body.
     *
     * @param array{body: array<string, mixed>} $response
     */
    public static function encodeBody(array $response): string
    {
        return json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE)
            ?: '{"ok":false,"error":"Response encoding failed"}';
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function rpcErrorResponse(RpcError $e): array
    {
        $response = self::error($e->status, $e->getMessage());
        if ($e->data !== null) {
            $response['body']['data'] = $e->data;
        }
        if ($e->headers !== []) {
            $response['headers'] = $e->headers; // (a single call's: a batch answers 200 with each call's body)
        }
        return $response;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function error(int $status, string $message): array
    {
        return ['status' => $status, 'body' => ['ok' => false, 'error' => $message]];
    }

    private static function log(Throwable $e, string $name): void
    {
        if (self::$logger !== null) {
            (self::$logger)($e, $name);
            return;
        }
        ErrorLog::write("[lyn] Server function {$name}() threw " . get_class($e) . ": {$e->getMessage()} in " . self::fileOf($e));
    }

    private static function hostOf(string $origin): ?string
    {
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return "{$host}:{$port}";
    }

    private static function normalizeHost(string $host, string $origin): string
    {
        if (preg_match('/:\d+$/', $host) && !str_starts_with($host, '[')) {
            return $host;
        }
        if (str_starts_with($host, '[') && preg_match('/\]:\d+$/', $host)) {
            return $host;
        }
        $scheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        return $host . ':' . ($scheme === 'https' ? 443 : 80);
    }

    /**
     * @param array<int|string, mixed> $args
     * @return list<mixed>
     */
    /** @param string $name who is being called, for messages: 'App\\save()' or 'POST /api/loans' */
    private static function bindArguments(string $name, ReflectionFunction $ref, array $args): array
    {
        $params = $ref->getParameters();
        $bound = [];

        if ($args !== [] && !array_is_list($args)) {
            $known = [];
            foreach ($params as $param) {
                $pName = $param->getName();
                $known[$pName] = true;
                if ($param->isVariadic()) {
                    break;
                }
                if (array_key_exists($pName, $args)) {
                    $bound[] = self::checkType($name, $param, $args[$pName]);
                } elseif ($param->isDefaultValueAvailable()) {
                    $bound[] = $param->getDefaultValue();
                } else {
                    throw new RpcError("{$name}: missing argument \${$pName}");
                }
            }
            foreach (array_keys($args) as $key) {
                if (!isset($known[$key]) || is_int($key)) {
                    throw new RpcError("{$name}: unknown argument '" . substr((string) $key, 0, 50) . "'");
                }
            }
            return $bound;
        }

        $count = count($args);
        $variadic = null;
        foreach ($params as $i => $param) {
            if ($param->isVariadic()) {
                $variadic = $param;
                break;
            }
            if ($i < $count) {
                $bound[] = self::checkType($name, $param, $args[$i]);
            } elseif ($param->isDefaultValueAvailable()) {
                $bound[] = $param->getDefaultValue();
            } else {
                throw new RpcError("{$name}: missing argument \${$param->getName()}");
            }
        }
        if ($variadic !== null) {
            for ($i = count($bound); $i < $count; $i++) {
                $bound[] = self::checkType($name, $variadic, $args[$i]);
            }
        } elseif ($count > count($params)) {
            throw new RpcError("{$name} takes " . count($params) . ' argument' . (count($params) === 1 ? '' : 's') . ", {$count} given");
        }
        return $bound;
    }

    private static function checkType(string $fn, ReflectionParameter $param, mixed $value): mixed
    {
        $type = $param->getType();
        if ($type === null) {
            return $value;
        }
        $names = $type instanceof ReflectionUnionType
            ? array_map(static fn ($t): string => $t instanceof ReflectionNamedType ? $t->getName() : 'mixed', $type->getTypes())
            : [$type instanceof ReflectionNamedType ? $type->getName() : 'mixed'];
        if ($type->allowsNull()) {
            $names[] = 'null';
        }

        foreach ($names as $t) {
            $accepted = match ($t) {
                'mixed' => true,
                'null' => $value === null,
                // 2**63 as a float equals (float) PHP_INT_MAX, so the upper bound must be strict
                'int' => is_int($value) || (is_float($value) && floor($value) === $value
                    && $value >= (float) PHP_INT_MIN && $value < -(float) PHP_INT_MIN),
                'float' => is_int($value) || is_float($value),
                'string' => is_string($value),
                'bool' => is_bool($value),
                'true', 'false' => $value === ($t === 'true'),
                'array' => is_array($value),
                default => is_object($value) && ($value instanceof $t),
            };
            if ($accepted) {
                return match ($t) {
                    'int' => (int) $value,
                    'float' => (float) $value,
                    default => $value,
                };
            }
        }

        $position = $param->getPosition() + 1;
        // JSON's integers past PHP_INT_MAX are decoded as strings (never rounded): say so, not "string given"
        $given = in_array('int', $names, true) && is_string($value) && preg_match('/^-?\d{19,}$/', $value) === 1
            ? "the number {$value} given, which is outside an int's range (" . PHP_INT_MIN . ' to ' . PHP_INT_MAX . ')'
            : get_debug_type($value) . ' given';
        throw new RpcError(
            "{$fn}: argument #{$position} (\${$param->getName()}) must be of type " . implode('|', array_unique($names)) . ', ' . $given
        );
    }

    private static function unsupportedType(ReflectionParameter $param): ?string
    {
        $type = $param->getType();
        if ($type === null) {
            return null;
        }
        if ($type instanceof ReflectionIntersectionType) {
            return (string) $type;
        }
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $t) {
            if (!$t instanceof ReflectionNamedType || !in_array($t->getName(), self::JSON_TYPES, true)) {
                return (string) $t;
            }
        }
        return null;
    }
}
