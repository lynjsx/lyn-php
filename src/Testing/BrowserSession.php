<?php

declare(strict_types=1);

namespace Lyn\Testing;

use Lyn\Http\App;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\PrivateDir;
use Lyn\Runtime\Program;
use RuntimeException;

/**
 * Fluent headless browser hydration & interaction test runner for Lyn `.lyn` pages.
 *
 * Renders SSR pages via `Lyn\Http\App`, hydrates Lyn's real browser runtime (`runtime/dist/lyn.js`
 * + extensions) in Node.js, replays clicks/typing/navigation/mocked fetches, and asserts live DOM,
 * title, shallow URL, and zero runtime error state.
 */
final class BrowserSession
{
    /** @var array<string, array{status: int, headers: array<string, string>, body: string}> */
    private array $pages = [];

    /** @var list<array<string, mixed>> */
    private array $steps = [];

    /** @var list<array{prefix: string, body: string, contentType: string, status: int}> */
    private array $fetchMocks = [];

    /** @var list<array{match: string, result: mixed, ok: bool, error: ?string}> */
    private array $rpcMocks = [];

    private bool $checkNoErrors = true;

    /**
     * @param list<string> $extraUris Additional pages to pre-render for SPA navigation tests
     */
    public function __construct(
        private readonly App $app,
        private readonly string $startUri,
        array $extraUris = [],
    ) {
        foreach (array_unique([$startUri, ...$extraUris]) as $uri) {
            $res = $this->app->handle('GET', $uri);
            $this->pages[$uri] = [
                'status' => $res->status,
                'headers' => $res->headers,
                'body' => $res->body,
            ];
        }
    }

    public function mockFetch(string $urlPrefix, string $body, string $contentType = 'application/json', int $status = 200): self
    {
        $this->fetchMocks[] = ['prefix' => $urlPrefix, 'body' => $body, 'contentType' => $contentType, 'status' => $status];
        return $this;
    }

    public function mockRpc(string $fnContains, mixed $result, bool $ok = true, ?string $error = null): self
    {
        $this->rpcMocks[] = ['match' => $fnContains, 'result' => $result, 'ok' => $ok, 'error' => $error];
        return $this;
    }

    public function wait(int $ms = 30): self
    {
        $this->steps[] = ['op' => 'wait', 'ms' => max(1, $ms)];
        return $this;
    }

    public function back(): self
    {
        $this->steps[] = ['op' => 'back'];
        return $this;
    }

    public function click(string $selector): self
    {
        $this->steps[] = ['op' => 'click', 'selector' => $selector];
        return $this;
    }

    public function clickText(string $exactOrSubstring, string $tag = 'button'): self
    {
        $this->steps[] = ['op' => 'clickText', 'text' => $exactOrSubstring, 'tag' => $tag];
        return $this;
    }

    public function type(string $selector, string $value): self
    {
        $this->steps[] = ['op' => 'type', 'selector' => $selector, 'value' => $value];
        return $this;
    }

    /** Simulates HTML5 dragstart -> dragover -> drop -> dragend between two DOM elements. */
    public function dragAndDrop(string $sourceSelector, string $targetSelector): self
    {
        $this->steps[] = ['op' => 'dragAndDrop', 'source' => $sourceSelector, 'target' => $targetSelector];
        return $this;
    }

    public function assertExists(string $selector): self
    {
        $this->steps[] = ['op' => 'assertExists', 'selector' => $selector];
        return $this;
    }

    public function assertText(string $selector, string $contains): self
    {
        $this->steps[] = ['op' => 'assertText', 'selector' => $selector, 'contains' => $contains];
        return $this;
    }

    public function assertSee(string $text): self
    {
        $this->steps[] = ['op' => 'assertSee', 'text' => $text];
        return $this;
    }

    public function assertTitle(string $contains): self
    {
        $this->steps[] = ['op' => 'assertTitle', 'contains' => $contains];
        return $this;
    }

    public function assertUrlContains(string $substring): self
    {
        $this->steps[] = ['op' => 'assertUrl', 'contains' => $substring];
        return $this;
    }

    public function assertNoErrors(bool $enabled = true): self
    {
        $this->checkNoErrors = $enabled;
        return $this;
    }

    /**
     * Runs the hydration & interaction script in Node.js and returns the final page snapshot.
     *
     * @return array{url: string, title: string, errors: list<string>, bodyText: string}
     */
    public function run(): array
    {
        $node = Program::find('node');
        if ($node === null) {
            throw new RuntimeException('BrowserSession::run() requires node in PATH');
        }
        $browserModule = __DIR__ . '/js/fake-browser.js';
        if (!is_file($browserModule)) {
            throw new RuntimeException("Browser harness not found at {$browserModule}");
        }

        $tmpDir = PrivateDir::temp('browser') . '/' . bin2hex(random_bytes(8));
        mkdir($tmpDir, 0700);
        $cfgFile = $tmpDir . '/config.json';
        $scriptFile = $tmpDir . '/run.js';

        file_put_contents($cfgFile, json_encode([
            'browserModule' => $browserModule,
            'runtimePath' => BrowserRuntime::path(),
            'startUri' => $this->startUri,
            'pages' => $this->pages,
            'steps' => $this->steps,
            'fetchMocks' => $this->fetchMocks,
            'rpcMocks' => $this->rpcMocks,
            'checkNoErrors' => $this->checkNoErrors,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $js = <<<'JS'
'use strict';
const fs = require('node:fs');
const cfg = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const { installBrowser } = require(cfg.browserModule);

const consoleErrors = [];
const origErr = console.error;
console.error = (...args) => { consoleErrors.push(args.join(' ')); };

const b = installBrowser(cfg.pages, cfg.startUri);
const pageFetch = global.fetch;

global.fetch = (url, opts) => {
  const s = String(url);
  if (s === '/_lyn/rpc') {
    const body = JSON.parse((opts && opts.body) || '{}');
    const fn = String(body.fn || '');
    for (const m of cfg.rpcMocks) {
      if (fn.includes(m.match)) {
        return Promise.resolve({
          ok: m.ok, status: m.ok ? 200 : 400,
          headers: { get: () => 'application/json' },
          text: async () => JSON.stringify(m.ok ? { ok: true, result: m.result } : { ok: false, error: m.error || 'RPC error' }),
        });
      }
    }
    return Promise.resolve({
      ok: true, status: 200,
      headers: { get: () => 'application/json' },
      text: async () => JSON.stringify({ ok: true, result: null }),
    });
  }
  if (s.startsWith('/_lyn/live')) {
    return Promise.resolve({
      ok: true, status: 200,
      headers: { get: () => 'application/json' },
      text: async () => JSON.stringify({ events: [], cursor: 0 }),
    });
  }
  for (const m of cfg.fetchMocks) {
    if (s.startsWith(m.prefix)) {
      return Promise.resolve({
        ok: m.status >= 200 && m.status < 300,
        status: m.status,
        headers: { get: (k) => (k.toLowerCase() === 'content-type' ? m.contentType : null) },
        text: async () => m.body,
      });
    }
  }
  return pageFetch(url, opts);
};

const settle = (ms) => new Promise((r) => setTimeout(r, ms || 25));

(async () => {
  b.start(cfg.runtimePath);
  await settle(35);

  for (const step of cfg.steps) {
    if (step.op === 'wait') {
      await settle(step.ms);
    } else if (step.op === 'back') {
      b.history.back();
      await settle(25);
    } else if (step.op === 'click') {
      const el = b.$(step.selector);
      if (!el) throw new Error('click(): element not found: ' + step.selector);
      el.dispatchEvent({ type: 'click', button: 0 });
      await settle(25);
    } else if (step.op === 'clickText') {
      const els = b.$$(step.tag || 'button');
      const hit = els.find((e) => e.textContent.trim() === step.text)
        || els.find((e) => e.textContent.includes(step.text));
      if (!hit) throw new Error('clickText(): no <' + step.tag + '> matching: ' + step.text);
      hit.dispatchEvent({ type: 'click', button: 0 });
      await settle(25);
    } else if (step.op === 'type') {
      const el = b.$(step.selector);
      if (!el) throw new Error('type(): element not found: ' + step.selector);
      el.value = step.value;
      el.setAttribute('value', step.value);
      el.dispatchEvent({ type: 'input', target: el });
      await settle(25);
    } else if (step.op === 'dragAndDrop') {
      const src = b.$(step.source);
      const dst = b.$(step.target);
      if (!src) throw new Error('dragAndDrop(): source not found: ' + step.source);
      if (!dst) throw new Error('dragAndDrop(): target not found: ' + step.target);
      const store = Object.create(null);
      const dt = {
        effectAllowed: 'all',
        dropEffect: 'move',
        setData(k, v) { store[k] = String(v); },
        getData(k) { return store[k] || ''; },
      };
      src.dispatchEvent({ type: 'dragstart', dataTransfer: dt });
      await settle(15);
      const overEv = { type: 'dragover', dataTransfer: dt, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, stopPropagation() {} };
      dst.dispatchEvent(overEv);
      if (!overEv.defaultPrevented) {
        throw new Error('dragAndDrop(): target did not call preventDefault() on dragover: ' + step.target);
      }
      await settle(15);
      dst.dispatchEvent({ type: 'drop', dataTransfer: dt, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, stopPropagation() {} });
      src.dispatchEvent({ type: 'dragend', dataTransfer: dt });
      await settle(30);
    } else if (step.op === 'assertExists') {
      if (!b.$(step.selector)) throw new Error('assertExists(): missing ' + step.selector);
    } else if (step.op === 'assertText') {
      const el = b.$(step.selector);
      if (!el) throw new Error('assertText(): missing ' + step.selector);
      if (!el.textContent.includes(step.contains)) {
        throw new Error('assertText(' + step.selector + '): expected "' + step.contains + '" in "' + el.textContent + '"');
      }
    } else if (step.op === 'assertSee') {
      const txt = b.document.body.textContent;
      if (!txt.includes(step.text)) {
        throw new Error('assertSee(): expected "' + step.text + '" in page body');
      }
    } else if (step.op === 'assertTitle') {
      if (!String(b.document.title).includes(step.contains)) {
        throw new Error('assertTitle(): expected "' + step.contains + '" in "' + b.document.title + '"');
      }
    } else if (step.op === 'assertUrl') {
      const cur = global.window.location.pathname + global.window.location.search;
      if (!cur.includes(step.contains)) {
        throw new Error('assertUrlContains(): expected "' + step.contains + '" in "' + cur + '"');
      }
    }
  }

  const allErrors = [...consoleErrors, ...b.errors.map((e) => String(e && e.error || e))];
  if (cfg.checkNoErrors && allErrors.length > 0) {
    throw new Error('Browser runtime errors: ' + allErrors.join(' | '));
  }

  process.stdout.write(JSON.stringify({
    url: global.window.location.pathname + global.window.location.search,
    title: String(b.document.title || ''),
    errors: allErrors,
    bodyText: b.document.body.textContent.slice(0, 2000),
  }));
  process.exit(0);
})().catch((e) => {
  origErr(e && e.stack ? e.stack : String(e));
  process.exit(1);
});
JS;
        file_put_contents($scriptFile, $js);

        try {
            $cmd = escapeshellarg($node) . ' ' . escapeshellarg($scriptFile) . ' ' . escapeshellarg($cfgFile) . ' 2>&1';
            exec($cmd, $out, $code);
            $joined = implode("\n", $out);
            if ($code !== 0) {
                throw new RuntimeException("BrowserSession failed on {$this->startUri}:\n{$joined}");
            }
            $decoded = json_decode($joined, true);
            if (!is_array($decoded)) {
                throw new RuntimeException("BrowserSession returned invalid snapshot: {$joined}");
            }
            return $decoded;
        } finally {
            @unlink($cfgFile);
            @unlink($scriptFile);
            @rmdir($tmpDir);
        }
    }
}
