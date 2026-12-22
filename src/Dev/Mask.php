<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Config\Env;

/**
 * The one place that takes secrets out of the messages of errors before Lyn Studio shows or keeps them: a driver's
 * message can repeat the address it was given, password included.
 *
 * @internal
 */
final class Mask
{
    public const TEXT = '••••••••';

    private const CHARACTERS = 1000;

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
            if (strlen($value) >= 4 && Env::isSecretKey($key)) { // (a shorter one is in every text)
                $secrets[$value] = $secrets[rawurlencode($value)] = self::TEXT;
            }
        }
        $message = strtr($message, $secrets);
        $message = implode('', array_map(self::address(...), preg_split('/(\s+)/', $message, flags: PREG_SPLIT_DELIM_CAPTURE) ?: []));
        return (string) preg_replace('/\b(password|passwd|pwd)(\s*=\s*)(?:"[^"]*"?|\'[^\']*\'?|[^\s;,&)]+)/i', '$1$2' . self::TEXT, $message);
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
        if ($scheme !== false && $scheme > 0 && ctype_alnum($before[$scheme - 1])) {
            return substr($before, 0, $scheme + 3) . self::TEXT . substr($word, $at);
        }
        // The first colon with something behind it; not the one of {"to":"ann@x.example"}
        for ($colon = strpos($before, ':'); $colon !== false; $colon = strpos($before, ':', $colon + 1)) {
            if ($colon === $at - 1 || (substr($before, max(0, $colon - 1), 1) === '"' && $before[$colon + 1] === '"')) {
                continue;
            }
            $user = strcspn(strrev(substr($before, 0, $colon)), '"\'`(<[{=,;');
            return substr($before, 0, $colon - $user) . self::TEXT . substr($word, $at);
        }
        return $word;
    }
}
