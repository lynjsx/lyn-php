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

        $this->whichNamesAreProduction();
        $this->filesThatHideTheName();
    }

    private function whichNamesAreProduction(): void
    {
        $log = sys_get_temp_dir() . '/lyn_stage_' . bin2hex(random_bytes(4)) . '.log';
        $before = ini_set('error_log', $log);
        try {
            foreach (['development', 'Dev', ' LOCAL ', 'test', 'testing'] as $name) {
                Env::reset();
                Env::set('APP_ENV', $name);
                Assert::same([false, null], [Env::isProduction(), Env::unknownStage()], $name);
            }
            foreach (['production', 'PROD', ' Production '] as $name) {
                Env::reset();
                Env::set('APP_ENV', $name);
                Assert::same([true, null], [Env::isProduction(), Env::unknownStage()], $name);
            }
            Assert::true(!is_file($log), 'known names are not worth a word');

            $odd = 'staging-' . bin2hex(random_bytes(4));
            for ($request = 0; $request < 3; $request++) {
                Env::reset();
                Env::set('APP_ENV', $odd);
                Assert::same([true, true], [Env::isProduction(), Env::isProduction()], 'a name that is not known counts as production');
            }
            Assert::same(1, substr_count((string) file_get_contents($log), "APP_ENV={$odd} counts as production. Where you develop, write local"), 'said once, not with every request');

            Env::reset();
            Env::set('APP_ENV', 'local');
            Env::set('LYN_ENV', "prod\nution\x1b[31m" . str_repeat('x', 500));
            Assert::true(Env::isProduction(), 'LYN_ENV comes first');
            Assert::matches('/^LYN_ENV=prod\?ution\?\[31mx{1,60} counts as production/', (string) Env::unknownStage());
        } finally {
            ini_set('error_log', (string) $before);
            @unlink($log);
            Env::reset();
        }
    }

    /** What an .env file looks like must never start a server in development. */
    private function filesThatHideTheName(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_env_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $was = [getenv('APP_ENV'), getenv('LYN_ENV')];
        putenv('APP_ENV');
        putenv('LYN_ENV');
        try {
            foreach ([
                'a comment behind a quoted value' => "APP_ENV=\"production\" # live\n",
                'a tab before the comment' => "APP_ENV=production\t# live\n",
                'a byte order mark and a letter in Latin-1' => "\xEF\xBB\xBFAPP_ENV=production\nNAME=caf\xE9\n",
                'line ends of an old Mac' => "A=1\rAPP_ENV=production\r",
            ] as $what => $text) {
                Env::reset();
                file_put_contents("{$dir}/env", $text);
                Env::load("{$dir}/env", override: true);
                Assert::same([true, null], [Env::isProduction(), Env::unknownStage()], $what);
            }
            $link = Os::link("{$dir}/nothing", "{$dir}/link");
            file_put_contents("{$dir}/utf16", mb_convert_encoding("APP_ENV=production\n", 'UTF-16LE', 'UTF-8'));
            foreach (['utf16' => 'UTF-16', ...($link ? ['link' => 'Could not read env file'] : []), '' => 'Could not read env file'] as $name => $says) {
                Env::reset();
                Assert::throws(static fn () => Env::load("{$dir}/{$name}"), $says);
                Assert::true(Env::isProduction(), "'{$name}' can't be read, so it may say production");
            }
            Env::reset();
            Assert::same([], Env::load("{$dir}/none"), 'no file is no mistake');
            Assert::true(!Env::isProduction(), 'and means development');
        } finally {
            foreach (['APP_ENV', 'LYN_ENV'] as $i => $name) {
                putenv($was[$i] === false ? $name : "{$name}={$was[$i]}");
            }
            foreach (['env', 'utf16', 'link'] as $name) {
                @unlink("{$dir}/{$name}");
            }
            @rmdir($dir);
            Env::reset();
        }
    }
}
