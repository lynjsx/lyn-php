# Microservices & `--split` Mode

Lyn lets you start as a clean monolith and split heavy server functions (`billing`, `reports`, `ai`, `exports`) onto dedicated worker processes with **zero code changes** — offloading CPU/IO load from your primary instance.

## 1. Annotate functions with `#[Service('name')]`

```php
<?php

namespace App\Ui\Pages;

use Lyn\Service;

#[Service('billing')]
function charge_invoice(int $invoiceId): array
{
    // Runs locally in dev, or on dedicated `billing` nodes in --split mode
    return ['charged' => $invoiceId, 'node' => \Lyn\Service\Mesh::selfName()];
}
```

## 2. Run in `--split` Mode Locally

One command discovers every `#[Service('...')]` function in your project, spawns isolated PHP worker processes per service, generates a shared `INTERNAL_SERVICE_KEY`, and wires the primary gateway to offload those RPCs automatically:

```bash
# Auto-spawn 1 worker per #[Service] + primary gateway on :8080
vendor/bin/lyn serve --split

# Spawn 2 round-robin replicas per service with automatic failover
vendor/bin/lyn serve --split --replicas 2 --port 8080

# Or run a single isolated service node manually
vendor/bin/lyn serve --service billing --port 8081
```

## 3. Production Deployment (`lyn split:plan`)

Generate the exact worker commands and environment variables for systemd, Docker, Kubernetes, or Limer:

```bash
vendor/bin/lyn split:plan --replicas 2 --port 8080
```

Set these environment variables on your nodes (no `app/boot.php` wiring needed — `Mesh::bootFromEnv()` auto-configures on boot):

- **On each service worker**:
  ```bash
  LYN_SERVICE=billing
  INTERNAL_SERVICE_KEY=your-shared-secret
  ```
  Isolated service workers execute **only** functions belonging to their own `#[Service('billing')]` and reject unrelated RPC calls with `403 Forbidden`.
  A worker without `INTERNAL_SERVICE_KEY` refuses **every** call (`500`, and a line in the error log): it never
  runs calls unauthenticated, and it never falls back to `APP_KEY`, which signs user tokens.
- **On the primary gateway**:
  ```bash
  LYN_SERVICE=gateway
  INTERNAL_SERVICE_KEY=your-shared-secret
  LYN_SPLIT_SERVICES='{"billing":["http://10.0.0.11:8081/_lyn/rpc","http://10.0.0.12:8081/_lyn/rpc"],"reports":["http://10.0.0.13:8082/_lyn/rpc"]}'
  ```
  (Compact syntax is also supported: `billing=http://10.0.0.11:8081/_lyn/rpc,http://10.0.0.12:8081/_lyn/rpc;reports=http://10.0.0.13:8082/_lyn/rpc`.)

## Built-In Resilience & Security

- **Signed calls**: Every gateway → worker RPC carries a short-lived (60 s) `Authorization: Bearer` token signed
  with `INTERNAL_SERVICE_KEY` (or the `secret:` given to `Mesh::register()`), never with `APP_KEY`. It carries the
  caller's service name and `Auth::user()`, names the target service (`aud`), and holds a hash of the exact
  request body, so it can't be sent to another service or reused for a different call. The name a service is
  registered under on the gateway must match the worker's `LYN_SERVICE`. A gateway without a key refuses to call.
- **One-time tokens**: a token works once, so a captured call can't be sent again within its 60 seconds (the
  gateway signs each attempt, retries included, with a new token). Used token ids are kept in the system temp
  directory (`/tmp/lyn-<uid>`), shared by the workers of one host that run as the same user. Replicas on several hosts need a shared store:
  `ServiceAuth::preventReplay(fn (string $jti, int $until): bool => $redis->set("jti:$jti", 1, ['nx', 'exat' => $until]))`.
  `ServiceAuth::allowReplay()` turns the check off.
- **Visitor address**: the token also carries the visitor's address, as the gateway sees it (through
  `LYN_TRUSTED_PROXIES` if the gateway sits behind your own proxy). On the worker, `Request::clientIp()` returns
  it for the duration of the call, so `#[RateLimit]` counts per visitor rather than per gateway. A worker that
  calls on to another passes the same address on. No proxy settings are needed on the workers: the address is
  read only from a token the worker has verified.
- **Trust**: whoever holds `INTERNAL_SERVICE_KEY` can sign any call as any user. Give it only to your own nodes,
  and keep worker ports off the public network. With [per-service keys](#per-service-keys-ed25519), a node can
  only sign as itself, and only to the nodes that list its key.
- **Errors**: when a worker can't be reached, the browser sees "Microservice 'billing' is unavailable"; the
  internal URL and the transport error go to the error log (and to the browser only with debug on).
- **Attributes**: the node that owns a function checks its `#[Auth]` and `#[Permission]`. For a function with
  `#[Auth]`, the gateway already refuses visitors who aren't signed in, without sending the call.
- **Guards**: `ServerRegistry::configure(guard: ...)` on the gateway receives the function's declared name, not
  the caller's spelling, so a prefix check like `str_starts_with($fn, 'App\\Admin\\')` can't be bypassed in
  lowercase.
- **Round-Robin + Automatic Failover**: Passing multiple replica URLs to `Mesh::register()` or `LYN_SPLIT_SERVICES` distributes calls round-robin and automatically fails over to the next replica on 5xx or network failure.
- **Zero-Overhead When Unused**: Apps that don't set `LYN_SERVICE` or `LYN_SPLIT_SERVICES` pay zero routing overhead.

## Per-service keys (Ed25519)

Every node holds `INTERNAL_SERVICE_KEY`, so one compromised worker can sign calls to every other node, as any
caller and any user. Per-service keys remove that: each caller signs with its own Ed25519 secret key, and each
node lists the public keys it accepts, by caller name. A node that holds only public keys can verify calls but
can't make one. (Needs the `sodium` extension, which PHP bundles; on Windows, put
`extension=sodium` in php.ini.)

Make a keypair for each node that calls others: the gateway, and any worker that calls on to another.

```bash
vendor/bin/lyn service:keygen gateway
# LYN_SERVICE_SIGNING_KEY=...     (on the gateway only, kept secret)
# LYN_SERVICE_PUBLIC_KEYS=gateway:...   (on every node the gateway calls)
```

```bash
# Gateway: signs with its own key; no INTERNAL_SERVICE_KEY needed
LYN_SERVICE=gateway
LYN_SERVICE_SIGNING_KEY=<gateway's secret key>

# billing: accepts the gateway; also calls reports, with its own key
LYN_SERVICE=billing
LYN_SERVICE_PUBLIC_KEYS=gateway:<gateway's public key>
LYN_SERVICE_SIGNING_KEY=<billing's secret key>

# reports: accepts the gateway and billing
LYN_SERVICE=reports
LYN_SERVICE_PUBLIC_KEYS=gateway:<gateway's public key>,billing:<billing's public key>
```

How it works:

- A process with `LYN_SERVICE_SIGNING_KEY` signs all its mesh calls with it, as `ed25519.<claims>.<signature>`
  tokens (an HMAC token has two parts and no prefix, so neither can pass as the other). The claims are those of
  the HMAC tokens: `typ`, `aud`, `bh`, `jti`, `svc`, `user`/`sub`, `ip`, `iat`/`exp`, with the same 60 s TTL,
  30 s clock leeway and `preventReplay()`.
- A node with `LYN_SERVICE_PUBLIC_KEYS` accepts only those tokens, and only when they are signed by a key listed
  under the token's own caller name (`svc`): billing's key can't sign as the gateway. HMAC tokens are refused,
  even if the node also has `INTERNAL_SERVICE_KEY`. A list it can't read (a typo, a key of the wrong length)
  refuses every call rather than fall back to HMAC.
- The list is the node's allowlist of callers: leave out the ones that must not call it. `ServiceAuth`
  middleware still narrows further with `allowedServices:`, and takes `publicKeys:` to set the list in code
  (`ServiceAuth::useKeys(signingKey: ..., publicKeys: [...])` sets both for the process).
- A caller's name is its `LYN_SERVICE` (`Mesh::identify()`); list it under the same name on the nodes it calls.
- To change a key, list the old and new public keys under the same name (`gateway:<old>,gateway:<new>`), move
  the caller to the new secret key, then remove the old one.
- Set the caller's signing key and the receivers' public keys in the same deploy: a node with public keys
  refuses HMAC calls, and a node without them refuses Ed25519 calls.

What it doesn't protect against: a compromised node can still sign as itself, to every node that lists its key,
and claim any user there, since nodes trust the user their caller passes on. Keep each node's list to the
callers that need it (and `allowedServices:` where you use the middleware). Without any of these variables,
nothing changes: calls are signed and checked with `INTERNAL_SERVICE_KEY` as before.

## Common Snippets

### Manual Mesh Registration (Custom Timeouts, Retries & Prefixes)

```php
// app/boot.php
use Lyn\Config\Env;
use Lyn\Service\Mesh;

Mesh::identify('gateway');
Mesh::register(
    name: 'billing',
    url: ['http://10.0.0.11:8081/_lyn/rpc', 'http://10.0.0.12:8081/_lyn/rpc'],
    secret: Env::require('INTERNAL_SERVICE_KEY'),
    prefixes: ['App\\Billing\\'],
    timeoutSeconds: 8,
    retries: 2,
);

// Direct server-to-server call from any PHP code
$receipt = Mesh::call('billing', 'App\\Billing\\charge', [42, 1999]);
```

### Checking service tokens in your own endpoints

`ServiceAuth` checks the same tokens the workers check, as middleware for an app that only other services call:
the token must be signed with `INTERNAL_SERVICE_KEY` (or, with public keys configured, by a listed caller's
Ed25519 key), meant for this service and made for this request body. The caller's user is passed on to
`Auth::user()`.

```php
use Lyn\Service\ServiceAuth;

$app->use(new ServiceAuth(allowedServices: ['gateway']));   // audience: defaults to Mesh::selfName()

// Calling it from another service: sign the exact body you send
$body = json_encode(['report' => 7]);
$token = ServiceAuth::issue('reports', $body, Auth::user());
```

### Systemd Template for Production Split Workers

```ini
# /etc/systemd/system/lyn-billing@.service
[Unit]
Description=Lyn Billing Service Replica (%i)
After=network.target

[Service]
User=www-data
WorkingDirectory=/srv/myapp
Environment=LYN_SERVICE=billing
Environment=INTERNAL_SERVICE_KEY=replace-with-strong-secret
ExecStart=/usr/bin/php -d opcache.enable_cli=1 -S 127.0.0.1:%i -t public public/index.php
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
systemctl enable --now lyn-billing@8081 lyn-billing@8082
```
