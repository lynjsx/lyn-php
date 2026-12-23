<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Compiler\CompileError;
use Lyn\Http\LocalVisitor;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\ServerRegistry;
use Throwable;

/**
 * Ignition-style developer error page rendered only in dev mode (`App::hot()`).
 * Maps compiled cache paths back to `.lyn` source files and shows source snippets, stack trace,
 * redacted request info, and executed SQL queries.
 *
 * Only a visitor at this computer sees it. `lyn serve --host=0.0.0.0` and tunnels let others in too: they get a plain
 * page, and the details are in the terminal.
 */
final class ErrorPage
{
    private static bool $devServer = false;

    /**
     * What `lyn serve`'s routers do first with a request: error messages in answers, and components' code readable with
     * source maps to the .lyn files, for a visitor at this computer only.
     *
     * @internal
     */
    public static function startRequest(): void
    {
        self::$devServer = true;
        $local = self::isAllowed();
        ServerRegistry::configure(debug: $local);
        ComponentRegistry::debug($local);
    }

    /** Whether `lyn serve` runs this request. @internal */
    public static function onDevServer(): bool
    {
        return self::$devServer;
    }

    /**
     * Whether the visitor may see what an error tells: the rule of Lyn Studio without a guard. The address is the one
     * that connected, whichever proxies the app trusts.
     *
     * @internal
     */
    public static function isAllowed(?Request $request = null): bool
    {
        $headers = $request?->headers ?? [];
        if ($request === null) {
            foreach ($_SERVER as $name => $value) {
                if (is_string($value) && str_starts_with((string) $name, 'HTTP_')) {
                    $headers[LocalVisitor::headerName(substr((string) $name, 5))] = $value;
                }
            }
        }
        return LocalVisitor::isLocal((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), $headers)
            && ($request === null || LocalVisitor::isLoopback($request->ip));
    }

    /** What everybody else gets for an error. It says nothing about it, only where the developer finds it. */
    public static function plain(bool $json = false): Response
    {
        if ($json) {
            return Response::json(['error' => 'Internal Server Error'], 500);
        }
        // (the title and the line breaks: a page that is open shows this text over itself, see errorText() in hmr.js)
        return new Response(500, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
            "<!DOCTYPE html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><title>Lyn error</title></head>\n"
            . "<body>\n<h1>Something went wrong</h1>\n<p>The details are in the terminal of the development server, and in a browser"
            . " on the developer's own computer.</p>\n</body>\n</html>\n");
    }

    /**
     * The answer of `lyn serve`'s routers to an error the app didn't answer, such as a compile error.
     *
     * @internal
     */
    public static function unanswered(Throwable $e): Response
    {
        $kind = $e instanceof CompileError ? 'Compile error' : get_class($e);
        // (a compile error's message names the .lyn file itself)
        $where = $e instanceof CompileError ? '' : (Lyn::sourceOfCompiled($e->getFile()) ?? $e->getFile()) . ':' . $e->getLine();
        @file_put_contents('php://stderr', "[lyn] {$kind}: {$e->getMessage()}" . ($where !== '' ? " in {$where}" : '') . "\n");
        if (!self::isAllowed()) {
            return self::plain();
        }
        return new Response(500, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
            '<!DOCTYPE html><meta charset="utf-8"><title>Lyn error</title>'
            . '<pre style="white-space:pre-wrap;font:14px/1.5 ui-monospace,monospace;padding:1.5rem;color:#b91c1c">'
            . Html::escape($kind . ': ' . Mask::secrets($e->getMessage()) . ($where !== '' ? "\n\n{$where}" : '')) . '</pre>');
    }

    /**
     * Development (lyn serve): PHP's notices, warnings and deprecations go to the terminal, with the .lyn file and
     * line they came from, instead of into the response. Printed there (PHP's display_errors), they break a
     * server function's JSON (its call fails though the function worked) and put a page into quirks mode, in
     * development only. Errors the code silences (@, error_reporting) stay silent. $project maps compiled files.
     *
     * @param ?callable(string): ?string $sourceOf a compiled file's .lyn source, or null
     */
    public static function logNotices(?callable $sourceOf = null, ?callable $write = null): void
    {
        @ini_set('display_errors', '0');
        $write ??= static fn (string $line) => file_put_contents('php://stderr', $line);
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use ($sourceOf, $write): bool {
            if ((error_reporting() & $level) === 0) {
                return true; // silenced
            }
            $kind = match ($level) {
                E_DEPRECATED, E_USER_DEPRECATED => 'Deprecated',
                E_NOTICE, E_USER_NOTICE => 'Notice',
                default => 'Warning',
            };
            $where = ($sourceOf !== null ? $sourceOf($file) : null) ?? $file;
            $write("[lyn] PHP {$kind}: {$message} in {$where}:{$line}\n");
            return true;
        });
    }

    /**
     * @param list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> $queries
     */
    public static function render(Throwable $e, Project $project, Request $request, array $queries = []): Response
    {
        ServerRegistry::report($e, $request->method . ' ' . $request->path);
        if (!self::isAllowed($request)) {
            return self::plain($request->expectsJson());
        }
        if ($request->expectsJson()) {
            $mappedFile = $project->sourceOfCompiled($e->getFile()) ?? $e->getFile();
            return Response::json([
                'error' => Mask::secrets($e->getMessage()),
                'exception' => get_class($e),
                'file' => $mappedFile,
                'line' => $e->getLine(),
            ], 500);
        }

        $mappedFile = $project->sourceOfCompiled($e->getFile()) ?? $e->getFile();
        // (the compiler keeps every statement on its line of the .lyn file)
        $snippet = self::codeSnippet($project->sourcePathOfCompiled($e->getFile()) ?? $e->getFile(), $e->getLine(), 8);

        $framesHtml = '';
        foreach ($e->getTrace() as $i => $frame) {
            $fFile = isset($frame['file']) ? ($project->sourceOfCompiled((string) $frame['file']) ?? (string) $frame['file']) : '[internal]';
            $fLine = isset($frame['line']) ? ':' . $frame['line'] : '';
            $call = (isset($frame['class']) ? $frame['class'] . ($frame['type'] ?? '::') : '') . ($frame['function'] ?? '');
            $framesHtml .= '<div class="frame"><span class="idx">#' . $i . '</span>'
                . '<span class="fn">' . Html::escape($call) . '()</span>'
                . '<span class="loc">' . Html::escape($fFile . $fLine) . '</span></div>';
        }

        $headersHtml = '';
        foreach ($request->headers as $k => $v) {
            $val = Mask::header((string) $k, (string) $v);
            $headersHtml .= '<tr><td>' . Html::escape((string) $k) . '</td><td>' . Html::escape($val) . '</td></tr>';
        }

        $queriesHtml = '';
        foreach ($queries as $q) {
            $queriesHtml .= '<div class="q"><code>' . Html::escape(Mask::secrets($q['sql'])) . '</code>'
                . '<span class="meta">' . $q['durationMs'] . ' ms · ' . $q['rows'] . ' rows</span></div>';
        }
        if ($queriesHtml === '') {
            $queriesHtml = '<p class="muted">No SQL queries executed.</p>';
        }

        $class = Html::escape(get_class($e));
        $msg = Html::escape(Mask::secrets($e->getMessage()));
        $loc = Html::escape($mappedFile . ':' . $e->getLine());
        $reqLine = Html::escape($request->method . ' ' . Mask::url($request->uri));

        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$class} — Lyn Dev Error</title>
<style>
  :root{--bg:#0b0e11;--card:#12161c;--border:#262e38;--text:#e6edf3;--muted:#8b949e;--accent:#f43f5e;--code:#0d1117;--hl:rgba(244,63,94,.18)}
  *{box-sizing:border-box} body{margin:0;background:var(--bg);color:var(--text);font:14px/1.5 ui-sans-serif,system-ui,-apple-system,sans-serif}
  .wrap{max-width:1080px;margin:0 auto;padding:28px 20px 60px}
  .top{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;font-size:12px;color:var(--muted)}
  .badge{background:rgba(244,63,94,.15);color:#fda4af;border:1px solid rgba(244,63,94,.35);padding:3px 9px;border-radius:999px;font-weight:600}
  .studio-link{color:#93c5fd;text-decoration:none;font-weight:600} .studio-link:hover{text-decoration:underline}
  .hero{background:var(--card);border:1px solid var(--border);border-left:4px solid var(--accent);border-radius:10px;padding:20px 22px;margin-bottom:18px}
  .hero .cls{color:#fda4af;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px}
  .hero h1{margin:6px 0 8px;font-size:21px;line-height:1.3;word-break:break-word}
  .hero .loc{color:var(--muted);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  .card{background:var(--card);border:1px solid var(--border);border-radius:10px;margin-bottom:16px;overflow:hidden}
  .card h2{margin:0;padding:12px 16px;font-size:13px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);border-bottom:1px solid var(--border)}
  .code{background:var(--code);font:13px/1.6 ui-monospace,SFMono-Regular,Menlo,monospace;overflow-x:auto;padding:8px 0}
  .line{display:flex;padding:0 16px;white-space:pre}
  .line.active{background:var(--hl);border-left:3px solid var(--accent);padding-left:13px}
  .ln{width:48px;color:#5b6e8c;user-select:none;flex-shrink:0}
  .frame{display:grid;grid-template-columns:40px 1fr auto;gap:12px;padding:9px 16px;border-bottom:1px solid var(--border);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  .frame:last-child{border-bottom:none}
  .idx{color:var(--muted)} .fn{color:#93c5fd} .loc{color:var(--muted)}
  table{width:100%;border-collapse:collapse;font-size:12px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
  td{padding:8px 16px;border-bottom:1px solid var(--border);vertical-align:top} td:first-child{color:#93c5fd;width:220px}
  .q{display:flex;justify-content:space-between;gap:16px;padding:10px 16px;border-bottom:1px solid var(--border);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  .q .meta{color:var(--muted);white-space:nowrap} .muted{color:var(--muted);padding:12px 16px;margin:0}
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div><span class="badge">500</span> &nbsp;<code>{$reqLine}</code></div>
    <a class="studio-link" href="/_lyn/studio">Open Lyn Studio →</a>
  </div>
  <div class="hero">
    <div class="cls">{$class}</div>
    <h1>{$msg}</h1>
    <div class="loc">{$loc}</div>
  </div>
  <div class="card">
    <h2>Source</h2>
    <div class="code">{$snippet}</div>
  </div>
  <div class="card">
    <h2>Stack Trace</h2>
    {$framesHtml}
  </div>
  <div class="card">
    <h2>SQL Queries</h2>
    {$queriesHtml}
  </div>
  <div class="card">
    <h2>Request Headers</h2>
    <table>{$headersHtml}</table>
  </div>
</div>
</body>
</html>
HTML;

        return new Response(500, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'], $html);
    }

    private static function codeSnippet(string $file, int $line, int $radius): string
    {
        if (!is_file($file)) {
            return '<div class="line"><span class="ln">-</span><span>Source file unavailable</span></div>';
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return '';
        }
        $start = max(1, $line - $radius);
        $end = min(count($lines), $line + $radius);
        $out = '';
        for ($n = $start; $n <= $end; $n++) {
            $cls = $n === $line ? 'line active' : 'line';
            $out .= '<div class="' . $cls . '"><span class="ln">' . $n . '</span><span>' . Html::escape($lines[$n - 1] ?? '') . '</span></div>';
        }
        return $out;
    }
}
