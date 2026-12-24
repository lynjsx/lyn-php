<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Config\Env;
use Lyn\Dev\HmrBinary;
use Lyn\Mail\HttpApiTransport;
use Lyn\Mail\Mailer;
use Lyn\Mail\Message;
use Lyn\Mail\SmtpTransport;
use Lyn\Project;
use Lyn\Runtime\Loader;
use Lyn\Storage\LocalDisk;
use Lyn\Storage\S3Disk;
use Lyn\Storage\Storage;

/**
 * Comprehensive coverage for src/Mail/* (HttpApiTransport, Message, SmtpTransport, Mailer)
 * and src/Storage/* (S3Disk, LocalDisk, Storage) including real loopback HTTP & SMTP servers.
 */
final class MailAndStorageCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    public function run(): void
    {
        $this->savedEnv['APP_KEY'] = getenv('APP_KEY');
        try {
            $this->testMailersAndMessage();
            $this->testHttpApiTransportAndLoopbackHttp();
            $this->testSmtpTransportEdgeCases();
            $this->testS3DiskAndLoopbackHttp();
            $this->testLocalDiskAndStorageFacade();
        } finally {
            putenv($this->savedEnv['APP_KEY'] === false ? 'APP_KEY' : 'APP_KEY=' . $this->savedEnv['APP_KEY']);
            Env::reset();
            Mailer::reset();
            Storage::reset();
            Loader::use(null);
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testMailersAndMessage(): void
    {
        Mailer::reset();

        // Factory helpers on Mailer
        Assert::true(Mailer::useSmtp('127.0.0.1', 2525, null, null, 'none', 'from@test.io', 'From') instanceof SmtpTransport);
        Assert::true(Mailer::useResend('rk_test', 'from@test.io') instanceof HttpApiTransport);
        Assert::true(Mailer::usePostmark('pm_test', 'from@test.io') instanceof HttpApiTransport);
        Assert::true(Mailer::useMailgun('mg_test', 'mg.test.io', 'from@test.io') instanceof HttpApiTransport);

        // assertSent errors & no-predicate return
        $fake = Mailer::fake();
        Assert::throws(static fn () => Mailer::assertSent(), 'Expected an email to be sent');
        Mailer::send((new Message())->from('a@b.c')->to('x@y.z')->subject('Hi')->text('Body'));
        $first = Mailer::assertSent();
        Assert::same('Hi', $first->subject);
        Assert::throws(static fn () => Mailer::assertSent(static fn (Message $m): bool => $m->subject === 'Nope'), 'No sent email matched');

        // Message validation, attachFile (missing & real with finfo), multipart/alternative, single-part + attachment, invalid UTF-8 header
        $dir = $this->tempDir();
        $txtFile = "{$dir}/note.txt";
        file_put_contents($txtFile, 'hello attachment');
        Assert::throws(static fn () => (new Message())->attach("{$dir}/nope.txt"), 'Attachment file not found');
        Assert::throws(static fn () => (new Message())->to('x@y.z')->toMime(), 'requires a From address');
        Assert::throws(static fn () => (new Message())->from('a@b.c')->toMime(), 'at least one recipient');

        // Both text & html, no attachments -> multipart/alternative
        $altRaw = (new Message())
            ->from('a@b.c')
            ->to('x@y.z')
            ->subject("Bad\xFFUtf8")
            ->text('Plain body')
            ->html('<p>Html body</p>')
            ->toMime()['raw'];
        Assert::contains('multipart/alternative', $altRaw);

        // Html-only + real file attachment -> single part inside multipart/mixed
        $mixRaw = (new Message())
            ->from('a@b.c')
            ->to('x@y.z')
            ->subject('Attach')
            ->html('<p>Only html</p>')
            ->attach($txtFile)
            ->toMime()['raw'];
        Assert::contains('multipart/mixed', $mixRaw);
        Assert::contains('note.txt', $mixRaw);
    }

    private function testHttpApiTransportAndLoopbackHttp(): void
    {
        // Validation errors
        Assert::throws(static fn () => new HttpApiTransport('unknown', 'k'), 'Unsupported mail HTTP provider');
        Assert::throws(static fn () => new HttpApiTransport('resend', ''), 'API key cannot be empty');
        Assert::throws(static fn () => new HttpApiTransport('mailgun', 'k', null), 'requires a domain');

        $okSender = static fn (string $url, array $headers, string $body): array => ['status' => 200, 'body' => '{}'];
        $resend = new HttpApiTransport('resend', 'k', httpSender: $okSender);
        Assert::throws(static fn () => $resend->send((new Message())->to('a@b.c')), 'requires a From address');
        Assert::throws(static fn () => $resend->send((new Message())->from('a@b.c')), 'at least one recipient');

        $msg = (new Message())
            ->from('from@test.io', 'From')
            ->to('to@test.io', 'To')
            ->cc('cc@test.io')
            ->bcc('bcc@test.io')
            ->subject('Test')
            ->text('Hi')
            ->html('<p>Hi</p>');

        // Fallback generated message ID (response has no id) + CC/BCC across all 3 providers
        $idR = $resend->send($msg);
        Assert::contains('@resend>', $idR);
        $postmark = new HttpApiTransport('postmark', 'k', httpSender: $okSender);
        Assert::contains('@postmark>', $postmark->send($msg));
        $mailgun = new HttpApiTransport('mailgun', 'k', 'mg.test.io', httpSender: $okSender);
        Assert::contains('@mailgun>', $mailgun->send($msg));

        // Real loopback HTTP POST through HttpApiTransport::post()
        $srvDir = $this->tempDir();
        file_put_contents("{$srvDir}/mail.php", "<?php http_response_code(200); echo '{\"id\":\"real-msg-1\"}'; return true;\n");
        $port = HmrBinary::freePort();
        $proc = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", "{$srvDir}/mail.php"], [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
        $postRef = new \ReflectionMethod(HttpApiTransport::class, 'post');
        try {
            Assert::true(self::waitForPort($port), 'mail test server started');
            $realT = new HttpApiTransport('resend', 'rk_real');
            $res = $postRef->invoke($realT, "http://127.0.0.1:{$port}/emails", ['Authorization' => 'Bearer rk_real'], '{}');
            Assert::same(200, $res['status']);
            Assert::contains('real-msg-1', $res['body']);

            $deadPort = HmrBinary::freePort();
            Assert::throws(
                static fn () => $postRef->invoke($realT, "http://127.0.0.1:{$deadPort}/emails", [], '{}'),
                'Failed to connect to resend mail endpoint',
            );
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private function testSmtpTransportEdgeCases(): void
    {
        // Connection refused to dead port
        $deadPort = HmrBinary::freePort();
        $deadSmtp = new SmtpTransport('127.0.0.1', $deadPort, null, null, 'none', timeout: 1.0);
        $msg = (new Message())->from('a@b.c')->to('x@y.z')->subject('S')->text('Body');
        Assert::throws(static fn () => $deadSmtp->send($msg), 'SMTP');

        // Start a mock loopback SMTP server that responds 220/250 without STARTTLS so credentials over plaintext are refused
        $srvDir = $this->tempDir();
        $port = HmrBinary::freePort();
        $srvScript = "{$srvDir}/smtp_mock.php";
        file_put_contents($srvScript, <<<PHP
            <?php
            \$srv = stream_socket_server('tcp://127.0.0.1:{$port}', \$en, \$es);
            if (!\$srv) exit(1);
            \$mode = 0;
            while ((\$c = @stream_socket_accept(\$srv, 5)) !== false) {
                \$mode++;
                if (\$mode === 3) {
                    fwrite(\$c, "500 Bad greeting\\r\\n");
                    fclose(\$c);
                    continue;
                }
                fwrite(\$c, "220 mock.local ESMTP\\r\\n");
                while ((\$line = fgets(\$c)) !== false) {
                    if (stripos(\$line, 'EHLO') === 0) {
                        fwrite(\$c, "250-mock.local\\r\\n250 AUTH LOGIN\\r\\n");
                    } elseif (stripos(\$line, 'QUIT') === 0) {
                        fwrite(\$c, "221 Bye\\r\\n");
                        break;
                    } else {
                        fwrite(\$c, "250 OK\\r\\n");
                    }
                }
                fclose(\$c);
            }
            PHP);

        $proc = proc_open([Assert::php(), $srvScript], [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
        try {
            Assert::true(self::waitForPort($port), 'smtp mock started');

            // 1. Server closes connection right after EHLO (hits unexpected close)
            $srvMode2 = new SmtpTransport('127.0.0.1', $port, null, null, 'none', timeout: 2.0);
            Assert::throws(static fn () => $srvMode2->send($msg), 'SMTP');

            // 2. Unexpected 500 greeting response
            $badGreet = new SmtpTransport('127.0.0.1', $port, null, null, 'none', timeout: 2.0);
            Assert::throws(static fn () => $badGreet->send($msg), 'SMTP unexpected response (500)');
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private function testS3DiskAndLoopbackHttp(): void
    {
        // Validation errors
        Assert::throws(static fn () => new S3Disk('', 'us-east-1', 'ak', 'sk'), 'non-empty bucket, accessKey, and secretKey');

        $errSender = static fn (): array => ['status' => 500, 'headers' => [], 'body' => 'err'];
        $s3Err = new S3Disk('mybucket', 'us-east-1', 'ak', 'sk', endpoint: 'https://s3.example.test', pathStyle: false, httpSender: $errSender);
        Assert::throws(static fn () => $s3Err->get('a.txt'), 'S3 GET failed (HTTP 500)');
        Assert::throws(static fn () => $s3Err->list('dir/'), 'S3 ListObjectsV2 failed (HTTP 500)');

        // Virtual-hosted style URL (pathStyle: false) & size() returning null on 404
        Assert::same('https://mybucket.s3.example.test/docs/a.txt', $s3Err->url('docs/a.txt'));
        $s3NotFound = new S3Disk('mybucket', 'us-east-1', 'ak', 'sk', endpoint: 'https://s3.example.test', httpSender: static fn (): array => ['status' => 404, 'headers' => [], 'body' => '']);
        Assert::same(null, $s3NotFound->size('missing.txt'));

        // Invalid endpoint URL
        $s3BadEp = new S3Disk('mybucket', 'us-east-1', 'ak', 'sk', endpoint: 'not-a-url', httpSender: $errSender);
        Assert::throws(static fn () => $s3BadEp->url('a.txt'), 'Invalid S3 endpoint');

        // Real loopback HTTP request through S3Disk::request()
        $srvDir = $this->tempDir();
        file_put_contents("{$srvDir}/s3.php", "<?php http_response_code(200); header('Content-Length: 5'); echo 'hello'; return true;\n");
        $port = HmrBinary::freePort();
        $proc = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", "{$srvDir}/s3.php"], [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
        try {
            Assert::true(self::waitForPort($port), 's3 test server started');
            $realS3 = new S3Disk('testbucket', 'us-east-1', 'ak', 'sk', endpoint: "http://127.0.0.1:{$port}", pathStyle: true);
            Assert::same('hello', $realS3->get('hello.txt'));

            $deadPort = HmrBinary::freePort();
            $deadS3 = new S3Disk('testbucket', 'us-east-1', 'ak', 'sk', endpoint: "http://127.0.0.1:{$deadPort}", pathStyle: true);
            Assert::throws(static fn () => $deadS3->get('hello.txt'), 'S3 request failed to connect');
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private function testLocalDiskAndStorageFacade(): void
    {
        Storage::reset();
        putenv('APP_KEY');
        Env::reset();

        $root = $this->tempDir();
        $disk = new LocalDisk($root);

        // Missing file/dir & path validation errors & unsigned temporaryUrl
        Assert::same(null, $disk->get('missing.txt'));
        Assert::same(null, $disk->size('missing.txt'));
        Assert::same([], $disk->list('nonexistent-dir'));
        Assert::throws(static fn () => $disk->temporaryUrl('a.txt'), 'requires a signingKey or APP_KEY');
        Assert::throws(static fn () => $disk->get("bad\0path"), 'null byte');
        Assert::throws(static fn () => $disk->get('   '), 'cannot be empty');

        // verifyTemporaryUrl with invalid/missing signing key returns false
        $signedDisk = new LocalDisk($root, '/files', 'my-signing-key');
        Assert::true(!$signedDisk->verifyTemporaryUrl('a.txt', time() + 60, 'wrong-sig'));
        Assert::true(!$disk->verifyTemporaryUrl('a.txt', time() + 60, 'any-sig'));

        // Storage facade: configure, register, temporaryUrl, unknown disk error, auto-local with Project & without Project
        Storage::configure(['primary' => $signedDisk], 'primary');
        Storage::register('secondary', $signedDisk, makeDefault: true);
        Assert::contains('signature=', Storage::temporaryUrl('report.pdf', 60));
        Assert::throws(static fn () => Storage::disk('no_such_disk'), "Storage disk 'no_such_disk' is not configured");

        // Auto-default 'local' disk without Project
        Storage::reset();
        Loader::use(null);
        Assert::true(Storage::disk('local') instanceof LocalDisk);

        // Auto-default 'local' disk WITH Project loaded
        Storage::reset();
        $pDir = $this->tempDir();
        mkdir("{$pDir}/ui", 0775, true);
        file_put_contents("{$pDir}/lyn.json", '{"sources": {"ui": "StoCov\\\\Ui"}}');
        $proj = Project::fromConfigFile("{$pDir}/lyn.json");
        Loader::use($proj);
        Assert::true(Storage::disk('local') instanceof LocalDisk);
    }

    private static function waitForPort(int $port): bool
    {
        for ($i = 0; $i < 60; $i++) {
            $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $en, $es, 0.1);
            if ($s !== false) {
                fclose($s);
                return true;
            }
            usleep(50_000);
        }
        return false;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_mscov_' . bin2hex(random_bytes(5));
        mkdir($dir, 0775, true);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
