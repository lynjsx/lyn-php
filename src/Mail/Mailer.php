<?php

declare(strict_types=1);

namespace Lyn\Mail;

use Lyn\Config\Env;
use Lyn\Dev\ActivityStore;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency transactional email facade with SMTP, Resend/Postmark/Mailgun HTTP APIs,
 * local log delivery, `.lyn` component HTML rendering, durable `Queue` dispatch, and `Mailer::fake()`.
 */
final class Mailer
{
    public const QUEUE_HANDLER = '_lyn_mail_send';

    private static ?TransportInterface $transport = null;
    private static ?string $defaultFromEmail = null;
    private static ?string $defaultFromName = null;
    private static bool $queueRegistered = false;

    /** Whether fake() chose the transport: what a test sends isn't for Lyn Studio */
    private static bool $faked = false;

    public static function configure(
        TransportInterface $transport,
        ?string $defaultFromEmail = null,
        ?string $defaultFromName = null,
    ): void {
        self::$transport = $transport;
        self::$faked = false;
        if ($defaultFromEmail !== null && $defaultFromEmail !== '') {
            self::$defaultFromEmail = $defaultFromEmail;
            self::$defaultFromName = $defaultFromName;
        }
    }

    public static function useSmtp(
        string $host,
        int $port = 587,
        ?string $username = null,
        ?string $password = null,
        string $encryption = 'tls',
        ?string $defaultFromEmail = null,
        ?string $defaultFromName = null,
    ): SmtpTransport {
        $t = new SmtpTransport($host, $port, $username, $password, $encryption);
        self::configure($t, $defaultFromEmail, $defaultFromName);
        return $t;
    }

    public static function useResend(string $apiKey, ?string $defaultFromEmail = null, ?string $defaultFromName = null): HttpApiTransport
    {
        $t = new HttpApiTransport('resend', $apiKey);
        self::configure($t, $defaultFromEmail, $defaultFromName);
        return $t;
    }

    public static function usePostmark(string $serverToken, ?string $defaultFromEmail = null, ?string $defaultFromName = null): HttpApiTransport
    {
        $t = new HttpApiTransport('postmark', $serverToken);
        self::configure($t, $defaultFromEmail, $defaultFromName);
        return $t;
    }

    public static function useMailgun(string $apiKey, string $domain, ?string $defaultFromEmail = null, ?string $defaultFromName = null): HttpApiTransport
    {
        $t = new HttpApiTransport('mailgun', $apiKey, $domain);
        self::configure($t, $defaultFromEmail, $defaultFromName);
        return $t;
    }

    public static function useLog(?string $logFile = null, ?string $defaultFromEmail = null, ?string $defaultFromName = null): LogTransport
    {
        $t = new LogTransport($logFile);
        self::configure($t, $defaultFromEmail, $defaultFromName);
        return $t;
    }

    /** Captures all outgoing emails in memory for tests. */
    public static function fake(?string $defaultFromEmail = 'noreply@lyn.local', ?string $defaultFromName = 'Lyn'): ArrayTransport
    {
        $t = new ArrayTransport();
        self::configure($t, $defaultFromEmail, $defaultFromName);
        self::$faked = true;
        return $t;
    }

    public static function send(Message $message): string
    {
        $prepared = self::applyDefaults($message);
        // In development, a copy for Lyn Studio's Sent Mail page
        $kept = self::$faked ? null : ActivityStore::keeping();
        $at = microtime(true);
        $transport = null;
        try {
            $transport = self::$transport ?? self::fallbackTransport();
            $id = $transport->send($prepared);
        } catch (Throwable $e) {
            $kept?->addMail($prepared, self::nameOf($transport), 'failed', $at, $e->getMessage());
            throw $e;
        }
        $kept?->addMail($prepared, self::nameOf($transport), $transport instanceof LogTransport || $transport instanceof ArrayTransport ? 'logged' : 'sent', $at);
        return $id;
    }

    private static function nameOf(?TransportInterface $transport): string
    {
        return match (true) {
            $transport === null => 'none',
            $transport instanceof SmtpTransport => 'smtp',
            $transport instanceof LogTransport => 'log',
            $transport instanceof ArrayTransport => 'memory',
            $transport instanceof HttpApiTransport => $transport->provider(),
            default => \Lyn\Dev\Text::nameOf($transport),
        };
    }

    /**
     * Used when no transport was configured. In development the whole message goes to the PHP error log,
     * so a sign-up or reset link can be copied from there. A production server must not quietly write
     * reset links and other secrets to its log instead of sending them, so it fails loudly; and where
     * APP_ENV doesn't say which one this is, only the envelope (recipients, subject) is logged.
     */
    private static function fallbackTransport(): TransportInterface
    {
        $env = strtolower(trim((string) Env::get('APP_ENV', '')));
        if (Env::isProduction()) {
            throw new RuntimeException(
                'No mailer is configured, so the email was not sent. Call Mailer::useSmtp(), useResend(), usePostmark() '
                . 'or useMailgun() in app/boot.php (or Mailer::useLog() to write mail to a file on purpose).'
            );
        }
        $dev = in_array($env, ['local', 'dev', 'development', 'testing', 'test'], true);
        return new LogTransport(summaryOnly: !$dev);
    }

    /**
     * Dispatches `$message` onto Lyn's durable `Queue` so email sending never blocks HTTP responses.
     */
    public static function queue(Message $message, string $queue = 'mail', int $delay = 0, int $maxAttempts = 3): int
    {
        self::ensureQueueHandler();
        $prepared = self::applyDefaults($message);
        return Queue::dispatch(self::QUEUE_HANDLER, $prepared->toArray(), $queue, $delay, $maxAttempts);
    }

    /**
     * Registers the durable queue worker handler for `Mailer::queue()`.
     * Called automatically by `Mailer::queue()`; call in `app/boot.php` for standalone queue workers.
     */
    public static function ensureQueueHandler(): void
    {
        if (self::$queueRegistered) {
            return;
        }
        Queue::register(self::QUEUE_HANDLER, static function (array $payload, Job $job): array {
            $job->progress(30, 'Sending email');
            $msg = Message::fromArray($payload);
            $id = self::send($msg);
            $job->progress(100, 'Delivered');
            return ['messageId' => $id, 'to' => $msg->allRecipients()];
        });
        self::$queueRegistered = true;
    }

    /** @return list<Message> */
    public static function sent(): array
    {
        return self::$transport instanceof ArrayTransport ? self::$transport->messages : [];
    }

    /**
     * Asserts that at least one captured email matches `$predicate` (for use with `Mailer::fake()`).
     *
     * @param ?callable(Message): bool $predicate
     */
    public static function assertSent(?callable $predicate = null): Message
    {
        $sent = self::sent();
        if ($sent === []) {
            throw new RuntimeException('Expected an email to be sent, but none were captured.');
        }
        if ($predicate === null) {
            return $sent[0];
        }
        foreach ($sent as $msg) {
            if ($predicate($msg)) {
                return $msg;
            }
        }
        throw new RuntimeException('No sent email matched the given predicate.');
    }

    public static function reset(): void
    {
        self::$transport = null;
        self::$defaultFromEmail = null;
        self::$defaultFromName = null;
        self::$queueRegistered = false;
        self::$faked = false;
    }

    private static function applyDefaults(Message $message): Message
    {
        if ($message->from === null && self::$defaultFromEmail !== null) {
            $message->from(self::$defaultFromEmail, self::$defaultFromName);
        }
        return $message;
    }
}
