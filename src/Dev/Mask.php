<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Config\Env;

/**
 * The one place that takes secrets out of the messages of errors before a page shows them (Lyn Studio, the Admin Console,
 * the development error page) or Studio keeps them: a driver's message can repeat the address it was given, password
 * included.
 *
 * @internal
 */
final class Mask
{
    public const TEXT = '••••••••';

    private const CHARACTERS = 1000;

    /** What a shell sets to a path, not to a secret, whatever the name looks like */
    private const PATHS = ['PWD', 'OLDPWD', 'SSH_AUTH_SOCK'];

    /** More of a message than this isn't even looked at */
    private const BYTES = 64 * 1024;

    /** What secrets() leaves of $message, at most 1,000 characters of it. */
    public static function message(string $message): string
    {
        return Text::cut(self::secrets(Text::start($message, self::BYTES)[0]), self::CHARACTERS);
    }

    /**
     * $message without the user and password of an address (also one that can't be parsed, or without a scheme), the
     * values of `password=` and the like, and the values of secret settings.
     */
    public static function secrets(string $message): string
    {
        $message = Text::utf8($message);
        $secrets = [];
        foreach (Env::all() as $key => $value) {
            if (strlen($value) >= 4 && Env::isSecretKey($key) && !self::isPath($key, $value)) { // (a shorter one is in every text)
                $secrets[$value] = $secrets[rawurlencode($value)] = self::TEXT;
            }
        }
        $message = strtr($message, $secrets);
        $message = implode('', array_map(self::address(...), preg_split('/(\s+)/', $message, flags: PREG_SPLIT_DELIM_CAPTURE) ?: []));
        return (string) preg_replace('/\b(password|passwd|pwd)(\s*=\s*)(?:"[^"]*"?|\'[^\']*\'?|[^\s;,&)]+)/i', '$1$2' . self::TEXT, $message);
    }

    /** The value of a request or response header, or TEXT for one that carries a secret. */
    public static function header(string $name, string $value): string
    {
        $name = str_replace('-', '_', $name);
        return in_array(strtolower($name), ['cookie', 'set_cookie'], true) || Env::isSecretKey($name) ? self::TEXT : self::secrets(self::url($value));
    }

    /** $url without the values of secret names in its query: /reset?token=. In an address in it too: /login?next=/reset?token=. */
    public static function url(string $url): string
    {
        return (string) preg_replace_callback('/([?&;])([^=&;?#\s]+)=([^&;#\s]+)/', static fn (array $m): string => Env::isSecretKey(rawurldecode($m[2])) || self::holdsSecret($m[3])
            ? "{$m[1]}{$m[2]}=" . self::TEXT : $m[0], $url);
    }

    /** Whether a value of a query is an address with a secret in its own query, however often it is encoded. */
    public static function holdsSecret(string $value): bool
    {
        for ($i = 0; $i < 4; $i++) {
            if (preg_match_all('/[?&;]([^=&;?#\s]+)=[^&;#\s]/', $value, $m) > 0 && array_filter($m[1], static fn (string $name): bool => Env::isSecretKey(rawurldecode($name))) !== []) {
                return true;
            }
            $plain = rawurldecode($value);
            if ($plain === $value) {
                return false;
            }
            $value = $plain;
        }
        return true; // (encoded more often than any program does: what it says isn't known)
    }

    /** Whether a setting is a path of the shell's, or a folder: the app's own is in the message of each error in its files. */
    private static function isPath(string $key, string $value): bool
    {
        return in_array($key, self::PATHS, true) || (preg_match('~^(?:/|[a-z]:[/\\\\])~i', $value) === 1 && @is_dir($value));
    }

    /**
     * A word without what an address in it has before its last @ (S3cr/et@1 is a password somebody has):
     * redis://app:secret@host, and app:secret@host as many clients are given it. ann@x.example has no password and stays.
     */
    private static function address(string $word): string
    {
        $at = strrpos($word, '@');
        if ($at === false) {
            return $word;
        }
        $before = substr($word, 0, $at);
        $scheme = strpos($before, '://');
        if ($scheme !== false) {
            return substr($before, 0, $scheme + 3) . self::TEXT . substr($word, $at);
        }
        // The first colon with something behind it; not one after a closing quote, as in {"id":7,"to":"ann@x.example"}
        for ($colon = strpos($before, ':'); $colon !== false; $colon = strpos($before, ':', $colon + 1)) {
            if ($colon === $at - 1 || self::quoteEnds(substr($before, max(0, $colon - 8), min(8, $colon)))) {
                continue;
            }
            $user = strcspn(strrev(substr($before, 0, $colon)), '"\'`(<[{=,;');
            return substr($before, 0, $colon - $user) . self::TEXT . substr($word, $at);
        }
        return $word;
    }

    /** Whether $text ends with a quote that closes: one at the start, or after a sign (`dsn=':secret@host'`), opens. */
    private static function quoteEnds(string $text): bool
    {
        $name = rtrim($text, '"\'\\'); // (also \", in JSON that is a text of other JSON)
        return in_array(substr($text, -1), ['"', "'"], true) && $name !== '' && !str_contains('(<[{=,;:`', $name[-1]);
    }
}
