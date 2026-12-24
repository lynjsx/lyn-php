<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth\OAuth;
use Lyn\Config\Env;
use Lyn\Http\Request;

final class OAuthTest
{
    public function run(): void
    {
        try {
            $this->testGitHubPkceAndPrivateEmailFallback();
            $this->testGoogleDiscordCustomAndCsrfProtection();
            $this->testOnlyVerifiedEmailsAreEmails();
            $this->testStateCookieSecureClearedAndSignedWithDotEnvKey();
        } finally {
            OAuth::reset();
            Env::reset();
        }
    }

    private function testGitHubPkceAndPrivateEmailFallback(): void
    {
        OAuth::setStateSecret('oauth-test-secret');
        OAuth::configure('github', 'gh_client', 'gh_secret', 'https://app.test/auth/github/callback');

        $redir = OAuth::redirect('github');
        Assert::same(302, $redir->status);
        $loc = $redir->headers['Location'] ?? '';
        Assert::contains('https://github.com/login/oauth/authorize?', $loc);
        Assert::contains('code_challenge_method=S256', $loc);
        Assert::contains('scope=read%3Auser%20user%3Aemail', $loc);

        parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
        Assert::true(!empty($q['state']) && !empty($q['code_challenge']));

        // Extract signed state cookie from Set-Cookie header
        preg_match('/_lyn_oauth_state=([^;]+)/', $redir->headers['Set-Cookie'] ?? '', $cm);
        $cookieVal = $cm[1] ?? '';
        Assert::true($cookieVal !== '', 'signed OAuth state cookie issued');

        $sentTokenBody = '';
        OAuth::useHttpSender(static function (string $method, string $url, array $headers, string $body) use (&$sentTokenBody): array {
            if ($url === 'https://github.com/login/oauth/access_token') {
                $sentTokenBody = $body;
                return ['status' => 200, 'body' => json_encode(['access_token' => 'gho_tok123', 'expires_in' => 28800])];
            }
            if ($url === 'https://api.github.com/user') {
                Assert::same('Bearer gho_tok123', $headers['Authorization'] ?? '');
                return ['status' => 200, 'body' => json_encode(['id' => 42, 'login' => 'octo', 'name' => 'Octo Cat', 'email' => null, 'avatar_url' => 'https://img/octo.png'])];
            }
            if ($url === 'https://api.github.com/user/emails') {
                return ['status' => 200, 'body' => json_encode([
                    ['email' => 'alt@gh.test', 'primary' => false, 'verified' => true],
                    ['email' => 'octo@gh.test', 'primary' => true, 'verified' => true],
                ])];
            }
            return ['status' => 404, 'body' => ''];
        });

        $cbReq = new Request(
            'GET',
            '/auth/github/callback',
            query: ['code' => 'auth_code_99', 'state' => $q['state']],
            cookies: [OAuth::STATE_COOKIE => $cookieVal],
        );
        $user = OAuth::handleCallback('github', $cbReq);
        Assert::same('github', $user->provider);
        Assert::same('42', $user->id);
        Assert::same('octo@gh.test', $user->email, 'private GitHub email resolved via /user/emails');
        Assert::same('Octo Cat', $user->name);
        Assert::same('https://img/octo.png', $user->avatar);
        Assert::same('gho_tok123', $user->accessToken);

        parse_str($sentTokenBody, $tokFields);
        Assert::same('auth_code_99', $tokFields['code'] ?? null);
        Assert::true(!empty($tokFields['code_verifier']), 'PKCE code_verifier sent to token endpoint');
        $recomputedChallenge = rtrim(strtr(base64_encode(hash('sha256', (string) $tokFields['code_verifier'], true)), '+/', '-_'), '=');
        Assert::same($q['code_challenge'], $recomputedChallenge, 'PKCE S256 challenge matches verifier');
    }

    private function testGoogleDiscordCustomAndCsrfProtection(): void
    {
        OAuth::configure('discord', 'dc_id', 'dc_sec', 'https://app.test/auth/discord/cb');
        $auth = OAuth::authorization('discord');

        OAuth::useHttpSender(static function (string $method, string $url): array {
            if (str_contains($url, 'oauth2/token')) {
                return ['status' => 200, 'body' => json_encode(['access_token' => 'dc_tok', 'refresh_token' => 'dc_ref'])];
            }
            return ['status' => 200, 'body' => json_encode(['id' => '9988', 'global_name' => 'Gamer', 'email' => 'g@dc.test', 'verified' => true, 'avatar' => 'abc123'])];
        });

        $req = new Request('GET', '/auth/discord/cb', query: ['code' => 'c1', 'state' => $auth['state']]);
        $user = OAuth::handleCallback('discord', $req, expectedState: $auth['state'], codeVerifier: $auth['codeVerifier']);
        Assert::same('https://cdn.discordapp.com/avatars/9988/abc123.png', $user->avatar);
        Assert::same('dc_ref', $user->refreshToken);
        Assert::same('Gamer', $user->toArray()['name']);
        Assert::same('g@dc.test', $user->email, 'Discord verified:true');

        // CSRF state mismatch rejected
        $badReq = new Request('GET', '/auth/discord/cb', query: ['code' => 'c1', 'state' => 'forged-state']);
        Assert::throws(
            static fn () => OAuth::handleCallback('discord', $badReq, expectedState: $auth['state']),
            'state mismatch',
        );

        // Tampered cookie rejected
        $tampered = new Request('GET', '/auth/discord/cb', query: ['code' => 'c1', 'state' => $auth['state']], cookies: [OAuth::STATE_COOKIE => 'bad.sig']);
        Assert::throws(
            static fn () => OAuth::handleCallback('discord', $tampered),
            'Invalid or expired OAuth state cookie',
        );

        // Provider error reported cleanly
        $errReq = new Request('GET', '/auth/discord/cb', query: ['error' => 'access_denied', 'error_description' => 'User cancelled']);
        Assert::throws(
            static fn () => OAuth::handleCallback('discord', $errReq),
            'User cancelled',
        );

        // Custom OIDC provider
        OAuth::registerProvider('okta', [
            'authorizeUrl' => 'https://org.okta.com/oauth2/v1/authorize',
            'tokenUrl' => 'https://org.okta.com/oauth2/v1/token',
            'userUrl' => 'https://org.okta.com/oauth2/v1/userinfo',
            'defaultScopes' => ['openid', 'email'],
        ]);
        OAuth::configure('okta', 'ok_id', 'ok_sec', 'https://app.test/cb');
        $oktaAuth = OAuth::authorization('okta');
        Assert::contains('https://org.okta.com/oauth2/v1/authorize?', $oktaAuth['url']);
    }

    /**
     * A provider that lets anyone put any address on their account mustn't hand that address to the app as
     * $email: an app that finds accounts by email would sign the attacker into the victim's account.
     */
    private function testOnlyVerifiedEmailsAreEmails(): void
    {
        OAuth::setStateSecret('oauth-test-secret');
        $login = function (string $provider, array $profile, ?array $githubEmails = null): \Lyn\Auth\OAuthUser {
            $fetched = 0;
            OAuth::useHttpSender(static function (string $method, string $url) use ($profile, $githubEmails, &$fetched): array {
                if (str_contains($url, 'token')) {
                    return ['status' => 200, 'body' => json_encode(['access_token' => 'tok'])];
                }
                if ($url === 'https://api.github.com/user/emails') {
                    $fetched++;
                    return $githubEmails === null ? ['status' => 403, 'body' => '{}'] : ['status' => 200, 'body' => json_encode($githubEmails)];
                }
                return ['status' => 200, 'body' => json_encode($profile)];
            });
            OAuth::configure($provider, 'id', 'secret', 'https://app.test/cb');
            $auth = OAuth::authorization($provider);
            $req = new Request('GET', '/cb', query: ['code' => 'c', 'state' => $auth['state']]);
            $user = OAuth::handleCallback($provider, $req, expectedState: $auth['state'], codeVerifier: $auth['codeVerifier']);
            if ($provider === 'github') {
                Assert::same(1, $fetched, 'GitHub: /user/emails is always asked, even when the profile has an email');
            }
            return $user;
        };

        // GitHub: the public profile email is just text the user typed
        $u = $login('github', ['id' => 1, 'login' => 'mallory', 'email' => 'victim@corp.test'], [
            ['email' => 'victim@corp.test', 'primary' => true, 'verified' => false],
        ]);
        Assert::same(null, $u->email, 'GitHub: unverified profile email is not $email');
        Assert::same('victim@corp.test', $u->unverifiedEmail);
        Assert::same('victim@corp.test', $u->toArray()['unverifiedEmail']);

        $u = $login('github', ['id' => 1, 'login' => 'm', 'email' => 'victim@corp.test'], [
            ['email' => 'victim@corp.test', 'primary' => true, 'verified' => false],
            ['email' => 'm@own.test', 'primary' => false, 'verified' => true],
        ]);
        Assert::same('m@own.test', $u->email, 'GitHub: a verified address wins over the unverified primary');
        Assert::same(null, $u->unverifiedEmail);

        $u = $login('github', ['id' => 1, 'login' => 'm', 'email' => null], [['email' => 'x@y.test', 'primary' => true, 'verified' => 'true']]);
        Assert::same(null, $u->email, 'GitHub: only verified === true counts');
        Assert::same('x@y.test', $u->unverifiedEmail);

        $u = $login('github', ['id' => 1, 'login' => 'm', 'email' => 'p@x.test'], null);
        Assert::same(null, $u->email, 'GitHub: /user/emails failing leaves the profile email unverified');
        Assert::same('p@x.test', $u->unverifiedEmail);

        // Google: email_verified, as a boolean or the string some endpoints send
        // Without an id, everybody the provider says nothing about would be one account
        foreach ([[], ['sub' => null, 'id' => null], ['sub' => ''], ['sub' => '  '], ['id' => ''], ['sub' => true], ['sub' => ['1']], ['id' => false]] as $none) {
            Assert::throws(static fn () => $login('google', $none + ['email' => 'a@g.test', 'email_verified' => true]), 'has no id');
        }
        Assert::same(['0', '7', '12345678901234567890'], [$login('google', ['sub' => 0])->id, $login('google', ['sub' => null, 'id' => 7])->id, $login('google', ['sub' => '12345678901234567890'])->id]);

        Assert::same(null, $login('google', ['sub' => 's', 'email' => 'a@g.test', 'email_verified' => false])->email);
        Assert::same(null, $login('google', ['sub' => 's', 'email' => 'a@g.test'])->email, 'Google: no claim, not verified');
        Assert::same('a@g.test', $login('google', ['sub' => 's', 'email' => 'a@g.test', 'email_verified' => true])->email);
        Assert::same('a@g.test', $login('google', ['sub' => 's', 'email' => 'a@g.test', 'email_verified' => 'true'])->email);
        Assert::same('a@g.test', $login('google', ['sub' => 's', 'email' => 'a@g.test', 'email_verified' => false])->unverifiedEmail);

        // Discord: verified
        Assert::same(null, $login('discord', ['id' => '1', 'email' => 'd@d.test', 'verified' => false])->email);
        Assert::same(null, $login('discord', ['id' => '1', 'email' => 'd@d.test'])->email);
        Assert::same('d@d.test', $login('discord', ['id' => '1', 'email' => 'd@d.test'])->unverifiedEmail);

        // Microsoft: mail / userPrincipalName are whatever a tenant's admin typed
        $u = $login('microsoft', ['id' => 'm1', 'mail' => 'ceo@victim.test', 'userPrincipalName' => 'x@evil.onmicrosoft.com']);
        Assert::same(null, $u->email, 'Microsoft: never verified');
        Assert::same('ceo@victim.test', $u->unverifiedEmail);

        // Custom providers: the OIDC claim, or the definition's word
        $def = ['authorizeUrl' => 'https://idp.test/a', 'tokenUrl' => 'https://idp.test/token', 'userUrl' => 'https://idp.test/me'];
        OAuth::registerProvider('idp', $def);
        Assert::same(null, $login('idp', ['sub' => '1', 'email' => 'c@i.test'])->email, 'custom: unverified by default');
        Assert::same('c@i.test', $login('idp', ['sub' => '1', 'email' => 'c@i.test', 'email_verified' => true])->email);
        OAuth::registerProvider('idp2', $def + ['emailVerified' => true]);
        Assert::same('c@i.test', $login('idp2', ['sub' => '1', 'email' => 'c@i.test'])->email, "custom: 'emailVerified' => true");
    }

    private function testStateCookieSecureClearedAndSignedWithDotEnvKey(): void
    {
        OAuth::reset();
        OAuth::configure('github', 'gh', 'gh_secret', 'https://app.test/cb');
        OAuth::configure('google', 'go', 'go_secret', 'http://localhost:8000/cb');

        Assert::contains('; Secure', OAuth::redirect('github')->headers['Set-Cookie'], 'https callback: Secure by default');
        Assert::true(!str_contains(OAuth::redirect('google')->headers['Set-Cookie'], 'Secure'), 'http callback: not Secure');
        Assert::contains('; Secure', OAuth::redirect('google', secureCookie: true)->headers['Set-Cookie']);
        Assert::true(!str_contains(OAuth::redirect('github', secureCookie: false)->headers['Set-Cookie'], 'Secure'));

        $clear = OAuth::clearStateCookie('github');
        Assert::contains(OAuth::STATE_COOKIE . '=;', $clear);
        Assert::contains('Max-Age=0', $clear);
        Assert::contains('; Secure', $clear);
        Assert::true(!str_contains(OAuth::clearStateCookie(), 'Secure'));

        // APP_KEY from .env (not in the process environment) signs the cookie
        $cookieOf = static function (): string {
            preg_match('/_lyn_oauth_state=([^;]+)/', OAuth::redirect('github')->headers['Set-Cookie'], $m);
            return rawurldecode($m[1]);
        };
        $verify = static function (string $cookie): bool {
            $m = new \ReflectionMethod(OAuth::class, 'verifyStatePayload');
            return $m->invoke(null, $cookie, 'dotenv-app-key') !== null;
        };
        Assert::true(!$verify($cookieOf()), 'without APP_KEY the client-secret fallback signs');
        $file = tempnam(sys_get_temp_dir(), 'lyn-oauth-env');
        file_put_contents($file, "APP_KEY=dotenv-app-key\n");
        try {
            Env::load($file, override: true);
            Assert::true($verify($cookieOf()), 'APP_KEY from .env signs the state cookie');
        } finally {
            @unlink($file);
            Env::reset();
        }
    }
}
