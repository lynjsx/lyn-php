<?php

declare(strict_types=1);

namespace Lyn\Lsp;

use JsonException;
use Throwable;

/**
 * Standard Language Server Protocol (LSP 3.17) server over JSON-RPC 2.0 stdio streams.
 *
 * Works with any LSP client (VS Code, Cursor, Neovim, Zed, Helix, Emacs) via:
 *
 *     lyn lsp
 *
 * Supports full document sync, live compiler diagnostics, completions, hover docs,
 * cross-file go-to-definition, and document symbols.
 */
final class Server
{
    public const VERSION = '0.13.4';

    /** JSON-RPC 2.0 error codes */
    private const PARSE_ERROR = -32700;
    private const INVALID_REQUEST = -32600;
    private const INTERNAL_ERROR = -32603;

    /** @var array<string, string> document URI => current unsaved text */
    private array $documents = [];

    private bool $shutdownRequested = false;

    public function __construct(
        private readonly Analyzer $analyzer = new Analyzer(enablePhpLint: true),
    ) {
    }

    /**
     * Runs the blocking stdio JSON-RPC message loop until `exit` or EOF.
     *
     * @param resource $in
     * @param resource $out
     */
    public function serve($in = STDIN, $out = STDOUT): int
    {
        while (true) {
            $msg = self::readFrame($in);
            if ($msg === null) {
                return $this->shutdownRequested ? 0 : 0;
            }
            if (is_int($msg)) {
                // A bad message is one client mistake, not the end of the session: answer it and keep serving.
                // Its id can't be known, so the error carries none, as JSON-RPC 2.0 asks.
                self::writeMessage($out, $this->error(null, $msg, $msg === self::PARSE_ERROR ? 'Parse error' : 'Invalid Request'));
                continue;
            }
            $method = $msg['method'] ?? null;
            if ($method === 'exit') {
                return $this->shutdownRequested ? 0 : 1;
            }
            $responses = $this->handleMessage($msg);
            foreach ($responses as $res) {
                self::writeMessage($out, $res);
            }
        }
    }

    /**
     * Processes a single decoded JSON-RPC 2.0 message and returns 0 or more outgoing frames
     * (responses and/or server notifications such as `textDocument/publishDiagnostics`).
     *
     * @param array<string, mixed> $msg
     * @return list<array<string, mixed>>
     */
    public function handleMessage(array $msg): array
    {
        $id = $msg['id'] ?? null;
        $hasId = array_key_exists('id', $msg);
        $method = isset($msg['method']) && is_string($msg['method']) ? $msg['method'] : '';
        $params = isset($msg['params']) && is_array($msg['params']) ? $msg['params'] : [];

        try {
            return $this->dispatch($id, $hasId, $method, $params);
        } catch (Throwable $e) {
            // The analyzer compiles whatever the editor holds (and reads lyn.json, which may be half-written), so
            // one request can fail. That request gets an error; the server and its open documents carry on.
            $message = 'Lyn language server: ' . $method . ' failed: ' . $e->getMessage();
            return $hasId
                ? [$this->error($id, self::INTERNAL_ERROR, $message)]
                : [['jsonrpc' => '2.0', 'method' => 'window/logMessage', 'params' => ['type' => 1, 'message' => $message]]];
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function dispatch(mixed $id, bool $hasId, string $method, array $params): array
    {
        return match ($method) {
            'initialize' => [$this->result($id, [
                'capabilities' => [
                    'textDocumentSync' => [
                        'openClose' => true,
                        'change' => 1, // Full document sync
                        'save' => ['includeText' => true],
                    ],
                    'completionProvider' => [
                        'triggerCharacters' => ['<', ':', '$', ' '],
                    ],
                    'hoverProvider' => true,
                    'definitionProvider' => true,
                    'documentSymbolProvider' => true,
                ],
                'serverInfo' => [
                    'name' => 'lyn-lsp',
                    'version' => self::VERSION,
                ],
            ])],
            'initialized', '$/cancelRequest', '$/setTrace' => [],
            'shutdown' => $this->handleShutdown($id),
            'textDocument/didOpen' => $this->handleDidOpen($params),
            'textDocument/didChange' => $this->handleDidChange($params),
            'textDocument/didSave' => $this->handleDidSave($params),
            'textDocument/didClose' => $this->handleDidClose($params),
            'textDocument/completion' => [$this->result($id, $this->handleCompletion($params))],
            'textDocument/hover' => [$this->result($id, $this->handleHover($params))],
            'textDocument/definition' => [$this->result($id, $this->handleDefinition($params))],
            'textDocument/documentSymbol' => [$this->result($id, $this->handleDocumentSymbol($params))],
            default => $hasId ? [$this->error($id, -32601, "Method not found: {$method}")] : [],
        };
    }

    /**
     * Reads one `Content-Length`-framed JSON-RPC 2.0 message from `$in`.
     *
     * @param resource $in
     * @return array<string, mixed>|null
     */
    public static function readMessage($in): ?array
    {
        $frame = self::readFrame($in);
        return is_array($frame) ? $frame : null;
    }

    /**
     * Reads one framed message: the decoded message, null at the end of the stream, or a JSON-RPC error code
     * (PARSE_ERROR, INVALID_REQUEST) for a frame that arrived whole but isn't a message, which the loop answers
     * and then reads on from.
     *
     * @param resource $in
     * @return array<string, mixed>|int|null
     */
    private static function readFrame($in): array|int|null
    {
        $contentLength = null;
        while (true) {
            $line = fgets($in);
            if ($line === false) {
                return null;
            }
            $trimmed = trim($line);
            if ($trimmed === '') {
                if ($contentLength !== null) {
                    break;
                }
                continue;
            }
            if (stripos($trimmed, 'Content-Length:') === 0) {
                $contentLength = (int) trim(substr($trimmed, 15));
            }
        }
        if ($contentLength <= 0) {
            // A header block with a length that isn't a positive number: there is no body to skip
            return self::INVALID_REQUEST;
        }
        $body = '';
        while (strlen($body) < $contentLength) {
            $chunk = fread($in, $contentLength - strlen($body));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $body .= $chunk;
        }
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::PARSE_ERROR;
        }
        // A message is a JSON object; LSP doesn't send batches (lists) or bare values
        return is_array($decoded) && ($decoded === [] || !array_is_list($decoded)) ? $decoded : self::INVALID_REQUEST;
    }

    /**
     * Writes one `Content-Length`-framed JSON-RPC 2.0 message to `$out`.
     *
     * @param resource $out
     * @param array<string, mixed> $message
     */
    public static function writeMessage($out, array $message): void
    {
        // Substitute: a hover or diagnostic can quote a file that isn't valid UTF-8, which would otherwise throw here
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        fwrite($out, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
        fflush($out);
    }

    /** @return list<array<string, mixed>> */
    private function handleShutdown(mixed $id): array
    {
        $this->shutdownRequested = true;
        return [$this->result($id, null)];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidOpen(array $params): array
    {
        $td = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = (string) ($td['uri'] ?? '');
        $text = (string) ($td['text'] ?? '');
        if ($uri === '') {
            return [];
        }
        $this->documents[$uri] = $text;
        return [$this->publishDiagnostics($uri, $text)];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidChange(array $params): array
    {
        $td = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = (string) ($td['uri'] ?? '');
        $changes = is_array($params['contentChanges'] ?? null) ? $params['contentChanges'] : [];
        if ($uri === '' || $changes === []) {
            return [];
        }
        $last = end($changes);
        if (is_array($last) && isset($last['text']) && is_string($last['text'])) {
            $this->documents[$uri] = $last['text'];
            return [$this->publishDiagnostics($uri, $last['text'])];
        }
        return [];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidSave(array $params): array
    {
        $td = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = (string) ($td['uri'] ?? '');
        if ($uri === '') {
            return [];
        }
        $text = isset($params['text']) && is_string($params['text'])
            ? $params['text']
            : ($this->documents[$uri] ?? $this->readDisk($uri));
        $this->documents[$uri] = $text;
        return [$this->publishDiagnostics($uri, $text)];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidClose(array $params): array
    {
        $td = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = (string) ($td['uri'] ?? '');
        unset($this->documents[$uri]);
        if ($uri === '') {
            return [];
        }
        return [[
            'jsonrpc' => '2.0',
            'method' => 'textDocument/publishDiagnostics',
            'params' => ['uri' => $uri, 'diagnostics' => []],
        ]];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{isIncomplete: bool, items: list<array<string, mixed>>}
     */
    private function handleCompletion(array $params): array
    {
        [$uri, $text, $line, $char] = $this->extractPosition($params);
        if ($uri === '') {
            return ['isIncomplete' => false, 'items' => []];
        }
        return [
            'isIncomplete' => false,
            'items' => $this->analyzer->completions($uri, $text, $line, $char),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function handleHover(array $params): ?array
    {
        [$uri, $text, $line, $char] = $this->extractPosition($params);
        if ($uri === '') {
            return null;
        }
        return $this->analyzer->hover($uri, $text, $line, $char);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function handleDefinition(array $params): ?array
    {
        [$uri, $text, $line, $char] = $this->extractPosition($params);
        if ($uri === '') {
            return null;
        }
        return $this->analyzer->definition($uri, $text, $line, $char);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDocumentSymbol(array $params): array
    {
        $td = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = (string) ($td['uri'] ?? '');
        if ($uri === '') {
            return [];
        }
        $text = $this->documents[$uri] ?? $this->readDisk($uri);
        return $this->analyzer->documentSymbols($text);
    }

    /** @return array{0: string, 1: string, 2: int, 3: int} */
    private function extractPosition(array $params): array
    {
        $td = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $pos = is_array($params['position'] ?? null) ? $params['position'] : [];
        $uri = (string) ($td['uri'] ?? '');
        $text = $uri !== '' ? ($this->documents[$uri] ?? $this->readDisk($uri)) : '';
        return [$uri, $text, (int) ($pos['line'] ?? 0), (int) ($pos['character'] ?? 0)];
    }

    private function readDisk(string $uri): string
    {
        $path = Analyzer::uriToPath($uri);
        return $path !== null && is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** @return array<string, mixed> */
    private function publishDiagnostics(string $uri, string $text): array
    {
        return [
            'jsonrpc' => '2.0',
            'method' => 'textDocument/publishDiagnostics',
            'params' => [
                'uri' => $uri,
                'diagnostics' => $this->analyzer->diagnostics($uri, $text),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private function error(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
