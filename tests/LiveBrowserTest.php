<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\JsMinifier;
use Lyn\Lyn;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\ComponentRegistry;

/**
 * runtime/live.js in the browser: PHP renders an island that uses live(), Node hydrates it with the page's
 * scripts (src/Testing/js/fake-dom.js for the DOM), and each scenario drives the subscription by hand: the poll timer
 * (setTimeout is a fake clock, so backoff delays are read, not waited for), /_lyn/live and /_lyn/rpc replies,
 * a BroadcastChannel from a sibling tab, and an EventSource for a push hub (Live::useHub, Mercure).
 */
final class LiveBrowserTest
{
    private const SOURCE = <<<'PHP'
<?php
function LiveOrders(): mixed
{
    $orders = live('orders', ['a']);
    return <div><p class="n">{count($orders)}</p><ul>{array_map(fn($o) => <li>{$o}</li>, $orders)}</ul></div>;
}
PHP;

    /** What every scenario starts with: the fakes, then the runtime and the page's components. */
    private const PRELUDE = <<<'JS'
        const assert = require('assert');
        const { install } = require(FAKE_DOM);
        const { $, $$, body, errors } = install(HTML);
        console.error = () => {};

        // A fake clock: timers wait until tick() runs them, and their delays are kept to check the backoff
        const realTimeout = setTimeout;
        const timers = new Map();
        const delays = [];
        let nextTimer = 1;
        global.setTimeout = (fn, ms) => { const id = nextTimer++; timers.set(id, fn); delays.push(ms); return id; };
        global.clearTimeout = (id) => { timers.delete(id); };
        const flush = () => new Promise((resolve) => realTimeout(resolve, 0));
        const lastDelay = () => delays[delays.length - 1];
        async function tick() {
          for (const [id, fn] of [...timers]) {
            if (!timers.has(id)) continue;
            timers.delete(id);
            await fn();
          }
          await flush();
          await flush();
        }

        // fetch: /_lyn/live and /_lyn/rpc answer from queues the scenario fills
        const polls = [];
        const pollReplies = [];
        let defaultPoll = null; // the reply when none is queued (null: a poll nobody expected fails the fetch)
        const rpcCalls = [];
        const rpcReplies = [];
        const response = (r) => ({
          ok: r.status >= 200 && r.status < 300,
          status: r.status,
          headers: r.noHeaders ? undefined : { get: (k) => (k === 'ETag' ? r.etag || null : null) },
          json: async () => r.body,
          text: async () => JSON.stringify(r.body),
        });
        global.fetch = async (url, opts) => {
          if (url.startsWith('/_lyn/live')) {
            polls.push({ url, headers: opts.headers, cache: opts.cache });
            const r = pollReplies.shift() || defaultPoll;
            if (!r) throw new Error('unexpected poll ' + url);
            if (r.throws) throw new Error(r.throws);
            return response(r);
          }
          if (url === '/_lyn/rpc') {
            rpcCalls.push({ headers: opts.headers, body: JSON.parse(opts.body) });
            const r = rpcReplies.shift();
            if (!r) throw new Error('unexpected rpc');
            return response(r);
          }
          throw new Error('unexpected fetch ' + url);
        };

        // Sibling tabs: a BroadcastChannel the scenario can post into and read from
        const tabs = [];
        global.BroadcastChannel = class {
          constructor(name) {
            if (global.noBroadcast) throw new Error('BroadcastChannel blocked');
            this.name = name;
            this.posted = [];
            tabs.push(this);
          }
          postMessage(msg) {
            if (this.failPost) throw new Error('DataCloneError');
            this.posted.push(JSON.parse(JSON.stringify(msg)));
          }
        };

        // The push hub's EventSource
        const hubs = [];
        let hubFails = false;
        global.EventSource = class {
          constructor(url) {
            if (hubFails) { hubFails = false; throw new Error('bad hub URL'); }
            this.url = url;
            this.closed = false;
            hubs.push(this);
          }
          close() { this.closed = true; }
        };

        // visibilitychange: fake-dom's document has no events of its own
        const docListeners = [];
        document.hidden = false;
        document.addEventListener = (type, fn) => docListeners.push([type, fn]);
        const visibility = (hidden) => {
          document.hidden = hidden;
          for (const [type, fn] of docListeners) if (type === 'visibilitychange') fn();
        };

        /*SETUP*/
        require(RUNTIME);
        require(COMPONENTS);
        // The live module's own bind(), for subscriptions the compiler doesn't write (refresh functions, lists)
        let modules = null;
        __lyn.extend('liveTestSpy', (internals) => { modules = internals.modules; });
        const live = modules.live;
        const root = $('[data-pe-comp="LiveOrders"]');
        const texts = () => $$('li').map((li) => li.textContent).join(',');
        JS;

    /** @var array<string, string> scenario => its steps (they run in an async function, after PRELUDE) */
    private const SCENARIOS = [
        'polling' => <<<'JS'
            // Hydration subscribed the island: the server's cursor, the first poll at the fastest step (1.5s ±15%)
            assert.strictEqual(tabs.length, 1, 'one BroadcastChannel per page');
            assert.strictEqual(tabs[0].name, 'lyn:live');
            assert.strictEqual(timers.size, 1, 'a poll is scheduled');
            assert.ok(lastDelay() >= 1275 && lastDelay() <= 1725, 'first delay ~1.5s: ' + lastDelay());

            pollReplies.push({ status: 200, etag: 'W/"e1"', body: { cursor: 7, events: [
              null,
              { channel: 'orders', payload: ['x'] },
              { channel: 'orders', payload: ['a', 'b'] },
              { channel: 'other', payload: 1 },
            ] } });
            await tick();
            assert.strictEqual(polls[0].url, '/_lyn/live?channels=orders&since=5', 'polls its channels from the server cursor');
            assert.strictEqual(polls[0].cache, 'no-store');
            assert.strictEqual(polls[0].headers['If-None-Match'], undefined, 'no ETag yet');
            assert.strictEqual(texts(), 'a,b', 'the latest event of the channel replaces the state');
            assert.strictEqual($('p').textContent, '2');
            assert.deepStrictEqual(tabs[0].posted.map((m) => m.cursor), [7], 'the batch is shared with sibling tabs');
            assert.ok(lastDelay() >= 1275 && lastDelay() <= 1725, 'traffic keeps the fastest step');

            // Backoff: 304, an error status, a network failure, then idle at the slowest step
            pollReplies.push({ status: 304 }, { status: 503 }, { throws: 'offline' }, { status: 200, body: { cursor: 7, events: [] } });
            await tick();
            assert.strictEqual(polls[1].url, '/_lyn/live?channels=orders&since=7', 'the cursor moved');
            assert.strictEqual(polls[1].headers['If-None-Match'], 'W/"e1"', 'the ETag is sent back');
            assert.ok(lastDelay() >= 2550 && lastDelay() <= 3450, '304 backs off to ~3s: ' + lastDelay());
            await tick();
            assert.ok(lastDelay() >= 4250 && lastDelay() <= 5750, 'an error status backs off to ~5s: ' + lastDelay());
            await tick();
            assert.ok(lastDelay() >= 8500 && lastDelay() <= 11500, 'a failed fetch backs off to ~10s: ' + lastDelay());
            await tick();
            assert.ok(lastDelay() >= 8500, 'and stays at the slowest step while idle');
            pollReplies.push({ status: 304 }, { status: 500 }, { throws: 'offline' });
            await tick();
            await tick();
            await tick();
            assert.ok(lastDelay() >= 8500, 'no step past the slowest');

            // Events snap back to the fastest step; an idle poll steps down once; a reply without headers or cursor
            pollReplies.push({ status: 200, noHeaders: true, body: { events: [{ channel: 'orders', payload: null }] } });
            await tick();
            assert.strictEqual(texts(), 'a,b', 'an event without a payload leaves the state alone');
            assert.ok(lastDelay() <= 1725, 'events reset the backoff');
            pollReplies.push({ status: 200, body: null });
            await tick();
            assert.ok(lastDelay() >= 2550 && lastDelay() <= 3450, 'an empty reply backs off one step');
            assert.strictEqual(polls[polls.length - 1].headers['If-None-Match'], 'W/"e1"', 'the ETag is kept when a reply has none');

            // A sibling tab's poll: its events apply here, its cursor and ETag are taken, the backoff resets
            const posted = tabs[0].posted.length;
            tabs[0].onmessage({ data: null });
            tabs[0].onmessage({ data: { cursor: 3 } });
            tabs[0].onmessage({ data: { cursor: 4, events: [] } });
            tabs[0].onmessage({ data: { channels: ['orders'], since: 7, cursor: 20, etag: 'W/"e9"', events: [{ channel: 'orders', payload: ['t'] }] } });
            await flush();
            assert.strictEqual(texts(), 't', 'events from another tab apply');
            assert.strictEqual(tabs[0].posted.length, posted, 'and are not posted back');
            assert.ok(lastDelay() <= 1725, 'and reset the backoff');
            pollReplies.push({ status: 304 });
            await tick();
            assert.strictEqual(polls[polls.length - 1].url, '/_lyn/live?channels=orders&since=20', "the other tab's cursor");
            assert.strictEqual(polls[polls.length - 1].headers['If-None-Match'], 'W/"e9"', "and its ETag");

            // A hidden tab doesn't poll; showing it polls at once, at the fastest step
            visibility(true);
            const before = polls.length;
            await tick();
            assert.strictEqual(polls.length, before, 'no poll while hidden');
            assert.strictEqual(timers.size, 0, 'and none scheduled');
            visibility(true);
            assert.strictEqual(polls.length, before, 'hiding again does nothing');
            pollReplies.push({ status: 200, body: { cursor: 21, events: [{ channel: 'orders', payload: ['v'] }] } });
            visibility(false);
            await flush();
            await flush();
            assert.strictEqual(polls.length, before + 1, 'visible again: polls now');
            assert.strictEqual(texts(), 'v');

            // A poll already running isn't started twice
            pollReplies.push({ status: 304 });
            const first = __lyn.live.refresh();
            await __lyn.live.refresh();
            await first;
            await flush();
            assert.strictEqual(polls.length, before + 2, 'one poll at a time');

            // A fixed interval (lyn.live.setIntervalMs) replaces the steps, 200ms at least
            __lyn.live.setIntervalMs(50);
            pollReplies.push({ status: 304 });
            await tick();
            assert.ok(lastDelay() >= 170 && lastDelay() <= 230, 'interval floored to 200ms: ' + lastDelay());
            __lyn.live.setIntervalMs('soon');
            pollReplies.push({ status: 304 });
            await tick();
            assert.ok(lastDelay() >= 170 && lastDelay() <= 230, 'a bad interval is 200ms too');
            __lyn.live.setIntervalMs(1000);
            pollReplies.push({ status: 304 });
            await tick();
            assert.ok(lastDelay() >= 850 && lastDelay() <= 1150, 'a set interval: ' + lastDelay());

            // A posted batch that can't be cloned for other tabs still applies here
            tabs[0].failPost = true;
            pollReplies.push({ status: 200, body: { cursor: 22, events: [{ channel: 'orders', payload: ['w'] }] } });
            await tick();
            assert.strictEqual(texts(), 'w');

            // The island leaves the page: its subscription goes, and the poll timer with it
            root.remove();
            await tick();
            assert.strictEqual(timers.size, 0, 'no subscriptions, no timer');
            const after = polls.length;
            await __lyn.live.refresh();
            assert.strictEqual(polls.length, after, 'and no poll');
            tabs[0].onmessage({ data: { cursor: 23, events: [{ channel: 'orders', payload: ['late'] }] } });
            await flush();
            assert.strictEqual(timers.size, 0, "another tab's events don't restart polling with nothing subscribed");
            assert.deepStrictEqual(errors, []);
            JS,

        'push' => <<<'JS'
            // The poll reply names a push hub (Live::useHub): the page switches to an EventSource and stops polling
            pollReplies.push({ status: 200, body: { cursor: 6, hub: 'https://hub.test', token: 'a b', events: [] } });
            await tick();
            assert.strictEqual(hubs.length, 1);
            assert.strictEqual(hubs[0].url, 'https://hub.test/subscribe?token=a%20b', 'the token is in the subscribe URL');
            assert.strictEqual(timers.size, 0, 'no polling while connected');

            hubs[0].onmessage({ data: JSON.stringify({ id: 30, channel: 'orders', payload: ['h1', 'h2'] }) });
            await flush();
            assert.strictEqual(texts(), 'h1,h2', 'pushed events apply');
            assert.strictEqual(tabs[0].posted[0].cursor, 30, 'and go to sibling tabs, with the cursor');
            hubs[0].onmessage({ data: JSON.stringify({ id: 2, channel: 'orders', payload: ['old'] }) });
            hubs[0].onmessage({ data: '{not json' });
            await flush();
            assert.strictEqual(texts(), 'old', 'an older id still applies, a bad message is dropped');
            assert.strictEqual(timers.size, 0, 'still no polling');
            await __lyn.live.refresh();
            assert.strictEqual(polls.length, 1, 'refresh() does nothing while pushed to');
            tabs[0].onmessage({ data: { channels: ['orders'], since: 30, cursor: 31, events: [{ channel: 'orders', payload: ['tab'] }] } });
            await flush();
            assert.strictEqual(timers.size, 0, "another tab's events don't restart polling");

            // The hub drops (token expired, hub down): back to polling from the last cursor
            hubs[0].onerror();
            assert.ok(hubs[0].closed, 'the EventSource is closed');
            assert.strictEqual(timers.size, 1, 'polling again');

            // A Mercure hub (hubUrl): connected to as given; a second hub in a reply while connected is ignored
            pollReplies.push({ status: 200, body: { cursor: 32, hubUrl: 'https://mercure.test/.well-known/mercure?topic=orders', events: [] } });
            await tick();
            assert.strictEqual(polls[1].url, '/_lyn/live?channels=orders&since=31');
            assert.strictEqual(hubs[1].url, 'https://mercure.test/.well-known/mercure?topic=orders');
            hubs[1].onerror();
            hubs[1].onerror();
            assert.strictEqual(timers.size, 1, 'a second error from the same source schedules once');

            // A hub URL the browser refuses: polling goes on
            hubFails = true;
            pollReplies.push({ status: 200, body: { hub: 'https://hub.test', token: 't', events: [] } });
            await tick();
            assert.strictEqual(hubs.length, 2, 'no EventSource made');
            assert.strictEqual(timers.size, 1, 'still polling');

            // No EventSource in this browser: polling goes on
            const ES = global.EventSource;
            global.EventSource = undefined;
            pollReplies.push({ status: 200, body: { hub: 'https://hub.test', token: 't', events: [] } });
            await tick();
            assert.strictEqual(timers.size, 1, 'polling without EventSource');
            global.EventSource = ES;

            // Connected, then the island leaves: the next refresh closes the EventSource
            pollReplies.push({ status: 200, body: { hub: 'https://hub.test', token: 't', events: [] } });
            await tick();
            assert.strictEqual(hubs.length, 3);
            hubs[1].onerror(); // a late error from an EventSource already replaced
            assert.strictEqual(timers.size, 0, 'no polling while the current one is connected');
            root.remove();
            await __lyn.live.refresh();
            assert.ok(hubs[2].closed, 'closed once nothing listens');
            assert.deepStrictEqual(errors, []);
            JS,

        'refresh' => <<<'JS'
            // Subscriptions with a refresh function: an event on any of their channels calls it for fresh data
            root.remove();
            await tick(); // the island's subscription goes
            assert.strictEqual(timers.size, 0);

            live.bind(null);
            live.bind('orders');
            const st = {};
            const holder = document.createElement('div');
            body.appendChild(holder);
            live.bind(st, {
              none: null,
              empty: {},
              blank: { channels: [] },
              items: { channels: ['items', '', 'items:7'], rpc: 'list_items', args: [7], cursor: 40 },
              one: { channel: 'stats' },
              noArgs: { channel: 'tags', rpc: 'list_tags', args: 'x' },
            }, holder);
            assert.strictEqual(timers.size, 1, 'subscribed: a poll is scheduled');

            pollReplies.push({ status: 200, body: { cursor: 41, events: [
              { channel: 'items', payload: null },
              { channel: 'items:7', payload: null },
              { channel: 'stats', payload: { n: 3 } },
            ] } });
            await tick(); // the poll, which schedules the refresh calls (0-150ms apart)
            assert.strictEqual(polls[0].url, '/_lyn/live?channels=' + encodeURIComponent('items,items:7,stats,tags') + '&since=40', 'every channel, the highest cursor');
            assert.deepStrictEqual(st, { one: { n: 3 } }, 'a channel without refresh takes the payload');
            defaultPoll = { status: 304 }; // from here on the polls don't matter

            // No server module on the page: the refresh is a POST to /_lyn/rpc
            rpcReplies.push({ status: 200, body: { result: ['i1'] } }, { status: 200, body: ['i2'] });
            await tick();
            assert.deepStrictEqual(rpcCalls.map((c) => c.body), [{ fn: 'list_items', args: [7] }, { fn: 'list_items', args: [7] }], 'one call per subscribed channel');
            assert.strictEqual(rpcCalls[0].headers['X-Lyn-Rpc'], '1');
            assert.deepStrictEqual(st.items, ['i2'], 'the refreshed value (a reply without result is the value)');

            // A refresh already running isn't started again for the next event
            tabs[0].onmessage({ data: { events: [{ channel: 'tags' }] } });
            tabs[0].onmessage({ data: { events: [{ channel: 'tags' }] } });
            await flush();
            rpcReplies.push({ status: 200, body: { result: ['t1'] } });
            await tick();
            assert.strictEqual(rpcCalls.length, 3, 'one call while one is in flight');
            assert.deepStrictEqual(rpcCalls[2].body, { fn: 'list_tags', args: [] }, 'args that are not a list are none');
            assert.deepStrictEqual(st.noArgs, ['t1']);

            // Failed refreshes are reported (lyn:error) and the state kept
            tabs[0].onmessage({ data: { events: [{ channel: 'tags' }] } });
            rpcReplies.push({ status: 500, body: { error: 'db down' } });
            await tick();
            tabs[0].onmessage({ data: { events: [{ channel: 'tags' }] } });
            rpcReplies.push({ status: 502, body: null });
            await tick();
            assert.deepStrictEqual(errors.map((e) => e.where + ': ' + e.error.message), [
              'live refresh list_tags: db down',
              'live refresh list_tags: RPC failed (502)',
            ]);
            assert.deepStrictEqual(st.noArgs, ['t1'], 'kept');

            // With the server module on the page, refreshes go through lyn.callServer
            __lyn.callServer = async (fn, args) => ['via ' + fn + '(' + args.join(',') + ')'];
            tabs[0].onmessage({ data: { events: [{ channel: 'items' }] } });
            await tick();
            assert.deepStrictEqual(st.items, ['via list_items(7)']);
            JS,

        'no-broadcast' => <<<'JS'
            // Set before the runtime ran (see the scenario's setup): BroadcastChannel throws, the page polls alone
            assert.strictEqual(tabs.length, 0);
            pollReplies.push({ status: 200, body: { cursor: 9, events: [{ channel: 'orders', payload: ['solo'] }] } });
            await tick();
            assert.strictEqual(texts(), 'solo', 'works without sibling tabs');
            JS,
    ];

    public function run(): void
    {
        $nodeBin = Os::node();
        if ($nodeBin === '') {
            echo "  (LiveBrowserTest skipped: node not found)\n";
            return;
        }

        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        Assert::same(['blocks', 'live'], BrowserRuntime::modulesFor($compiled->jsCode), 'a live() island brings the live module');
        $dir = sys_get_temp_dir() . '/lyn_live_browser_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("{$dir}/components.php", $compiled->phpCode);
            // As pages get it: minified, with the runtime modules it uses in front
            file_put_contents("{$dir}/components.js", BrowserRuntime::withComponents(JsMinifier::minify($compiled->jsCode)));
            require "{$dir}/components.php";
            $html = (string) ComponentRegistry::render('LiveOrders', []);
            ComponentRegistry::resetRenderSession();
            Assert::contains('"live":{"orders":{"channel":"orders","cursor":', $html, 'the server records the channel and cursor');
            // The cursor the page was rendered at (the database's latest event id; none here)
            $html = (string) preg_replace('/"cursor":\d+/', '"cursor":5', $html);

            foreach (self::SCENARIOS as $name => $steps) {
                $setup = $name === 'no-broadcast' ? 'global.noBroadcast = true;' : '';
                $this->runScenario($nodeBin, $dir, $name, $html, $setup, $steps);
            }
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    private function runScenario(string $nodeBin, string $dir, string $name, string $html, string $setup, string $steps): void
    {
        $prelude = strtr(self::PRELUDE, [
            'FAKE_DOM' => json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js'),
            'HTML' => json_encode($html),
            'RUNTIME' => json_encode(BrowserRuntime::path()),
            'COMPONENTS' => json_encode("{$dir}/components.js"),
            '/*SETUP*/' => $setup,
        ]);
        $script = $prelude . "\n(async () => {\n" . $steps . "\n})().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });\n";
        $file = "{$dir}/scenario_{$name}.js";
        file_put_contents($file, $script);
        $out = [];
        exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "live.js scenario '{$name}' failed:\n" . implode("\n", $out));
        Assert::same('ok', end($out), "live.js scenario '{$name}' finished");
    }
}
