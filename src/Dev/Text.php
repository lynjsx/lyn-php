<?php

declare(strict_types=1);

namespace Lyn\Dev;

/**
 * Texts of any origin, made fit for a JSON answer: valid UTF-8, and cut without half a character at the end.
 *
 * @internal
 */
final class Text
{
    /** The name of an object's class without its namespace, `custom` when the class has none */
    public static function nameOf(object $object): string
    {
        $class = new \ReflectionClass($object);
        return $class->isAnonymous() ? 'custom' : $class->getShortName();
    }

    /** $text with the replacement character for each byte that isn't UTF-8 */
    public static function utf8(string $text): string
    {
        return preg_match('//u', $text) === 1 ? $text : (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The start of a text of any origin and size: valid UTF-8, at most $bytes of it, then … when there was more. The rest
     * is never looked at, so a mail of many megabytes costs no more memory than what is kept of it.
     *
     * @return array{0: string, 1: bool} the text, and whether something of it is missing
     */
    public static function start(string $text, int $bytes): array
    {
        $start = self::utf8(substr($text, 0, $bytes + 4)); // (4: a character that is cut there is behind the limit)
        return [self::cutBytes($start, $bytes), strlen($text) > $bytes || strlen($start) > $bytes];
    }

    /** At most $characters of a UTF-8 text, then … when there was more */
    public static function cut(string $text, int $characters): string
    {
        if (strlen($text) <= $characters) {
            return $text;
        }
        // (in two steps: PCRE counts to 65,535)
        $all = '/\A(?:.{1000}){' . intdiv($characters, 1000) . '}.{' . $characters % 1000 . '}(?=.)/us';
        return preg_match($all, $text, $start) === 1 ? $start[0] . '…' : $text;
    }

    /** At most $bytes of a UTF-8 text, then … when there was more */
    public static function cutBytes(string $text, int $bytes): string
    {
        if (strlen($text) <= $bytes) {
            return $text;
        }
        while ($bytes > 0 && (ord($text[$bytes]) & 0xC0) === 0x80) { // in the middle of a character
            $bytes--;
        }
        return substr($text, 0, $bytes) . '…';
    }
}
