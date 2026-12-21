<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Config\Config;
use Lyn\Config\Env;
use RuntimeException;

final class ConfigEnvTest
{
    public function run(): void
    {
        Env::reset();
        Config::reset();

        // 1. Hardened .env parsing: BOM, CRLF, export, quotes, escapes, inline comments, interpolation, cycles
        $raw = "\xEF\xBB\xBF"
            . "# Top comment\r\n"
            . "APP_NAME=\"Lyn \\\"Killer\\\"\"\r\n"
            . "export APP_ENV=local # inline comment\r\n"
            . "HASH_IN_QUOTE=\"color #ff00aa\"\r\n"
            . "SINGLE='literal \${APP_NAME} \\n'\r\n"
            . "MULTILINE=\"line1\nline2\"\r\n"
            . "BOOL_T=true\r\n"
            . "BOOL_F=false\r\n"
            . "NULL_VAL=null\r\n"
            . "EMPTY_VAL=\r\n"
            . "BASE_URL=https://example.com\r\n"
            . "API_URL=\${BASE_URL}/api\r\n"
            . "FALLBACK_URL=\${MISSING_VAR:-http://localhost:8080}\r\n"
            . "CYCLE_A=\${CYCLE_B}\r\n"
            . "CYCLE_B=\${CYCLE_A}\r\n"
            . "APP_KEY=super-secret-key-123\r\n"
            . "DB_PASSWORD=hunter2\r\n"
            . "INVALID KEY=ignored\r\n";

        $tmp = sys_get_temp_dir() . '/lyn_env_test_' . bin2hex(random_bytes(4)) . '.env';
        file_put_contents($tmp, $raw);
        try {
            Env::load($tmp, override: true);
            Assert::same('Lyn "Killer"', env('APP_NAME'), 'double-quoted escapes');
            Assert::same('local', env('APP_ENV'), 'export + inline comment stripped');
            Assert::same('color #ff00aa', env('HASH_IN_QUOTE'), '# inside quotes preserved');
            Assert::same('literal ${APP_NAME} \\n', env('SINGLE'), 'single quotes stay literal');
            Assert::same("line1\nline2", env('MULTILINE'), 'multiline quoted value');
            Assert::same(true, env('BOOL_T'), 'true coercion');
            Assert::same(false, env('BOOL_F'), 'false coercion');
            Assert::same(null, env('NULL_VAL'), 'null coercion');
            Assert::same('', env('EMPTY_VAL'), 'empty value');
            Assert::same('https://example.com/api', env('API_URL'), '${VAR} interpolation');
            Assert::same('http://localhost:8080', env('FALLBACK_URL'), '${VAR:-default} fallback');
            Assert::same('', env('CYCLE_A'), 'circular interpolation terminates safely');
            Assert::same('default-val', env('NON_EXISTENT_XYZ', 'default-val'), 'missing env returns default');

            // Required throws on missing
            $threw = false;
            try {
                Env::require('DEFINITELY_MISSING_KEY');
            } catch (RuntimeException) {
                $threw = true;
            }
            Assert::true($threw, 'Env::require throws on missing key');

            // Secret masking for Studio
            $masked = Env::masked();
            Assert::same('••••••••', $masked['APP_KEY'], 'APP_KEY masked');
            Assert::same('••••••••', $masked['DB_PASSWORD'], 'DB_PASSWORD masked');
            Assert::same('local', $masked['APP_ENV'], 'non-secret APP_ENV visible');

            // Studio's view hides only the middle of a secret, and keeps whole values out of short ones
            Assert::same('sk_l••••••••3f9a', Env::maskMiddle('sk_live_0123456789abcdef3f9a'), 'long value keeps 4 at each end');
            Assert::same('ab••••••••yz', Env::maskMiddle('abcdefxyz' . 'yz'), 'medium value keeps 2 at each end');
            Assert::same('••••••••', Env::maskMiddle('short'), 'short value hidden whole');
            Assert::same('éé••••••••üü', Env::maskMiddle('ééabcdefüü'), 'multibyte characters are not cut');
            $rows = array_column(Env::partlyMasked(), null, 'key');
            Assert::true($rows['APP_KEY']['masked'], 'APP_KEY marked masked');
            Assert::same('local', $rows['APP_ENV']['value'], 'APP_ENV shown as is');
            Assert::true(!($rows['APP_ENV']['masked']), 'APP_ENV not masked');
            Assert::same(Env::get('APP_KEY'), Env::loaded('APP_KEY'), 'loaded() gives the full value');
            Assert::same(null, Env::loaded('PATH'), 'loaded() ignores the process environment');
        } finally {
            @unlink($tmp);
            Env::reset();
        }

        // 2. Config dot-notation & directory loading
        Config::set('app.name', 'Lyn');
        Config::set('app.debug', true);
        Assert::same('Lyn', config('app.name'), 'config dot-notation get');
        Assert::same(true, config('app.debug'), 'config boolean');
        Assert::same('fallback', config('app.missing', 'fallback'), 'config default');
        Assert::true(Config::has('app.name'), 'Config::has true');
        Assert::same(false, Config::has('app.nope'), 'Config::has false');

        $cfgDir = sys_get_temp_dir() . '/lyn_cfg_' . bin2hex(random_bytes(4));
        mkdir($cfgDir, 0775, true);
        file_put_contents($cfgDir . '/db.php', "<?php return ['driver' => 'sqlite', 'timeout' => 5];");
        try {
            Config::load($cfgDir);
            Assert::same('sqlite', config('db.driver'), 'Config::load directory');
            Assert::same(5, config('db.timeout'), 'Config::load int');
        } finally {
            @unlink($cfgDir . '/db.php');
            @rmdir($cfgDir);
            Config::reset();
        }
    }
}
