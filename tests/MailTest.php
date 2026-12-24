<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Db\Db;
use Lyn\Lyn;
use Lyn\Mail\HttpApiTransport;
use Lyn\Mail\Mailer;
use Lyn\Mail\Message;
use Lyn\Mail\SmtpTransport;
use Lyn\Queue\Queue;

final class MailTest
{
    public function run(): void
    {
        try {
            $this->testMessageAndComponentRendering();
            $this->testSmtpProtocol();
            $this->testHttpApiTransports();
            $this->testLogAndQueueDelivery();
        } finally {
            Mailer::reset();
            Queue::reset();
            Db::reset();
        }
    }

    private function testMessageAndComponentRendering(): void
    {
        $tmp = sys_get_temp_dir() . '/lyn_mail_comp_' . bin2hex(random_bytes(4)) . '.lyn';
        file_put_contents($tmp, <<<'PHP'
<?php
namespace MailDemo;
function WelcomeEmail(string $name): mixed
{
    return <div><h1>Welcome, {$name}!</h1><p>Your shift roster is ready.</p></div>;
}
PHP);
        try {
            Lyn::loadFile($tmp);

            $msg = Message::make()
                ->from('ops@shiftgrid.io', 'ShiftGrid Ops')
                ->to('elena@shiftgrid.io', 'Elena Vance')
                ->cc('lead@shiftgrid.io')
                ->bcc('audit@shiftgrid.io')
                ->replyTo('support@shiftgrid.io')
                ->subject('Roster Published — Week 51')
                ->header('X-App', 'ShiftGrid')
                ->component('MailDemo\\WelcomeEmail', ['name' => 'Elena'])
                ->attachData("a,b\n1,2\n", 'roster.csv', 'text/csv');

            Assert::contains('<h1>Welcome, Elena!</h1>', (string) $msg->html);
            Assert::contains('Welcome, Elena!', (string) $msg->text, 'auto plain-text fallback from .lyn component');
            Assert::same(['elena@shiftgrid.io', 'lead@shiftgrid.io', 'audit@shiftgrid.io'], $msg->allRecipients());

            $mime = $msg->toMime();
            Assert::contains('multipart/mixed', $mime['raw']);
            Assert::contains('multipart/alternative', $mime['raw']);
            Assert::contains('filename="roster.csv"', $mime['raw']);
            Assert::contains('X-App: ShiftGrid', $mime['raw']);
            Assert::notContains('audit@shiftgrid.io', $mime['raw'], 'BCC never leaks into MIME headers');

            // Round-trip serialization for Queue
            $restored = Message::fromArray($msg->toArray());
            Assert::same($msg->subject, $restored->subject);
            Assert::same($msg->html, $restored->html);
            Assert::same("a,b\n1,2\n", $restored->attachments[0]['content']);

            // Security checks
            Assert::throws(static fn () => Message::make()->to('not-an-email'), 'Invalid email address');
            Assert::throws(static fn () => Message::make()->subject("Bad\r\nBcc: evil@x.com"), 'cannot contain CR, LF');
        } finally {
            @unlink($tmp);
        }
    }

    private function testSmtpProtocol(): void
    {
        // Use a real bidirectional local socket pair to test full SMTP dialogue + dot-stuffing!
        [$client, $server] = Os::sockets();

        // Pre-load server responses for the full SMTP dialogue (AUTH PLAIN path)
        fwrite($server, "220 mail.test ESMTP\r\n");
        fwrite($server, "250-mail.test\r\n250 AUTH PLAIN LOGIN\r\n");
        fwrite($server, "235 Auth OK\r\n");
        fwrite($server, "250 Mail OK\r\n");
        fwrite($server, "250 Rcpt OK\r\n");
        fwrite($server, "354 End data with <CR><LF>.<CR><LF>\r\n");
        fwrite($server, "250 Queued\r\n");

        $smtp = new SmtpTransport(
            host: 'mail.test',
            port: 2525,
            username: 'user@test',
            password: 'secret',
            encryption: 'none',
            heloHost: 'lyn.test',
            streamFactory: static fn () => $client,
        );

        $msg = Message::make()
            ->from('no-reply@lyn.test')
            ->to('bob@lyn.test')
            ->subject('Hello SMTP')
            ->text("Line 1\n.Dot-stuffed line");

        $id = $smtp->send($msg);
        Assert::contains('@lyn.test>', $id);

        $transcript = Os::received($server);

        Assert::contains('EHLO lyn.test', $transcript);
        Assert::contains('AUTH PLAIN ' . base64_encode("\0user@test\0secret"), $transcript);
        Assert::contains('MAIL FROM:<no-reply@lyn.test>', $transcript);
        Assert::contains('RCPT TO:<bob@lyn.test>', $transcript);
        Assert::contains("DATA\r\n", $transcript);
        Assert::contains("QUIT\r\n", $transcript);
    }

    private function testHttpApiTransports(): void
    {
        $calls = [];
        $sender = static function (string $url, array $headers, string $body) use (&$calls): array {
            $calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
            return ['status' => 200, 'body' => '{"id":"msg_123"}'];
        };

        $msg = Message::make()
            ->from('ops@lyn.test', 'Lyn')
            ->to('alice@lyn.test')
            ->subject('API Mail')
            ->text('Plain')
            ->html('<p>HTML</p>')
            ->attachData('abc', 'note.txt', 'text/plain');

        // Resend
        $r = new HttpApiTransport('resend', 're_key', httpSender: $sender);
        Assert::same('msg_123', $r->send($msg));
        Assert::same('https://api.resend.com/emails', $calls[0]['url']);
        Assert::same('Bearer re_key', $calls[0]['headers']['Authorization']);

        // Postmark
        $p = new HttpApiTransport('postmark', 'pm_tok', httpSender: $sender);
        Assert::same('msg_123', $p->send($msg));
        Assert::same('pm_tok', $calls[1]['headers']['X-Postmark-Server-Token']);

        // Mailgun
        $mg = new HttpApiTransport('mailgun', 'mg_key', domain: 'mg.lyn.test', httpSender: $sender);
        Assert::same('msg_123', $mg->send($msg));
        Assert::same('https://api.mailgun.net/v3/mg.lyn.test/messages', $calls[2]['url']);
        Assert::contains('Basic ', $calls[2]['headers']['Authorization']);

        // Non-2xx raises error
        $failing = new HttpApiTransport('resend', 'bad', httpSender: static fn (): array => ['status' => 401, 'body' => 'Unauthorized']);
        Assert::throws(static fn () => $failing->send($msg), 'resend mail API failed (HTTP 401)');
    }

    private function testLogAndQueueDelivery(): void
    {
        $logFile = sys_get_temp_dir() . '/lyn_mail_' . bin2hex(random_bytes(4)) . '.log';
        try {
            Mailer::useLog($logFile, 'noreply@lyn.test', 'Lyn');
            Mailer::send(Message::make()->to('dev@lyn.test')->subject('Log Check')->text('Logged!'));
            Assert::contains('SUBJECT=Log Check', (string) file_get_contents($logFile));

            // Durable Queue delivery + Mailer::fake() assertion
            Db::connect('sqlite::memory:');
            Mailer::fake('noreply@lyn.test', 'Lyn');
            $jobId = Mailer::queue(Message::make()->to('queued@lyn.test')->subject('Queued Alert')->html('<b>Hi</b>'));
            Assert::true($jobId > 0);
            Assert::same(0, count(Mailer::sent()), 'not sent before queue worker runs');

            Assert::same('processed', Queue::workNext('mail'), 'queue worker processes mail job');
            $sent = Mailer::assertSent(static fn (Message $m): bool => $m->subject === 'Queued Alert');
            Assert::same(['queued@lyn.test'], $sent->allRecipients());
            Assert::same('completed', Queue::progress($jobId)['status'] ?? null);
        } finally {
            @unlink($logFile);
        }
    }
}
