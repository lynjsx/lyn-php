<?php

declare(strict_types=1);

namespace Lyn\Http;

/**
 * Whether a request comes from this computer, for what only the developer may use (Lyn Studio, the Admin Console
 * without a password).
 *
 * A connection from 127.0.0.1 isn't enough: a tunnel (ngrok, cloudflared) or a reverse proxy runs on this computer
 * too, and connects from 127.0.0.1 for a visitor anywhere. Most say who they connect for in a header, so every address
 * in such a header has to be this computer's as well. The headers can only make a visitor less local: one who connects
 * from elsewhere and sends `X-Forwarded-For: 127.0.0.1` stays remote.
 *
 * What passes on no address can't be told from a local browser: raw TCP (`ssh -R`, `ngrok tcp`), and a proxy that isn't
 * set to send X-Forwarded-For, such as nginx with only `proxy_pass`.
 */
final class LocalVisitor
{
    /** Headers in which proxies name the visitor's address. lyn-hmr (hmr/visitor.go) reads the same ones */
    private const ADDRESS_HEADERS = ['x-forwarded-for', 'x-real-ip', 'cf-connecting-ip', 'true-client-ip', 'x-client-ip',
        'x-cluster-client-ip', 'fly-client-ip'];

    /**
     * @param string $peer the address that connected (REMOTE_ADDR), never one from a header
     * @param array<array-key, mixed> $headers
     */
    public static function isLocal(string $peer, array $headers): bool
    {
        return self::isLoopback($peer) && self::remoteHeader($headers) === null;
    }

    /**
     * The first header that says the request was made for someone elsewhere, as "Name: value", or null.
     *
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed>|null $sent the headers as they were sent; default this request's
     */
    public static function remoteHeader(array $headers, ?array $sent = null): ?string
    {
        // $_SERVER has one HTTP_X_FORWARDED_FOR for X-Forwarded-For, X_Forwarded_For and X.Forwarded.For, so a
        // visitor's could hide the one a tunnel added: look at every header by the name it was sent with
        $sent ??= PHP_SAPI !== 'cli' && function_exists('getallheaders') ? getallheaders() : [];
        $host = null;
        foreach ([$headers, $sent] as $set) {
            foreach ($set as $name => $value) {
                if (strtolower((string) $name) === 'host' && is_string($value)) {
                    $host ??= self::hostName($value);
                }
            }
        }
        foreach ([$headers, $sent] as $set) {
            foreach ($set as $name => $value) {
                $key = self::headerName((string) $name);
                $value = is_scalar($value) ? trim((string) $value, " \t") : '';
                if ($value === '') {
                    continue;
                }
                $remote = match (true) {
                    // No header has such a name: PHP's server makes one of a folded line and the header after it
                    preg_match('/\s/', (string) $name) === 1 => true,
                    // It also joins a line without a colon to the next header: X-A and X-Forwarded-For
                    preg_match('/.(' . implode('|', self::ADDRESS_HEADERS) . ')$/D', $key, $m) === 1 => self::hasRemote(explode(',', $value)),
                    in_array($key, self::ADDRESS_HEADERS, true) => self::hasRemote(explode(',', $value)),
                    $key === 'forwarded' => self::isForwardedElsewhere($value, $host),
                    // A tunnel that asks for localhost here tells the name the visitor used
                    $key === 'x-forwarded-host' => self::hasOtherHost(explode(',', $value), $host),
                    default => false,
                };
                if ($remote) {
                    return ucwords($key, '-') . ': ' . substr($value, 0, 100);
                }
            }
        }
        return null;
    }

    /** The name under which PHP sees a header, with dashes: x-forwarded-for for X_Forwarded_For and X.Forwarded.For */
    public static function headerName(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '-', strtolower($name));
    }

    /**
     * For a refusal: which header told, when one did. Otherwise nothing.
     *
     * @param array<array-key, mixed> $headers
     */
    public static function reason(array $headers): string
    {
        $header = self::remoteHeader($headers);
        if ($header === null) {
            return '';
        }
        // lyn-hmr's "unknown": the proxy named another host, or no address
        $why = str_ends_with($header, ': unknown') ? 'which gave another host name or hid the address' : $header;
        return ". This request is from another computer, or came through a proxy or tunnel ({$why}): open it at localhost,"
            . ' on the port `lyn serve` shows';
    }

    /** Whether $address is this computer's: 127.0.0.0/8 or ::1, also written ::ffff:127.0.0.1. */
    public static function isLoopback(string $address): bool
    {
        $address = strtolower(trim($address, " \t"));
        if ($address === 'localhost') {
            return true;
        }
        $packed = filter_var($address, FILTER_VALIDATE_IP) !== false ? inet_pton($address) : false;
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }
        return strlen($packed) === 4 ? $packed[0] === "\x7f" : $packed === str_repeat("\0", 15) . "\x01";
    }

    /** Whether a Host header names this computer: localhost, *.localhost, 127.0.0.1 or [::1], with any port. */
    public static function isLocalHost(string $host): bool
    {
        $name = self::hostName($host);
        return $name !== null && ($name === 'localhost' || str_ends_with($name, '.localhost') || self::isLoopback($name));
    }

    /** @param list<string> $hops addresses, maybe with a port; anything else ("unknown", "_hidden") counts as remote */
    private static function hasRemote(array $hops): bool
    {
        foreach ($hops as $hop) {
            $hop = self::unquoted($hop);
            // The address alone, 192.0.2.1:4711 or [2001:db8::1]:4711. Anything more isn't an address: a quote the
            // visitor left open can swallow what the proxy added after it
            $address = preg_match('/^(?|\[([^\[\]]+)\]|([^:\[\]]+))(?::\d+)?$/D', $hop, $m) === 1 ? $m[1] : $hop;
            if ($hop !== '' && !self::isLoopback($address)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $names */
    private static function hasOtherHost(array $names, ?string $host): bool
    {
        foreach ($names as $name) {
            $name = self::unquoted($name);
            if ($name !== '' && !self::isLocalHost($name) && ($host === null || self::hostName($name) !== $host)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a Forwarded header (RFC 7239) names an address or host elsewhere, or isn't one: `for=127.0.0.1 evil`, or
     * a quote left open, could be what a visitor sent to hide what the proxy added after it.
     */
    private static function isForwardedElsewhere(string $value, ?string $host): bool
    {
        $for = $hosts = [];
        for ($at = 0; $at < strlen($value); $at += strlen($m[0])) {
            if (preg_match('/[ \t;,]*(?:([\w!#$%&\'*+.^`|~-]+)[ \t]*=[ \t]*("(?:[^"\\\\]|\\\\.)*"|[^\s;,"\\\\]+)[ \t]*(?=[;,]|\z)|\z)/A', $value, $m, 0, $at) !== 1) {
                return true;
            }
            $name = strtolower($m[1] ?? '');
            $given = stripslashes($m[2] ?? '');
            if ($name === 'for') {
                $for[] = trim($given, " \t\"") === '' ? 'unknown' : $given;
            } elseif ($name === 'host') {
                $hosts[] = $given;
            }
        }
        return self::hasRemote($for) || self::hasOtherHost($hosts, $host);
    }

    /** Without the white space around it and one pair of quotes. A quote that has no other stays: that is no address. */
    private static function unquoted(string $value): string
    {
        $value = trim($value, " \t");
        return strlen($value) > 1 && $value[0] === '"' && str_ends_with($value, '"') ? trim(substr($value, 1, -1), " \t") : $value;
    }

    /**
     * The name in a Host header, lowercased, without its port or IPv6 brackets: "[::1]:8080" is "::1". Null when it is
     * no name with maybe a port: what is left of `localhost:80@evil.test` or `[::1].evil.test` names nothing.
     */
    public static function hostName(string $host): ?string
    {
        $host = strtolower(trim($host, " \t")); // (not a NUL, which trim() alone drops)
        if (preg_match('/^(?:\[([^\[\]]*)\](?::\d*)?|(.*:.*:.*))$/D', $host, $m) === 1) {
            $address = $m[2] ?? $m[1]; // (the second: a bare IPv6 address)
            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $address : null;
        }
        return preg_match('/^([\w\-\x80-\xff][\w.\-\x80-\xff]*)(?::\d*)?$/D', $host, $m) === 1 ? $m[1] : null;
    }
}
