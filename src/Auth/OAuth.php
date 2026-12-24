<?php

declare(strict_types=1);

namespace Lyn\Auth;

use Closure;
use InvalidArgumentException;
use Lyn\Http\Request;
use Lyn\Http\Response;
use RuntimeException;

/**
 * Zero-dependency OAuth 2.0 Authorization Code + PKCE (S256) social authentication helper.
 *
 * Includes built-in presets for GitHub, Google, Discord, and Microsoft, plus custom OAuth2/OIDC
 * provider registration via `OAuth::registerProvider()`. Uses stateless HMAC-signed `state` +
 * PKCE verifier cookies so callbacks verify securely across horizontally scaled servers.
 */
final class OAuth
{
    public const STATE_COOKIE = '_lyn_oauth_state';

    /** The purpose claim (typ) of the signed state cookie, so no other token signed with the same key passes as one */
    public const STATE_TYPE = 'lyn-oauth-state';

    /** @var array<string, array{authorizeUrl: string, tokenUrl: string, userUrl: string, defaultScopes: list<string>, extraAuthorizeParams?: array<string, string>, emailsUrl?: string}> */
    private const BUILTIN_PROVIDERS = [
        'github' => [
            'authorizeUrl' => 'https://github.com/login/oauth/authorize',
            'tokenUrl' => 'https://github.com/login/oauth/access_token',
            'userUrl' => 'https://api.github.com/user',
            'emailsUrl' => 'https://api.github.com/user/emails',
            'defaultScopes' => ['read:user', 'user:email'],
        ],
        'google' => [
            'authorizeUrl' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'tokenUrl' => 'https://oauth2.googleapis.com/token',
            'userUrl' => 'https://openidconnect.googleapis.com/v1/userinfo',
            'defaultScopes' => ['openid', 'email', 'profile'],
            'extraAuthorizeParams' => ['access_type' => 'offline', 'prompt' => 'select_account'],
        ],
        'discord' => [
            'authorizeUrl' => 'https://discord.com/api/oauth2/authorize',
            'tokenUrl' => 'https://discord.com/api/oauth2/token',
            'userUrl' => 'https://discord.com/api/users/@me',
            'defaultScopes' => ['identify', 'email'],
        ],
        'microsoft' => [
            'authorizeUrl' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
            'tokenUrl' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
            'userUrl' => 'https://graph.microsoft.com/v1.0/me',
            'defaultScopes' => ['openid', 'profile', 'email', 'User.Read'],
        ],
    ];

    /** @var array<string, array<string, mixed>> */
    private static array $customProviders = [];

    /** @var array<string, array{clientId: string, clientSecret: string, redirectUri: string, scopes: list<string>, pkce: bool}> */
    private static array $configs = [];

    private static ?string $stateSecret = null;

    /** @var ?Closure(string, string, array<string, string>, string): array{status: int, body: string} */
    private static ?Closure $httpSender = null;

    /**
     * Registers a custom OAuth 2.0 / OIDC provider definition.
     *
     * The profile's email counts as verified when the provider says so with OIDC's `email_verified` claim, or
     * when the definition says `'emailVerified' => true` (a provider that only ever returns verified addresses).
     *
     * @param array{authorizeUrl: string, tokenUrl: string, userUrl: string, defaultScopes?: list<string>, extraAuthorizeParams?: array<string, string>, emailVerified?: bool} $definition
     */
    public static function registerProvider(string $name, array $definition): void
    {
        $key = strtolower(trim($name));
        if ($key === '' || empty($definition['authorizeUrl']) || empty($definition['tokenUrl']) || empty($definition['userUrl'])) {
            throw new InvalidArgumentException('OAuth provider requires name, authorizeUrl, tokenUrl, and userUrl');
        }
        $definition['defaultScopes'] ??= [];
        self::$customProviders[$key] = $definition;
    }

    /**
     * Configures client credentials for an OAuth provider (`github`, `google`, `discord`, `microsoft`, or custom).
     *
     * @param list<string>|null $scopes
     */
    public static function configure(
        string $provider,
        string $clientId,
        string $clientSecret,
        string $redirectUri,
        ?array $scopes = null,
        bool $pkce = true,
    ): void {
        $key = strtolower(trim($provider));
        $def = self::providerDefinition($key);
        if ($clientId === '' || $redirectUri === '') {
            throw new InvalidArgumentException("OAuth::configure('{$key}') requires clientId and redirectUri");
        }
        self::$configs[$key] = [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'redirectUri' => $redirectUri,
            'scopes' => $scopes ?? $def['defaultScopes'],
            'pkce' => $pkce,
        ];
    }

    /** Sets the HMAC key used to sign the stateless OAuth state/PKCE cookie (defaults to `APP_KEY` or clientSecret). */
    public static function setStateSecret(string $secret): void
    {
        self::$stateSecret = $secret;
    }

    /**
     * Injects a custom HTTP sender for unit tests.
     *
     * @param ?callable(string, string, array<string, string>, string): array{status: int, body: string} $sender
     */
    public static function useHttpSender(?callable $sender): void
    {
        self::$httpSender = $sender !== null ? Closure::fromCallable($sender) : null;
    }

    /**
     * Builds the authorization URL, cryptographic `state`, PKCE `codeVerifier`, and signed state cookie token.
     *
     * @param list<string>|null $scopes
     * @param array<string, string> $extraParams
     * @return array{url: string, state: string, codeVerifier: string, cookieToken: string}
     */
    public static function authorization(string $provider, ?array $scopes = null, array $extraParams = []): array
    {
        $key = strtolower(trim($provider));
        $cfg = self::configFor($key);
        $def = self::providerDefinition($key);

        $state = self::b64url(random_bytes(24));
        $verifier = self::b64url(random_bytes(32));
        $challenge = self::b64url(hash('sha256', $verifier, true));

        $params = array_merge($def['extraAuthorizeParams'] ?? [], [
            'client_id' => $cfg['clientId'],
            'redirect_uri' => $cfg['redirectUri'],
            'response_type' => 'code',
            'state' => $state,
        ], $extraParams);

        $useScopes = $scopes ?? $cfg['scopes'];
        if ($useScopes !== []) {
            $params['scope'] = implode(' ', $useScopes);
        }
        if ($cfg['pkce']) {
            $params['code_challenge'] = $challenge;
            $params['code_challenge_method'] = 'S256';
        }

        $sep = str_contains($def['authorizeUrl'], '?') ? '&' : '?';
        $url = $def['authorizeUrl'] . $sep . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $cookieToken = self::signStatePayload([
            // The purpose: an Auth::issueToken() token signed with the same APP_KEY is never taken for a state
            'typ' => self::STATE_TYPE,
            'p' => $key,
            's' => $state,
            'v' => $verifier,
            'exp' => time() + 600,
        ], self::secretFor($key));

        return [
            'url' => $url,
            'state' => $state,
            'codeVerifier' => $verifier,
            'cookieToken' => $cookieToken,
        ];
    }

    /**
     * Returns an HTTP 302 redirect `Response` to the provider's login page with a signed `HttpOnly; SameSite=Lax` state cookie.
     * The cookie is `Secure` when the configured redirect URI is https (pass $secureCookie to decide yourself).
     *
     * @param list<string>|null $scopes
     * @param array<string, string> $extraParams
     */
    public static function redirect(string $provider, ?array $scopes = null, array $extraParams = [], ?bool $secureCookie = null): Response
    {
        $auth = self::authorization($provider, $scopes, $extraParams);
        $secureCookie ??= self::httpsCallback($provider);
        $cookie = self::STATE_COOKIE . '=' . rawurlencode($auth['cookieToken'])
            . '; Path=/; HttpOnly; SameSite=Lax; Max-Age=600'
            . ($secureCookie ? '; Secure' : '');
        return new Response(302, [
            'Location' => $auth['url'],
            'Set-Cookie' => $cookie,
            'Cache-Control' => 'no-store',
        ], '');
    }

    /**
     * The Set-Cookie value that removes the state cookie: send it with the callback's response, so a state
     * can't be used again.
     */
    public static function clearStateCookie(?string $provider = null): string
    {
        return self::STATE_COOKIE . '=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0'
            . ($provider !== null && self::httpsCallback($provider) ? '; Secure' : '');
    }

    private static function httpsCallback(string $provider): bool
    {
        $uri = self::$configs[strtolower(trim($provider))]['redirectUri'] ?? '';
        return str_starts_with(strtolower($uri), 'https://');
    }

    /**
     * Verifies OAuth callback `state`, exchanges `code` + PKCE `code_verifier` for tokens,
     * and fetches the normalized `OAuthUser` profile. Its `email` is set only when the provider verified it
     * (see OAuthUser).
     */
    public static function handleCallback(
        string $provider,
        Request $request,
        ?string $expectedState = null,
        ?string $codeVerifier = null,
    ): OAuthUser {
        $key = strtolower(trim($provider));
        $cfg = self::configFor($key);
        $def = self::providerDefinition($key);

        if (isset($request->query['error']) && (string) $request->query['error'] !== '') {
            $desc = (string) ($request->query['error_description'] ?? $request->query['error']);
            throw new RuntimeException("OAuth provider error: {$desc}");
        }

        $code = trim((string) ($request->query['code'] ?? ''));
        $state = trim((string) ($request->query['state'] ?? ''));
        if ($code === '' || $state === '') {
            throw new RuntimeException('OAuth callback missing code or state parameter');
        }

        // Verify CSRF state + recover PKCE verifier from explicit args or signed state cookie
        if ($expectedState === null) {
            $rawCookie = $request->cookies[self::STATE_COOKIE] ?? '';
            $cookieData = $rawCookie !== '' ? self::verifyStatePayload(rawurldecode($rawCookie), self::secretFor($key)) : null;
            if ($cookieData === null || ($cookieData['p'] ?? '') !== $key) {
                throw new RuntimeException('Invalid or expired OAuth state cookie');
            }
            $expectedState = (string) ($cookieData['s'] ?? '');
            $codeVerifier ??= (string) ($cookieData['v'] ?? '');
        }
        if ($expectedState === '' || !hash_equals($expectedState, $state)) {
            throw new RuntimeException('OAuth state mismatch (possible CSRF attempt)');
        }

        // Exchange authorization code for access token
        $tokenForm = [
            'grant_type' => 'authorization_code',
            'client_id' => $cfg['clientId'],
            'client_secret' => $cfg['clientSecret'],
            'code' => $code,
            'redirect_uri' => $cfg['redirectUri'],
        ];
        if ($cfg['pkce'] && $codeVerifier !== null && $codeVerifier !== '') {
            $tokenForm['code_verifier'] = $codeVerifier;
        }

        $tokenRes = self::httpRequest(
            'POST',
            $def['tokenUrl'],
            [
                'Accept' => 'application/json',
                'Content-Type' => 'application/x-www-form-urlencoded',
                'User-Agent' => 'Lyn-OAuth/1.0',
            ],
            http_build_query($tokenForm, '', '&', PHP_QUERY_RFC3986),
        );
        if ($tokenRes['status'] < 200 || $tokenRes['status'] >= 300) {
            throw new RuntimeException("OAuth token exchange failed (HTTP {$tokenRes['status']})");
        }
        $tokenData = json_decode($tokenRes['body'], true);
        if (!is_array($tokenData) || empty($tokenData['access_token'])) {
            throw new RuntimeException('OAuth token response did not include access_token');
        }

        $accessToken = (string) $tokenData['access_token'];
        $refreshToken = isset($tokenData['refresh_token']) ? (string) $tokenData['refresh_token'] : null;
        $expiresIn = isset($tokenData['expires_in']) && is_numeric($tokenData['expires_in']) ? (int) $tokenData['expires_in'] : null;

        // Fetch normalized user profile
        $userHeaders = [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept' => 'application/json',
            'User-Agent' => 'Lyn-OAuth/1.0',
        ];
        $userRes = self::httpRequest('GET', $def['userUrl'], $userHeaders, '');
        if ($userRes['status'] < 200 || $userRes['status'] >= 300) {
            throw new RuntimeException("OAuth user profile request failed (HTTP {$userRes['status']})");
        }
        $raw = json_decode($userRes['body'], true, 512, JSON_BIGINT_AS_STRING); // (an id can be longer than PHP's int)
        if (!is_array($raw)) {
            throw new RuntimeException('OAuth user profile response was not valid JSON');
        }

        [$email, $unverifiedEmail] = self::emails($key, $def, $raw, $userHeaders);

        return new OAuthUser(
            provider: $key,
            id: self::extractId($key, $raw),
            email: $email,
            unverifiedEmail: $unverifiedEmail,
            name: self::extractName($key, $raw),
            avatar: self::extractAvatar($key, $raw),
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresIn: $expiresIn,
            raw: $raw,
        );
    }

    public static function reset(): void
    {
        self::$customProviders = [];
        self::$configs = [];
        self::$stateSecret = null;
        self::$httpSender = null;
    }

    /** @return array{authorizeUrl: string, tokenUrl: string, userUrl: string, defaultScopes: list<string>, extraAuthorizeParams?: array<string, string>, emailsUrl?: string} */
    private static function providerDefinition(string $key): array
    {
        if (isset(self::$customProviders[$key])) {
            return self::$customProviders[$key];
        }
        if (isset(self::BUILTIN_PROVIDERS[$key])) {
            return self::BUILTIN_PROVIDERS[$key];
        }
        throw new InvalidArgumentException("Unknown OAuth provider '{$key}'");
    }

    /** @return array{clientId: string, clientSecret: string, redirectUri: string, scopes: list<string>, pkce: bool} */
    private static function configFor(string $key): array
    {
        if (!isset(self::$configs[$key])) {
            throw new InvalidArgumentException("OAuth provider '{$key}' is not configured. Call OAuth::configure('{$key}', ...) first.");
        }
        return self::$configs[$key];
    }

    private static function secretFor(string $key): string
    {
        if (self::$stateSecret !== null && self::$stateSecret !== '') {
            return \Lyn\Config\Env::checkSecret(self::$stateSecret, 'The OAuth state secret');
        }
        // Env reads .env as well as the process environment, where APP_KEY usually is
        $envKey = \Lyn\Config\Env::get('APP_KEY');
        if (is_string($envKey) && $envKey !== '') {
            return \Lyn\Config\Env::checkSecret($envKey, 'APP_KEY');
        }
        $secret = self::$configs[$key]['clientSecret'] ?? '';
        if ($secret !== '') {
            return hash('sha256', 'lyn-oauth:' . $secret);
        }
        throw new RuntimeException('Set APP_KEY or OAuth::setStateSecret() to sign OAuth state cookies');
    }

    /** @param array<string, mixed> $payload */
    private static function signStatePayload(array $payload, string $secret): string
    {
        $b64 = self::b64url(json_encode($payload, JSON_THROW_ON_ERROR));
        $sig = self::b64url(hash_hmac('sha256', $b64, $secret, true));
        return "{$b64}.{$sig}";
    }

    /** @return array<string, mixed>|null */
    private static function verifyStatePayload(string $token, string $secret): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        $expected = self::b64url(hash_hmac('sha256', $parts[0], $secret, true));
        if (!hash_equals($expected, $parts[1])) {
            return null;
        }
        $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if (!is_string($raw)) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['typ'] ?? null) !== self::STATE_TYPE || ((int) ($data['exp'] ?? 0)) < time()) {
            return null;
        }
        return $data;
    }

    /** @param array<string, mixed> $raw */
    private static function extractId(string $provider, array $raw): string
    {
        // Without one, everybody of whom the provider says nothing would be the same account
        $id = $raw['sub'] ?? $raw['id'] ?? null;
        if ((!is_string($id) && !is_int($id) && !is_float($id)) || trim((string) $id) === '') {
            throw new RuntimeException("The profile that {$provider} sent has no id, so nobody can be signed in with it");
        }
        return (string) $id;
    }

    /**
     * The profile's address, as [verified, unverified]: one of them, or neither. Only a provider's own word
     * makes an address verified, because an account takeover is one step away otherwise: an app that finds
     * the account by email signs in whoever put the victim's address on their own provider account.
     *
     * @param array<string, mixed> $def
     * @param array<string, mixed> $raw
     * @param array<string, string> $headers
     * @return array{0: ?string, 1: ?string}
     */
    private static function emails(string $key, array $def, array $raw, array $headers): array
    {
        $given = self::extractEmail($key, $raw);
        $split = static fn (?string $email, bool $verified): array => $verified ? [$email, null] : [null, $email];
        switch ($key) {
            case 'github':
                // The profile's email is whatever the user made public; /user/emails says which are verified
                $emails = [];
                if (isset($def['emailsUrl'])) {
                    $res = self::httpRequest('GET', $def['emailsUrl'], $headers, '');
                    $list = $res['status'] >= 200 && $res['status'] < 300 ? json_decode($res['body'], true) : null;
                    $emails = is_array($list) ? array_values(array_filter($list, static fn ($e): bool => is_array($e) && is_string($e['email'] ?? null) && $e['email'] !== '')) : [];
                }
                $verified = array_values(array_filter($emails, static fn (array $e): bool => ($e['verified'] ?? false) === true));
                $primary = array_values(array_filter($verified, static fn (array $e): bool => ($e['primary'] ?? false) === true));
                $pick = $primary[0]['email'] ?? $verified[0]['email'] ?? null;
                if ($pick !== null) {
                    return [(string) $pick, null];
                }
                return [null, $given ?? (isset($emails[0]['email']) ? (string) $emails[0]['email'] : null)];
            case 'google':
                return $split($given, self::claimTrue($raw['email_verified'] ?? null));
            case 'discord':
                return $split($given, ($raw['verified'] ?? null) === true);
            case 'microsoft':
                // Graph's mail and userPrincipalName are set by each tenant's admins and say nothing about who
                // owns the address (with the 'common' endpoint, any tenant can sign in): never verified
                return [null, $given];
            default:
                return $split($given, ($def['emailVerified'] ?? false) === true || self::claimTrue($raw['email_verified'] ?? null));
        }
    }

    /** OIDC's email_verified: a boolean, though some providers send the string "true" */
    private static function claimTrue(mixed $claim): bool
    {
        return $claim === true || $claim === 'true';
    }

    /** @param array<string, mixed> $raw */
    private static function extractEmail(string $provider, array $raw): ?string
    {
        foreach (['email', 'mail', 'userPrincipalName'] as $k) {
            if (isset($raw[$k]) && is_string($raw[$k]) && trim($raw[$k]) !== '') {
                return trim($raw[$k]);
            }
        }
        return null;
    }

    /** @param array<string, mixed> $raw */
    private static function extractName(string $provider, array $raw): ?string
    {
        foreach (['name', 'displayName', 'global_name', 'username', 'login'] as $k) {
            if (isset($raw[$k]) && is_string($raw[$k]) && trim($raw[$k]) !== '') {
                return trim($raw[$k]);
            }
        }
        return null;
    }

    /** @param array<string, mixed> $raw */
    private static function extractAvatar(string $provider, array $raw): ?string
    {
        if ($provider === 'discord' && !empty($raw['avatar']) && !empty($raw['id'])) {
            return "https://cdn.discordapp.com/avatars/{$raw['id']}/{$raw['avatar']}.png";
        }
        foreach (['avatar_url', 'picture', 'avatar'] as $k) {
            if (isset($raw[$k]) && is_string($raw[$k]) && $raw[$k] !== '') {
                return $raw[$k];
            }
        }
        return null;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function httpRequest(string $method, string $url, array $headers, string $body): array
    {
        if (self::$httpSender !== null) {
            return (self::$httpSender)($method, $url, $headers, $body);
        }
        // Certificates checked, a timeout, and no redirects (which would take these headers elsewhere)
        $ctx = \Lyn\Http\Outbound::context($method, $headers, $body, 10.0);
        $fp = @fopen($url, 'rb', false, $ctx);
        if (!is_resource($fp)) {
            throw new RuntimeException("OAuth HTTP request failed to connect to {$url}");
        }
        $meta = stream_get_meta_data($fp);
        $resBody = (string) stream_get_contents($fp);
        fclose($fp);
        $status = 0;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return ['status' => $status, 'body' => $resBody];
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
