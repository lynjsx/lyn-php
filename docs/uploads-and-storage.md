# File Uploads, Progress & Cloud Storage

Lyn provides first-class `multipart/form-data` uploads, live `0–100%` browser upload progress via `call()`, and zero-dependency `LocalDisk` + AWS SigV4 `S3Disk` storage (AWS S3, Cloudflare R2, MinIO, DigitalOcean Spaces).

## Reactive Browser Upload with Progress (Zero JS)

Add a 6th destructured slot (`$progress`, integer `0..100`) to `call()`. Passing a `File`, `Blob`, or `FormData` to `$upload(...)` streams real upload progress automatically:

```php
function AvatarUploader(): mixed
{
    [$uploaded, $status, $error, $loading, $upload, $progress] = call(
        '/api/upload',
        method: 'POST',
        lazy: true,
    );

    return (
        <div>
            <input
                type="file"
                accept="image/*"
                onChange={(e) => {
                    if (e.target.files[0]) {
                        $upload(e.target.files[0]);
                    }
                }}
            />
            {$loading ? <progress value={$progress} max="100">{$progress}%</progress> : null}
            {$error !== null ? <p class="error">{$error}</p> : null}
            {$uploaded !== null ? <img src={$uploaded['url']} alt="Avatar" /> : null}
        </div>
    );
}
```

## Multipart `#[Route]` Endpoint

Type-hint `UploadedFile $file` (matching the form field name) or `Request $req`:

```php
use Lyn\Http\UploadedFile;
use Lyn\Route;
use Lyn\Storage\Storage;

#[Route('/api/upload', method: 'POST')]
function upload_avatar(UploadedFile $file, string $caption = ''): array
{
    $file->validate(
        maxBytes: 5_000_000,
        allowedMimes: ['image/*'],
        allowedExtensions: ['png', 'jpg', 'jpeg', 'webp'],
    );
    $path = $file->store('avatars');
    return ['path' => $path, 'url' => Storage::url($path), 'caption' => $caption];
}
```

For multi-file inputs (`photos[]`), inject `Request $req` and call `$req->files('photos')`.

### What Lyn checks, and what you check

- **Only your own site can post.** A browser upload whose `Sec-Fetch-Site` or `Origin` says it comes from
  another site is a `403` (see [endpoints](endpoints.md)): a page elsewhere can't upload with your visitor's
  cookies.
- **`$file->mimeType` is read from the file's bytes**, for `POST` uploads (`$_FILES`) and for `PUT`/`PATCH`
  bodies Lyn parses itself. The type the browser declared is ignored: `shell.php` sent as `image/png` is
  `text/x-php`. This needs PHP's `fileinfo` extension; without it the declared type is all there is. It is on by default,
  except in PHP for Windows: put `extension=fileinfo` in php.ini there.
- **`allowedMimes: ['image/*']` doesn't let SVG in.** An SVG can run scripts when opened from your site; name
  `'image/svg+xml'` on its own to accept it, and serve it as a download.
- **`store()` picks the extension from the type**, not from the name the client sent: a PNG is saved as
  `.png` whatever it was called, and a GIF with PHP inside named `x.phtml` as `.gif`. A type Lyn doesn't
  know keeps the client's extension, unless a web server could run it or a browser would open it as a page
  of your site (`php`, `phtml`, `phar`, `html`, `svg`, `.htaccess`...): then `.bin`. `$file->safeExtension()`
  tells you which. `storeAs()` and `moveTo()` use the name you give them, so don't build it from
  `$file->name`.
- **The default `local` disk is `<project>/storage`**, beside `public/` and never inside it: under PHP-FPM or
  Apache the working directory is `public/`, and files there are served as they are, so an uploaded `.php`
  would run. To give uploads public URLs, configure a `LocalDisk` whose folder your web server serves
  without running PHP in it, or send files from an endpoint after checking who asks.

### How large a file can be

Lyn takes multipart bodies of up to 50 MB, but PHP drops a `POST` upload larger than php.ini's
`upload_max_filesize` (2 MB by default) before Lyn sees it, and a body larger than `post_max_size` (8 MB) is
dropped whole. Raise both for larger files, in php.ini or on the command line
(`php -d upload_max_filesize=20M -d post_max_size=21M ...`). A file PHP dropped fails `validate()` with a
message that says so:

```php
// With upload_max_filesize=2M, a 3 MB file:
$file->validate(maxBytes: 10_000_000);
// "File exceeds the server's maximum upload size (2M, upload_max_filesize in php.ini)."
$file->validate(maxBytes: 1_048_576);
// "File exceeds maximum allowed size of 1 MB." (as for a 1.5 MB file PHP let through)
```

## Local & S3 / R2 / MinIO Storage

```php
use Lyn\Storage\LocalDisk;
use Lyn\Storage\S3Disk;
use Lyn\Storage\Storage;

Storage::configure([
    'local' => new LocalDisk(__DIR__ . '/storage', '/storage', signingKey: env('APP_KEY')),
    's3' => new S3Disk(
        bucket: env('S3_BUCKET'),
        region: env('S3_REGION', 'auto'),
        accessKey: env('S3_ACCESS_KEY'),
        secretKey: env('S3_SECRET_KEY'),
        endpoint: env('S3_ENDPOINT'), // Cloudflare R2 / MinIO / AWS
        publicUrl: env('S3_PUBLIC_URL'),
    ),
], default: 'local');

// Put, get, delete, list, and presigned temporary URLs (GET download or PUT direct upload):
Storage::put('invoices/2026.pdf', $pdfBytes, ['Content-Type' => 'application/pdf'], disk: 's3');
$downloadUrl = Storage::temporaryUrl('invoices/2026.pdf', ttlSeconds: 900, method: 'GET', disk: 's3');
$directPutUrl = Storage::temporaryUrl('uploads/raw.mp4', ttlSeconds: 300, method: 'PUT', disk: 's3');
```

Keys are cleaned the same way on both disks, so a path means the same object whichever disk you use:
backslashes become `/`, empty and `.` segments are dropped (`/docs/./a//b.txt` is `docs/a/b.txt`), and a `..`
segment throws `InvalidArgumentException`. On S3 a `..` key would be stored as written, but browsers collapse `..`
in URLs, so its `url()` would point at a different object. `list()` on S3 follows continuation tokens, so it
returns every key under the prefix, not just the first 1,000; a bucket with many keys takes one request per 1,000.
