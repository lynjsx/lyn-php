# Cache: keep slow results for a while

```php
<?php
// ui/pages/Rates.lyn: the page at /rates
namespace App\Ui\Pages;

use Lyn\Cache\Cache;

function fetch_rates(): array
{
    sleep(1); // a slow API
    return ['EUR' => 0.92, 'GBP' => 0.79];
}

function Rates(): mixed
{
    $rates = Cache::remember('fx:usd', 300, fn () => fetch_rates()); // at most once in 5 minutes
    return <p>1 USD = {$rates['EUR']} EUR</p>;
}
```

There is nothing to set up: values are files in the project's cache folder. In a Laravel app they go to the app's own
cache (`config/cache.php`).

## Forget a value when the data changes

```php
function product(int $id): ?array
{
    return Cache::remember("product:{$id}", 3600, fn () => db('products')->find($id));
}

#[Auth('admin')]
function rename_product(int $id, string $name): void
{
    db('products')->where('id', $id)->update(['name' => $name]);
    Cache::forget("product:{$id}"); // after the write: before it, another request could keep the old row again
}
```

## Put the visitor in the key

```php
Cache::remember('orders', 60, fn () => my_orders());                // wrong: everyone gets the first visitor's orders
Cache::remember('orders:' . Auth::id(), 60, fn () => my_orders());  // each user has their own
```

The same goes for the language, the page number and everything else the result depends on.

## Choose a store

```php
// app/boot.php (the "bootstrap" of lyn.json)
use Lyn\Cache\Cache;

if (env('REDIS_URL')) {
    Cache::useRedis(env('REDIS_URL'), 'shop:');   // redis://:password@10.0.0.5:6379/0, or rediss://... for TLS
}
```

| Call | Who shares it | Notes |
| --- | --- | --- |
| (none) | This machine's PHP processes | Files in `.lyn-cache/data`, readable by one account: run the web server, the queue worker and cron as the same user |
| `Cache::useFiles($dir)` | This machine's PHP processes | The same in a folder you choose, outside the web root |
| `Cache::useApcu('shop:')` | This machine's PHP-FPM workers | Fastest. Needs `ext-apcu`; gone when PHP-FPM restarts; commands don't see it |
| `Cache::useRedis($url, 'shop:')` | Every server | Redis or Valkey; no extension needed |
| `Cache::useStore($store)` | You decide | Any object with the five methods of `Lyn\Cache\Store` |

`lyn clear` deletes compiled files and leaves the cache; `Cache::flush()` empties it.

## Count

```php
function may_send_reset(string $email): bool
{
    return Cache::increment('reset:' . strtolower($email), 1, 3600) <= 3; // 3 an hour
}
```

Requests that count at the same moment all count. The number keeps the time it got first. For a whole server function,
[`#[RateLimit]`](auth-and-middleware.md) is shorter.

## Run a scheduled task on one of several servers

```php
Cache::useRedis(env('REDIS_URL'), 'shop:');
Schedule::call(fn () => send_daily_digest(), 'daily-digest')->dailyAt('08:30')->onOneServer();
```

## Test

```php
$cache = Cache::fake();            // an empty cache in memory
rename_product(1, 'Gyokuro');
Assert::same(null, $cache->get('product:1'));
```

## Reference

| Call | Gives |
| --- | --- |
| `Cache::remember($key, $seconds, $make)` | The kept value, or `$make()`'s. An exception keeps nothing; nor does `null` |
| `Cache::get($key, $default = null)` | The value, or `$default` |
| `Cache::has($key)` | Whether there is one |
| `Cache::put($key, $value, $seconds = null)` | `false` when the store couldn't take it. `null` seconds: until it is forgotten |
| `Cache::forget($key)`, `Cache::flush()` | `false` when the store couldn't be reached |
| `Cache::increment($key, $by = 1, $seconds = null)` | The new number. Throws when the store can't be reached |

- **What can be kept:** strings (UTF-8), numbers, booleans and arrays of them, as JSON. An object is an error: keep
  `$model->toArray()`.
- **When the store is down**, `remember()` runs the function every time and the error log says so once. Pages get
  slower, not broken.
- **Many misses at once** each run the function. For very slow work, let a [scheduled task](schedule.md) call
  `Cache::put()` and pages `Cache::get()`.
- **Studio** (Overview → Cache) lists keys, sizes and the time left, and can forget one or all. It doesn't show values.
