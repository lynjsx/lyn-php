<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Config\Env;
use Lyn\Mail\HttpApiTransport;
use Lyn\Mail\Mailer;
use Lyn\Mail\Message;
use Lyn\Mail\SmtpTransport;
use Lyn\Storage\S3Disk;
use ReflectionProperty;

/**
 * Regression tests for feedback #3 items 8 (STARTTLS downgrade), 17 (display-name injection) and the mail and
 * S3 parts of 26 (log fallback, HTTP API headers/attachments/Reply-To, S3 list paging, `..` in S3 keys).
 */
final class Feedback3MailStorageTest
{
    public function run(): void
    {
        try {
            $this->testStarttlsIsRequiredWithTls();
            $this->testAuthOnlyOverEncryptionOrExplicitNone();
            $this->testDisplayNamesCannotAddRecipients();
            $this->testHttpApisCarryHeadersReplyToAndAttachments();
            $this->testNoMailerFallback();
            $this->testS3ListFollowsContinuationTokens();
            $this->testS3KeysRejectDotDot();
        } finally {
            Mailer::reset();
        }
    }

    /**
     * A fake SMTP server: the replies are written up front, then the client talks to the other end of the pair.
     *
     * @return array{0: resource, 1: resource}
     */
    private function smtpPair(string $replies, bool $closeAfter = false): array
    {
        [$client, $server] = Os::sockets();
        stream_set_timeout($client, 3);
        fwrite($server, $replies);
        if ($closeAfter) {
            // The server stops talking, so a TLS handshake reads end-of-file and fails rather than hanging.
            stream_socket_shutdown($server, STREAM_SHUT_WR);
        }
        return [$client, $server];
    }

    /** @param resource $server */
    private function transcript($server): string
    {
        return Os::received($server);
    }

    private function smtp($client, string $encryption): SmtpTransport
    {
        return new SmtpTransport(
            host: 'mail.test',
            port: 587,
            username: 'user',
            password: 's3cret',
            encryption: $encryption,
            heloHost: 'lyn.test',
            streamFactory: static fn () => $client,
        );
    }

    private function message(): Message
    {
        return Message::make()->from('no-reply@lyn.test')->to('bob@lyn.test')->subject('Reset')->text('https://app.test/reset/abc');
    }

    private function testStarttlsIsRequiredWithTls(): void
    {
        // The confirmed exploit: a man in the middle strips STARTTLS from EHLO and the client sent AUTH PLAIN in clear.
        [$client, $server] = $this->smtpPair("220 mail.test ESMTP\r\n250-mail.test\r\n250 AUTH PLAIN LOGIN\r\n235 OK\r\n250 OK\r\n250 OK\r\n354 Go\r\n250 Queued\r\n");
        Assert::throws(fn () => $this->smtp($client, 'tls')->send($this->message()), 'does not offer STARTTLS');
        $t = $this->transcript($server);
        Assert::notContains('AUTH', $t, 'no credentials after a stripped STARTTLS');
        Assert::notContains('MAIL FROM', $t, 'no message after a stripped STARTTLS');

        // The word STARTTLS in the greeting line (the server's host name) is not the extension.
        [$client, $server] = $this->smtpPair("220 mail.test ESMTP\r\n250-starttls.mail.test\r\n250 AUTH PLAIN\r\n235 OK\r\n");
        Assert::throws(fn () => $this->smtp($client, 'tls')->send($this->message()), 'does not offer STARTTLS');
        Assert::notContains('AUTH', $this->transcript($server));

        // Replies pipelined after the 220 to STARTTLS were sent in plaintext; they must not be read as TLS replies.
        [$client, $server] = $this->smtpPair("220 mail.test ESMTP\r\n250-mail.test\r\n250 STARTTLS\r\n220 Go ahead\r\n250-mail.test\r\n250 AUTH PLAIN\r\n235 OK\r\n");
        Assert::throws(fn () => $this->smtp($client, 'tls')->send($this->message()), 'unexpected data after the STARTTLS reply');
        Assert::notContains('AUTH', $this->transcript($server));

        // STARTTLS offered but the handshake fails: stop, don't fall back to plaintext.
        [$client, $server] = $this->smtpPair("220 mail.test ESMTP\r\n250-mail.test\r\n250 STARTTLS\r\n220 Go ahead\r\n", closeAfter: true);
        Assert::throws(fn () => $this->smtp($client, 'tls')->send($this->message()), 'STARTTLS negotiation failed');
        $t = $this->transcript($server);
        Assert::contains("STARTTLS\r\n", $t);
        Assert::notContains('AUTH', $t);

        // A misspelt mode used to mean plaintext; now it is a configuration error.
        Assert::throws(static fn () => new SmtpTransport(encryption: 'starttls'), "must be 'tls', 'ssl' or 'none'");
    }

    private function testAuthOnlyOverEncryptionOrExplicitNone(): void
    {
        $replies = "220 mail.test ESMTP\r\n250-mail.test\r\n250 AUTH=PLAIN LOGIN\r\n235 OK\r\n250 OK\r\n250 OK\r\n354 Go\r\n250 Queued\r\n";

        // 'none' is an explicit opt-in to plaintext (a local Mailpit), so AUTH goes ahead.
        [$client, $server] = $this->smtpPair($replies);
        $this->smtp($client, 'none')->send($this->message());
        Assert::contains('AUTH PLAIN ' . base64_encode("\0user\0s3cret"), $this->transcript($server), "AUTH=PLAIN form is understood");

        // 'ssl' sockets are encrypted from the start.
        [$client, $server] = $this->smtpPair($replies);
        $this->smtp($client, 'ssl')->send($this->message());
        Assert::contains('AUTH PLAIN', $this->transcript($server));

        // Without PLAIN on offer, LOGIN is used; "PLAIN" elsewhere in the reply doesn't count.
        [$client, $server] = $this->smtpPair("220 mail.test ESMTP\r\n250-plain.mail.test\r\n250 AUTH LOGIN\r\n334 VXNlcm5hbWU6\r\n334 UGFzc3dvcmQ6\r\n235 OK\r\n250 OK\r\n250 OK\r\n354 Go\r\n250 Queued\r\n");
        $this->smtp($client, 'none')->send($this->message());
        $t = $this->transcript($server);
        Assert::contains("AUTH LOGIN\r\n", $t);
        Assert::notContains('AUTH PLAIN', $t);
    }

    private function testDisplayNamesCannotAddRecipients(): void
    {
        // The confirmed exploit: a user-chosen name that closes the address and starts another.
        $msg = Message::make()
            ->from('ops@site.com', 'Site, Inc.')
            ->to('victim@site.com', 'Bob <attacker@evil.com>, Bob')
            ->replyTo('help@site.com', 'Al "The Pal" \\ Smith')
            ->subject('Reset your password')
            ->text('link');
        $raw = $msg->toMime()['raw'];
        Assert::contains("\r\nTo: \"Bob <attacker@evil.com>, Bob\" <victim@site.com>\r\n", $raw);
        Assert::contains("\r\nFrom: \"Site, Inc.\" <ops@site.com>\r\n", $raw);
        Assert::contains("\r\nReply-To: \"Al \\\"The Pal\\\" \\\\ Smith\" <help@site.com>\r\n", $raw);

        // Plain names stay readable.
        Assert::same('Elena Vance <elena@site.com>', Message::formatAddr(['email' => 'elena@site.com', 'name' => 'Elena Vance']));
        Assert::same("O'Brien-Smith <o@site.com>", Message::formatAddr(['email' => 'o@site.com', 'name' => "O'Brien-Smith"]));
        // Text that looks like an encoded word is quoted, so a client doesn't decode it into another name.
        Assert::same('"=?UTF-8?B?QWRtaW4=?=" <x@site.com>', Message::formatAddr(['email' => 'x@site.com', 'name' => '=?UTF-8?B?QWRtaW4=?=']));

        // Non-ASCII names are encoded words: no comma, quote or angle bracket survives into the header.
        $encoded = Message::formatAddr(['email' => 'victim@site.com', 'name' => 'Zoë <attacker@evil.com>, Zoë']);
        Assert::matches('/^=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=(?: =\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=)* <victim@site.com>$/', $encoded);

        // Long names are split into encoded words of at most 75 characters that decode back to the name.
        $long = str_repeat('Élodie-Ægir ', 12);
        $name = trim($long);
        $words = explode(' ', substr(Message::formatAddr(['email' => 'e@site.com', 'name' => $name]), 0, -strlen(' <e@site.com>')));
        $decoded = '';
        foreach ($words as $w) {
            Assert::true(strlen($w) <= 75, "encoded word too long: {$w}");
            Assert::matches('/^=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=$/', $w);
            $decoded .= base64_decode(substr($w, 10, -2), true);
        }
        Assert::same($name, $decoded);
        Assert::true(preg_match('//u', $decoded) === 1, 'each word ends on a whole character');

        // The HTTP APIs get the same well-formed addresses.
        $bodies = [];
        $sender = static function (string $url, array $headers, string $body) use (&$bodies): array {
            $bodies[] = $body;
            return ['status' => 200, 'body' => '{"id":"m1"}'];
        };
        (new HttpApiTransport('postmark', 'tok', httpSender: $sender))->send($msg);
        $pm = json_decode($bodies[0], true);
        Assert::same('"Bob <attacker@evil.com>, Bob" <victim@site.com>', $pm['To']);
        Assert::same('"Site, Inc." <ops@site.com>', $pm['From']);
        (new HttpApiTransport('resend', 'key', httpSender: $sender))->send($msg);
        Assert::same(['"Bob <attacker@evil.com>, Bob" <victim@site.com>'], json_decode($bodies[1], true)['to']);
        (new HttpApiTransport('mailgun', 'key', domain: 'mg.site.com', httpSender: $sender))->send($msg);
        parse_str($bodies[2], $mg);
        Assert::same('"Bob <attacker@evil.com>, Bob" <victim@site.com>', $mg['to']);

        // Quoted local parts can smuggle commas and angle brackets past PHP's email validator.
        Assert::throws(static fn () => Message::make()->to('"a,b"@site.com'), 'quoted local parts');
        // A header name with a colon would write a second header line.
        Assert::throws(static fn () => Message::make()->header('To: attacker@evil.com, X', 'y'), 'Invalid email header name');
    }

    private function testHttpApisCarryHeadersReplyToAndAttachments(): void
    {
        $calls = [];
        $sender = static function (string $url, array $headers, string $body) use (&$calls): array {
            $calls[] = ['headers' => $headers, 'body' => $body];
            return ['status' => 200, 'body' => '{"id":"m1"}'];
        };
        $msg = Message::make()
            ->from('ops@lyn.test', 'Lyn')
            ->to('alice@lyn.test')
            ->replyTo('help@lyn.test', 'Help Desk')
            ->subject('Invoice')
            ->text('See attached')
            ->header('X-Ref', 'inv-42')
            ->attachData("%PDF-1.4 bytes\r\n--x", 'invoice "May".pdf', 'application/pdf');

        (new HttpApiTransport('resend', 'key', httpSender: $sender))->send($msg);
        $resend = json_decode($calls[0]['body'], true);
        Assert::same(['X-Ref' => 'inv-42'], $resend['headers']);
        Assert::same('application/pdf', $resend['attachments'][0]['content_type']);
        Assert::same('Help Desk <help@lyn.test>', $resend['reply_to']);

        (new HttpApiTransport('postmark', 'tok', httpSender: $sender))->send($msg);
        $pm = json_decode($calls[1]['body'], true);
        Assert::same([['Name' => 'X-Ref', 'Value' => 'inv-42']], $pm['Headers']);

        // Mailgun: Reply-To and custom headers as h: fields, attachments as multipart file parts.
        (new HttpApiTransport('mailgun', 'key', domain: 'mg.lyn.test', httpSender: $sender))->send($msg);
        $ct = $calls[2]['headers']['Content-Type'];
        Assert::matches('/^multipart\/form-data; boundary=lyn_form_[0-9a-f]{24}$/', $ct);
        $boundary = substr($ct, strlen('multipart/form-data; boundary='));
        $body = $calls[2]['body'];
        Assert::contains("name=\"h:Reply-To\"\r\n\r\nHelp Desk <help@lyn.test>\r\n", $body);
        Assert::contains("name=\"h:X-Ref\"\r\n\r\ninv-42\r\n", $body);
        Assert::contains("name=\"to\"\r\n\r\nalice@lyn.test\r\n", $body);
        Assert::contains("name=\"attachment\"; filename=\"invoice %22May%22.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.4 bytes\r\n--x\r\n--{$boundary}", $body);
        Assert::true(str_ends_with($body, "--{$boundary}--\r\n"));

        // Without attachments Mailgun still gets a plain form, now with Reply-To.
        $plain = Message::make()->from('ops@lyn.test')->to('a@lyn.test')->replyTo('r@lyn.test')->subject('s')->text('t')->header('X-Ref', '1');
        (new HttpApiTransport('mailgun', 'key', domain: 'mg.lyn.test', httpSender: $sender))->send($plain);
        Assert::same('application/x-www-form-urlencoded', $calls[3]['headers']['Content-Type']);
        parse_str($calls[3]['body'], $fields);
        Assert::same('r@lyn.test', $fields['h:Reply-To'] ?? null);
        Assert::same('1', $fields['h:X-Ref'] ?? null);
    }

    private function testNoMailerFallback(): void
    {
        $prop = new ReflectionProperty(Env::class, 'values');
        $savedEnv = $prop->getValue();
        $savedLog = ini_get('error_log');
        $log = sys_get_temp_dir() . '/lyn_f3_mail_' . bin2hex(random_bytes(4)) . '.log';
        ini_set('error_log', $log);
        $msg = fn (): Message => Message::make()->from('no-reply@lyn.test')->to('user@lyn.test')->subject('Reset your password')->text('https://app.test/reset/SECRET-TOKEN');
        try {
            Mailer::reset();

            // Production: never write the reset link to the log instead of sending it.
            $prop->setValue(null, ['APP_ENV' => 'production'] + $savedEnv);
            Assert::throws(fn () => Mailer::send($msg()), 'No mailer is configured');
            Assert::same('', is_file($log) ? (string) file_get_contents($log) : '');

            // Development keeps the whole message in the log, so the link can be clicked from there.
            $prop->setValue(null, ['APP_ENV' => 'local'] + $savedEnv);
            Mailer::send($msg());
            $dev = (string) file_get_contents($log);
            Assert::contains('SUBJECT=Reset your password', $dev);
            Assert::contains(base64_encode('https://app.test/reset/SECRET-TOKEN'), $dev);
            file_put_contents($log, '');

            // APP_ENV missing or something else (staging): log who and what, not the body.
            $prop->setValue(null, ['APP_ENV' => ''] + $savedEnv);
            Mailer::send($msg());
            $other = (string) file_get_contents($log);
            Assert::contains('TO=user@lyn.test SUBJECT=Reset your password', $other);
            Assert::notContains(base64_encode('https://app.test/reset/SECRET-TOKEN'), $other);
            Assert::notContains('SECRET-TOKEN', $other);
        } finally {
            $prop->setValue(null, $savedEnv);
            ini_set('error_log', $savedLog === false ? '' : $savedLog);
            @unlink($log);
        }
    }

    private function s3(callable $sender): S3Disk
    {
        return new S3Disk(
            bucket: 'b',
            region: 'auto',
            accessKey: 'AK',
            secretKey: 'SK',
            endpoint: 'https://r2.example.com',
            publicUrl: 'https://cdn.example.com',
            httpSender: $sender,
        );
    }

    private function testS3ListFollowsContinuationTokens(): void
    {
        $all = [];
        for ($i = 0; $i < 2500; $i++) {
            $all[] = sprintf('logs/%05d.txt', $i);
        }
        $urls = [];
        $s3 = $this->s3(static function (string $method, string $url) use ($all, &$urls): array {
            $urls[] = $url;
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $start = isset($q['continuation-token']) ? (int) substr((string) $q['continuation-token'], 4) : 0;
            $page = array_slice($all, $start, 1000);
            $more = $start + 1000 < count($all);
            $xml = '<ListBucketResult><IsTruncated>' . ($more ? 'true' : 'false') . '</IsTruncated>';
            foreach ($page as $k) {
                $xml .= "<Contents><Key>{$k}</Key></Contents>";
            }
            if ($more) {
                // Real tokens are opaque and may hold characters such as / that must be encoded in the query.
                $xml .= '<NextContinuationToken>tok/' . ($start + 1000) . '</NextContinuationToken>';
            }
            return ['status' => 200, 'headers' => [], 'body' => $xml . '</ListBucketResult>'];
        });
        $keys = $s3->list('logs');
        Assert::same(2500, count($keys), 'every page is read, not just the first 1,000 keys');
        Assert::same($all, $keys);
        Assert::same(3, count($urls));
        Assert::contains('continuation-token=tok%2F2000', $urls[2]);

        $broken = $this->s3(static fn (): array => ['status' => 200, 'headers' => [], 'body' => '<ListBucketResult><IsTruncated>true</IsTruncated><Contents><Key>a</Key></Contents></ListBucketResult>']);
        Assert::throws(static fn () => $broken->list(), 'no continuation token');

        $looping = $this->s3(static fn (): array => ['status' => 200, 'headers' => [], 'body' => '<ListBucketResult><IsTruncated>true</IsTruncated><NextContinuationToken>same</NextContinuationToken></ListBucketResult>']);
        Assert::throws(static fn () => $looping->list(), 'repeated a continuation token');
    }

    private function testS3KeysRejectDotDot(): void
    {
        $requests = [];
        $s3 = $this->s3(static function (string $method, string $url) use (&$requests): array {
            $requests[] = $url;
            return ['status' => 200, 'headers' => [], 'body' => ''];
        });
        // Browsers collapse `..` in a URL, so this public link would point at private/secret.txt.
        Assert::throws(static fn () => $s3->url('avatars/../private/secret.txt'), 'path traversal');
        Assert::throws(static fn () => $s3->temporaryUrl('../other-prefix/x', 60), 'path traversal');
        Assert::throws(static fn () => $s3->put('a/..\\..\\b', 'x'), 'path traversal');
        Assert::throws(static fn () => $s3->get("a\0b"), 'null byte');
        Assert::throws(static fn () => $s3->url('/./'), 'cannot be empty');
        Assert::same([], $requests, 'nothing is sent for a refused key');

        // Empty and `.` segments are dropped, the same as LocalDisk does.
        Assert::same('https://cdn.example.com/docs/x/y.txt', $s3->url('/docs/./x//y.txt'));
        Assert::true($s3->put('docs\\a.txt', 'x'));
        Assert::same('https://r2.example.com/b/docs/a.txt', $requests[0]);
        // Dots inside a name are fine.
        Assert::same('https://cdn.example.com/v1..2/file..txt', $s3->url('v1..2/file..txt'));
    }
}
