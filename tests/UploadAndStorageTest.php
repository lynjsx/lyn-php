<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Http\Request;
use Lyn\Http\UploadedFile;
use Lyn\Project;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Storage\LocalDisk;
use Lyn\Storage\S3Disk;
use Lyn\Storage\Storage;
use Lyn\Validation\ValidationError;

final class UploadAndStorageTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testUploadedFileAndLocalDisk();
            $this->testMultipartRequestAndEndpoint();
            $this->testS3DiskSigV4();
            $node = Os::node();
            if ($node !== '') {
                $this->testBrowserUploadProgress($node);
            }
        } finally {
            Storage::reset();
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testUploadedFileAndLocalDisk(): void
    {
        $disk = Storage::fake('local', 'secret-sign-key');
        $this->dirs[] = $disk->root();

        $file = UploadedFile::fake('avatar.png', 'PNGDATA123', 'image/png');
        Assert::true($file->isValid());
        Assert::same('png', $file->extension());
        Assert::same(10, $file->size);
        Assert::same(hash('sha256', 'PNGDATA123'), $file->hash());
        Assert::same('avatar.png', $file->toArray()['name']);

        // Validation rules
        $file->validate(maxBytes: 1024, allowedMimes: ['image/*'], allowedExtensions: ['png', 'jpg']);
        Assert::throws(
            static fn () => $file->validate(maxBytes: 5),
            'maximum allowed size',
            ValidationError::class,
        );
        Assert::throws(
            static fn () => $file->validate(allowedMimes: ['application/pdf']),
            'Unsupported file type',
            ValidationError::class,
        );
        Assert::throws(
            static fn () => $file->validate(allowedExtensions: ['jpg']),
            'not allowed',
            ValidationError::class,
        );

        // Store on LocalDisk
        $storedPath = $file->store('avatars');
        Assert::true(str_starts_with($storedPath, 'avatars/') && str_ends_with($storedPath, '.png'));
        Assert::true(Storage::exists($storedPath));
        Assert::same('PNGDATA123', Storage::get($storedPath));
        Assert::same(10, Storage::size($storedPath));
        Assert::same([$storedPath], Storage::list('avatars'));
        Assert::contains('/storage/avatars/', Storage::url($storedPath));

        // Signed temporary URL verification
        $signed = $disk->temporaryUrl($storedPath, 300, 'GET');
        parse_str((string) parse_url($signed, PHP_URL_QUERY), $q);
        Assert::true($disk->verifyTemporaryUrl($storedPath, (int) $q['expires'], (string) $q['signature'], 'GET'));
        Assert::true(!$disk->verifyTemporaryUrl($storedPath, (int) $q['expires'], (string) $q['signature'], 'PUT'), 'wrong method rejected');
        Assert::true(!$disk->verifyTemporaryUrl($storedPath, (int) $q['expires'], (string) $q['signature'], 'GET', now: (int) $q['expires'] + 10), 'expired URL rejected');

        // Path traversal blocked
        Assert::throws(static fn () => Storage::put('../escape.txt', 'nope'), 'path traversal');
        Assert::true(Storage::delete($storedPath));
        Assert::true(!Storage::exists($storedPath));

        // moveTo works directly
        $dest = $this->tempDir() . '/moved/pic.png';
        $file->moveTo($dest);
        Assert::same('PNGDATA123', file_get_contents($dest));
    }

    private function testMultipartRequestAndEndpoint(): void
    {
        $disk = Storage::fake('local', 'ep-key');
        $this->dirs[] = $disk->root();

        $boundary = '----LynBoundary1234';
        // A part's type is read from its bytes, not from its Content-Type line: these are a PNG's first bytes
        $png = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0RAW_PNG_BYTES";
        $body = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"caption\"\r\n\r\n"
            . "Team Photo\r\n"
            . "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"team.png\"\r\n"
            . "Content-Type: image/png\r\n\r\n"
            . "{$png}\r\n"
            . "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"gallery[]\"; filename=\"a.jpg\"\r\n"
            . "Content-Type: image/jpeg\r\n\r\n"
            . "JPG_A\r\n"
            . "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"gallery[]\"; filename=\"b.jpg\"\r\n"
            . "Content-Type: image/jpeg\r\n\r\n"
            . "JPG_B\r\n"
            . "--{$boundary}--\r\n";

        $req = new Request('POST', '/api/upload', [], ['content-type' => "multipart/form-data; boundary={$boundary}"], $body);
        Assert::same('Team Photo', $req->input('caption'));
        Assert::true($req->hasFile('file'));
        Assert::same('team.png', $req->file('file')?->name);
        Assert::same($png, $req->file('file')?->contents());
        Assert::same(2, count($req->files('gallery')));
        Assert::same('JPG_B', $req->files('gallery')[1]->contents());

        // Multi-file $_FILES normalization
        $norm = Request::normalizePhpFiles([
            'docs' => [
                'name' => ['a.txt', 'b.txt'],
                'tmp_name' => ['', ''],
                'type' => ['text/plain', 'text/plain'],
                'size' => [3, 4],
                'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE],
            ],
        ]);
        Assert::same(1, count($norm['docs'] ?? []));
        Assert::same('a.txt', $norm['docs'][0]->name);

        // Full #[Route] endpoint accepting UploadedFile + form field + Request
        $dir = $this->tempDir();
        mkdir($dir . '/ui/Pages', 0777, true);
        mkdir($dir . '/ui/Api', 0777, true);
        file_put_contents($dir . '/ui/Pages/Index.lyn', "<?php\nnamespace Up\\Ui\\Pages;\nfunction Index(): mixed { return <p>ok</p>; }\n");
        file_put_contents($dir . '/ui/Api/Upload.lyn', <<<'PHP'
<?php
namespace Up\Ui\Api;

use Lyn\Http\Request;
use Lyn\Http\UploadedFile;
use Lyn\Route;
use Lyn\Storage\Storage;

#[Route('/api/upload', method: 'POST')]
function upload_typed(UploadedFile $file, string $caption = ''): array
{
    $file->validate(maxBytes: 1024 * 1024, allowedMimes: ['image/*']);
    $path = $file->storeAs('uploads/' . $file->name);
    return ['path' => $path, 'caption' => $caption, 'size' => $file->size, 'url' => Storage::url($path)];
}

#[Route('/api/upload-req', method: 'POST')]
function upload_via_request(Request $req): array
{
    return [
        'caption' => $req->input('caption'),
        'galleryCount' => count($req->files('gallery')),
        'fileName' => $req->file('file')?->name,
    ];
}
PHP);

        $project = new Project([$dir . '/ui' => 'Up\\Ui'], $dir . '/.lyn-cache', $dir, pages: $dir . '/ui/Pages');
        $app = new App($project);

        $res1 = $app->handle('POST', '/api/upload', ['content-type' => "multipart/form-data; boundary={$boundary}"], $body);
        Assert::same(200, $res1->status, "Typed upload endpoint failed: {$res1->body}");
        $d1 = json_decode($res1->body, true);
        Assert::same('uploads/team.png', $d1['path'] ?? null);
        Assert::same('Team Photo', $d1['caption'] ?? null);
        Assert::same($png, Storage::get('uploads/team.png'));

        $res2 = $app->handle('POST', '/api/upload-req', ['content-type' => "multipart/form-data; boundary={$boundary}"], $body);
        Assert::same(200, $res2->status, "Request upload endpoint failed: {$res2->body}");
        $d2 = json_decode($res2->body, true);
        Assert::same(2, $d2['galleryCount'] ?? 0);
        Assert::same('team.png', $d2['fileName'] ?? null);
    }

    private function testS3DiskSigV4(): void
    {
        $requests = [];
        $store = [];
        $s3 = new S3Disk(
            bucket: 'lyn-uploads',
            region: 'auto',
            accessKey: 'AKIA_TEST_KEY',
            secretKey: 'SECRET_TEST_KEY',
            endpoint: 'https://r2.example.com',
            pathStyle: true,
            publicUrl: 'https://cdn.example.com',
            httpSender: static function (string $method, string $url, array $headers, string $body) use (&$requests, &$store): array {
                $requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
                $path = (string) parse_url($url, PHP_URL_PATH);
                $key = ltrim(substr($path, strlen('/lyn-uploads')), '/');
                if ($method === 'PUT') {
                    $store[$key] = $body;
                    return ['status' => 200, 'headers' => [], 'body' => ''];
                }
                if ($method === 'GET' && $key === '') {
                    $xml = '<ListBucketResult>';
                    foreach (array_keys($store) as $k) {
                        $xml .= '<Contents><Key>' . htmlspecialchars($k, ENT_XML1) . '</Key></Contents>';
                    }
                    return ['status' => 200, 'headers' => [], 'body' => $xml . '</ListBucketResult>'];
                }
                if ($method === 'GET') {
                    return isset($store[$key])
                        ? ['status' => 200, 'headers' => [], 'body' => $store[$key]]
                        : ['status' => 404, 'headers' => [], 'body' => ''];
                }
                if ($method === 'HEAD') {
                    return isset($store[$key])
                        ? ['status' => 200, 'headers' => ['content-length' => (string) strlen($store[$key])], 'body' => '']
                        : ['status' => 404, 'headers' => [], 'body' => ''];
                }
                if ($method === 'DELETE') {
                    unset($store[$key]);
                    return ['status' => 204, 'headers' => [], 'body' => ''];
                }
                return ['status' => 400, 'headers' => [], 'body' => ''];
            },
        );

        Assert::true($s3->put('docs/hello.txt', 'hello r2', ['Content-Type' => 'text/plain']));
        Assert::contains('AWS4-HMAC-SHA256 Credential=AKIA_TEST_KEY/', $requests[0]['headers']['Authorization']);
        Assert::same(hash('sha256', 'hello r2'), $requests[0]['headers']['x-amz-content-sha256']);
        Assert::true($s3->exists('docs/hello.txt'));
        Assert::same(8, $s3->size('docs/hello.txt'));
        Assert::same('hello r2', $s3->get('docs/hello.txt'));
        Assert::same(['docs/hello.txt'], $s3->list('docs/'));
        Assert::same('https://cdn.example.com/docs/hello.txt', $s3->url('docs/hello.txt'));

        $presignedPut = $s3->temporaryUrl('docs/direct.png', 600, 'PUT', now: 1700000000);
        Assert::contains('https://r2.example.com/lyn-uploads/docs/direct.png?', $presignedPut);
        Assert::contains('X-Amz-Algorithm=AWS4-HMAC-SHA256', $presignedPut);
        Assert::contains('X-Amz-Expires=600', $presignedPut);
        Assert::contains('X-Amz-Signature=', $presignedPut);

        Assert::true($s3->delete('docs/hello.txt'));
        Assert::same(null, $s3->get('docs/hello.txt'));
    }

    private function testBrowserUploadProgress(string $node): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/ui/Pages', 0777, true);
        file_put_contents($dir . '/ui/Pages/Index.lyn', <<<'PHP'
<?php
namespace UpProg\Ui\Pages;

function Index(): mixed
{
    [$res, $status, $err, $loading, $upload, $progress, , $code] = call('/api/upload', method: 'POST', lazy: true, credentials: 'include', headers: ['X-Upload' => '1']);
    return <section>
        <p class="code">{$code}</p>
        <p class="out">{$status}|{$loading ? '1' : '0'}|{$progress}|{$err ?? ''}|{json_encode($res)}</p>
        <button class="go" onClick={() => $upload(window.__mockFile)}>Upload</button>
        <button class="unnamed" onClick={() => $upload('/api/empty', window.__mockUnnamedBlob)}>Unnamed</button>
        <button class="nobody" onClick={() => $upload('/api/empty')}>NoBody</button>
        <button class="err" onClick={() => $upload('/api/fail', window.__mockForm)}>Fail</button>
        <button class="abort" onClick={() => $upload('/api/slow', window.__mockForm)}>Slow</button>
    </section>;
}
PHP);

        $project = new Project([$dir . '/ui' => 'UpProg\\Ui'], $dir . '/.lyn-cache', $dir, pages: $dir . '/ui/Pages');
        $app = new App($project);
        $page = $app->handle('GET', '/');
        Assert::same(200, $page->status, $page->body);
        Assert::contains('"progress":0', $page->body);

        $pagesJson = json_encode(['/' => ['status' => 200, 'headers' => $page->headers, 'body' => $page->body]], JSON_UNESCAPED_SLASHES);
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js', JSON_UNESCAPED_SLASHES);
        $runtime = json_encode(BrowserRuntime::path(), JSON_UNESCAPED_SLASHES);

        $js = <<<JS
'use strict';
const assert = require('node:assert');
const { installBrowser } = require({$browser});
const b = installBrowser({$pagesJson}, '/');
const origErr = console.error;
console.error = () => {};

const progressLog = [];
let sentBody = null;
let xhrWithCreds = false;
let xhrHeaders = {};
let abortedXhr = 0;

global.XMLHttpRequest = class MockXHR {
  constructor() { this.upload = {}; this.status = 0; this.responseText = ''; this._headers = {}; }
  open(method, url) { this.method = method; this.url = url; }
  setRequestHeader(k, v) { this._headers[k] = v; }
  getResponseHeader(k) { return this.url === '/api/empty' ? null : (k.toLowerCase() === 'content-type' ? 'application/json' : null); }
  abort() {
    abortedXhr++;
    clearTimeout(this._t);
    this.onabort && this.onabort();
  }
  send(body) {
    sentBody = body;
    xhrWithCreds = !!this.withCredentials;
    xhrHeaders = this._headers;
    if (this.url === '/api/fail') {
      setTimeout(() => this.onerror && this.onerror(), 5);
      return;
    }
    if (this.url === '/api/empty') {
      setTimeout(() => { this.status = 204; this.responseText = ''; this.onload && this.onload(); }, 5);
      return;
    }
    if (this.url === '/api/slow') {
      this._t = setTimeout(() => { this.status = 200; this.responseText = '{"ok":true}'; this.onload && this.onload(); }, 80);
      return;
    }
    setTimeout(() => {
      this.upload.onprogress && this.upload.onprogress({ lengthComputable: true, loaded: 50, total: 100 });
      progressLog.push(50);
    }, 5);
    setTimeout(() => {
      this.status = 201;
      this.responseText = JSON.stringify({ stored: 'avatars/pic.png' });
      this.onload && this.onload();
    }, 20);
  }
};

global.window.__mockFile = new Blob(['IMG'], { type: 'image/png' });
global.window.__mockFile.name = 'pic.png';
global.window.__mockUnnamedBlob = new Blob(['RAW']);
global.window.__mockForm = new FormData();
global.window.__mockForm.append('k', 'v');

b.start({$runtime});
const settle = (ms) => new Promise((r) => setTimeout(r, ms));
const click = (sel) => b.$(sel).dispatchEvent({ type: 'click', button: 0 });
const txt = (sel) => b.$(sel).textContent;

(async () => {
  assert.strictEqual(txt('p[class="out"]'), 'idle|0|0||null');
  click('button[class="go"]');
  await settle(12);
  assert.strictEqual(txt('p[class="out"]'), 'loading|1|50||null', 'live 50% upload progress streamed to \$progress');
  await settle(25);
  assert.strictEqual(txt('p[class="out"]'), 'success|0|100||{"stored":"avatars\\\\/pic.png"}');
  assert.strictEqual(txt('p[class="code"]'), '201', "the XHR response's status in \$code");
  assert.ok(sentBody instanceof FormData, 'Blob/File automatically wrapped in FormData');
  assert.strictEqual(xhrWithCreds, true, 'credentials include propagated to XHR');
  assert.strictEqual(xhrHeaders['X-Upload'], '1', 'custom headers propagated to XHR');
  assert.strictEqual(xhrHeaders['Content-Type'], undefined, 'FormData lets browser set multipart boundary');

  // Unnamed Blob + 204 empty XHR + no-body XHR
  click('button[class="unnamed"]');
  await settle(20);
  assert.strictEqual(txt('p[class="out"]'), 'success|0|100||null');
  assert.strictEqual(txt('p[class="code"]'), '204');
  click('button[class="nobody"]');
  await settle(20);
  assert.strictEqual(txt('p[class="out"]'), 'success|0|100||null');

  // Abort in-flight XHR when a newer request starts
  click('button[class="abort"]');
  await settle(5);
  click('button[class="err"]');
  await settle(25);
  assert.ok(abortedXhr >= 1, 'previous XHR aborted');
  assert.strictEqual(txt('p[class="out"]'), 'error|0|0|Network error|null');
  assert.strictEqual(txt('p[class="code"]'), '0', 'a network error gives 0');
})().catch((e) => { origErr(e && e.stack || e); process.exit(1); });
JS;
        $jsFile = $this->tempDir() . '/upload_prog.js';
        file_put_contents($jsFile, $js);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($jsFile) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "Upload progress browser test failed:\n" . implode("\n", $out));
    }

    private function tempDir(): string
    {
        $d = sys_get_temp_dir() . '/lyn_upload_' . bin2hex(random_bytes(4));
        mkdir($d, 0777, true);
        $this->dirs[] = $d;
        return $d;
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir . '/' . $e;
            is_dir($p) ? self::rmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
