<?php

declare(strict_types=1);

namespace Lyn\Http;

use JsonException;

/**
 * Immutable HTTP request object passed through middleware and available to handlers.
 */
final class Request
{
    public readonly string $method;
    public readonly string $path;

    /** @var array<string, string> lowercase header names */
    public readonly array $headers;

    /** @var array<string, mixed> */
    private array $attributes;

    /** @var array<string, list<UploadedFile>> */
    public readonly array $files;

    /** @var array<string, mixed> */
    public readonly array $form;

    /** @var array<string, string> */
    public readonly array $cookies;

    /** The most fields and files read from a raw multipart body (PHP's own max_input_vars is 1000 too) */
    public const MAX_MULTIPART_PARTS = 1000;

    /** The longest header block of one multipart part; a part with a longer one is ignored */
    private const MAX_PART_HEADER_BYTES = 16384;

    /** @var list<string>|null set by trustProxies(); null: LYN_TRUSTED_PROXIES from the environment */
    private static ?array $trustedProxies = null;

    /** The visitor's address a verified mesh call carried (see meshClient()), or null */
    private static ?string $meshClient = null;

    /**
     * The path of a request target: '/blog/post?page=2' is '/blog/post'.
     *
     * Not parse_url(): it reads a target that starts with '//' as a host and a path, so '//a//evil.com/' would
     * be the path '//evil.com/' (and the trailing-slash redirect sent browsers to evil.com) and '//x/admin'
     * would be '/admin'. Here everything before the query is the path, as the browser sent it. Only an
     * absolute-form target ('http://host/path', which HTTP/1.1 servers must accept) has its host left out.
     * Letters, digits and - . _ ~ that were sent percent-encoded are decoded (they mean the same, RFC 3986), so
     * '/%61dmin' doesn't look like another path than '/admin' to a middleware while the router opens it.
     */
    public static function pathOf(string $uri): string
    {
        $path = substr($uri, 0, strcspn($uri, '?#'));
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1) {
            $parsed = parse_url($path, PHP_URL_PATH);
            $path = is_string($parsed) ? $parsed : '';
        }
        if (str_contains($path, '%')) {
            $path = (string) preg_replace_callback('/%(?:2[de]|3[0-9]|4[1-9a-f]|5[0-9af]|6[1-9a-f]|7[0-9ae])/i',
                static fn (array $m): string => chr((int) hexdec(substr($m[0], 1))), $path);
        }
        return str_starts_with($path, '/') ? $path : '/' . $path;
    }

    /** What proxies, CDNs and tunnels add to the requests they pass on (hmr/main.go has the same list) */
    private const FORWARDING_HEADERS = '/^(forwarded.*|via|x-forwarded.*|x-original-.+|cf-.+|cdn-loop|client-ip|true-client-ip'
        . '|(fly|fastly)-client-ip|do-connecting-ip|x-(real|client|cluster-client|remote|azure-client|envoy-external)-(ip|addr|address)'
        . '|x-(azure|appengine|vercel|envoy)-.+)$/D';

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $attributes
     * @param array<string, UploadedFile|list<UploadedFile>> $files
     * @param array<string, mixed> $form
     */
    public function __construct(
        string $method,
        public readonly string $uri,
        public readonly array $query = [],
        array $headers = [],
        public readonly string $body = '',
        array $cookies = [],
        public readonly string $ip = '127.0.0.1',
        array $attributes = [],
        array $files = [],
        array $form = [],
    ) {
        $this->method = strtoupper($method);
        // '/admin/' and '//admin' open what '/admin' does (or redirect to it), so that is what middleware compares
        $path = rtrim((string) preg_replace('#/{2,}#', '/', self::pathOf($uri)), '/');
        $this->path = $path === '' ? '/' : $path;
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower($k)] = $v;
        }
        $this->headers = $normalized;
        $this->attributes = $attributes;
        // Without cookies given, they are the Cookie header's: middleware that reads a session or an API
        // cookie then sees the request's own, wherever the Request was built
        $this->cookies = $cookies === [] && isset($normalized['cookie']) ? self::parseCookies($normalized['cookie']) : $cookies;

        $normFiles = [];
        foreach ($files as $k => $v) {
            if ($v instanceof UploadedFile) {
                $normFiles[(string) $k] = [$v];
            } elseif (is_array($v)) {
                $list = array_values(array_filter($v, static fn ($item): bool => $item instanceof UploadedFile));
                if ($list !== []) {
                    $normFiles[(string) $k] = $list;
                }
            }
        }
        $parsedForm = $form;

        // Parse raw multipart/form-data body when files weren't explicitly provided (tests, App::handle, PUT)
        $ct = (string) ($this->headers['content-type'] ?? '');
        if ($normFiles === [] && $parsedForm === [] && $this->body !== '' && stripos($ct, 'multipart/form-data') !== false) {
            [$parsedForm, $normFiles] = self::parseMultipart($ct, $this->body);
        } elseif ($parsedForm === [] && $this->body !== '' && stripos($ct, 'application/x-www-form-urlencoded') !== false) {
            parse_str($this->body, $parsedForm);
        }

        $this->files = $normFiles;
        $this->form = $parsedForm;
    }

    /**
     * Builds a Request from PHP globals ($_SERVER, $_GET, $_COOKIE, php://input).
     */
    public static function fromGlobals(int $maxBodyBytes = 1048576): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            }
        }

        $body = '';
        $stream = fopen('php://input', 'rb');
        if ($stream !== false) {
            $body = (string) stream_get_contents($stream, $maxBodyBytes + 1);
            fclose($stream);
        }

        $cookies = [];
        foreach ($_COOKIE as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $cookies[$k] = $v;
            }
        }

        $ip = self::clientIp();
        $files = self::normalizePhpFiles($_FILES);
        $form = $_POST;

        return new self($method, $uri, $query, $headers, $body, $cookies, $ip, [], $files, $form);
    }

    /**
     * Normalizes PHP's `$_FILES` superglobal (both single and multi-file `name="photos[]"`) into UploadedFile lists.
     *
     * @param array<string, mixed> $rawFiles
     * @return array<string, list<UploadedFile>>
     */
    public static function normalizePhpFiles(array $rawFiles): array
    {
        $out = [];
        foreach ($rawFiles as $field => $entry) {
            if (!is_array($entry) || !isset($entry['name'])) {
                continue;
            }
            if (is_array($entry['name'])) {
                $count = count($entry['name']);
                for ($i = 0; $i < $count; $i++) {
                    $err = (int) ($entry['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                    if ($err === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    $out[(string) $field][] = UploadedFile::fromPhpFile([
                        'name' => $entry['name'][$i] ?? '',
                        'tmp_name' => $entry['tmp_name'][$i] ?? '',
                        'type' => $entry['type'][$i] ?? '',
                        'size' => $entry['size'][$i] ?? 0,
                        'error' => $err,
                    ]);
                }
            } else {
                $err = (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $out[(string) $field] = [UploadedFile::fromPhpFile($entry)];
            }
        }
        return $out;
    }

    /**
     * Parses a raw RFC 7578 `multipart/form-data` HTTP body into `[$fields, $files]`.
     *
     * @return array{0: array<string, mixed>, 1: array<string, list<UploadedFile>>}
     */
    public static function parseMultipart(string $contentType, string $body): array
    {
        if (preg_match('/boundary=(?:"([^"]+)"|([^\s;]+))/i', $contentType, $bm) !== 1) {
            return [[], []];
        }
        $boundary = ($bm[1] !== '' ? $bm[1] : $bm[2]);
        if (strlen($boundary) > 200) {
            return [[], []]; // (RFC 2046 allows 70 characters; searching for a long one can take seconds)
        }
        $delimiter = '--' . $boundary;
        // At most MAX_MULTIPART_PARTS parts, as PHP's max_input_vars limits its own parsing: a body of many tiny
        // parts would otherwise cost far more memory and time than its size suggests. The rest is ignored.
        $parts = explode($delimiter, $body, self::MAX_MULTIPART_PARTS + 2);
        array_shift($parts); // preamble before first boundary
        if (count($parts) > self::MAX_MULTIPART_PARTS) {
            // Everything after the last part kept, unsplit: only the closing '--' unless there were more parts
            if (str_contains((string) array_pop($parts), $delimiter)) {
                \Lyn\Runtime\ErrorLog::write('[lyn] multipart body has more than ' . self::MAX_MULTIPART_PARTS . ' parts; the rest were ignored');
            }
        }

        $fields = [];
        $files = [];
        foreach ($parts as $part) {
            if ($part === '' || str_starts_with($part, '--')) {
                continue;
            }
            $part = ltrim($part, "\r\n");
            $split = strpos($part, "\r\n\r\n");
            $sepLen = 4;
            if ($split === false) {
                $split = strpos($part, "\n\n");
                $sepLen = 2;
            }
            if ($split === false || $split > self::MAX_PART_HEADER_BYTES) {
                continue; // (headers of megabytes of line breaks would each become a string of their own)
            }
            $rawHeaders = substr($part, 0, $split);
            $content = substr($part, $split + $sepLen);
            // Strip trailing CRLF or LF belonging to the next boundary
            if (str_ends_with($content, "\r\n")) {
                $content = substr($content, 0, -2);
            } elseif (str_ends_with($content, "\n")) {
                $content = substr($content, 0, -1);
            }

            $disp = '';
            $partMime = 'application/octet-stream';
            foreach (preg_split('/\r?\n/', $rawHeaders) ?: [] as $hLine) {
                if (stripos($hLine, 'Content-Disposition:') === 0) {
                    $disp = trim(substr($hLine, 20));
                } elseif (stripos($hLine, 'Content-Type:') === 0) {
                    $partMime = trim(substr($hLine, 13));
                }
            }
            if (preg_match('/\bname="([^"]+)"/', $disp, $nm) !== 1) {
                continue;
            }
            $fieldName = $nm[1];
            $isList = str_ends_with($fieldName, '[]');
            $cleanName = $isList ? substr($fieldName, 0, -2) : $fieldName;

            if (preg_match('/\bfilename="([^"]*)"/', $disp, $fm) === 1) {
                if ($fm[1] === '' && $content === '') {
                    continue;
                }
                $files[$cleanName][] = UploadedFile::fromBytes($fm[1] !== '' ? $fm[1] : 'upload.bin', $content, $partMime);
            } elseif ($isList) {
                $fields[$cleanName][] = $content;
            } else {
                $fields[$cleanName] = $content;
            }
        }
        return [$fields, $files];
    }

    /** Returns the first uploaded file for `$key`, or `null`. */
    public function file(string $key): ?UploadedFile
    {
        return $this->files[$key][0] ?? null;
    }

    /**
     * Returns all uploaded files for `$key` (supports multi-file `photos[]` inputs).
     *
     * @return list<UploadedFile>
     */
    public function files(string $key): array
    {
        return $this->files[$key] ?? [];
    }

    public function hasFile(string $key): bool
    {
        return isset($this->files[$key][0]) && $this->files[$key][0]->isValid();
    }

    /** @return array<string, list<UploadedFile>> */
    public function allFiles(): array
    {
        return $this->files;
    }

    /** Looks up an input field from form/multipart data, JSON body, or query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->form)) {
            return $this->form[$key];
        }
        $json = $this->json();
        if (is_array($json) && array_key_exists($key, $json)) {
            return $json[$key];
        }
        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }
        return $default;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /**
     * The first header that shows a proxy or tunnel passed this request on (Forwarded, X-Forwarded-*, X-Real-IP,
     * CF-Connecting-IP, ...), or null. For checks that ask whether the visitor sits at this machine: a tunnel running
     * here connects from 127.0.0.1 for visitors from anywhere. Absence proves nothing; combine it with other checks.
     */
    public function forwardingHeader(): ?string
    {
        foreach (array_keys($this->headers) as $name) {
            $name = strtolower(strtr((string) $name, '_', '-'));
            if (preg_match(self::FORWARDING_HEADERS, $name) === 1) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Whether the visitor reached the app over HTTPS: PHP says so (the HTTPS server variable), or the request
     * came from a trusted proxy (trustProxies(), LYN_TRUSTED_PROXIES) whose X-Forwarded-Proto says https.
     * From anyone else X-Forwarded-Proto is ignored, as X-Forwarded-For is in clientIp().
     */
    public function isSecure(): bool
    {
        $https = $_SERVER['HTTPS'] ?? null;
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }
        $proto = $this->header('x-forwarded-proto');
        $trusted = self::trustedProxies();
        if ($proto === null || $trusted === []) {
            return false;
        }
        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array('*', $trusted, true) && !self::ipInRanges($peer, $trusted)) {
            return false;
        }
        // The proxy nearest the visitor writes first; that hop is the one the visitor used
        return strtolower(trim(explode(',', $proto)[0])) === 'https';
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth !== null && preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m) === 1) {
            return trim($m[1]);
        }
        return null;
    }

    public function expectsJson(): bool
    {
        $accept = strtolower((string) $this->header('accept', ''));
        $ct = strtolower((string) $this->header('content-type', ''));
        return str_contains($accept, 'application/json')
            || str_contains($ct, 'application/json')
            || $this->header('x-lyn-rpc') === '1';
    }

    /** How deep JSON in a request body may nest (arrays and objects); deeper is refused with a 400. */
    public const JSON_MAX_DEPTH = 64;

    /**
     * Decodes the JSON request body: null when it's empty or not an object or array. A body that isn't valid JSON,
     * or nests deeper than JSON_MAX_DEPTH, throws an RpcError (400), which an endpoint answers with
     * {"error": "Invalid JSON in request body: ..."}, as it answers one it decodes itself.
     *
     * @return array<string, mixed>|null
     * @throws \Lyn\Runtime\RpcError
     */
    public function json(): ?array
    {
        if (trim($this->body) === '') {
            return null;
        }
        $decoded = self::decodeJson($this->body);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * $body decoded as JSON (objects as arrays), or an RpcError (400) that says what is wrong with it: the same
     * for server functions, endpoints and Request::json().
     *
     * @throws \Lyn\Runtime\RpcError
     */
    public static function decodeJson(string $body, int $flags = 0): mixed
    {
        try {
            return json_decode($body, true, self::JSON_MAX_DEPTH, $flags | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $why = match ($e->getCode()) {
                JSON_ERROR_DEPTH => ': it nests deeper than ' . self::JSON_MAX_DEPTH . ' levels',
                JSON_ERROR_UTF16 => ': a string holds half of a UTF-16 surrogate pair (\\ud800-\\udfff) on its own',
                JSON_ERROR_UTF8 => ': it is not valid UTF-8',
                default => '',
            };
            throw new \Lyn\Runtime\RpcError('Invalid JSON in request body' . $why, 400);
        }
    }

    /**
     * Whether a browser says this request comes from another site, the way server functions check it:
     * Sec-Fetch-Site other than same-origin or none, or an Origin (including "null") whose host and port aren't
     * the Host header's. A request with neither header (curl, another server) isn't: only browsers carry a
     * visitor's cookies to a site on another site's behalf.
     */
    public function isCrossSite(): bool
    {
        $site = $this->header('sec-fetch-site');
        if ($site !== null && !in_array(strtolower(trim($site)), ['same-origin', 'none'], true)) {
            return true;
        }
        $origin = $this->header('origin');
        if ($origin === null) {
            return false;
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'])) {
            return true; // "null" (sandboxed frames, data: URLs) and anything else that names no site
        }
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $originHost = strtolower($parts['host']) . ':' . ($parts['port'] ?? $defaultPort);
        $host = strtolower(trim((string) $this->header('host')));
        if ($host === '') {
            return true;
        }
        if (preg_match('/:\d+$/', $host) !== 1 || (str_starts_with($host, '[') && preg_match('/\]:\d+$/', $host) !== 1)) {
            $host .= ':' . $defaultPort;
        }
        return $originHost !== $host;
    }

    /**
     * Believes X-Forwarded-For from these proxies (addresses or CIDR ranges, '10.0.0.0/8'), so that the
     * address rate limits and logs use is the visitor's, not the proxy's. '*' trusts whichever address
     * connected, for hosts whose proxies' addresses aren't known; then only the last address in the header
     * is believed. `LYN_TRUSTED_PROXIES` in .env does the same, comma-separated.
     *
     * @param list<string> $proxies
     */
    public static function trustProxies(array $proxies): void
    {
        self::$trustedProxies = array_values(array_filter(array_map('trim', $proxies), static fn (string $p): bool => $p !== ''));
    }

    /** Forgets trustProxies() (for tests): LYN_TRUSTED_PROXIES is read again. */
    public static function resetTrustedProxies(): void
    {
        self::$trustedProxies = null;
    }

    /**
     * The visitor's address: $peer (REMOTE_ADDR by default), or, when $peer is a trusted proxy, the address
     * X-Forwarded-For names for the request it forwarded. Without trusted proxies, always $peer: anyone can
     * send X-Forwarded-For, so believing it from anyone would let a client choose its own address.
     */
    public static function clientIp(?string $peer = null, ?string $forwardedFor = null): string
    {
        // On a service node, during a call the gateway signed: the visitor it was made for, not the gateway
        if (self::$meshClient !== null) {
            return self::$meshClient;
        }
        $peer ??= (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $forwardedFor ??= isset($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])
            ? $_SERVER['HTTP_X_FORWARDED_FOR'] : null;
        $trusted = self::trustedProxies();
        if ($trusted === [] || $forwardedFor === null || trim($forwardedFor) === '') {
            return $peer;
        }
        if (!in_array('*', $trusted, true) && !self::ipInRanges($peer, $trusted)) {
            return $peer;
        }
        // Each proxy adds the address it was connected from at the end, so read from the right: the first
        // address that isn't one of ours is the visitor. Whatever is left of it, the visitor wrote.
        $client = $peer;
        foreach (array_reverse(explode(',', $forwardedFor)) as $hop) {
            $ip = self::bareIp(trim($hop));
            if ($ip === null) {
                break;
            }
            $client = $ip;
            if (!self::ipInRanges($ip, $trusted)) {
                break;
            }
        }
        return $client;
    }

    /**
     * Sets the visitor's address for the rest of a service call (null ends it). ServerRegistry calls it on an
     * isolated node with the address in the gateway's signed service token, so rate limits and anything else
     * that reads clientIp() count per visitor, not per gateway. The token is checked first: only the gateway
     * can choose this address. An invalid address is ignored.
     *
     * @internal
     */
    public static function meshClient(?string $ip): void
    {
        self::$meshClient = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /** @return list<string> */
    private static function trustedProxies(): array
    {
        if (self::$trustedProxies !== null) {
            return self::$trustedProxies;
        }
        foreach ([\Lyn\Config\Env::get('LYN_TRUSTED_PROXIES'), getenv('LYN_TRUSTED_PROXIES')] as $list) {
            if (is_string($list) && trim($list) !== '') {
                return array_values(array_filter(array_map('trim', explode(',', $list)), static fn (string $p): bool => $p !== ''));
            }
        }
        return [];
    }

    /** '1.2.3.4', '1.2.3.4:5678', '[::1]:80' and '::1' => the address alone; null for anything else ('unknown') */
    private static function bareIp(string $value): ?string
    {
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $value, $m) === 1) {
            $value = $m[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $m) === 1) {
            $value = $m[1];
        }
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    /** @param list<string> $ranges addresses and CIDR ranges ('*' matches nothing here) */
    private static function ipInRanges(string $ip, array $ranges): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($ranges as $range) {
            [$net, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];
            $netBin = @inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = $bits === null ? strlen($bin) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    /** 'a=1; b=two%20words' => ['a' => '1', 'b' => 'two words'], as PHP fills $_COOKIE */
    private static function parseCookies(string $header): array
    {
        $cookies = [];
        foreach (explode(';', $header) as $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;
            }
            $name = trim(substr($pair, 0, $eq));
            if ($name !== '' && !isset($cookies[$name])) {
                $cookies[$name] = urldecode(trim(substr($pair, $eq + 1)));
            }
        }
        return $cookies;
    }

    public function withAttribute(string $key, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;
        return $clone;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /** @return array<string, mixed> every attribute middleware set with withAttribute() */
    public function attributes(): array
    {
        return $this->attributes;
    }
}
