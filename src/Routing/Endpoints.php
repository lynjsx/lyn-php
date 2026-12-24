<?php

declare(strict_types=1);

namespace Lyn\Routing;

use JsonException;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use ReflectionFunction;
use Throwable;

/**
 * Answers the project's JSON endpoints: plain functions with #[Route].
 *
 *     #[Route('/api/loans/{id}')]
 *     function loan(int $id): array { ... }              // GET /api/loans/7
 *
 *     #[Route('/api/loans', method: 'POST')]
 *     function applyForLoan(int $configId, float $amount): array { ... }
 *                                                        // POST /api/loans {"configId": 2, "amount": 5000}
 *
 * {param}s in the path fill the parameters of the same name. The other parameters come from the query string
 * for GET and DELETE, and from the keys of a JSON object body for POST, PUT and PATCH, which must be sent with
 * Content-Type: application/json (so a form on another site can't post to them). An endpoint that takes a
 * Request or an UploadedFile also takes forms and multipart bodies, but only from the same site: a browser
 * request that says it comes from another one (Sec-Fetch-Site, Origin against Host) is a 403, as for server
 * functions. Values are converted to and checked against the parameter types: a bad one is a 400.
 *
 * The return value is sent as JSON with status 200; null sends 204 No Content; a Lyn\Http\Response is sent as
 * it is (Response::json($data, 201) chooses the status). Throw RpcError('Not found', 404) to answer with an
 * error: the body is {"error": "Not found"}, plus "data" if given. Other exceptions are a 500 (with the
 * message only in debug mode) and go to the logger configured on ServerRegistry.
 *
 * Endpoints are public URLs: check who is asking inside each one (or with middleware in Laravel).
 */
final class Endpoints
{
    public function __construct(private readonly Islands $islands)
    {
    }

    /**
     * The endpoint's response, or null when no endpoint answers this request (a page may, or nothing: 404).
     *
     * @param array<string, mixed> $query the parsed query string
     * @param array<string, string> $headers lowercase names
     * @param Request|null $request the request as global middleware passed it on (its URI, cookies, address and
     *     attributes reach a `Request $req` parameter and the endpoint's #[Middleware])
     */
    public function handle(string $method, string $path, array $query = [], array $headers = [], string $body = '', ?Request $request = null): ?Response
    {
        $method = strtoupper($method);
        $this->islands->boot($request);
        $routes = $this->islands->project()->routes();
        if ($routes->endpoints() === []) {
            return null;
        }
        $matches = $routes->matchEndpoints($path);
        if ($matches === []) {
            return null;
        }
        $wanted = $method === 'HEAD' ? 'GET' : $method;
        if (!isset($matches[$wanted])) {
            if ($wanted === 'GET' && $routes->match($path, $query) !== null) {
                return null; // a page has this URL
            }
            $allow = array_keys($matches);
            if (!isset($matches['GET']) && $routes->match($path, $query) !== null) {
                $allow[] = 'GET';
            }
            if (in_array('GET', $allow, true)) {
                $allow[] = 'HEAD';
            }
            $allow = implode(', ', $allow);
            return $method === 'OPTIONS'
                ? new Response(204, ['Allow' => $allow], '')
                : self::error(405, 'Method Not Allowed', ['Allow' => $allow]);
        }

        [$endpoint, $args] = $matches[$wanted];
        $response = $this->call($endpoint, $args, $query, $headers, $body, $request ?? new Request(
            $method,
            $path . ($query === [] ? '' : '?' . http_build_query($query)),
            $query,
            $headers,
            '',
            array_filter($_COOKIE, static fn ($v, $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH),
            Request::clientIp(),
        ));
        return $method === 'HEAD' ? new Response($response->status, $response->headers, '') : $response;
    }

    /** Whether $value (a string, or an array of them, keys too) is valid UTF-8. */
    private static function isUtf8(mixed $value): bool
    {
        if (is_string($value)) {
            return preg_match('//u', $value) === 1;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                if (!self::isUtf8((string) $k) || !self::isUtf8($v)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $args from the path
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function call(EndpointRoute $endpoint, array $args, array $query, array $headers, string $body, Request $request): Response
    {
        $label = "{$endpoint->method} {$endpoint->path}";
        $fromPath = array_flip($endpoint->placeholders);
        $isRequestType = static fn (string $t): bool => in_array(strtolower(ltrim(trim($t), '?\\')), ['request', 'lyn\\http\\request'], true);
        $isUploadType = static fn (string $t): bool => in_array(strtolower(ltrim(trim($t), '?\\')), ['uploadedfile', 'lyn\\http\\uploadedfile'], true);
        // The request as it came (its URI, not the route's pattern), with the body and the uploads PHP parsed
        $req = new Request(
            $request->method,
            $request->uri,
            $query,
            $headers,
            $body,
            $request->cookies,
            $request->ip,
            $request->attributes(),
            $_FILES !== [] ? Request::normalizePhpFiles($_FILES) : $request->files,
            $_POST !== [] ? $_POST : $request->form,
        );

        // Text that isn't UTF-8 (?q=%C0%AF) is refused here, with the parameter it came in: passed on, it would
        // fail later, where the response is encoded as JSON, as a 500
        foreach (['Path parameter' => array_intersect_key($args, $fromPath), 'Query parameter' => $query, 'Form field' => $req->form] as $what => $values) {
            foreach ($values as $name => $value) {
                if (!self::isUtf8($value)) {
                    return self::error(400, "{$what} '{$name}' is not valid UTF-8");
                }
            }
        }

        if ($endpoint->takesBody()) {
            $contentType = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));
            $isMultipart = $contentType === 'multipart/form-data';
            $isFormUrl = $contentType === 'application/x-www-form-urlencoded';
            $isJson = $contentType === 'application/json' || str_ends_with($contentType, '+json');
            $acceptsRawRequest = false;
            $acceptsUpload = false;
            $paramNames = [];
            foreach ($endpoint->params as $param) {
                $paramNames[$param['name']] = true;
                if ($isRequestType($param['type'])) {
                    $acceptsRawRequest = true;
                }
                if ($isUploadType($param['type'])) {
                    $acceptsUpload = true;
                }
            }
            if (!$isJson && !($isMultipart && ($acceptsUpload || $acceptsRawRequest)) && !($isFormUrl && $acceptsRawRequest) && !$acceptsRawRequest) {
                return self::error(415, 'Send the body as JSON, with Content-Type: application/json');
            }
            // A form on another site can send a form, multipart or text body (not JSON) with the visitor's
            // cookies, so those are refused when the browser says the page that sent them is elsewhere
            if (!$isJson && $req->isCrossSite()) {
                return self::error(403, 'Cross-site requests to this endpoint are not allowed');
            }
            $maxBytes = self::maxBodyBytes($contentType);
            $length = $headers['content-length'] ?? null;
            if (strlen($body) > $maxBytes || ($length !== null && (int) $length > $maxBytes)) {
                return self::error(413, 'Request body is too large');
            }
            if (Request::isCutShort($length, $headers['content-encoding'] ?? null, $contentType, $body)) {
                return self::error(400, 'The request ended before its body was complete');
            }
            $data = [];
            if ($isMultipart || $isFormUrl) {
                $data = $req->form;
            } elseif ($isJson && trim($body) !== '') {
                try {
                    $data = Request::decodeJson($body, JSON_BIGINT_AS_STRING);
                } catch (RpcError $e) {
                    return self::error(400, $e->getMessage());
                }
                if (!is_array($data) || ($data !== [] && array_is_list($data))) {
                    return self::error(400, 'The body must be a JSON object whose keys are the parameters');
                }
            }
            $missing = [];
            foreach ($endpoint->params as $param) {
                $pName = $param['name'];
                if ($isRequestType($param['type'])) {
                    $args[$pName] = $req;
                    continue;
                }
                if ($isUploadType($param['type'])) {
                    $uploaded = $req->file($pName);
                    if ($uploaded !== null) {
                        $args[$pName] = $uploaded;
                    } elseif (!$param['optional'] && !$param['nullable']) {
                        $missing[] = "\"{$pName}\"";
                    } elseif ($param['nullable']) {
                        $args[$pName] = null;
                    }
                    continue;
                }
                if (!isset($fromPath[$pName]) && !$param['optional'] && !$param['variadic'] && !array_key_exists($pName, $data)) {
                    $missing[] = "\"{$pName}\"";
                }
            }
            if ($missing !== []) {
                return self::error(400, 'Missing ' . self::join($missing) . ' in the request body');
            }
            $paramTypes = [];
            foreach ($endpoint->params as $param) {
                $paramTypes[$param['name']] = $param['type'];
            }
            foreach ($data as $key => $value) {
                if (isset($fromPath[$key])) {
                    return self::error(400, "\"{$key}\" comes from the path, not the request body");
                }
                if ($acceptsRawRequest && !isset($paramNames[$key])) {
                    continue;
                }
                if (!isset($args[$key])) {
                    if (($isMultipart || $isFormUrl) && isset($paramTypes[$key]) && is_string($value)) {
                        $cast = PageRoute::cast($value, $paramTypes[$key]);
                        if ($cast === null) {
                            return self::error(400, "Form field '{$key}' must be " . self::describe($paramTypes[$key]));
                        }
                        $args[$key] = $cast;
                    } else {
                        $args[$key] = $value;
                    }
                }
            }
        } else {
            $missing = [];
            $invalid = [];
            foreach ($endpoint->params as $param) {
                $name = $param['name'];
                if ($isRequestType($param['type'])) {
                    $args[$name] = $req;
                    continue;
                }
                if (isset($fromPath[$name])) {
                    continue;
                }
                if (!array_key_exists($name, $query)) {
                    if (!$param['optional'] && !$param['variadic']) {
                        $missing[] = "'{$name}'";
                    }
                    continue;
                }
                $value = PageRoute::cast($query[$name], $param['type']);
                if ($value === null) {
                    $invalid[] = "Query parameter '{$name}' must be " . self::describe($param['type']);
                    continue;
                }
                $args[$name] = $value;
            }
            if ($missing !== [] || $invalid !== []) {
                $problems = $missing === [] ? [] : ['Missing query parameter' . (count($missing) > 1 ? 's ' : ' ') . self::join($missing)];
                return self::error(400, implode('. ', [...$problems, ...$invalid]));
            }
        }

        try {
            $this->islands->project()->requireSymbol($endpoint->function);
            $ref = new ReflectionFunction($endpoint->function);
            return \Lyn\Http\Attributes::wrapHttp($ref, $req, function () use ($label, $ref, $args, $endpoint): Response {
                try {
                    $result = $ref->invokeArgs(ServerRegistry::bindNamed($label, $ref, $args));
                } catch (RpcError $e) {
                    return self::rpcError($e);
                } catch (Throwable $e) {
                    $mapped = ServerRegistry::mapException($e);
                    if ($mapped !== null) {
                        return self::rpcError($mapped);
                    }
                    ServerRegistry::report($e, $endpoint->function);
                    return self::error(500, ServerRegistry::isDebug()
                        ? ServerRegistry::details($e)
                        : 'Internal Server Error');
                }

                if ($result instanceof Response) {
                    return $result;
                }
                if ($result === null) {
                    return new Response(204, ['Cache-Control' => 'no-store'], '');
                }
                try {
                    return Response::json($result);
                } catch (JsonException $e) {
                    ServerRegistry::report($e, $endpoint->function);
                    return self::error(500, ServerRegistry::isDebug()
                        ? "The return value of {$endpoint->function}() can't be encoded as JSON: {$e->getMessage()}"
                        : 'Internal Server Error');
                }
            }, isPage: false, args: $args);
        } catch (RpcError $e) {
            return self::rpcError($e);
        } catch (Throwable $e) {
            $mapped = ServerRegistry::mapException($e);
            if ($mapped !== null) {
                return self::rpcError($mapped);
            }
            ServerRegistry::report($e, $endpoint->function);
            return self::error(500, ServerRegistry::isDebug()
                ? ServerRegistry::details($e)
                : 'Internal Server Error');
        }
    }

    /** The largest body an endpoint takes with this content type: 50 MB for uploads, else maxBodyBytes. */
    public static function maxBodyBytes(string $contentType): int
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));
        return $type === 'multipart/form-data'
            ? max(52_428_800, ServerRegistry::maxBodyBytes())
            : ServerRegistry::maxBodyBytes();
    }

    private static function rpcError(RpcError $e): Response
    {
        $body = ['error' => $e->getMessage()];
        if ($e->data !== null) {
            $body['data'] = $e->data;
        }
        return Response::json($body, $e->status);
    }

    /** @param array<string, string> $headers */
    private static function error(int $status, string $message, array $headers = []): Response
    {
        return Response::json(['error' => $message], $status, $headers);
    }

    /** @param list<string> $items 'a', 'b' and 'c' */
    private static function join(array $items): string
    {
        $last = array_pop($items);
        return $items === [] ? (string) $last : implode(', ', $items) . ' and ' . $last;
    }

    /** int => 'an integer', ?string => 'a string', int|float => 'an integer or a number' */
    private static function describe(string $type): string
    {
        $names = [
            'int' => 'an integer', 'float' => 'a number', 'bool' => 'true or false (1, 0, true, false, yes, no, on, off)',
            'array' => 'an array (name[]=a&name[]=b)', 'string' => 'a string', 'true' => 'true', 'false' => 'false',
        ];
        $parts = [];
        foreach (explode('|', $type) as $t) {
            $t = strtolower(ltrim(trim($t), '?\\'));
            if (isset($names[$t])) {
                $parts[] = $names[$t];
            }
        }
        return $parts === [] ? 'of type ' . $type : implode(' or ', array_unique($parts));
    }
}
