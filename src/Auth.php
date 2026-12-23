<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;
use Closure;
use Lyn\Auth\FileTokenRevocations;
use Lyn\Auth\Session;
use Lyn\Auth\TokenRevocations;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Runtime\ErrorLog;
use Lyn\Runtime\PrivateDir;
use Lyn\Runtime\RpcError;
use RuntimeException;

/**
 * Dual-purpose Authentication & Authorization class and PHP 8 Attribute.
 *
 * As an attribute on a page, JSON endpoint, or server function:
 *
 *     #[Auth]                        // requires a signed-in user
 *     #[Auth('admin')]               // requires the 'admin' gate
 *     #[Auth(redirect: '/signin')]   // custom login redirect for pages
 *
 * As a plain PHP API:
 *
 *     Auth::attempt(['email' => $email, 'password' => $password]);
 *     $user = Auth::user();
 *     Auth::authorize('edit-post', $post);
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Auth
{
    private const SESSION_KEY = '_lyn_auth_id';
    /** Which password the session was signed in with (see passwordMark()) */
    private const PASSWORD_KEY = '_lyn_auth_pw';
    private const IMPERSONATOR_KEY = '_lyn_impersonator_id';
    private const IMPERSONATING_KEY = '_lyn_impersonating';

    private static ?Closure $userResolver = null;
    private static ?Closure $currentUserResolver = null;
    private static ?Closure $accountsResolver = null;
    private static ?Closure $impersonateHandler = null;
    private static ?Closure $stopImpersonatingHandler = null;
    private static string $table = 'users';
    private static string $idColumn = 'id';
    private static string $passwordColumn = 'password';
    private static string $loginRedirect = '/login';
    private static ?string $secret = null;

    /** @var array<string, Closure> */
    private static array $gates = [];

    /** True while impersonate() signs in the other user, so login() keeps who started it */
    private static bool $impersonatingNow = false;

    private static mixed $cachedUser = null;
    private static bool $userLoaded = false;

    /** @var array<string, mixed>|null propagated user from a verified ServiceAuth token */
    private static ?array $propagatedUser = null;

    /** @var (Closure(): ?array<string, mixed>)|null reads this request's token under useStatelessToken() */
    private static ?Closure $statelessClaims = null;

    /** The cookie useStatelessToken() reads, which logout() clears */
    private static ?string $statelessCookie = null;

    private static ?TokenRevocations $revocations = null;

    /** A hash of a random password made with hash(), so a login for an unknown user costs what a real one does */
    private static ?string $dummyHash = null;

    /** The `typ` of tokens issueToken() makes and verifyToken() accepts when no type is given */
    public const TOKEN_GENERIC = 'token';

    /** The `typ` useStatelessToken() accepts as a signed-in user: issue them with type: Auth::TOKEN_ACCESS */
    public const TOKEN_ACCESS = 'access';

    /** The `typ` of the tokens Mesh signs for service-to-service calls */
    public const TOKEN_SERVICE = 'service';

    /** Seconds of clock difference between servers that verifyToken() tolerates by default */
    public const CLOCK_LEEWAY = 30;

    public function __construct(
        public readonly ?string $ability = null,
        public readonly ?string $redirect = null,
    ) {
    }

    /**
     * Configures authentication defaults and optional custom hooks for dev impersonation.
     *
     * @param (callable(int|string $id): mixed)|null $userResolver custom user lookup by ID (default: Db::table($table)->find($id))
     * @param (callable(): mixed)|null $currentUserResolver custom active-user reader (for apps using their own session store)
     * @param (callable(): list<array<string, mixed>>)|null $accountsResolver lists impersonatable accounts for Lyn Studio
     * @param (callable(array<string, mixed>|int|string $target): void)|null $impersonateHandler custom impersonation hook
     * @param (callable(): void)|null $stopImpersonatingHandler custom stop-impersonation hook
     */
    public static function configure(
        ?callable $userResolver = null,
        ?string $table = null,
        ?string $idColumn = null,
        ?string $passwordColumn = null,
        ?string $loginRedirect = null,
        ?string $secret = null,
        ?callable $currentUserResolver = null,
        ?callable $accountsResolver = null,
        ?callable $impersonateHandler = null,
        ?callable $stopImpersonatingHandler = null,
    ): void {
        if ($userResolver !== null) {
            self::$userResolver = Closure::fromCallable($userResolver);
        }
        if ($currentUserResolver !== null) {
            self::$currentUserResolver = Closure::fromCallable($currentUserResolver);
        }
        if ($accountsResolver !== null) {
            self::$accountsResolver = Closure::fromCallable($accountsResolver);
        }
        if ($impersonateHandler !== null) {
            self::$impersonateHandler = Closure::fromCallable($impersonateHandler);
        }
        if ($stopImpersonatingHandler !== null) {
            self::$stopImpersonatingHandler = Closure::fromCallable($stopImpersonatingHandler);
        }
        if ($table !== null) {
            self::$table = $table;
        }
        if ($idColumn !== null) {
            self::$idColumn = $idColumn;
        }
        if ($passwordColumn !== null) {
            self::$passwordColumn = $passwordColumn;
        }
        if ($loginRedirect !== null) {
            self::$loginRedirect = $loginRedirect;
        }
        if ($secret !== null) {
            self::$secret = $secret;
        }
    }

    public static function loginRedirect(): string
    {
        return self::$loginRedirect;
    }

    public static function tableName(): string
    {
        return self::$table;
    }

    public static function idColumn(): string
    {
        return self::$idColumn;
    }

    public static function passwordColumn(): string
    {
        return self::$passwordColumn;
    }

    /** Hashes a password with Argon2id (falling back to PASSWORD_DEFAULT if unavailable). */
    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    /** True when $hash was made with older settings than hash() uses now, so it should be made again. */
    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm());
    }

    private static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * Attempts to authenticate a user from the database table using the given credentials.
     * The 'password' key is verified against the stored hash; all other keys are matched as WHERE clauses.
     *
     * @param array<string, mixed> $credentials e.g. ['email' => 'a@b.com', 'password' => 'secret']
     */
    public static function attempt(array $credentials): bool
    {
        $password = $credentials[self::$passwordColumn] ?? null;
        if (!is_string($password) || $password === '') {
            return false;
        }

        $query = Db::table(self::$table);
        $hasCriteria = false;
        foreach ($credentials as $col => $val) {
            if ($col === self::$passwordColumn) {
                continue;
            }
            $query = $query->where((string) $col, $val);
            $hasCriteria = true;
        }
        if (!$hasCriteria) {
            return false;
        }

        $user = $query->first();
        if ($user === null || !isset($user[self::$passwordColumn]) || !is_string($user[self::$passwordColumn])) {
            // Verify against a hash made the way real ones are (same algorithm and cost), so an unknown email
            // takes as long as a wrong password and the response time doesn't tell which accounts exist
            self::$dummyHash ??= self::hash(bin2hex(random_bytes(16)));
            password_verify($password, self::$dummyHash);
            return false;
        }

        $hash = $user[self::$passwordColumn];
        if (!self::verify($password, $hash)) {
            return false;
        }
        if (self::needsRehash($hash)) {
            $user[self::$passwordColumn] = self::rehash($user, $password) ?? $hash;
        }

        self::login($user);
        return true;
    }

    /**
     * Stores a new hash after a successful login when the stored one was made with older settings (bcrypt, a
     * lower cost), the only moment the plain password is known. A failed update must not block the login.
     *
     * @param array<string, mixed> $user
     * @return string|null the new hash, or null when the old one is still stored
     */
    private static function rehash(array $user, string $password): ?string
    {
        if (!isset($user[self::$idColumn])) {
            return null;
        }
        try {
            $hash = self::hash($password);
            Db::table(self::$table)
                ->where(self::$idColumn, $user[self::$idColumn])
                ->update([self::$passwordColumn => $hash]);
            return $hash;
        } catch (\Throwable $e) {
            ErrorLog::write('[lyn] Auth: could not upgrade the password hash of user ' . $user[self::$idColumn] . ': ' . $e->getMessage());
            return null;
        }
    }

    /** What a session keeps of the password hash it was signed in with: enough to see that it was changed since. */
    private static function passwordMark(string $hash): string
    {
        return substr(hash('sha256', 'lyn-session|' . $hash), 0, 32);
    }

    /**
     * Signs in a user (array with ID column, or scalar ID) and regenerates the session ID.
     *
     * With the users table of configure(), the sign-in ends when the user's password changes: every other session of
     * theirs is signed out. Call login() again after changing it, so the session that did it stays signed in.
     *
     * @param array<string, mixed>|int|string $user
     */
    public static function login(array|int|string $user): void
    {
        Session::regenerate();
        if (!self::$impersonatingNow) {
            // A sign-in of its own: stopImpersonating() must not bring back whoever used this session before
            Session::forget(self::IMPERSONATING_KEY);
            Session::forget(self::IMPERSONATOR_KEY);
        }
        $hash = is_array($user) ? ($user[self::$passwordColumn] ?? null) : null;
        if (is_string($hash) && $hash !== '') {
            Session::put(self::PASSWORD_KEY, self::passwordMark($hash));
        } else {
            Session::forget(self::PASSWORD_KEY); // user() adds it when it loads the user
        }
        if (is_array($user)) {
            $id = $user[self::$idColumn] ?? throw new RuntimeException("User array is missing '" . self::$idColumn . "' key");
            Session::put(self::SESSION_KEY, $id);
            self::$cachedUser = self::stripPassword($user);
            self::$userLoaded = true;
        } else {
            Session::put(self::SESSION_KEY, $user);
            self::$cachedUser = null;
            self::$userLoaded = false;
        }
        Permissions::clearCache();
    }

    /**
     * Signs out the current user and invalidates the session. Under useStatelessToken(), it also revokes the
     * token this request was signed in with, so it stops working everywhere that checks revocations.
     */
    public static function logout(): void
    {
        if (self::$statelessClaims !== null) {
            $claims = (self::$statelessClaims)();
            if ($claims !== null && is_string($claims['jti'] ?? null) && $claims['jti'] !== '') {
                self::revokeToken($claims['jti'], (int) $claims['exp']);
            }
        }
        if (self::$statelessCookie !== null && isset($_COOKIE[self::$statelessCookie])) {
            // The revoked token would be sent on every request until it expires: tell the browser to drop it
            unset($_COOKIE[self::$statelessCookie]);
            if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !headers_sent()) {
                setcookie(self::$statelessCookie, '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
            }
        }
        self::$cachedUser = null;
        self::$userLoaded = false;
        Permissions::clearCache();
        Session::invalidate();
    }

    /**
     * The id of the signed-in user, or null: user()'s, so in a `--split` service it is the caller's user and in a
     * test the one given to actingAs().
     */
    public static function id(): int|string|null
    {
        if (self::$propagatedUser !== null) {
            $id = self::$propagatedUser[self::$idColumn] ?? null;
            return is_int($id) || is_string($id) ? $id : null;
        }
        if (!self::$userLoaded && self::$currentUserResolver === null && self::$userResolver === null && Session::has(self::PASSWORD_KEY)) {
            self::user(); // signs the session out if the password was changed since
        }
        return self::sessionId();
    }

    private static function sessionId(): int|string|null
    {
        $id = Session::get(self::SESSION_KEY);
        return (is_int($id) || is_string($id)) ? $id : null;
    }

    /**
     * Whether this request asked who the visitor is and it is someone: its response is theirs, not for a shared cache.
     *
     * @internal
     */
    public static function userWasUsed(): bool
    {
        return self::$propagatedUser !== null || (self::$userLoaded && self::$cachedUser !== null);
    }

    /**
     * Enables stateless HMAC-SHA256 authentication from a cookie or Authorization: Bearer header
     * (ideal for sharing user identity across microservices with zero shared session storage).
     *
     * Only tokens issued with type: Auth::TOKEN_ACCESS count as a signed-in user, so a password-reset or
     * email-verification token can't be used to log in. The token's payload is the user: it is not reloaded,
     * so a changed role only takes effect when the token expires. Revoked tokens are refused: see logout(),
     * revokeToken() and revokeUserTokens().
     */
    public static function useStatelessToken(string $cookieName = 'lyn_token', ?string $secret = null): void
    {
        if ($secret !== null) {
            self::$secret = $secret;
        }
        self::$statelessCookie = $cookieName;
        self::$statelessClaims = static function () use ($cookieName, $secret): ?array {
            $raw = null;
            if (isset($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName]) && $_COOKIE[$cookieName] !== '') {
                $raw = $_COOKIE[$cookieName];
            } elseif (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])
                && preg_match('/^Bearer\s+(.+)$/i', trim($_SERVER['HTTP_AUTHORIZATION']), $m) === 1) {
                $raw = trim($m[1]);
            }
            if ($raw === null) {
                return null;
            }
            return self::verifyToken($raw, $secret, type: self::TOKEN_ACCESS, checkRevoked: true);
        };
        self::$currentUserResolver = self::$statelessClaims;
        self::clearCache();
    }

    /**
     * Revokes one token by its id (the `jti` claim every token from issueToken() has). $expiresAt is the token's
     * `exp`: the revocation is kept until then (plus the clock leeway), after which the token is refused anyway.
     *
     *     $claims = Auth::verifyToken($token, type: Auth::TOKEN_ACCESS);
     *     Auth::revokeToken($claims['jti'], $claims['exp']);
     */
    public static function revokeToken(string $jti, int $expiresAt): void
    {
        $until = $expiresAt + self::CLOCK_LEEWAY;
        if ($jti === '' || $until < time()) {
            return;
        }
        self::revocations()->put('jti:' . $jti, 1, $until);
    }

    /**
     * Revokes every token of a user issued before now: tokens whose `sub` (or, without one, the id column of
     * configure(), `id` by default) is $userId and that were issued before this call, to the microsecond
     * (`iatu`; a token with only a whole-second `iat` counts as issued at the start of its second). Tokens
     * issued after the call (a new sign-in, or the token you hand back after a password change) still work.
     *
     * The revocation is kept for $longestTtl seconds: make it at least the longest TTL you issue tokens with.
     */
    public static function revokeUserTokens(int|string $userId, int $longestTtl = 7 * 86400): void
    {
        $micro = self::microNow();
        self::revocations()->put('sub:' . $userId, $micro, intdiv($micro, 1_000_000) + max(1, $longestTtl) + self::CLOCK_LEEWAY);
    }

    /** Wall-clock time in microseconds since the epoch */
    private static function microNow(): int
    {
        [$usec, $sec] = explode(' ', microtime());
        return (int) $sec * 1_000_000 + (int) round((float) $usec * 1_000_000);
    }

    /**
     * Sets where revoked tokens are kept (null: the default, files in the system temp directory, which every
     * PHP worker on this host shares). Several hosts need a store they share: see TokenRevocations.
     */
    public static function useRevocationStore(?TokenRevocations $store): void
    {
        self::$revocations = $store;
    }

    /**
     * Sets a trusted user identity propagated from an authenticated service-to-service call (ServiceAuth).
     *
     * @internal
     * @param array<string, mixed> $user
     */
    public static function setPropagatedUser(array $user): void
    {
        self::$propagatedUser = self::stripPassword($user);
        self::$cachedUser = self::$propagatedUser;
        self::$userLoaded = true;
    }

    /** @internal */
    public static function clearPropagatedUser(): void
    {
        self::$propagatedUser = null;
        self::clearCache();
    }

    /**
     * Returns the signed-in user (password column stripped if array), or null for guests.
     */
    public static function user(): mixed
    {
        if (self::$propagatedUser !== null) {
            return self::$propagatedUser;
        }
        if (self::$userLoaded) {
            return self::$cachedUser;
        }
        if (self::$currentUserResolver !== null) {
            $user = (self::$currentUserResolver)();
            self::$cachedUser = is_array($user) ? self::stripPassword($user) : $user;
            self::$userLoaded = true;
            return self::$cachedUser;
        }
        $id = self::sessionId();
        if ($id === null) {
            self::$cachedUser = null;
            self::$userLoaded = true;
            return null;
        }

        if (self::$userResolver !== null) {
            $user = (self::$userResolver)($id);
        } elseif (Db::hasConnection()) {
            $user = Db::table(self::$table)->find($id, self::$idColumn);
            if ($user !== null && !self::samePassword($user)) {
                $user = null;
            }
        } else {
            $user = [self::$idColumn => $id];
        }

        self::$cachedUser = is_array($user) ? self::stripPassword($user) : $user;
        self::$userLoaded = true;
        return self::$cachedUser;
    }

    /**
     * Whether $user's password is still the one this session was signed in with; if not, the session is signed out.
     * One that doesn't say yet (signed in by id, or before an upgrade) gets the current password's mark.
     *
     * @param array<string, mixed> $user
     */
    private static function samePassword(array $user): bool
    {
        $hash = $user[self::$passwordColumn] ?? null;
        $mark = Session::get(self::PASSWORD_KEY);
        if (!is_string($hash) || $hash === '') {
            return true; // signs in another way (OAuth, a link)
        }
        if (!is_string($mark)) {
            if (Session::canSave()) { // (or the visitor's next request adds it)
                Session::put(self::PASSWORD_KEY, self::passwordMark($hash));
            }
            return true;
        }
        if (hash_equals($mark, self::passwordMark($hash))) {
            return true;
        }
        if (Session::canSave()) {
            Session::invalidate();
        } else {
            $_SESSION = []; // closed by the app, and output was sent: signed out here, and again on every next request
        }
        return false;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function guest(): bool
    {
        return !self::check();
    }

    /**
     * Defines an authorization gate:
     *     Auth::defineGate('admin', fn(array $user) => ($user['role'] ?? '') === 'admin');
     */
    public static function defineGate(string $ability, callable $callback): void
    {
        self::$gates[$ability] = Closure::fromCallable($callback);
    }


    public static function can(string $ability, mixed ...$args): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }
        if (isset(self::$gates[$ability])) {
            return (bool) (self::$gates[$ability])($user, ...$args);
        }
        if ($args === []) {
            return Permissions::allowed($ability, $user);
        }
        return false;
    }

    /**
     * Ensures the current user is authenticated and passes $ability, or throws RpcError (401/403).
     *
     * @throws RpcError
     */
    public static function authorize(?string $ability = null, mixed ...$args): void
    {
        if (self::guest()) {
            throw new RpcError('Unauthenticated', 401);
        }
        if ($ability !== null && !self::can($ability, ...$args)) {
            throw new RpcError('Forbidden', 403);
        }
    }

    /**
     * Issues an HMAC-SHA256 signed stateless token (for APIs, email verification, password reset).
     *
     * $type is stored as the `typ` claim and $audience as `aud`; verifyToken() only accepts the token when it is
     * asked for the same type (and audience), so a token made for one purpose can't be used for another:
     *
     *     $link = Auth::issueToken(['sub' => $id], 3600, type: 'password-reset');
     *     $claims = Auth::verifyToken($token, type: 'password-reset');
     *
     * @param array<string, mixed> $payload
     */
    public static function issueToken(
        array $payload,
        int $ttlSeconds = 3600,
        ?string $secret = null,
        string $type = self::TOKEN_GENERIC,
        ?string $audience = null,
    ): string {
        $key = self::resolveSecret($secret);
        // The arguments win over the payload's own typ/aud, so user data put in the payload can't change them.
        // Every token gets an id (jti), so it can be revoked on its own
        $issued = self::microNow();
        $iat = intdiv($issued, 1_000_000);
        // iatu: the issue time in microseconds, so revokeUserTokens() can tell a token from just before it from
        // one issued just after it (the new token after a password change), within the same second
        // (a payload that sets its own iat gets the matching iatu)
        if (is_int($payload['iat'] ?? null) && !array_key_exists('iatu', $payload)) {
            $payload['iatu'] = $payload['iat'] * 1_000_000;
        }
        $data = $payload + ['iat' => $iat, 'iatu' => $issued, 'exp' => $iat + max(1, $ttlSeconds), 'jti' => bin2hex(random_bytes(16))];
        $data['typ'] = $type;
        unset($data['aud']);
        if ($audience !== null) {
            $data['aud'] = $audience;
        }
        $encoded = self::base64UrlEncode((string) json_encode($data, JSON_THROW_ON_ERROR));
        $sig = self::base64UrlEncode(hash_hmac('sha256', $encoded, $key, true));
        return "{$encoded}.{$sig}";
    }

    /**
     * Verifies a signed token and returns its payload, or null if it is invalid, expired, of another type, or
     * meant for another audience.
     *
     * $type defaults to the type issueToken() uses by default. A token that names an audience is only accepted
     * when $audience is the same. $leeway is how many seconds the issuing server's clock may be ahead or
     * behind this one (applied to exp, nbf and iat). With $checkRevoked, a token revoked with revokeToken() or
     * revokeUserTokens() is refused too (useStatelessToken() always checks).
     *
     * @return array<string, mixed>|null
     */
    public static function verifyToken(
        string $token,
        ?string $secret = null,
        string $type = self::TOKEN_GENERIC,
        ?string $audience = null,
        int $leeway = self::CLOCK_LEEWAY,
        bool $checkRevoked = false,
    ): ?array {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        [$encoded, $sig] = $parts;
        $key = self::resolveSecret($secret);
        $expected = self::base64UrlEncode(hash_hmac('sha256', $encoded, $key, true));
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $raw = self::base64UrlDecode($encoded);
        if ($raw === null) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !self::claimsValid($data, $type, $audience, $leeway)) {
            return null;
        }
        if ($checkRevoked && self::isRevoked($data)) {
            return null;
        }
        return $data;
    }

    /**
     * The checks of verifyToken() that follow the signature: type, audience, exp, nbf and iat with $leeway.
     * Shared with tokens signed another way (ServiceAuth's Ed25519 tokens).
     *
     * @internal
     * @param array<mixed> $data
     */
    public static function claimsValid(array $data, string $type, ?string $audience, int $leeway = self::CLOCK_LEEWAY): bool
    {
        if (($data['typ'] ?? null) !== $type) {
            return false;
        }
        if (array_key_exists('aud', $data) ? $data['aud'] !== $audience : $audience !== null) {
            return false;
        }
        $now = time();
        $leeway = max(0, $leeway);
        if (!isset($data['exp']) || !is_int($data['exp']) || $data['exp'] + $leeway < $now) {
            return false;
        }
        // Not valid yet, or issued in the future by more than the clocks can differ
        foreach (['nbf', 'iat'] as $claim) {
            if (array_key_exists($claim, $data) && (!is_int($data[$claim]) || $data[$claim] - $leeway > $now)) {
                return false;
            }
        }
        return true;
    }

    /**
     * True when $claims' token was revoked by id, or its user's tokens were revoked after it was issued.
     *
     * @param array<mixed> $claims
     */
    private static function isRevoked(array $claims): bool
    {
        $store = self::revocations();
        $jti = $claims['jti'] ?? null;
        if (is_string($jti) && $jti !== '' && $store->get('jti:' . $jti) !== null) {
            return true;
        }
        $sub = $claims['sub'] ?? $claims[self::$idColumn] ?? null;
        if (is_int($sub) || (is_string($sub) && $sub !== '')) {
            $notBefore = $store->get('sub:' . $sub);
            if ($notBefore !== null) {
                // Microseconds; a token without iatu counts from the start of its second, and one without any
                // issue time can't show it came after the revocation
                $issued = is_int($claims['iatu'] ?? null) ? $claims['iatu']
                    : (is_int($claims['iat'] ?? null) ? $claims['iat'] * 1_000_000 : null);
                if ($issued === null || $issued < $notBefore) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The revocation store: the one given to useRevocationStore(), else files in the system temp directory, in
     * a folder named after the signing secret, so apps on one host that don't trust each other's tokens don't
     * share revocations either.
     */
    private static function revocations(): TokenRevocations
    {
        if (self::$revocations === null) {
            $name = 'lyn-token-revocations';
            $ns = substr(hash('sha256', 'lyn-revocations|' . (self::$secret ?? (string) Env::get('APP_KEY', ''))), 0, 16);
            // Where they were before they had a folder per user: still used there, so that tokens revoked before an
            // upgrade stay revoked, but only if no other account could have removed any
            $old = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name;
            $dir = PrivateDir::isPrivate($old) && PrivateDir::isPrivate($old . DIRECTORY_SEPARATOR . $ns)
                ? $old
                : PrivateDir::temp('token-revocations');
            self::$revocations = new FileTokenRevocations($dir . DIRECTORY_SEPARATOR . $ns);
        }
        return self::$revocations;
    }

    /**
     * Switches the current session to impersonate $user (dev/admin helper).
     * Remembers the original user ID so stopImpersonating() can restore it cleanly.
     *
     * @param array<string, mixed>|int|string $user
     */
    public static function impersonate(array|int|string $user): void
    {
        if (!self::isImpersonating()) {
            $originalId = self::$propagatedUser !== null ? self::sessionId() : self::idOf(self::user()) ?? self::id();
            if ($originalId !== null) {
                Session::put(self::IMPERSONATOR_KEY, $originalId);
            } else {
                Session::forget(self::IMPERSONATOR_KEY);
            }
        }
        Session::put(self::IMPERSONATING_KEY, true);

        self::$impersonatingNow = true;
        try {
            if (self::$impersonateHandler !== null) {
                (self::$impersonateHandler)($user);
                self::clearCache();
                return;
            }
            self::login($user);
        } finally {
            self::$impersonatingNow = false;
        }
    }

    /**
     * Stops impersonating and restores the original user session (or signs out if started as guest).
     */
    public static function stopImpersonating(): void
    {
        $originalId = self::impersonatorId();
        Session::forget(self::IMPERSONATING_KEY);
        Session::forget(self::IMPERSONATOR_KEY);

        if (self::$stopImpersonatingHandler !== null) {
            (self::$stopImpersonatingHandler)();
            self::clearCache();
            return;
        }

        if ($originalId !== null) {
            self::login($originalId);
        } else {
            self::logout();
        }
    }

    public static function isImpersonating(): bool
    {
        return Session::get(self::IMPERSONATING_KEY) === true;
    }

    public static function impersonatorId(): int|string|null
    {
        $id = Session::get(self::IMPERSONATOR_KEY);
        return (is_int($id) || is_string($id)) ? $id : null;
    }

    /** The id of a user as user() gives it: a row, or an object of the app's own (stateless tokens, other frameworks) */
    private static function idOf(mixed $user): int|string|null
    {
        $id = is_array($user) ? ($user[self::$idColumn] ?? null) : ($user->{self::$idColumn} ?? null);
        return is_int($id) || is_string($id) ? $id : null;
    }

    /**
     * Whether impersonate() changes who user() is: with a currentUserResolver (stateless tokens, another framework's
     * sign-in) only an impersonateHandler can.
     *
     * @internal
     */
    public static function canImpersonate(): bool
    {
        return self::$impersonateHandler !== null || self::$currentUserResolver === null;
    }

    /**
     * The account with this id or, without an id, this email address (passwords stripped), or null when there is none:
     * from accountsResolver and the userResolver of configure(), or the users table.
     *
     * @internal
     * @return array<string, mixed>|null
     */
    public static function findAccount(int|string|null $id, string $email = ''): ?array
    {
        $ownTable = self::$accountsResolver === null && Db::hasConnection() && \Lyn\Db\Schema::hasTable(self::$table);
        if ($ownTable) {
            $column = $id !== null ? self::$idColumn : 'email';
            $hasColumn = in_array($column, array_column(\Lyn\Db\Schema::columns(self::$table), 'name'), true);
            $row = $hasColumn ? self::rowWhere($column, $id ?? $email) : null;
            // The database may take "1.0", or MySQL "1abc", for the id 1
            if ($row !== null && ($id === null || (string) $row[self::$idColumn] === (string) $id)) {
                return self::account($row);
            }
        }
        foreach (self::accounts($ownTable ? 200 : PHP_INT_MAX) as $account) {
            $same = $id !== null
                ? (string) ($account[self::$idColumn] ?? $account['id'] ?? '') === (string) $id
                : $email !== '' && is_string($account['email'] ?? null) && strcasecmp($account['email'], $email) === 0;
            if ($same) {
                return $account;
            }
        }
        $user = $id !== null && self::$userResolver !== null ? (self::$userResolver)($id) : null;
        return is_array($user) ? self::account($user) : null;
    }

    /** @return array<string, mixed>|null */
    private static function rowWhere(string $column, int|string $value): ?array
    {
        try {
            return Db::table(self::$table)->where($column, $value)->first();
        } catch (\PDOException $e) {
            if (in_array((string) $e->getCode(), ['22P02', '22003'], true)) {
                return null; // PostgreSQL: "abc" or 99999999999 can't be in an integer column at all
            }
            throw $e;
        }
    }

    /**
     * An account for the tools that list them: no password, and "id" also when the id column has another name.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function account(array $row): array
    {
        return self::stripPassword($row) + ['id' => $row[self::$idColumn] ?? null];
    }

    /**
     * user() for Studio, which names someone without a name or email by the "id", and finds them by it in the list of
     * accounts: the value of the id column, also when there is another column that is called "id".
     *
     * @internal
     */
    public static function userWithId(): mixed
    {
        $user = self::user();
        return is_array($user) && $user !== [] ? ['id' => $user[self::$idColumn] ?? $user['id'] ?? '?'] + $user : $user;
    }

    /**
     * Lists accounts available for dev impersonation in Lyn Studio (passwords always stripped). "id" is what
     * findAccount() takes, as in userWithId().
     *
     * @return list<array<string, mixed>>
     */
    public static function impersonatableAccounts(int $limit = 50): array
    {
        return array_map(static fn (array $account): array => ['id' => $account[self::$idColumn] ?? $account['id']] + $account, self::accounts($limit));
    }

    /**
     * Accounts whose `role` is one of these (in small letters), wherever they are among all: impersonatableAccounts()
     * ends after the first ones, which may all be customers.
     *
     * @internal
     * @param list<string> $roles
     * @return list<array<string, mixed>>
     */
    public static function accountsWithRole(array $roles, int $limit = 50): array
    {
        $found = [];
        $table = self::$accountsResolver === null && Db::hasConnection() && \Lyn\Db\Schema::hasTable(self::$table)
            && in_array('role', array_column(\Lyn\Db\Schema::columns(self::$table), 'name'), true);
        $rows = $table ? array_map(self::account(...), Db::table(self::$table)->whereIn('role', $roles)->limit($limit)->get()) : [];
        foreach ([...self::accounts(self::$accountsResolver === null ? $limit : PHP_INT_MAX), ...$rows] as $account) {
            $id = $account[self::$idColumn] ?? $account['id'] ?? null;
            if (is_string($account['role'] ?? null) && in_array(strtolower(trim($account['role'])), $roles, true)) {
                $found[(string) (is_scalar($id) ? $id : count($found))] ??= ['id' => $id] + $account;
            }
        }
        return array_slice(array_values($found), 0, $limit);
    }

    /** @return list<array<string, mixed>> */
    private static function accounts(int $limit): array
    {
        if (self::$accountsResolver !== null) {
            $list = array_slice(array_values(array_filter((self::$accountsResolver)(), is_array(...))), 0, $limit);
        } elseif (Db::hasConnection() && \Lyn\Db\Schema::hasTable(self::$table)) {
            $list = Db::table(self::$table)->limit($limit)->get();
        } else {
            return [];
        }
        return array_map(self::account(...), $list);
    }

    /**
     * Asks a currentUserResolver (tokens, another framework) again for each request App handles: in a process that
     * answers more than one, the visitor before would otherwise stay signed in for the next.
     *
     * @internal
     */
    public static function startRequest(): void
    {
        if (self::$currentUserResolver !== null && self::$propagatedUser === null) {
            self::clearCache();
        }
    }

    /** Clears cached user (call between requests in long-lived workers or tests). */
    public static function clearCache(): void
    {
        self::$cachedUser = null;
        self::$userLoaded = false;
        self::$propagatedUser = null;
        Permissions::clearCache();
    }

    public static function reset(): void
    {
        self::$userResolver = null;
        self::$currentUserResolver = null;
        self::$accountsResolver = null;
        self::$impersonateHandler = null;
        self::$stopImpersonatingHandler = null;
        self::$table = 'users';
        self::$idColumn = 'id';
        self::$passwordColumn = 'password';
        self::$loginRedirect = '/login';
        self::$secret = null;
        self::$gates = [];
        self::$cachedUser = null;
        self::$userLoaded = false;
        self::$propagatedUser = null;
        self::$statelessClaims = null;
        self::$statelessCookie = null;
        self::$revocations = null;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function stripPassword(array $user): array
    {
        unset($user[self::$passwordColumn]);
        return $user;
    }

    private static function resolveSecret(?string $secret): string
    {
        $key = $secret ?? self::$secret ?? (string) Env::get('APP_KEY', '');
        if ($key === '') {
            throw new RuntimeException('No signing secret configured. Set APP_KEY in .env or call Auth::configure(secret: ...)');
        }
        return Env::checkSecret($key, 'The token signing secret (APP_KEY)');
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $padded = strtr($data, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem !== 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, true);
        return $decoded === false ? null : $decoded;
    }
}
