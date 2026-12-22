<?php

declare(strict_types=1);

namespace Lyn\Mail;

use InvalidArgumentException;
use Lyn\Runtime\ComponentRegistry;

/**
 * Fluent email message builder with RFC 5322 / MIME rendering, `.lyn` component HTML rendering,
 * header-injection protection, and array serialization for durable `Lyn\Queue\Queue` delivery.
 */
final class Message
{
    /** @var list<array{email: string, name: ?string}> */
    public array $to = [];

    /** @var list<array{email: string, name: ?string}> */
    public array $cc = [];

    /** @var list<array{email: string, name: ?string}> */
    public array $bcc = [];

    /** @var array{email: string, name: ?string}|null */
    public ?array $from = null;

    /** @var array{email: string, name: ?string}|null */
    public ?array $replyTo = null;

    public string $subject = '';
    public ?string $text = null;
    public ?string $html = null;

    /** @var array<string, string> */
    public array $headers = [];

    /** @var list<array{name: string, mime: string, content: string}> */
    public array $attachments = [];

    /** @var list<string>|null the header lines toMime() wrote last */
    private ?array $written = null;

    public static function make(): self
    {
        return new self();
    }

    public function from(string $email, ?string $name = null): self
    {
        $this->from = self::addr($email, $name);
        return $this;
    }

    public function replyTo(string $email, ?string $name = null): self
    {
        $this->replyTo = self::addr($email, $name);
        return $this;
    }

    public function to(string $email, ?string $name = null): self
    {
        $this->to[] = self::addr($email, $name);
        return $this;
    }

    public function cc(string $email, ?string $name = null): self
    {
        $this->cc[] = self::addr($email, $name);
        return $this;
    }

    public function bcc(string $email, ?string $name = null): self
    {
        $this->bcc[] = self::addr($email, $name);
        return $this;
    }

    public function subject(string $subject): self
    {
        $this->subject = self::cleanHeader($subject);
        return $this;
    }

    public function text(string $text): self
    {
        $this->text = $text;
        return $this;
    }

    public function html(string $html): self
    {
        $this->html = $html;
        return $this;
    }

    /**
     * Renders a registered `.lyn` component as the HTML body of this email (with auto plain-text fallback).
     *
     * @param array<string, mixed> $props
     */
    public function component(string $componentName, array $props = []): self
    {
        $rendered = ComponentRegistry::render($componentName, $props)->html;
        $this->html = $rendered;
        if ($this->text === null) {
            $plain = html_entity_decode(strip_tags(preg_replace('/<(?:br|\/p|\/div|\/tr|\/li)\b[^>]*>/i', "\n", $rendered) ?? $rendered), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $this->text = trim((string) preg_replace("/[ \t]+\n/", "\n", $plain));
        }
        return $this;
    }

    public function header(string $name, string $value): self
    {
        // A name with a colon or space would let `header('To: x@evil.com, X', ...)` write a second To line.
        if (preg_match('/^[\x21-\x39\x3B-\x7E]+$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid email header name: '{$name}'");
        }
        $this->headers[$name] = self::cleanHeader($value);
        return $this;
    }

    public function attach(string $filePath, ?string $name = null, ?string $mime = null): self
    {
        if (!is_file($filePath)) {
            throw new InvalidArgumentException("Attachment file not found: {$filePath}");
        }
        $bytes = (string) file_get_contents($filePath);
        $detected = $mime ?? 'application/octet-stream';
        if ($mime === null && function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $m = @finfo_file($fi, $filePath);
                if (is_string($m) && $m !== '') {
                    $detected = $m;
                }
            }
        }
        return $this->attachData($bytes, $name ?? basename($filePath), $detected);
    }

    public function attachData(string $bytes, string $name, string $mime = 'application/octet-stream'): self
    {
        $this->attachments[] = [
            'name' => self::cleanHeader(basename($name)),
            'mime' => self::cleanHeader($mime),
            'content' => $bytes,
        ];
        return $this;
    }

    /** @return list<string> all recipient email addresses (to + cc + bcc) */
    public function allRecipients(): array
    {
        $emails = [];
        foreach ([$this->to, $this->cc, $this->bcc] as $group) {
            foreach ($group as $a) {
                $emails[] = $a['email'];
            }
        }
        return array_values(array_unique($emails));
    }

    /**
     * Renders a full RFC 5322 + MIME message string (with message-id header).
     *
     * @return array{messageId: string, raw: string}
     */
    public function toMime(?string $host = null): array
    {
        if ($this->from === null) {
            throw new InvalidArgumentException('Email message requires a From address');
        }
        if ($this->to === [] && $this->cc === [] && $this->bcc === []) {
            throw new InvalidArgumentException('Email message requires at least one recipient');
        }
        $domain = $host ?? (explode('@', $this->from['email'])[1] ?? 'lyn.local');
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';

        $lines = [
            'Date: ' . gmdate('r'),
            'Message-ID: ' . $messageId,
            'From: ' . self::formatAddr($this->from),
        ];
        if ($this->to !== []) {
            $lines[] = 'To: ' . implode(', ', array_map(self::formatAddr(...), $this->to));
        }
        if ($this->cc !== []) {
            $lines[] = 'Cc: ' . implode(', ', array_map(self::formatAddr(...), $this->cc));
        }
        if ($this->replyTo !== null) {
            $lines[] = 'Reply-To: ' . self::formatAddr($this->replyTo);
        }
        $lines[] = 'Subject: ' . self::encodeHeader($this->subject, "\r\n ");
        $lines[] = 'MIME-Version: 1.0';
        foreach ($this->headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }

        $bodySection = $this->buildBodyMime($lines);
        $this->written = $lines;
        return [
            'messageId' => $messageId,
            'raw' => implode("\r\n", $lines) . "\r\n\r\n" . $bodySection,
        ];
    }

    /**
     * The headers besides the addresses and the subject: those that were written when the message was built for its
     * transport (Date, Message-ID, ...), or for a transport that builds none (an HTTP API) those the app set.
     *
     * @return list<array{0: string, 1: string}> name and value
     * @internal
     */
    public function otherHeaders(): array
    {
        $headers = [];
        foreach ($this->written ?? array_map(static fn (string $name, string $value): string => "{$name}: {$value}", array_map(strval(...), array_keys($this->headers)), $this->headers) as $line) {
            [$name, $value] = explode(':', $line, 2);
            if (!in_array(strtolower($name), ['from', 'to', 'cc', 'bcc', 'reply-to', 'subject'], true)) {
                $headers[] = [$name, ltrim($value)];
            }
        }
        return $headers;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'to' => $this->to,
            'cc' => $this->cc,
            'bcc' => $this->bcc,
            'from' => $this->from,
            'replyTo' => $this->replyTo,
            'subject' => $this->subject,
            'text' => $this->text,
            'html' => $this->html,
            'headers' => $this->headers,
            'attachments' => array_map(static fn (array $a): array => [
                'name' => $a['name'],
                'mime' => $a['mime'],
                'content_b64' => base64_encode($a['content']),
            ], $this->attachments),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $m = new self();
        $m->to = is_array($data['to'] ?? null) ? $data['to'] : [];
        $m->cc = is_array($data['cc'] ?? null) ? $data['cc'] : [];
        $m->bcc = is_array($data['bcc'] ?? null) ? $data['bcc'] : [];
        $m->from = is_array($data['from'] ?? null) ? $data['from'] : null;
        $m->replyTo = is_array($data['replyTo'] ?? null) ? $data['replyTo'] : null;
        $m->subject = (string) ($data['subject'] ?? '');
        $m->text = isset($data['text']) ? (string) $data['text'] : null;
        $m->html = isset($data['html']) ? (string) $data['html'] : null;
        $m->headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];
        foreach (is_array($data['attachments'] ?? null) ? $data['attachments'] : [] as $a) {
            $m->attachments[] = [
                'name' => (string) ($a['name'] ?? 'attachment.bin'),
                'mime' => (string) ($a['mime'] ?? 'application/octet-stream'),
                'content' => (string) base64_decode((string) ($a['content_b64'] ?? ''), true),
            ];
        }
        return $m;
    }

    /** @param list<string> $headers */
    private function buildBodyMime(array &$headers): string
    {
        $hasText = $this->text !== null;
        $hasHtml = $this->html !== null;
        $hasAtt = $this->attachments !== [];

        if (!$hasAtt) {
            if ($hasText && $hasHtml) {
                $alt = 'lyn_alt_' . bin2hex(random_bytes(8));
                $headers[] = "Content-Type: multipart/alternative; boundary=\"{$alt}\"";
                return "--{$alt}\r\n"
                    . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode((string) $this->text))
                    . "--{$alt}\r\n"
                    . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode((string) $this->html))
                    . "--{$alt}--\r\n";
            }
            $type = $hasHtml ? 'text/html' : 'text/plain';
            $headers[] = "Content-Type: {$type}; charset=UTF-8";
            $headers[] = 'Content-Transfer-Encoding: base64';
            return chunk_split(base64_encode((string) ($hasHtml ? $this->html : ($this->text ?? ''))));
        }

        $mixed = 'lyn_mix_' . bin2hex(random_bytes(8));
        $headers[] = "Content-Type: multipart/mixed; boundary=\"{$mixed}\"";
        $out = '';

        if ($hasText && $hasHtml) {
            $alt = 'lyn_alt_' . bin2hex(random_bytes(8));
            $out .= "--{$mixed}\r\nContent-Type: multipart/alternative; boundary=\"{$alt}\"\r\n\r\n"
                . "--{$alt}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode((string) $this->text))
                . "--{$alt}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode((string) $this->html))
                . "--{$alt}--\r\n";
        } else {
            $type = $hasHtml ? 'text/html' : 'text/plain';
            $out .= "--{$mixed}\r\nContent-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode((string) ($hasHtml ? $this->html : ($this->text ?? ''))));
        }

        foreach ($this->attachments as $att) {
            $safeName = str_replace('"', '', $att['name']);
            $out .= "--{$mixed}\r\n"
                . "Content-Type: {$att['mime']}; name=\"{$safeName}\"\r\n"
                . "Content-Disposition: attachment; filename=\"{$safeName}\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($att['content']));
        }
        return $out . "--{$mixed}--\r\n";
    }

    /** @return array{email: string, name: ?string} */
    private static function addr(string $email, ?string $name): array
    {
        $clean = self::cleanHeader(trim($email));
        if (filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("Invalid email address: '{$email}'");
        }
        // PHP's validator accepts quoted local parts such as `"a,b"@x.com`, which can carry commas and
        // angle brackets into the address list. Real mailboxes almost never need them, so refuse them.
        if (str_contains($clean, '"')) {
            throw new InvalidArgumentException("Invalid email address: '{$email}' (quoted local parts are not supported)");
        }
        return ['email' => $clean, 'name' => $name !== null && trim($name) !== '' ? self::cleanHeader(trim($name)) : null];
    }

    /**
     * Formats one address as `name <email>`, with the name written so that a mail parser always reads it
     * as a single display name. Used for MIME headers and for the address strings sent to HTTP mail APIs.
     *
     * @param array{email: string, name: ?string} $addr
     */
    public static function formatAddr(array $addr): string
    {
        $name = $addr['name'] ?? null;
        if ($name === null || $name === '') {
            return $addr['email'];
        }
        return self::displayName($name) . ' <' . $addr['email'] . '>';
    }

    private static function displayName(string $name): string
    {
        // Non-ASCII names become RFC 2047 encoded words: base64 text has no comma, quote or angle bracket.
        if (preg_match('/[^\x20-\x7E]/', $name) === 1) {
            return self::encodeWords($name, ' ');
        }
        // Words made only of RFC 5322 atom characters are safe to write as they are ("Elena Vance").
        // A name that looks like an encoded word is quoted too, so clients don't decode it into something else.
        $atom = '[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~-]+';
        if (preg_match('/^' . $atom . '(?: ' . $atom . ')*$/', $name) === 1 && !str_contains($name, '=?')) {
            return $name;
        }
        // Anything else (commas, angle brackets, quotes, dots, @) goes in a quoted string. Unquoted,
        // `Bob <attacker@evil.com>, Bob` would read as two recipients.
        return '"' . addcslashes($name, '"\\') . '"';
    }

    private static function cleanHeader(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException('Email header value cannot contain CR, LF, or NUL bytes');
        }
        return $value;
    }

    private static function encodeHeader(string $value, string $separator = ' '): string
    {
        if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
            return self::encodeWords($value, $separator);
        }
        return $value;
    }

    /**
     * RFC 2047 caps an encoded word at 75 characters, so longer text is split into several words, each
     * ending on a whole UTF-8 character. Readers join adjacent encoded words back together.
     */
    private static function encodeWords(string $value, string $separator): string
    {
        $chars = preg_match_all('/./su', $value, $m) !== false ? $m[0] : str_split($value);
        if ($chars === [] || implode('', $chars) !== $value) {
            $chars = str_split($value); // invalid UTF-8: split by byte rather than lose text
        }
        $words = [];
        $chunk = '';
        foreach ($chars as $c) {
            // 45 bytes of base64 is 60 characters, plus the 12 of `=?UTF-8?B?` and `?=`.
            if ($chunk !== '' && strlen($chunk) + strlen($c) > 45) {
                $words[] = $chunk;
                $chunk = '';
            }
            $chunk .= $c;
        }
        $words[] = $chunk;
        return implode($separator, array_map(static fn (string $w): string => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
    }
}
