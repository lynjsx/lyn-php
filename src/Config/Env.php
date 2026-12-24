<?php

declare(strict_types=1);

namespace Lyn\Config;

use Closure;
use RuntimeException;

/**
 * Zero-dependency .env loader and accessor.
 *
 * Supports UTF-8 BOM, CRLF/LF, `export KEY=VAL`, single/double quotes, escape sequences inside double quotes,
 * inline `#` comments outside quotes, `${VAR}` interpolation with cycle detection, and automatic secret masking
 * for dev tooling.
 */
final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    /** @var list<string> */
    private const SECRET_PATTERNS = [
        'SECRET', 'KEY', 'PASSWORD', 'PASS', 'TOKEN', 'AUTH', 'PRIVATE', 'CREDENTIAL', 'DSN', 'WEBHOOK',
    ];

    /**
     * Loads a .env file into memory (and optionally into $_ENV / $_SERVER).
     * Existing environment variables are preserved unless $override is true.
     *
     * @return array<string, string> parsed key => value pairs from this file
     */
    public static function load(string $path, bool $override = false): array
    {
        if (!is_file($path) && !is_link($path) && !file_exists($path)) {
            return [];
        }
        $content = is_file($path) ? @file_get_contents($path) : false;
        if ($content === false || str_contains($content, "\0")) {
            self::$unreadable = true; // it may say that this is production
            throw new RuntimeException("Could not read env file: {$path}" . (is_string($content) ? ' (it is not a text file in UTF-8: UTF-16, perhaps)' : ''));
        }
        $parsed = self::parse($content, $override);
        foreach ($parsed as $key => $value) {
            if ($override || !self::hasRaw($key)) {
                self::$values[$key] = $value;
                $_ENV[$key] = $value;
            }
        }
        return $parsed;
    }

    /**
     * Parses .env content into key => value pairs without mutating global state.
     *
     * @return array<string, string>
     */
    public static function parse(string $content, bool $override = false): array
    {
        // Strip UTF-8 BOM
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $raw = [];
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $count = count($lines);

        for ($i = 0; $i < $count; $i++) {
            $line = trim($lines[$i]);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ') || str_starts_with($line, "export\t")) {
                $line = ltrim(substr($line, 6));
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }
            $valPart = ltrim(substr($line, $eq + 1));

            // Multiline quoted value support
            if ($valPart !== '' && ($valPart[0] === '"' || $valPart[0] === "'")) {
                $quote = $valPart[0];
                $buf = substr($valPart, 1);
                $closed = self::findClosingQuote($buf, $quote);
                while ($closed === null && $i + 1 < $count) {
                    $i++;
                    $buf .= "\n" . $lines[$i];
                    $closed = self::findClosingQuote($buf, $quote);
                }
                $inner = $closed !== null ? substr($buf, 0, $closed) : $buf;
                if ($quote === '"') {
                    $raw[$key] = ['value' => self::unescapeDoubleQuoted($inner), 'interpolate' => true];
                } else {
                    $raw[$key] = ['value' => $inner, 'interpolate' => false];
                }
            } else {
                // Unquoted: strip inline comments preceded by whitespace
                $unquoted = self::stripInlineComment($valPart);
                $raw[$key] = ['value' => rtrim($unquoted), 'interpolate' => true];
            }
        }

        $resolved = [];
        $resolving = [];
        $resolve = static function (string $key) use (&$resolve, &$raw, &$resolved, &$resolving, $override): string {
            if (array_key_exists($key, $resolved)) {
                return $resolved[$key];
            }
            if (isset($resolving[$key])) {
                // Circular reference: stop recursion cleanly
                return '';
            }
            if (!isset($raw[$key])) {
                return (string) (self::raw($key) ?? '');
            }
            $resolving[$key] = true;
            $entry = $raw[$key];
            $val = $entry['value'];
            if ($entry['interpolate'] && str_contains($val, '${')) {
                $val = preg_replace_callback(
                    '/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::-(.*?))?\}/',
                    static function (array $m) use (&$resolve, $override): string {
                        $ref = $m[1];
                        $fallback = $m[2] ?? '';
                        if (!$override && self::hasRaw($ref)) {
                            $existing = (string) self::raw($ref);
                            return $existing !== '' ? $existing : $fallback;
                        }
                        $v = $resolve($ref);
                        return $v !== '' ? $v : $fallback;
                    },
                    $val,
                ) ?? $val;
            }
            unset($resolving[$key]);
            $resolved[$key] = $val;
            return $val;
        };

        foreach (array_keys($raw) as $k) {
            $resolve($k);
        }

        return $resolved;
    }

    /**
     * Reads an environment variable with automatic coercion for true/false/null/empty.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $val = self::raw($key);
        if ($val === null) {
            return $default;
        }
        return match (strtolower($val)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => $val,
        };
    }

    /**
     * Reads a required environment variable or throws RuntimeException.
     */
    public static function require(string $key): string
    {
        $val = self::raw($key);
        if ($val === null || $val === '') {
            throw new RuntimeException("Missing required environment variable: {$key}");
        }
        return $val;
    }

    public static function set(string $key, string $value): void
    {
        self::$values[$key] = $value;
        $_ENV[$key] = $value;
    }

    public static function has(string $key): bool
    {
        return self::hasRaw($key);
    }

    /** The shortest signing secret (APP_KEY, INTERNAL_SERVICE_KEY...) accepted in production, in bytes. */
    public const MIN_SECRET_BYTES = 32;

    /** Names of an environment where somebody develops or tests (LYN_ENV or APP_ENV, in any case of the letters). */
    private const DEVELOPMENT = ['development', 'dev', 'local', 'test', 'testing'];

    /**
     * True when this is a production deployment: LYN_ENV, else APP_ENV (Laravel's too), says so. Dev tools refuse to
     * start there, exception details are never sent to the browser, and short signing secrets are refused. A name that
     * isn't one of `development`, `dev`, `local`, `test` and `testing` counts as production too (`staging`, or a
     * misspelled `prodution`), and the error log says so once an hour. Without either variable it is development, unless there is
     * a .env file that can't be read, or the app runs from a cache that `lyn cache` made for production.
     */
    public static function isProduction(): bool
    {
        $stage = self::stage();
        if ($stage === null || in_array(strtolower($stage[1]), self::DEVELOPMENT, true)) {
            return $stage === null && (self::$unreadable || (self::$built !== null && (self::$built)()));
        }
        self::sayUnknown();
        return true;
    }

    /** What to tell the developer when this is production only because the name of the environment isn't known. */
    public static function unknownStage(): ?string
    {
        $stage = self::stage();
        if ($stage === null || in_array(strtolower($stage[1]), ['production', 'prod', ...self::DEVELOPMENT], true)) {
            return null;
        }
        // (from outside, perhaps: no control characters, and not a whole file)
        $name = (string) preg_replace('/[^\x20-\x7E]+/', '?', substr($stage[1], 0, 60));
        return "{$stage[0]}={$name} counts as production. Where you develop, write local, development or test";
    }

    /** @return array{0: string, 1: string}|null the variable that names the environment, and the name */
    private static function stage(): ?array
    {
        foreach (['LYN_ENV', 'APP_ENV'] as $name) {
            $env = trim(self::raw($name) ?? '');
            if ($env !== '') {
                return [$name, $env];
            }
        }
        return null;
    }

    /** @var (Closure(): bool)|null */
    private static ?Closure $built = null;

    /**
     * Says whether this is an app built for production, asked only when neither LYN_ENV nor APP_ENV is set.
     *
     * @internal
     * @param (Closure(): bool)|null $built
     */
    public static function builtForProduction(?Closure $built): void
    {
        self::$built = $built;
    }

    /** Whether a .env file is there that can't be read */
    private static bool $unreadable = false;

    /** Whether this process has looked already at when the note about an unknown name was last written */
    private static bool $said = false;

    private static function sayUnknown(): void
    {
        if (self::$said || ($note = self::unknownStage()) === null) {
            return;
        }
        self::$said = true;
        try {
            $file = \Lyn\Runtime\PrivateDir::temp('notes') . '/stage-' . hash('xxh32', $note . getcwd());
            if ((int) @filemtime($file) > time() - 3600) {
                return; // (a web server starts anew with every request)
            }
            @touch($file);
        } catch (RuntimeException) {
            // no folder of our own: said each time
        }
        error_log("[lyn] {$note}");
    }

    /**
     * Returns $secret, or throws in production when it is shorter than MIN_SECRET_BYTES: a short or guessable
     * key lets anyone sign tokens, state cookies and storage URLs. `php -r 'echo bin2hex(random_bytes(32));'`
     * makes a good one.
     *
     * @throws RuntimeException
     */
    public static function checkSecret(string $secret, string $what = 'APP_KEY'): string
    {
        if (strlen($secret) < self::MIN_SECRET_BYTES && self::isProduction()) {
            throw new RuntimeException("{$what} must be at least " . self::MIN_SECRET_BYTES . ' bytes in production'
                . " (it is " . strlen($secret) . "). Make one with: php -r 'echo bin2hex(random_bytes(32));'");
        }
        return $secret;
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        $all = [];
        foreach ($_ENV as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $all[$k] = (string) $v;
            }
        }
        foreach (self::$values as $k => $v) {
            $all[$k] = $v;
        }
        ksort($all);
        return $all;
    }

    /**
     * Returns loaded env variables with sensitive values redacted (for dev UI / Studio).
     *
     * @return array<string, string>
     */
    public static function masked(): array
    {
        $out = [];
        foreach (self::$values as $key => $value) {
            $out[$key] = self::isSecretKey($key) ? self::maskValue($value) : $value;
        }
        ksort($out);
        return $out;
    }

    /**
     * The loaded variables for Studio's .env view: a secret's value has its middle hidden (`sk_l••••••••3f9a`),
     * and `masked` says so. The full value is only sent when asked for, through {@see loaded()}.
     *
     * @return list<array{key: string, value: string, masked: bool}>
     */
    public static function partlyMasked(): array
    {
        $out = [];
        foreach (self::$values as $key => $value) {
            $secret = self::isSecretKey($key) && $value !== '';
            $out[] = ['key' => $key, 'value' => $secret ? self::maskMiddle($value) : $value, 'masked' => $secret];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
        return $out;
    }

    /**
     * Hides the middle of a value, keeping a few characters at each end so two values can be told apart. Short
     * values are hidden whole, so the ends never give most of them away.
     */
    public static function maskMiddle(string $value): string
    {
        // By character, so a multibyte character is never cut in half (mbstring is optional)
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($value);
        $length = count($chars);
        if ($length < 8) {
            return '••••••••';
        }
        $keep = $length >= 16 ? 4 : 2;
        return implode('', array_slice($chars, 0, $keep)) . '••••••••' . implode('', array_slice($chars, -$keep));
    }

    /** A value loaded from a .env file (not the process environment), or null. */
    public static function loaded(string $key): ?string
    {
        return self::$values[$key] ?? null;
    }

    public static function isSecretKey(string $key): bool
    {
        $upper = strtoupper($key);
        foreach (self::SECRET_PATTERNS as $pattern) {
            if (str_contains($upper, $pattern)) {
                return true;
            }
        }
        return false;
    }

    public static function reset(): void
    {
        foreach (array_keys(self::$values) as $key) {
            unset($_ENV[$key]);
        }
        self::$said = false;
        self::$unreadable = false;
        self::$built = null;
        self::$values = [];
    }

    private static function hasRaw(string $key): bool
    {
        return self::raw($key) !== null;
    }

    private static function raw(string $key): ?string
    {
        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }
        if (array_key_exists($key, $_ENV) && is_scalar($_ENV[$key])) {
            return (string) $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER) && is_scalar($_SERVER[$key])) {
            return (string) $_SERVER[$key];
        }
        $g = getenv($key);
        return $g === false ? null : $g;
    }

    private static function findClosingQuote(string $str, string $quote): ?int
    {
        $len = strlen($str);
        for ($i = 0; $i < $len; $i++) {
            if ($quote === '"' && $str[$i] === '\\') {
                $i++; // skip escaped character
                continue;
            }
            if ($str[$i] === $quote) {
                return $i;
            }
        }
        return null;
    }

    private static function unescapeDoubleQuoted(string $str): string
    {
        $out = '';
        $len = strlen($str);
        for ($i = 0; $i < $len; $i++) {
            if ($str[$i] === '\\' && $i + 1 < $len) {
                $next = $str[++$i];
                $out .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '"' => '"',
                    '\\' => '\\',
                    '$' => '$',
                    default => '\\' . $next,
                };
            } else {
                $out .= $str[$i];
            }
        }
        return $out;
    }

    private static function stripInlineComment(string $val): string
    {
        $len = strlen($val);
        for ($i = 0; $i < $len; $i++) {
            if ($val[$i] === '#' && ($i === 0 || ctype_space($val[$i - 1]))) {
                return substr($val, 0, $i);
            }
        }
        return $val;
    }

    private static function maskValue(string $value): string
    {
        if ($value === '') {
            return '(empty)';
        }
        return '••••••••';
    }
}
