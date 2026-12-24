<?php

declare(strict_types=1);

namespace Lyn\Auth;

/**
 * Hardened session manager with CSRF token protection, flash messages, session-fixation regeneration,
 * and an automatic in-memory fallback for CLI/test environments where PHP sessions cannot start.
 *
 * The cookie is Secure in production (APP_ENV or LYN_ENV=production), and elsewhere when the request came over
 * HTTPS (HTTPS, port 443 or X-Forwarded-Proto: https). Force it either way with Session::secureCookie() or
 * SESSION_SECURE_COOKIE in .env.
 */
final class Session
{
    private const CSRF_KEY = '_lyn_csrf';
    private const FLASH_KEY = '_lyn_flash';

    private static bool $memoryMode = false;

    /** @var array<string, mixed> */
    private static array $memoryStore = [];

    private static bool $started = false;

    /** The app closed the session and a write opened it again: saved() closes it, as the app left it */
    private static bool $reopened = false;

    /** PHP couldn't open the session (where it is kept is down, say; PHP logged it): a write doesn't try again */
    private static bool $failed = false;

    /** Memory mode because this process has no PHP sessions (the command line), not because useMemory() asked */
    private static bool $fallback = false;

    /** Where output had already started when a web request tried to start the session, or null */
    private static ?string $tooLate = null;

    /** Session::secureCookie() override: null = decide from the request (or SESSION_SECURE_COOKIE) */
    private static ?bool $secure = null;

    /**
     * Forces the Secure flag on the session cookie on (true) or off (false), or back to automatic (null): for
     * proxies that terminate TLS and don't send X-Forwarded-Proto. SESSION_SECURE_COOKIE in .env does the same.
     */
    public static function secureCookie(?bool $secure): void
    {
        self::$secure = $secure;
    }

    /** Enables in-memory storage (ideal for tests and CLI). */
    public static function useMemory(bool $enabled = true): void
    {
        self::$memoryMode = $enabled;
        self::$fallback = false;
        if ($enabled) {
            self::$started = true;
        }
    }

    public static function start(): void
    {
        if (self::$memoryMode) {
            self::$started = true;
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::$started = true;
            self::$failed = false;
            return;
        }
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            // No cookies on the command line: keep the session in memory (tests, CLI scripts, phpdbg coverage runs)
            self::$memoryMode = true;
            self::$fallback = true;
            self::$started = true;
            return;
        }
        if (headers_sent($file, $line)) {
            // Too late to send the session cookie. Reads see an empty session; writes throw (see store()), so a
            // login that can't be saved fails instead of looking successful
            self::$tooLate = $file !== '' ? "{$file}:{$line}" : 'unknown location';
            self::$memoryMode = true;
            self::$fallback = true;
            self::$started = true;
            \Lyn\Runtime\ErrorLog::write('[lyn] Session started after output was sent (at ' . self::$tooLate . '): the session is not loaded or saved');
            return;
        }

        self::protectCookie();
        session_start();
        self::$failed = session_status() !== PHP_SESSION_ACTIVE;
        self::$started = true;
    }

    /**
     * Makes the cookie of the session that starts next as safe as Lyn's own, without starting it: HttpOnly,
     * SameSite=Lax (unless the app set another), Secure as described above, and only ids this server made. The
     * compiler calls it in a function that calls session_start() itself. What the app set for the name, the lifetime,
     * the path and the domain stays, and the options given to session_start() come last.
     */
    public static function protectCookie(): void
    {
        if (self::$memoryMode || session_status() !== PHP_SESSION_NONE || headers_sent()) {
            return;
        }
        session_set_cookie_params([
            'secure' => self::isSecure(),
            'httponly' => true,
            'samesite' => ini_get('session.cookie_samesite') ?: 'Lax',
        ]);
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
    }

    /** Whether the session cookie gets the Secure flag on this request. */
    public static function isSecure(): bool
    {
        if (self::$secure !== null) {
            return self::$secure;
        }
        $forced = \Lyn\Config\Env::get('SESSION_SECURE_COOKIE');
        if (is_bool($forced)) {
            return $forced;
        }
        // Production is served over HTTPS, even when a TLS-terminating proxy doesn't say so: never send the
        // session cookie over plain HTTP there (SESSION_SECURE_COOKIE=false for a site that really is HTTP only)
        if (\Lyn\Config\Env::isProduction()) {
            return true;
        }
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) == 443)
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::ensureStarted();
        $store = &self::store();
        return array_key_exists($key, $store) ? $store[$key] : $default;
    }

    public static function has(string $key): bool
    {
        self::ensureStarted();
        $store = &self::store();
        return array_key_exists($key, $store);
    }

    public static function put(string $key, mixed $value): void
    {
        self::ensureStarted();
        self::assertWritable();
        $store = &self::store();
        $store[$key] = $value;
        self::saved();
    }

    public static function forget(string $key): void
    {
        self::ensureStarted();
        self::assertWritable();
        $store = &self::store();
        unset($store[$key]);
        self::saved();
    }

    /** Stores a one-time flash value read and removed by getFlash(). */
    public static function flash(string $key, mixed $value): void
    {
        self::ensureStarted();
        self::assertWritable();
        $store = &self::store();
        if (!isset($store[self::FLASH_KEY]) || !is_array($store[self::FLASH_KEY])) {
            $store[self::FLASH_KEY] = [];
        }
        $store[self::FLASH_KEY][$key] = $value;
        self::saved();
    }

    public static function getFlash(string $key, mixed $default = null): mixed
    {
        self::ensureStarted();
        $store = &self::store();
        if (!isset($store[self::FLASH_KEY]) || !is_array($store[self::FLASH_KEY]) || !array_key_exists($key, $store[self::FLASH_KEY])) {
            return $default;
        }
        $val = $store[self::FLASH_KEY][$key];
        if (self::canSave()) {
            self::assertWritable(); // opens a closed session again: removed only here, the message would come again
            $store = &self::store();
        }
        unset($store[self::FLASH_KEY][$key]);
        self::saved();
        return $val;
    }

    /** Regenerates session ID to defend against session fixation attacks. */
    public static function regenerate(): void
    {
        self::ensureStarted();
        self::assertWritable();
        if (!self::$memoryMode && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        // Rotate CSRF token on privilege change
        self::put(self::CSRF_KEY, bin2hex(random_bytes(32)));
    }

    /** Clears all session data and regenerates the session ID. */
    public static function invalidate(): void
    {
        self::ensureStarted();
        self::assertWritable();
        if (self::$memoryMode) {
            self::$memoryStore = [];
            return;
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        self::saved();
    }

    /** Returns the per-session CSRF token, creating one lazily. */
    public static function csrfToken(): string
    {
        $token = self::get(self::CSRF_KEY);
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            self::put(self::CSRF_KEY, $token);
        }
        return $token;
    }

    /** Constant-time CSRF token verification. */
    public static function verifyCsrf(?string $candidate): bool
    {
        if (!is_string($candidate) || $candidate === '') {
            return false;
        }
        $expected = self::get(self::CSRF_KEY);
        if (!is_string($expected) || $expected === '') {
            return false;
        }
        return hash_equals($expected, $candidate);
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        self::ensureStarted();
        return self::store();
    }

    /**
     * Ends a request in a process that answers more of them (Octane): the memory that stands in for a session there
     * has no cookie telling visitors apart, so what it holds, a sign-in above all, would be the next visitor's too.
     *
     * @internal
     */
    public static function endRequest(): void
    {
        if (self::$memoryMode && !self::$fallback) {
            return; // useMemory(): a test's session
        }
        self::$memoryMode = false;
        self::$fallback = false;
        self::$memoryStore = [];
        self::$started = false;
        self::$reopened = false;
        self::$failed = false;
        self::$tooLate = null;
    }

    public static function reset(): void
    {
        self::$memoryMode = false;
        self::$fallback = false;
        self::$memoryStore = [];
        self::$started = false;
        self::$reopened = false;
        self::$failed = false;
        self::$tooLate = null;
        self::$secure = null;
    }

    private static function ensureStarted(): void
    {
        if (!self::$started) {
            self::start();
        }
    }

    /**
     * Whether what is written now is kept: not once output was sent before the session started, or after the app closed
     * it. For what can wait until the visitor's next request; put() and the others throw then.
     *
     * @internal
     */
    public static function canSave(): bool
    {
        self::ensureStarted();
        return self::$tooLate === null && (self::$memoryMode || session_status() === PHP_SESSION_ACTIVE || !headers_sent());
    }

    /**
     * Before a write: opens the session again if the app closed it (session_write_close(), to let the visitor's other
     * requests through), as nothing written to a closed one is kept: a sign-in would not last, nor a sign-out. saved()
     * closes it after the write.
     *
     * @throws \RuntimeException when output was sent before the session started, or since it was closed: PHP can't
     *                           open one then, so nothing written would be kept
     */
    private static function assertWritable(): void
    {
        if (self::$tooLate !== null) {
            throw new \RuntimeException(
                'The session can\'t be saved: output was sent (at ' . self::$tooLate . ') before the session started.'
                . ' Start it earlier, e.g. Session::start() in the bootstrap file'
            );
        }
        if (self::$memoryMode || self::$failed || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (headers_sent($file, $line)) {
            throw new \RuntimeException(
                'The session can\'t be saved: it was closed, and output was sent since (at '
                . ($file !== '' ? "{$file}:{$line}" : 'unknown location') . '). Save before that, or close it later'
            );
        }
        self::start();
        self::$reopened = session_status() === PHP_SESSION_ACTIVE;
    }

    /** After a write: closes a session that was closed before it, so the visitor's other requests don't wait again */
    private static function saved(): void
    {
        if (self::$reopened) {
            self::$reopened = false;
            session_write_close();
        }
    }

    /** @return array<string, mixed> */
    private static function &store(): array
    {
        if (self::$memoryMode) {
            return self::$memoryStore;
        }
        return $_SESSION;
    }
}
