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
     * $message without the user and password of an address (also one that can't be parsed), the values of `password=` and
     * the like, and the values of secret settings.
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
        // Up to the last @ of the word: S3cr/et@1 is a password somebody has
        $message = (string) preg_replace('#\b([a-z][a-z0-9+.-]*://)\S*@#i', '$1' . self::TEXT . '@', $message);
        return (string) preg_replace('/\b(password|passwd|pwd)(\s*=\s*)(?:"[^"]*"?|\'[^\']*\'?|[^\s;,&)]+)/i', '$1$2' . self::TEXT, $message);
    }
}
