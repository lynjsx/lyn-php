<?php

declare(strict_types=1);

namespace Lyn\Mail;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Zero-dependency HTTP API mail transport supporting Resend, Postmark, and Mailgun.
 */
final class HttpApiTransport implements TransportInterface
{
    /** @var ?Closure(string, array<string, string>, string): array{status: int, body: string} */
    private ?Closure $httpSender;

    /**
     * @param 'resend'|'postmark'|'mailgun' $provider
     * @param ?callable(string, array<string, string>, string): array{status: int, body: string} $httpSender
     */
    public function __construct(
        private readonly string $provider,
        private readonly string $apiKey,
        private readonly ?string $domain = null,
        private readonly ?string $endpoint = null,
        private readonly float $timeout = 10.0,
        ?callable $httpSender = null,
    ) {
        if (!in_array($provider, ['resend', 'postmark', 'mailgun'], true)) {
            throw new InvalidArgumentException("Unsupported mail HTTP provider: {$provider}");
        }
        if ($apiKey === '') {
            throw new InvalidArgumentException('Mail HTTP API key cannot be empty');
        }
        if ($provider === 'mailgun' && ($domain === null || $domain === '')) {
            throw new InvalidArgumentException('Mailgun transport requires a domain');
        }
        $this->httpSender = $httpSender !== null ? Closure::fromCallable($httpSender) : null;
    }

    /** @return 'resend'|'postmark'|'mailgun' */
    public function provider(): string
    {
        return $this->provider;
    }

    public function send(Message $message): string
    {
        if ($message->from === null) {
            throw new InvalidArgumentException('Email message requires a From address');
        }
        if ($message->allRecipients() === []) {
            throw new InvalidArgumentException('Email message requires at least one recipient');
        }

        [$url, $headers, $body] = match ($this->provider) {
            'resend' => $this->buildResend($message),
            'postmark' => $this->buildPostmark($message),
            'mailgun' => $this->buildMailgun($message),
        };

        $res = $this->post($url, $headers, $body);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException("{$this->provider} mail API failed (HTTP {$res['status']}): " . substr($res['body'], 0, 240));
        }
        $decoded = json_decode($res['body'], true);
        if (is_array($decoded)) {
            foreach (['id', 'MessageID'] as $k) {
                if (isset($decoded[$k]) && is_string($decoded[$k]) && $decoded[$k] !== '') {
                    return $decoded[$k];
                }
            }
        }
        return '<' . bin2hex(random_bytes(8)) . '@' . $this->provider . '>';
    }

    /** @return array{0: string, 1: array<string, string>, 2: string} */
    private function buildResend(Message $m): array
    {
        $payload = [
            'from' => Message::formatAddr($m->from),
            'to' => array_map(Message::formatAddr(...), $m->to),
            'subject' => $m->subject,
        ];
        if ($m->cc !== []) {
            $payload['cc'] = array_map(Message::formatAddr(...), $m->cc);
        }
        if ($m->bcc !== []) {
            $payload['bcc'] = array_map(Message::formatAddr(...), $m->bcc);
        }
        if ($m->replyTo !== null) {
            $payload['reply_to'] = Message::formatAddr($m->replyTo);
        }
        if ($m->html !== null) {
            $payload['html'] = $m->html;
        }
        if ($m->text !== null) {
            $payload['text'] = $m->text;
        }
        if ($m->attachments !== []) {
            $payload['attachments'] = array_map(static fn (array $a): array => [
                'filename' => $a['name'],
                'content' => base64_encode($a['content']),
                'content_type' => $a['mime'],
            ], $m->attachments);
        }
        if ($m->headers !== []) {
            $payload['headers'] = $m->headers;
        }
        return [
            $this->endpoint ?? 'https://api.resend.com/emails',
            [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array{0: string, 1: array<string, string>, 2: string} */
    private function buildPostmark(Message $m): array
    {
        $payload = [
            'From' => Message::formatAddr($m->from),
            'To' => implode(', ', array_map(Message::formatAddr(...), $m->to)),
            'Subject' => $m->subject,
        ];
        if ($m->cc !== []) {
            $payload['Cc'] = implode(', ', array_map(Message::formatAddr(...), $m->cc));
        }
        if ($m->bcc !== []) {
            $payload['Bcc'] = implode(', ', array_map(Message::formatAddr(...), $m->bcc));
        }
        if ($m->replyTo !== null) {
            $payload['ReplyTo'] = Message::formatAddr($m->replyTo);
        }
        if ($m->html !== null) {
            $payload['HtmlBody'] = $m->html;
        }
        if ($m->text !== null) {
            $payload['TextBody'] = $m->text;
        }
        if ($m->attachments !== []) {
            $payload['Attachments'] = array_map(static fn (array $a): array => [
                'Name' => $a['name'],
                'ContentType' => $a['mime'],
                'Content' => base64_encode($a['content']),
            ], $m->attachments);
        }
        if ($m->headers !== []) {
            $payload['Headers'] = array_map(
                static fn (string $name, string $value): array => ['Name' => $name, 'Value' => $value],
                array_keys($m->headers),
                array_values($m->headers),
            );
        }
        return [
            $this->endpoint ?? 'https://api.postmarkapp.com/email',
            [
                'X-Postmark-Server-Token' => $this->apiKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array{0: string, 1: array<string, string>, 2: string} */
    private function buildMailgun(Message $m): array
    {
        $fields = [
            'from' => Message::formatAddr($m->from),
            'to' => implode(', ', array_map(Message::formatAddr(...), $m->to)),
            'subject' => $m->subject,
        ];
        if ($m->cc !== []) {
            $fields['cc'] = implode(', ', array_map(Message::formatAddr(...), $m->cc));
        }
        if ($m->bcc !== []) {
            $fields['bcc'] = implode(', ', array_map(Message::formatAddr(...), $m->bcc));
        }
        if ($m->text !== null) {
            $fields['text'] = $m->text;
        }
        if ($m->html !== null) {
            $fields['html'] = $m->html;
        }
        // Mailgun takes any extra MIME header as an `h:Name` field, Reply-To included.
        if ($m->replyTo !== null) {
            $fields['h:Reply-To'] = Message::formatAddr($m->replyTo);
        }
        foreach ($m->headers as $name => $value) {
            $fields['h:' . $name] = $value;
        }
        $base = rtrim($this->endpoint ?? 'https://api.mailgun.net/v3', '/');
        $url = "{$base}/{$this->domain}/messages";
        $auth = 'Basic ' . base64_encode('api:' . $this->apiKey);
        if ($m->attachments === []) {
            return [
                $url,
                ['Authorization' => $auth, 'Content-Type' => 'application/x-www-form-urlencoded'],
                http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            ];
        }

        // Mailgun only accepts files as multipart/form-data `attachment` parts.
        $boundary = 'lyn_form_' . bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($m->attachments as $a) {
            // Form-data escapes quotes in file names as %22, the way browsers do.
            $file = str_replace(['"', '\\'], ['%22', '%5C'], $a['name']);
            $body .= "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"attachment\"; filename=\"{$file}\"\r\n"
                . "Content-Type: {$a['mime']}\r\n\r\n"
                . $a['content'] . "\r\n";
        }
        $body .= "--{$boundary}--\r\n";
        return [
            $url,
            ['Authorization' => $auth, 'Content-Type' => "multipart/form-data; boundary={$boundary}"],
            $body,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function post(string $url, array $headers, string $body): array
    {
        if ($this->httpSender !== null) {
            return ($this->httpSender)($url, $headers, $body);
        }
        // Certificates checked, a timeout, and no redirects (which would take these headers elsewhere)
        $ctx = \Lyn\Http\Outbound::context('POST', $headers, $body, (float) $this->timeout);
        $fp = @fopen($url, 'rb', false, $ctx);
        if (!is_resource($fp)) {
            throw new RuntimeException("Failed to connect to {$this->provider} mail endpoint");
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
}
