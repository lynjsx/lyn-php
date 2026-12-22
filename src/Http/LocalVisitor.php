<?php

declare(strict_types=1);

namespace Lyn\Http;

/**
 * Whether a request comes from this computer, for what only the developer may use (Lyn Studio, the Admin Console
 * without a password).
 *
 * A connection from 127.0.0.1 isn't enough: a tunnel (ngrok, cloudflared, a forwarded port) or a reverse proxy runs on
 * this computer too, and connects from 127.0.0.1 for a visitor anywhere. Those say who they connect for in a header, so
 * every address in such a header has to be this computer's as well. The headers can only make a visitor less local: one
 * who connects from elsewhere and sends `X-Forwarded-For: 127.0.0.1` stays remote.
 *
 * A tunnel that sends none of these headers can't be told from a local browser by its address, only by the Host it
 * asks for: check that too.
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
        // $_SERVER has one HTTP_X_FORWARDED_FOR for both X-Forwarded-For and X_Forwarded_For, so a visitor's
        // X_Forwarded_For could hide the one a tunnel added: look at every header by the name it was sent with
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
                $key = strtr(strtolower((string) $name), '_', '-');
                $value = is_scalar($value) ? trim((string) $value) : '';
                if ($value === '') {
                    continue;
                }
                $remote = match (true) {
                    in_array($key, self::ADDRESS_HEADERS, true) => self::hasRemote(explode(',', $value)),
                    $key === 'forwarded' => self::hasRemote(self::forwardedFor($value)),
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

    /**
     * For a refusal: which header told, when one did. Otherwise nothing.
     *
     * @param array<array-key, mixed> $headers
     */
    public static function reason(array $headers): string
    {
        $header = self::remoteHeader($headers);
        return $header === null ? '' : ". This request is from another computer, or came through a proxy or tunnel"
            . " ({$header}): open it at http://localhost instead";
    }

    /** Whether $address is this computer's: 127.0.0.0/8 or ::1, also written ::ffff:127.0.0.1. */
    public static function isLoopback(string $address): bool
    {
        $address = strtolower(trim($address));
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
            $hop = trim($hop, " \t\"");
            if ($hop !== '' && !self::isLoopback(self::hostName($hop) ?? '')) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $names */
    private static function hasOtherHost(array $names, ?string $host): bool
    {
        foreach ($names as $name) {
            $name = trim($name, " \t\"");
            if ($name !== '' && !self::isLocalHost($name) && self::hostName($name) !== $host) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> the for= values of a Forwarded header (RFC 7239) */
    private static function forwardedFor(string $value): array
    {
        preg_match_all('/(?:^|[;,])\s*for\s*=\s*("[^"]*"|[^;,\s]*)/i', $value, $found);
        return array_values($found[1]);
    }

    /** The name in a Host header, or the address of a hop, lowercased, without its port or IPv6 brackets */
    private static function hostName(string $host): ?string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            return $end === false || $end === 1 ? null : substr($host, 1, $end - 1);
        }
        if (substr_count($host, ':') === 1) {
            $host = substr($host, 0, (int) strpos($host, ':'));
        }
        return $host === '' ? null : $host;
    }
}
