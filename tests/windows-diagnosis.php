<?php
// TEMPORARY: is it the knock at the port or the first page that fails?
require dirname(__DIR__) . '/src/Autoloader.php'; \Lyn\Autoloader::register(); require __DIR__ . '/Assert.php'; require __DIR__ . '/Os.php';
if (PHP_OS_FAMILY === 'Windows') { require __DIR__ . '/windows.php'; }
use Lyn\Tests\{Assert, Os}; use Lyn\Dev\HmrBinary;
$dir = sys_get_temp_dir() . '/diag' . bin2hex(random_bytes(3)); mkdir($dir . '/ui/pages', 0777, true);
file_put_contents($dir . '/plain.php', '<?php echo "plain";');
file_put_contents($dir . '/lyn.json', '{"name":"Diag","sources":{"ui":"Diag\\\\Ui"}}');
file_put_contents($dir . '/ui/pages/Index.lyn', "<?php\nnamespace Diag\\Ui\\Pages;\nfunction Index(): mixed\n{\n    return <p>page</p>;\n}\n");
function get(int $port): string {
    $t = microtime(true); $s = @stream_socket_client("tcp://127.0.0.1:$port", $no, $why, 5);
    if (!$s) { return "no connection: $no $why"; }
    stream_set_timeout($s, 15); fwrite($s, "GET / HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nConnection: close\r\n\r\n"); $all = '';
    while (!feof($s)) { $part = fread($s, 8192); if ($part === false || ($part === '' && (stream_get_meta_data($s)['timed_out'] ?? false))) { $all .= '[timeout]'; break; } $all .= $part; }
    return sprintf('%.2fs %d bytes %s', microtime(true) - $t, strlen($all), json_encode(substr($all, 0, 40)));
}
foreach (['plain' => fn ($p) => [Assert::php(), '-S', "127.0.0.1:$p", $dir . '/plain.php'], 'serve' => fn ($p) => [Assert::php(), dirname(__DIR__) . '/bin/lyn', 'serve', $dir . '/lyn.json', "--port=$p"]] as $what => $command) {
    foreach (['no knock', 'knock', 'knock and 2 s', 'knock with a request'] as $how) {
        $port = HmrBinary::freePort(); $log = "$dir/$what.log"; @unlink($log);
        $server = proc_open($command($port), [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, ['LYN_HMR_BIN' => '/nowhere'] + getenv());
        if ($how === 'no knock') { sleep(5); }
        else { for ($i = 0; $i < 300 && !($up = @fsockopen('127.0.0.1', $port)); $i++) { usleep(50000); } if ($how === 'knock with a request') { fwrite($up, "GET / HTTP/1.0\r\n\r\n"); stream_get_contents($up); } fclose($up); if ($how === 'knock and 2 s') { sleep(2); } }
        echo "$what, $how: ", get($port), ' | ', get($port), "\n"; Os::stop($server);
    }
    echo file_get_contents($log), "\n";
}
