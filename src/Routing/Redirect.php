<?php

declare(strict_types=1);

namespace Lyn\Routing;

/** Thrown by Page::redirect(): stops rendering and sends the browser elsewhere. */
final class Redirect extends \RuntimeException
{
    /**
     * @param bool $external whether $url may name another site (Page::redirect(..., external: true))
     * @throws \InvalidArgumentException for control characters in $url (they would split the Location header)
     */
    public function __construct(public readonly string $url, public readonly int $status = 302, public readonly bool $external = false)
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new \InvalidArgumentException('Page::redirect(): the URL contains control characters (CR, LF, NUL...)');
        }
        parent::__construct("Redirect to {$url}");
    }

    /**
     * The host name $url leads to when it names one ('https://a.test/x', '//a.test/x', and '/\\a.test', which
     * browsers read as '//a.test'), or null for a URL on the current site ('/path', '?q', 'page'). A URL with a
     * scheme but no host (mailto:, javascript:) gives '', and so does one with spaces before it or control characters:
     * browsers leave them out, so that "/\t/a.test" is '//a.test', and other programs may not.
     */
    public static function targetHost(string $url): ?string
    {
        if (preg_match('/^ |[\x00-\x1F\x7F]/', $url) === 1) {
            return '';
        }
        $normalized = str_replace('\\', '/', $url);
        if (str_starts_with($normalized, '//')) {
            $normalized = 'http:' . $normalized;
        } elseif (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $normalized) !== 1) {
            return null;
        }
        $parts = parse_url($normalized);
        if (!is_array($parts) || !isset($parts['host'])) {
            return '';
        }
        return strtolower(trim($parts['host'], '[]'));
    }
}
