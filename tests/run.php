<?php

/**
 * php tests/run.php [--server=/path/to/server.php] [--filter=text]
 *
 * Every test starts the server on a free port with tests/App.php and talks to it over real sockets.
 */

$options = getopt('', ['server:', 'filter:']);
$server  = realpath($options['server'] ?? __DIR__ . '/../server.php');
$filter  = $options['filter'] ?? '';
$tests   = [];

function test(string $name, callable $run): void
{
    global $tests;
    $tests[$name] = $run;
}

function check(bool $ok, string $what, mixed $got = null): void
{
    if (!$ok) throw new Exception($what . (func_num_args() > 2 ? ', got ' . substr(var_export($got, true), 0, (int) (getenv("LONG") ?: 300)) : ''));
}

function same(mixed $expected, mixed $got, string $what): void
{
    check($expected === $got, "$what: expected " . substr(var_export($expected, true), 0, 200), $got);
}

final class Server
{
    public int $port;
    public int $pid;
    public string $dir;
    private $process;
    private array $started = [];
    private static array $all = [];

    public static function stopAll(): void
    {
        foreach (self::$all as $server) $server->stop();
        self::$all = [];
    }

    public function __construct(int $workers = 2, int $maxRequests = 100000, array $extra = [], array $php = [], private ?array $config = null)
    {
        global $server;
        $probe      = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->dir = sys_get_temp_dir() . '/server-test-' . getmypid() . '-' . $this->port;
        mkdir($this->dir);
        copy(__DIR__ . '/App.php', "$this->dir/App.php");
        $this->version('one');
        if ($config !== null) $this->config($config);

        $this->start($workers, $maxRequests, $extra, $php);
        self::$all[] = $this;
        for ($i = 0; $i < 100; $i++) {
            if ($socket = @stream_socket_client($this->address($extra), $errno, $error, 1)) {
                fclose($socket);
                if (is_file("$this->dir/boots") && count(file("$this->dir/boots")) >= 1) break;
            }
            usleep(50_000);
        }
        usleep(100_000);
        $this->started = $this->processes();
    }

    private function address(array $extra): string
    {
        foreach ($extra as $option) if (str_starts_with($option, '--listen=unix:')) return 'unix://' . substr($option, 14);
        return "tcp://127.0.0.1:$this->port";
    }

    private function start(int $workers, int $maxRequests, array $extra, array $php): void
    {
        global $server;
        $log           = ['file', "$this->dir/log", 'a'];
        $arguments     = $this->config === null ? [$this->port, $workers, $maxRequests] : ["$this->dir/server.json"];
        $this->process = proc_open([PHP_BINARY, ...$php, $server, ...$arguments, ...$extra], [['file', '/dev/null', 'r'], $log, $log], $pipes, $this->config === null ? $this->dir : '/');
        $this->pid     = proc_get_status($this->process)['pid'];
    }

    /** After a kill, with the same configuration. */
    public function again(): void
    {
        proc_close($this->process);
        $this->start(0, 0, [], []);
        until(fn() => ($socket = @stream_socket_client($this->address([]), $errno, $error, 1)) && fclose($socket));
        array_push($this->started, ...$this->processes());
    }

    public function config(array $config): void
    {
        file_put_contents("$this->dir/server.json", json_encode($config + ['listen' => "127.0.0.1:$this->port"]));
    }

    public function version(string $version): void
    {
        file_put_contents("$this->dir/version.php", "<?php return '$version';");
    }

    public function log(): string
    {
        return (string) file_get_contents("$this->dir/log");
    }

    public function running(): bool
    {
        return proc_get_status($this->process)['running'];
    }

    /** All processes below the server, itself included. */
    public function processes(): array
    {
        $all = $new = [$this->pid];
        while ($new) {
            $children = [];
            foreach ($new as $pid) $children = array_merge($children, preg_split('/\s+/', (string) @file_get_contents("/proc/$pid/task/$pid/children"), -1, PREG_SPLIT_NO_EMPTY));
            $new = array_map('intval', $children);
            $all = array_merge($all, $new);
        }
        return $all;
    }

    public function stop(): void
    {
        // The ones from the start too: a server that lost its parent process is not below it any more.
        foreach ([...$this->processes(), ...$this->started] as $pid) @posix_kill($pid, SIGKILL);
        proc_close($this->process);
        foreach (glob("$this->dir/*") as $file) unlink($file);
        rmdir($this->dir);
    }

    public function connect()
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:$this->port", $errno, $error, 3);
        check((bool) $socket, "connect failed: $error");
        return $socket;
    }

    /** One request on its own connection. */
    public function get(string $target, array $headers = [], string $method = 'GET', string $body = '', float $timeout = 3): object
    {
        $socket = $this->connect();
        send($socket, $target, [...$headers, 'Connection: close'], $method, $body);
        $response = receive($socket, $timeout, $method === 'HEAD');
        fclose($socket);
        return $response;
    }

    public function raw(string $data, float $timeout = 3): object
    {
        $socket = $this->connect();
        fwrite($socket, $data);
        return receive($socket, $timeout);
    }
}

function send($socket, string $target, array $headers = [], string $method = 'GET', string $body = ''): void
{
    $lines = ["$method $target HTTP/1.1", 'Host: test', ...$headers];
    if ($body !== '') $lines[] = 'Content-Length: ' . strlen($body);
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
}

/** Reads one response, by its Content-Length. status 0: none came. */
function receive($socket, float $timeout = 3, bool $head = false): object
{
    static $rest = [];
    $id   = get_resource_id($socket);
    $data = $rest[$id] ?? '';
    unset($rest[$id]);
    $end   = microtime(true) + $timeout;
    $total = null;
    stream_set_blocking($socket, false);
    while (true) {
        if ($total === null && ($split = strpos($data, "\r\n\r\n")) !== false) {
            $total = $split + 4 + (!$head && preg_match('/^content-length:\s*(\d+)/im', substr($data, 0, $split), $m) ? (int) $m[1] : 0);
        }
        if ($total !== null && strlen($data) >= $total) break;
        $read = [$socket];
        $none = null;
        $left = $end - microtime(true);
        if ($left <= 0 || !stream_select($read, $none, $none, (int) $left, (int) (fmod($left, 1) * 1e6))) break;
        $chunk = fread($socket, 65536);
        if ($chunk === '' || $chunk === false) break;
        $data .= $chunk;
    }
    if ($total !== null && strlen($data) > $total) {
        $rest[$id] = substr($data, $total);
        $data      = substr($data, 0, $total);
    }
    [$head, $body] = explode("\r\n\r\n", $data, 2) + [1 => ''];
    return (object) ['status' => (int) substr($head, 9, 3), 'head' => $head, 'body' => $body, 'json' => json_decode($body, true), 'complete' => $total !== null && strlen($data) === $total];
}

/** Runs $work in child processes. The returned function waits for them and gives their results. */
function parallel(int $count, callable $work): Closure
{
    $pipes = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if (pcntl_fork() === 0) {
            fclose($pair[0]);
            try {
                $result = $work($i);
            } catch (Throwable $e) {
                $result = $e->getMessage();
            }
            fwrite($pair[1], json_encode($result));
            fclose($pair[1]);
            posix_kill(getmypid(), SIGKILL); // no shutdown code of the parent
        }
        fclose($pair[1]);
        $pipes[] = $pair[0];
    }
    return function () use ($pipes): array {
        $results = array_map(fn($pipe) => json_decode(stream_get_contents($pipe), true), $pipes);
        foreach ($pipes as $_) pcntl_wait($status);
        return $results;
    };
}

/** Sends requests for $seconds and returns [answered, failed, slowest in ms]. */
function hammer(Server $server, string $target, float $seconds): array
{
    [$good, $bad, $slowest] = [0, 0, 0];
    for ($end = microtime(true) + $seconds; ($start = microtime(true)) < $end;) {
        try {
            $response = $server->get($target);
            $response->status === 200 && $response->complete ? $good++ : $bad++;
        } catch (Throwable) {
            $bad++;
        }
        $slowest = max($slowest, (microtime(true) - $start) * 1000);
    }
    return [$good, $bad, $slowest];
}

// ---------------------------------------------------------------- dispatch and processes

test('1 an idle keep-alive connection uses no CPU', function () {
    $server = new Server(1);
    $socket = $server->connect();
    send($socket, '/info');
    same(200, receive($socket)->status, 'status');
    $ticks  = function () use ($server) {
        $sum = 0;
        foreach ($server->processes() as $pid) {
            $fields = explode(' ', substr(strrchr(file_get_contents("/proc/$pid/stat"), ')'), 2));
            $sum   += $fields[11] + $fields[12];
        }
        return $sum;
    };
    $before = $ticks();
    sleep(2);
    $used = $ticks() - $before; // 1/100 s
    check($used <= 4, 'CPU ticks used in 2 s', $used);
});

test('2 a worker that reaches maxRequests is replaced', function () {
    $server = new Server(2, 5);
    $pids   = [];
    for ($i = 0; $i < 60; $i++) {
        $response = $server->get('/info');
        same(200, $response->status, "status of request $i");
        $pids[$response->json['pid']] = true;
    }
    check(count($pids) >= 10, 'different workers', count($pids));
});

test('2 a worker that is killed is replaced', function () {
    $server = new Server(1);
    $pid    = $server->get('/info')->json['pid'];
    posix_kill($pid, SIGKILL);
    $response = $server->get('/info');
    same(200, $response->status, 'status');
    check($response->json['pid'] !== $pid, 'another worker answers');
});

test('3 a client that sends half a body blocks nobody', function () {
    $server = new Server(1);
    $slow   = $server->connect();
    fwrite($slow, "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\n12345");
    usleep(50_000);
    $start = microtime(true);
    same(200, $server->get('/info')->status, 'status of the other request');
    check(microtime(true) - $start < 0.5, 'it is fast');
    fwrite($slow, '67890');
    same(md5('1234567890'), receive($slow)->json['md5'] ?? null, 'the slow body');
});

test('4 two requests in one packet get two answers', function () {
    $server = new Server(1);
    $socket = $server->connect();
    fwrite($socket, "GET /echo?n=1 HTTP/1.1\r\nHost: x\r\n\r\nPOST /echo?n=2 HTTP/1.1\r\nHost: x\r\nContent-Length: 2\r\n\r\nhiGET /echo?n=3 HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
    foreach (['1', '2', '3'] as $n) same($n, receive($socket)->json['get']['n'] ?? null, 'answer');
});

test('5 a chunked body is read', function () {
    $server = new Server(1);
    $socket = $server->connect();
    fwrite($socket, "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Type: application/x-www-form-urlencoded\r\nTransfer-Encoding: chunked\r\n\r\n4\r\na[b]\r\n3;ext=1\r\n");
    usleep(50_000);
    fwrite($socket, "=xy\r\n0\r\nTrailer: 1\r\n\r\nGET /echo?after=1 HTTP/1.1\r\nHost: x\r\n\r\n");
    same(['a' => ['b' => 'xy']], receive($socket)->json['post'] ?? null, '$_POST');
    same('1', receive($socket)->json['get']['after'] ?? null, 'the request after it');
});

test('6 HEAD has no body', function () {
    $server = new Server(1);
    $socket = $server->connect();
    fwrite($socket, "HEAD /big?kb=1 HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
    stream_set_timeout($socket, 3);
    $data = stream_get_contents($socket);
    check(str_contains($data, 'Content-Length: 1024'), 'Content-Length stays');
    check(str_ends_with($data, "\r\n\r\n"), 'nothing after the headers');
});

function multipart(array $parts): string
{
    return implode('', array_map(fn($part) => "--XyZ\r\nContent-Disposition: form-data; $part[0]\r\n" . (isset($part[2]) ? "Content-Type: $part[2]\r\n" : '') . "\r\n$part[1]\r\n", $parts)) . "--XyZ--\r\n";
}

test('6 a worker that ends still answers a connection it has accepted', function () {
    $server = new Server(1, 1);
    $early  = $server->connect();
    usleep(100_000); // accepted, and nothing sent yet
    same(200, $server->get('/info')->status, 'the last request of the worker');
    usleep(100_000);
    send($early, '/info', ['Connection: close']);
    same(200, receive($early)->status, 'status of the early connection');

    $silent = $server->connect();
    usleep(100_000);
    $server->get('/info');
    $start = microtime(true);
    receive($silent, 4);
    check(microtime(true) - $start < 2, 'a silent connection does not hold the worker');
});

test('7 multipart keeps every byte of a file', function () {
    $server = new Server(1);
    foreach (["abc\n\n", "\r\n", "", "\r\n--Xy", "a--XyZb", random_bytes(200000) . "\r\n\r\n"] as $content) {
        $json = $server->get('/echo', ['Content-Type: multipart/form-data; boundary=XyZ'], 'POST', multipart([['name="f"; filename="a.txt"', base64_encode($content), 'text/plain'], ['name="raw"; filename="b"', preg_replace('/[\x80-\xff]/', '.', $content), 'x/y']]))->json;
        same(base64_encode($content), $json['files']['f']['tmp_name'] ?? null, 'encoded file');
        same(preg_replace('/[\x80-\xff]/', '.', $content), $json['files']['raw']['tmp_name'] ?? null, 'raw file');
        same(strlen($content), $json['files']['raw']['size'], 'size');
    }
    // The worker answers first and removes them after that.
    $pid  = $server->get('/info')->json['pid'];
    $left = fn() => glob(sys_get_temp_dir() . "/php_upload_{$pid}_*");
    for ($i = 0; $i < 20 && $left(); $i++) usleep(50_000);
    same([], array_values($left()), 'temporary files left');
});

test('7 multipart names and $_FILES have the shape PHP gives them', function () {
    $server = new Server(1);
    $json   = $server->get('/echo', ['Content-Type: multipart/form-data; boundary=XyZ'], 'POST', multipart([
        ['name="u[ad]"', 'x'], ['name="u[list][]"', '1'], ['name="u[list][]"', '2'], ['name="a.b"', 'dot'],
        ['name="f[a][]"; filename="C:\\dir\\1.txt"', 'one', 'text/plain'], ['name="f[a][]"; filename="2.txt"', 'three'], ['name="none"; filename=""', ''],
    ]))->json;
    same(['u' => ['ad' => 'x', 'list' => ['1', '2']], 'a_b' => 'dot'], $json['post'] ?? null, '$_POST');
    same([
        'f'    => ['name' => ['a' => ['1.txt', '2.txt']], 'full_path' => ['a' => ['C:\\dir\\1.txt', '2.txt']], 'type' => ['a' => ['text/plain', '']], 'tmp_name' => ['a' => ['one', 'three']], 'error' => ['a' => [0, 0]], 'size' => ['a' => [3, 5]]],
        'none' => ['name' => '', 'full_path' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0],
    ], $json['files'] ?? null, '$_FILES');
});

/** A form with one file of $mb megabytes, sent in pieces. $stop: leaves after so many. Returns the response. */
function upload(Server $server, int $mb, string $target = '/upload', bool $chunked = false, ?int $stop = null, int $pause = 0): ?object
{
    $head   = "--XyZ\r\nContent-Disposition: form-data; name=\"who\"\r\n\r\nme\r\n--XyZ\r\nContent-Disposition: form-data; name=\"f\"; filename=\"big.bin\"\r\n\r\n";
    $tail   = "\r\n--XyZ--\r\n";
    $socket = $server->connect();
    fwrite($socket, "POST $target HTTP/1.1\r\nHost: x\r\nConnection: close\r\nContent-Type: multipart/form-data; boundary=XyZ\r\n"
        . ($chunked ? "Transfer-Encoding: chunked\r\n\r\n" : 'Content-Length: ' . (strlen($head) + ($mb << 20) + strlen($tail)) . "\r\n\r\n"));
    $write = fn(string $data) => @fwrite($socket, $chunked ? dechex(strlen($data)) . "\r\n$data\r\n" : $data);
    $write($head);
    for ($i = 0; $i < $mb; $i++) {
        if ($i === $stop) return null;
        $write(str_repeat(chr(65 + $i % 26), 1 << 20));
        if ($pause) usleep($pause);
    }
    $write($tail);
    if ($chunked) fwrite($socket, "0\r\n\r\n");
    return receive($socket, 10);
}

function upload_hash(int $mb): string
{
    $hash = hash_init('md5');
    for ($i = 0; $i < $mb; $i++) hash_update($hash, str_repeat(chr(65 + $i % 26), 1 << 20));
    return hash_final($hash);
}

test('7 a big upload goes to the disk and not into the memory', function () {
    $server = new Server(1, extra: ['--max-body=1M', '--max-upload=64M'], php: ['-d', 'memory_limit=32M']);
    foreach ([false, true] as $chunked) {
        $json = upload($server, 60, chunked: $chunked)?->json;
        same(['who' => 'me'], $json['post'] ?? null, 'the other field');
        same([60 << 20, 0, upload_hash(60)], [$json['size'] ?? null, $json['error'] ?? null, $json['md5'] ?? null], 'the file');
        check($json['peak'] < 8 << 20, 'memory', $json['peak']);
    }
    same(413, upload($server, 70, stop: 1) ?? $server->raw("POST /upload HTTP/1.1\r\nHost: x\r\nContent-Type: multipart/form-data; boundary=XyZ\r\nContent-Length: 73400320\r\n\r\n")->status, 'more than max-upload');
    $text = multipart([['name="long"', str_repeat('x', 2 << 20)]]);
    same(413, $server->get('/upload', ['Content-Type: multipart/form-data; boundary=XyZ'], 'POST', $text)->status, 'text is held in memory: max-body');
    same(413, $server->get('/echo', [], 'POST', str_repeat('x', 2 << 20))->status, 'and so is any other body');
});

test('7 an upload that ends half way leaves no file', function () {
    $server = new Server(2, extra: ['--max-upload=64M', '--request-timeout=1', '--read-timeout=2'], php: ['-d', 'upload_tmp_dir=.']);
    $files  = fn() => count(glob("$server->dir/php_upload_*"));
    upload($server, 20, stop: 10);
    usleep(300_000);
    same(0, $files(), 'the client has left');

    $socket = $server->connect();
    fwrite($socket, "POST /upload HTTP/1.1\r\nHost: x\r\nContent-Type: multipart/form-data; boundary=XyZ\r\nContent-Length: 90000\r\n\r\n--XyZ\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a\"\r\n\r\n" . str_repeat('x', 5000));
    usleep(300_000);
    same(1, $files(), 'while it arrives');
    same(408, receive($socket, 5)->status, 'a client that stops sending');
    same(0, $files(), 'after that');

    same(0, upload($server, 2, '/upload?ms=6000')->status, 'a page that hangs');
    usleep(300_000);
    same(0, $files(), 'after the worker was killed');
});

test('7 files of a server that crashed are removed at the next start', function () {
    $server = new Server(1, php: ['-d', 'upload_tmp_dir=.']);
    foreach (['php_upload_99999999_old' => 7200, 'php_upload_99999999_new' => 10, 'php_upload_' . getmypid() . '_alive' => 7200, 'other' => 7200] as $name => $age) touch("$server->dir/$name", time() - $age);
    posix_kill($server->pid, SIGHUP);
    check(until(fn() => substr_count($server->log(), 'Workers ready') === 2), 'the reload');
    same(['other', 'php_upload_' . getmypid() . '_alive', 'php_upload_99999999_new'], array_map('basename', [...glob("$server->dir/other"), ...glob("$server->dir/php_upload_*")]), 'what is left');
});

test('16 a reload waits for an upload', function () {
    $server = new Server(1, extra: ['--max-upload=64M', '--stop-timeout=20']);
    $wait   = parallel(1, fn() => upload($server, 14, pause: 500_000)?->json['size'] ?? null);
    sleep(1);
    posix_kill($server->pid, SIGHUP);
    same([14 << 20], $wait(), 'the file');
});

test('8 the workers end when the parent is killed', function () {
    $server    = new Server(2);
    $processes = $server->processes();
    check(count($processes) >= 3, 'processes');
    posix_kill($server->pid, SIGKILL);
    usleep(1_500_000);
    $left = array_filter(array_slice($processes, 1), fn($pid) => posix_kill($pid, 0));
    foreach ($left as $pid) posix_kill($pid, SIGKILL);
    same([], array_values($left), 'processes left');
});

test('9 a slow reader gets a large response whole and blocks nobody', function () {
    $server = new Server(1);
    $slow   = $server->connect();
    send($slow, '/big?kb=16000', ['Connection: close']);
    usleep(300_000);
    $start = microtime(true);
    same(200, $server->get('/info')->status, 'status of another request');
    check(microtime(true) - $start < 0.5, 'it is fast');
    $data = '';
    while (!feof($slow) && ($chunk = fread($slow, 262144)) !== '') {
        $data .= $chunk;
        if (strlen($data) < 2_000_000) usleep(2000);
    }
    same(16000 * 1024, strlen(explode("\r\n\r\n", $data, 2)[1] ?? ''), 'body length');
    same(md5(str_repeat('0123456789abcdef', 16000 * 64)), md5(explode("\r\n\r\n", $data, 2)[1]), 'body');
});

test('10 headers that arrive in pieces are all read', function () {
    $server = new Server(1);
    $socket = $server->connect();
    foreach (["GET /echo HTTP/1.1\r\n", "Host: x\r\nX-Late: ye", "s\r\n\r", "\n"] as $piece) {
        fwrite($socket, $piece);
        usleep(30_000);
    }
    same('yes', receive($socket)->json['headers']['x-late'] ?? null, 'header');
});

// ---------------------------------------------------------------- HTTP

test('11 too much is refused with 431 and 413', function () {
    $server = new Server(1, 1000, ['--max-head=2K', '--max-body=10K']);
    same(431, $server->raw("GET / HTTP/1.1\r\nHost: x\r\nX: " . str_repeat('a', 3000) . "\r\n\r\n")->status, 'headers');
    same(431, $server->raw('GET /' . str_repeat('a', 3000))->status, 'endless request line');
    same(413, $server->raw("POST /echo HTTP/1.1\r\nHost: x\r\nContent-Length: 10241\r\n\r\n")->status, 'Content-Length');
    same(413, $server->get('/echo', [], 'POST', str_repeat('a', 2_000_000))->status, 'while the client is still sending');
    same(413, $server->raw("POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\nffff\r\n")->status, 'chunked');
    same(10240, $server->get('/echo', [], 'POST', str_repeat('a', 10240))->json['size'] ?? null, 'exactly the limit');
});

test('11 malformed and ambiguous requests get 400', function () {
    $server = new Server(1);
    foreach ([
        'no HTTP at all'            => "hello\r\n\r\n",
        'no version'                => "GET /\r\n\r\n",
        'space before the colon'    => "GET / HTTP/1.1\r\nHost : x\r\n\r\n",
        'folded header'             => "GET / HTTP/1.1\r\nHost: x\r\nA: b\r\n c\r\n\r\n",
        'bare line feed'            => "GET / HTTP/1.1\r\nHost: x\nA: b\r\n\r\n",
        'bare carriage return'      => "GET / HTTP/1.1\r\nHost: x\r\nA: b\rC: d\r\n\r\n",
        'no Host'                   => "GET / HTTP/1.1\r\nA: b\r\n\r\n",
        'length and chunked'        => "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n",
        'two lengths'               => "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\nContent-Length: 6\r\n\r\n123456",
        'negative length'           => "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\n",
        'length with a sign'        => "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: +5\r\n\r\n12345",
        'bad chunk size'            => "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n0x5\r\n12345\r\n0\r\n\r\n",
        'chunk longer than its size' => "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n2\r\n12345\r\n0\r\n\r\n",
    ] as $what => $raw) same(400, $server->raw($raw, 1.5)->status, $what);
    same(501, $server->raw("POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip, chunked\r\n\r\n", 1.5)->status, 'other encodings');
    same(200, $server->get('/info')->status, 'the server still works');
});

test('11 half a request is answered with 408', function () {
    $server = new Server(1, 1000, ['--read-timeout=1']);
    same(408, $server->raw("GET / HTTP/1.1\r\nHost: x\r\n", 4)->status, 'status');
});

test('Expect: 100-continue is answered', function () {
    $server = new Server(1);
    $socket = $server->connect();
    fwrite($socket, "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Length: 2\r\nExpect: 100-continue\r\n\r\n");
    same(100, receive($socket)->status, 'first answer');
    fwrite($socket, 'ok');
    same(2, receive($socket)->json['size'] ?? null, 'body size');
});

test('12 the application is constructed in the worker', function () {
    $server = new Server(2);
    $info   = $server->get('/info')->json;
    same($info['pid'], $info['bornIn'], 'pid of the constructor');
});

test('13 $_COOKIE is filled like PHP does it', function () {
    $server = new Server(1);
    same(['a' => 'b c+d', 'e' => '', 'n' => ['x' => '1', 0 => '2']], $server->get('/echo', ['Cookie: a=b%20c+d; n[x]=1; n[]=2; a=second; e='])->json['cookie'] ?? null, '$_COOKIE');
});

test('13 scheme and client address come from a trusted proxy only', function () {
    $headers = ['X-Real-IP: 203.0.113.9', 'X-Forwarded-Proto: https'];

    $server = new Server(1);
    $plain  = $server->get('/echo')->json['server'];
    check(!isset($plain['HTTPS']), 'no HTTPS without a proxy');
    same([(string) $server->port, '127.0.0.1'], [$plain['SERVER_PORT'], $plain['REMOTE_ADDR']], 'port and address without a proxy');
    $proxied = $server->get('/echo', $headers)->json['server'];
    same(['on', '443', '203.0.113.9'], [$proxied['HTTPS'] ?? null, $proxied['SERVER_PORT'], $proxied['REMOTE_ADDR']], 'behind a proxy');
    same('198.51.100.7', $server->get('/echo', ['X-Forwarded-For: 1.2.3.4, 198.51.100.7'])->json['server']['REMOTE_ADDR'], 'X-Forwarded-For');
    same('127.0.0.1', $server->get('/echo', ['X_Real_IP: 1.2.3.4'])->json['server']['HTTP_X_REAL_IP'] ?? '127.0.0.1', 'underscore header');

    $server = new Server(1, 1000, ['--trusted-proxies=10.0.0.0/8']);
    $server = $server->get('/echo', $headers)->json['server'];
    same([false, '127.0.0.1'], [isset($server['HTTPS']), $server['REMOTE_ADDR']], 'untrusted peer');
});

test('13 the server listens on 127.0.0.1 only', function () {
    $server = new Server(1);
    $own    = preg_match('/src (\S+)/', (string) shell_exec('ip route get 192.0.2.1 2>/dev/null'), $m) ? $m[1] : null;
    check($own !== null, 'this machine has another address to try');
    check(!@stream_socket_client("tcp://$own:$server->port", $errno, $error, 1), "not reachable on $own");
});

test('14 nothing of a request is left for the next one', function () {
    $server = new Server(1);
    foreach (['ayse', 'mehmet'] as $who) {
        [$before, $name] = $server->get("/state?who=$who")->json;
        same(200, $before[0] ?: 200, 'http_response_code() before');
        same([[], '', false], array_slice($before, 1), 'headers, session id, headers_sent() before');
        same($who, $name, 'session');
    }
    same(['kept', 'abc123'], array_slice($server->get('/state?who=kept', ['Cookie: PHPSESSID=abc123'])->json, 1), 'session by cookie');
    same(['kept', 'abc123'], array_slice($server->get('/state?who=other', ['Cookie: PHPSESSID=abc123'])->json, 1), 'the same session again');
    check($server->get('/state?who=new')->json[2] !== 'abc123', 'a visitor without a cookie gets a new session');
});

test('15 an exception is logged and not shown', function () {
    $server   = new Server(1);
    $response = $server->get('/throw');
    same(500, $response->status, 'status');
    check(!str_contains($response->body, 'secret'), 'message is not sent', $response->body);
    check(str_contains($server->log(), 'secret password'), 'message is in the log');
});

test('exit() in the application gives a 500 and a new worker', function () {
    $server = new Server(1);
    same(500, $server->get('/exit')->status, 'status');
    same(200, $server->get('/info')->status, 'next request');
});

test('unix socket', function () {
    $path   = sys_get_temp_dir() . '/server-test-' . getmypid() . '.sock';
    $server = new Server(1, 1000, ["--listen=unix:$path"]);
    $socket = @stream_socket_client("unix://$path", $errno, $error, 1);
    check((bool) $socket, 'connect');
    send($socket, '/echo', ['X-Real-IP: 203.0.113.9', 'X-Forwarded-Proto: https']);
    $json = receive($socket)->json;
    same(['203.0.113.9', 'on'], [$json['server']['REMOTE_ADDR'], $json['server']['HTTPS']], 'address and scheme');
    posix_kill($server->pid, SIGTERM);
    for ($i = 0; $i < 30 && $server->running(); $i++) usleep(100_000);
    check(!file_exists($path), 'the socket file is removed');
});

// ---------------------------------------------------------------- dispatch, signals, reload

test('fast requests stay fast next to slow ones', function () {
    $server = new Server(4);
    $slow   = parallel(2, fn() => hammer($server, '/sleep?ms=300', 3));
    usleep(200_000);
    $times = [];
    for ($i = 0; $i < 400; $i++) {
        $start = microtime(true);
        same(200, $server->get('/info')->status, 'status');
        $times[] = (microtime(true) - $start) * 1000;
        usleep(2000);
    }
    foreach ($slow() as [$good, $bad]) same([true, 0], [$good > 0, $bad], 'slow requests');
    sort($times);
    check($times[395] < 50, 'p99 in ms', $times[395]);
});

test('workers that wait are joined by more, and let go again', function () {
    $server  = new Server(2, extra: ['--max-workers=6']);
    $before  = count($server->processes());
    $started = microtime(true);
    $results = parallel(18, fn() => $server->get('/sleep?ms=500')->status)();
    $took    = microtime(true) - $started;
    same(array_fill(0, 18, 200), $results, 'answers');
    check($took < 3, 'two workers alone need 4.5 s', $took);
    same($before + 4, count($server->processes()), 'processes, never above max-workers');

    // They leave after a quiet time, and the server goes on.
    for ($i = 0; $i < 200 && count($server->processes()) > $before; $i++) usleep(100_000);
    same($before, count($server->processes()), 'processes afterwards');
    check(!str_contains($server->log(), 'died'), 'nobody died', $server->log());
    same(200, $server->get('/info')->status, 'an answer afterwards');

    // The ones that came later end with the parent too.
    parallel(18, fn() => $server->get('/sleep?ms=300')->status)();
    $all = $server->processes();
    check(count($all) > $before, 'they come again');
    posix_kill($server->pid, SIGKILL);
    for ($i = 0; $i < 50 && ($left = array_filter($all, fn($pid) => is_dir("/proc/$pid") && !str_contains((string) @file_get_contents("/proc/$pid/stat"), ') Z '))); $i++) usleep(100_000);
    same([], array_values($left), 'processes left');
});

test('the application can say how many workers its database allows', function () {
    $server = new Server(2, extra: ['--max-workers=20']);
    file_put_contents("$server->dir/limit", '3');
    for ($i = 0; $i < 10; $i++) $server->get('/info');
    $before = count($server->processes());
    parallel(16, fn() => $server->get('/sleep?ms=300')->status)();
    same($before + 1, count($server->processes()), 'processes');
});

test('the memory of a request goes back to the system', function () {
    $server = new Server(1);
    $pid    = $server->get('/info')->json['pid'];
    $rss    = fn() => preg_match('/VmRSS:\s+(\d+)/', file_get_contents("/proc/$pid/status"), $m) ? $m[1] / 1024 : 0;
    $before = $rss();
    foreach ([60, 10] as $mb) { // at once, and in the next quiet moment
        same('eaten', $server->get("/eat?mb=$mb")->body, 'answer');
        usleep(600_000);
        check($rss() < $before + 5, "MB more than before, after $mb", $rss() - $before);
    }
    same($pid, $server->get('/info')->json['pid'], 'the same worker');
});

test('a request that takes too long loses its worker, the others do not', function () {
    $server = new Server(2, extra: ['--request-timeout=1']);
    $start  = microtime(true);
    same(0, $server->get('/sleep?ms=8000', timeout: 6)->status, 'no answer');
    check(microtime(true) - $start < 4, 'ended in time', microtime(true) - $start);
    check(str_contains($server->log(), 'GET /sleep?ms=8000 takes longer than 1 s'), 'the log names it', $server->log());
    sleep(2); // idle workers are not late
    same(1, substr_count($server->log(), 'died'), 'workers ended');
    same([200, 200], [$server->get('/info')->status, $server->get('/sleep?ms=700')->status], 'answers afterwards');
});

test('a response in parts arrives part by part', function () {
    $server = new Server(1);
    $socket = $server->connect();
    $start  = microtime(true);
    send($socket, '/parts?n=3&ms=400');
    stream_set_blocking($socket, true);
    $line = '';
    while ($line !== "part 1\n") $line = fgets($socket);
    check(microtime(true) - $start < 0.3, 'the first part does not wait for the rest', microtime(true) - $start);
    for ($rest = ''; !str_contains($rest, "\r\n0\r\n\r\n");) $rest .= fgets($socket);
    same("\r\n7\r\npart 2\n\r\n7\r\npart 3\n\r\n0\r\n\r\n", $rest, 'the other chunks');
    send($socket, '/info'); // the connection can go on
    same(200, receive($socket)->status, 'the next request');

    $old = $server->raw("GET /parts HTTP/1.0\r\nHost: x\r\n\r\n");
    check(!stripos($old->head, 'chunked') && str_contains($old->head, 'Connection: close'), 'HTTP/1.0 knows no chunks', $old->head);
    same('', $server->get('/parts', method: 'HEAD')->body, 'HEAD');

    $sized = $server->get('/parts?length=21');
    same(["part 1\npart 2\npart 3\n", false], [$sized->body, (bool) stripos($sized->head, 'chunked')], 'with a length');
    same("part 1\npart", $server->get('/parts?length=11')->body, 'not more than it said');
});

test('a response in parts that fails can be told from a complete one', function () {
    $server = new Server(1);
    same(500, $server->get('/parts?early=1')->status, 'before the head');
    foreach (['throw', 'exit'] as $how) {
        $socket = $server->connect();
        send($socket, "/parts?$how=1");
        stream_set_timeout($socket, 3);
        $all = stream_get_contents($socket);
        check(str_contains($all, 'part 1') && !str_contains($all, "\r\n0\r\n") && !str_contains($all, '500'), "$how: closed without an end", $all);
        same(200, $server->get('/info')->status, "after $how");
    }
    $socket = $server->connect();
    send($socket, '/parts?length=5000'); // promises more than it has
    stream_set_timeout($socket, 3);
    check(str_ends_with(stream_get_contents($socket), "part 3\n"), 'too short: closed');
});

test('a big response in parts needs the memory of one part', function () {
    $server = new Server(1);
    $pid    = $server->get('/info')->json['pid'];
    $socket = $server->connect();
    send($socket, '/parts?n=300&kb=1024', ['Connection: close']);
    $got = 0;
    while (!feof($socket)) $got += strlen((string) fread($socket, 1 << 20));
    check($got > 300 << 20, 'all of it', $got);
    preg_match('/VmHWM:\s+(\d+)/', file_get_contents("/proc/$pid/status"), $m);
    check($m[1] < 80 * 1024, 'MB at most', $m[1] / 1024);
});

test('a client that leaves ends its response, unless the application wants to go on', function () {
    $server = new Server(1);
    foreach (['' => false, '&stay=1' => true] as $how => $goesOn) {
        @unlink("$server->dir/mark");
        $socket = $server->connect();
        send($socket, "/parts?n=10&ms=100&mark=mark$how");
        usleep(250_000);
        fclose($socket);
        same(200, $server->get('/info', timeout: 5)->status, 'the worker is free again');
        same($goesOn, is_file("$server->dir/mark"), "to the end$how");
    }
});

test('a response in parts that gets on is not a page that hangs', function () {
    $server = new Server(3, extra: ['--request-timeout=1', '--stop-timeout=1']);
    $socket = $server->connect();
    send($socket, '/parts?n=9&ms=500', ['Connection: close']);
    $hangs = $server->connect();
    send($hangs, '/parts?n=2&ms=8000', ['Connection: close']);
    usleep(300_000);
    posix_kill($server->pid, SIGHUP); // it waits for them too
    foreach ([$socket, $hangs] as $one) stream_set_timeout($one, 8);
    check(str_contains(stream_get_contents($socket), 'part 9'), '4.5 s, in steps');
    check(!str_contains(stream_get_contents($hangs), 'part 2'), 'the other one is ended');
});

test('slow requests are named in the log', function () {
    $server = new Server(1, extra: ['--slow-log=0.3']);
    foreach (['/sleep?ms=500', '/burn?ms=400', '/sleep?ms=10', '/slow?ms=400&limit=5', '/parts?ms=150'] as $target) $server->get($target);
    preg_match_all('/Slow: (.*)/', $server->log(), $m);
    same(2, count($m[1]), 'lines');
    same('GET /sleep?ms=500 took 0.5 s, 0.0 s of it computing', $m[1][0], 'one that waits');
    check((bool) preg_match('~^GET /burn\?ms=400 took 0\.\d s, 0\.[2-5] s of it computing$~', $m[1][1]), 'one that computes', $m[1][1]);
});

test('--watch: a changed file is in use a moment later', function () {
    $server = new Server(2, extra: ['--watch']);
    $new    = fn(string $version) => until(fn() => ($server->get('/info')->json['version'] ?? '') === $version, 4);
    sleep(1);
    same(1, substr_count($server->log(), 'Workers ready'), 'nothing has changed yet');
    $server->version('two');
    check($new('two'), 'a file that is read at the start', $server->log());

    // A mistake: the old code goes on, and the corrected file is noticed.
    file_put_contents("$server->dir/version.php", "<?php return 'broken;");
    check(until(fn() => str_contains($server->log(), 'Reload failed')), 'the mistake is in the log', $server->log());
    same('two', $server->get('/info')->json['version'] ?? null, 'meanwhile');
    $server->version('three');
    check($new('three'), 'after the correction', $server->log());

    foreach (['four4', 'five5', 'six66', 'seven'] as $version) { // of one length, within a second
        $server->version($version);
        usleep(350_000);
    }
    check($new('seven'), 'the last of several quick changes', $server->log());

    $count = fn() => substr_count($server->log(), 'Workers ready');
    usleep(700_000);
    file_put_contents("$server->dir/later.php", '<?php return 1;');
    $before = $count();
    check(until(fn() => $count() > $before), 'a new file', $server->log());
    usleep(700_000);
    $before = $count();
    file_put_contents("$server->dir/notes.txt", 'x');
    sleep(1);
    same($before, $count(), 'a file that is not part of it');
});

test('--status tells what the workers do', function () {
    global $server;
    $script = $server;
    $one    = new Server(3, extra: ['--request-timeout=20', '--pid-file=pid']);
    $ask    = function () use ($script, $one) {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . " --status --pid-file=$one->dir/pid 2>&1", $lines, $code);
        return [implode("\n", $lines), $code];
    };
    $sockets = [$one->connect(), $one->connect()];
    send($sockets[0], '/sleep?ms=2500');
    send($sockets[1], '/slow?ms=2500&limit=0&x=' . "\xff");
    usleep(400_000);
    [$text, $code] = $ask();
    same(0, $code, 'exit code');
    check(str_contains($text, 'Workers: 3, 2 at work'), 'the numbers', $text);
    check(preg_match('/0\.\d s  GET \/sleep\?ms=2500$/m', $text) === 1, 'a request and its time', $text);
    check(str_contains($text, '(no limit)') && !str_contains($text, "\xff"), 'its own limit, and nothing for the terminal', $text);
    foreach ($sockets as $socket) receive($socket, 5);
    check(str_contains($ask()[0], '0 at work'), 'afterwards');
    posix_kill($one->pid, SIGTERM);
    for ($i = 0; $i < 60 && $one->running(); $i++) usleep(50_000);
    same(1, $ask()[1], 'when it has ended');
});

test('a server that was killed can be started again at once', function () {
    global $server;
    $dir   = (new Server(1))->dir;
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $tcp   = stream_socket_get_name($probe, false);
    fclose($probe);
    foreach (["unix:$dir/again.sock", $tcp] as $listen) {
        $start = fn() => proc_open([PHP_BINARY, $server, '--app=' . __DIR__ . '/App.php', "--listen=$listen", '--workers=2'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir);
        $open  = fn() => @stream_socket_client(str_starts_with($listen, 'unix:') ? 'unix://' . substr($listen, 5) : "tcp://$listen", $errno, $error, 2);
        $first = $start();
        for ($i = 0; $i < 60 && !($busy = $open()); $i++) usleep(50_000);
        send($busy, '/sleep?ms=2500');
        usleep(300_000);
        proc_terminate($first, SIGKILL);
        $second = $start();
        usleep(900_000);
        check(proc_get_status($second)['running'], "the second one runs on $listen");
        $socket = $open();
        send($socket, '/info');
        same(200, receive($socket)->status, 'and answers');
        same('slept', receive($busy, 4)->body, 'the request of the first one still ends');
        proc_terminate($second, SIGTERM);
        proc_close($second);
    }
});

test('AppServer::timeout(): a request sets its own limit, and only its own', function () {
    $server = new Server(4, extra: ['--request-timeout=1']);
    $took   = parallel(3, fn($i) => $server->get(['/slow?ms=3500&limit=0', '/slow?ms=2500&limit=6', '/slow?ms=2000&limit=0&then=default&more=5000'][$i], timeout: 9)->body);
    same(['slow', 'slow', ''], $took(), 'no limit, a longer one, and back to the default');
    same(1, substr_count($server->log(), 'takes longer than 1 s'), 'one was ended', $server->log());
    for ($i = 0; $i < 12; $i++) $server->get('/slow?ms=0&limit=0'); // every worker has had one
    same(0, $server->get('/sleep?ms=5000', timeout: 4)->status, 'the next request has the normal limit');

    $server = new Server(2);
    same(0, $server->get('/slow?ms=5000&limit=1', timeout: 4)->status, 'a limit without request-timeout');
    same(200, $server->get('/sleep?ms=1500')->status, 'and none for the next');
    same(500, $server->get('/slow?ms=0&limit=soon')->status, 'neither seconds nor default');
});

test('16 hundreds of workers end as quickly as a few', function () {
    $server = new Server(350);
    for ($i = 0; $i < 100 && !str_contains($server->log(), 'Workers ready'); $i++) usleep(100_000);
    posix_kill($server->pid, SIGHUP);
    for ($i = 0; $i < 100 && substr_count($server->log(), 'Workers ready') < 2; $i++) usleep(100_000);
    for ($i = 0; $i < 50 && count($server->processes()) > 352; $i++) usleep(100_000);
    same(352, count($server->processes()), 'processes 5 s after the reload');
});

test('16 a reload waits for a request without a limit, a stop does not', function () {
    $server = new Server(2, extra: ['--stop-timeout=1']);
    $long   = $server->connect();
    $normal = $server->connect();
    send($long, '/slow?ms=5000&limit=0');
    send($normal, '/sleep?ms=5000');
    usleep(200_000);
    posix_kill($server->pid, SIGHUP);
    usleep(600_000);
    same(200, $server->get('/info')->status, 'the new workers serve');
    posix_kill($server->pid, SIGHUP); // once more, the long one is two generations old now
    same('', (string) stream_get_contents($normal), 'the normal one is ended after stop-timeout');
    same('slow', receive($long, 8)->body, 'the long one is answered');
    usleep(700_000);
    same(4, count($server->processes()), 'the old processes are gone');

    $long = $server->connect();
    send($long, '/slow?ms=20000&limit=0');
    usleep(200_000);
    posix_kill($server->pid, SIGHUP);
    usleep(700_000);
    $start = microtime(true);
    posix_kill($server->pid, SIGTERM);
    while ($server->running() && microtime(true) - $start < 10) usleep(50_000);
    check(microtime(true) - $start < 4, 'the stop does not wait', microtime(true) - $start);
});

test('16 a reload replaces the first process too, and leaves nothing open', function () {
    $server = new Server(config: ['workers' => 1, 'pid-file' => 'pid', 'backlog' => 50]);
    $open   = fn() => array_map(fn($pid) => count(scandir("/proc/$pid/fd")), array_slice($server->processes(), 0, 3));

    $counts = [];
    for ($i = 0; $i < 6; $i++) {
        $socket = $server->connect();
        send($socket, '/sleep?ms=600'); // answered by a pool that an earlier first process has started
        usleep(100_000);
        posix_kill($server->pid, SIGHUP);
        same('slept', receive($socket)->body, 'the running request');
        for ($j = 0; $j < 60 && count($server->processes()) !== 3; $j++) usleep(50_000);
        $counts[] = $open();
    }
    same($counts[1], $counts[5], 'open files of the first process, pool and worker');
    same($server->pid, (int) file_get_contents("$server->dir/pid"), 'process id');

    // An option of the first process itself: another port.
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $other = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $server->config(['workers' => 1, 'listen' => "127.0.0.1:$other"]);
    posix_kill($server->pid, SIGHUP);
    usleep(1_200_000);
    check(!@stream_socket_client("tcp://127.0.0.1:$server->port", $errno, $error, 1), 'the old port is closed');
    $server->port = $other;
    same(200, $server->get('/info')->status, 'the new port');
    check(!is_file("$server->dir/pid"), 'the pid file that is not wanted any more');

    // Its end takes the workers along, reloaded or not.
    $all = $server->processes();
    posix_kill($server->pid, SIGKILL);
    for ($i = 0; $i < 40 && ($left = array_filter($all, fn($pid) => is_dir("/proc/$pid") && !str_contains((string) @file_get_contents("/proc/$pid/stat"), ') Z '))); $i++) usleep(100_000);
    same([], array_values($left), 'processes left');
});

test('workers that compute are not joined by more', function () {
    $server = new Server((int) shell_exec('nproc') + 2, extra: ['--max-workers=60']);
    $before = count($server->processes());
    parallel(40, function () use ($server) { for ($i = 0; $i < 5; $i++) $server->get('/burn?ms=100'); })();
    same($before, count($server->processes()), 'processes');
});

test('an open keep-alive connection does not hold a worker', function () {
    $server = new Server(1);
    $socket = $server->connect();
    send($socket, '/info');
    $response = receive($socket);
    check(str_contains($response->head, 'Connection: keep-alive'), 'keep-alive');
    $start = microtime(true);
    same(200, $server->get('/info')->status, 'status');
    check(microtime(true) - $start < 0.5, 'other clients do not wait for it', microtime(true) - $start);
});

test('16 SIGTERM lets the running request finish', function () {
    $server = new Server(2);
    $socket = $server->connect();
    send($socket, '/sleep?ms=800');
    usleep(200_000);
    posix_kill($server->pid, SIGTERM);
    same('slept', receive($socket)->body, 'the running request');
    for ($i = 0; $i < 20 && $server->running(); $i++) usleep(100_000);
    check(!$server->running(), 'the server has ended');
    check(!@stream_socket_client("tcp://127.0.0.1:$server->port", $errno, $error, 1), 'the port is closed');
});

test('16 SIGHUP under load: new code, no failed request', function () {
    $server = new Server(3, 200, [], ['-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0']);
    same('one', $server->get('/info')->json['version'] ?? null, 'version before');
    $load = parallel(4, fn($i) => hammer($server, $i ? '/info' : '/sleep?ms=100', 3.5));
    foreach (['two', 'three', 'four'] as $version) {
        usleep(700_000);
        $server->version($version);
        check(posix_kill($server->pid, SIGHUP), 'signal');
    }
    $results = $load();
    same(0, array_sum(array_column($results, 1)), 'failed of ' . array_sum(array_column($results, 0)) . ' requests');
    same('four', $server->get('/info')->json['version'], 'version after');
    same(0, substr_count($server->log(), 'died'), 'dead workers');
});

test('16 a file written right before a reload is cached', function () {
    $server = new Server(1, 200, [], ['-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0']);
    same('true', $server->get('/cached')->body, 'after the start');
    $server->version('new');
    posix_kill($server->pid, SIGHUP);
    usleep(700_000);
    same(['new', 'true'], [$server->get('/info')->json['version'], $server->get('/cached')->body], 'after the reload');
});

test('16 a reload to broken code keeps the old workers', function () {
    $server = new Server(2);
    touch("$server->dir/broken");
    posix_kill($server->pid, SIGHUP);
    usleep(700_000);
    same(200, $server->get('/info')->status, 'status');
    unlink("$server->dir/broken");
    $server->version('fixed');
    posix_kill($server->pid, SIGHUP);
    usleep(700_000);
    same('fixed', $server->get('/info')->json['version'], 'the next reload');
});

test('16 a worker that cannot start is not forked in a tight loop', function () {
    $server = new Server(1);
    touch("$server->dir/broken");
    $boots = count(file("$server->dir/boots"));
    @posix_kill($server->get('/info')->json['pid'], SIGKILL);
    sleep(2);
    $tries = count(file("$server->dir/boots")) - $boots;
    check($tries >= 1 && $tries <= 3, 'tries in 2 s', $tries);
    unlink("$server->dir/broken");
    same(200, $server->get('/info', timeout: 5)->status, 'it recovers');
});

test('server.json: options, paths from its directory, php settings', function () {
    $server = new Server(config: ['app' => 'App.php', 'workers' => 3, 'max-body' => '1K', 'pid-file' => 'pid', 'php' => ['memory_limit' => '77M']]);
    $info   = json_decode($server->get('/info')->body);
    same($server->dir, $info->dir, 'working directory');
    same('77M', $info->limit, 'php setting');
    same(413, $server->get('/echo', [], 'POST', str_repeat('x', 2000))->status, 'max-body');
    same(5, count($server->processes()), 'first process, pool and 3 workers');
    same($server->pid, (int) file_get_contents("$server->dir/pid"), 'pid-file');

    posix_kill($server->pid, SIGTERM);
    for ($i = 0; $i < 60 && $server->running(); $i++) usleep(50_000);
    check(!is_file("$server->dir/pid"), 'the pid file is removed');
});

test('server.json: the command line wins', function () {
    $server = new Server(extra: ['--workers=1'], config: ['workers' => 3]);
    same(3, count($server->processes()), 'first process, pool and 1 worker');
});

test('server.json: a reload reads it again, a broken one changes nothing', function () {
    $server = new Server(config: ['workers' => 1, 'php' => ['memory_limit' => '77M']]);
    $server->config(['workers' => 2, 'php' => ['memory_limit' => '88M']]);
    posix_kill($server->pid, SIGHUP);
    usleep(1_500_000);
    same('88M', json_decode($server->get('/info')->body)->limit, 'after the reload');
    same(4, count($server->processes()), 'first process, pool and 2 workers');

    file_put_contents("$server->dir/server.json", '{"workers": 5,}');
    posix_kill($server->pid, SIGHUP);
    usleep(1_500_000);
    same('88M', json_decode($server->get('/info')->body)->limit, 'the old workers serve');
    same(4, count($server->processes()), 'and nothing was added');
    check(str_contains($server->log(), 'is not valid JSON'), 'the reason is in the log');
});

/** Waits until $ready() is true, and returns whether it was. */
function until(callable $ready, float $seconds = 5): bool
{
    for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(50_000)) if ($ready()) return true;
    return $ready();
}

/** A program for the tests: writes when it starts and ends into $file, and needs $seconds to end. */
function program(string $file, float $seconds = 0): array
{
    $code = 'pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { usleep((int) ($_SERVER["argv"][2] * 1e6)); file_put_contents($_SERVER["argv"][1], "end " . getmypid() . "\n", FILE_APPEND); exit; });'
        . 'file_put_contents($_SERVER["argv"][1], "start " . getmypid() . "\n", FILE_APPEND); echo "hello from ", $_SERVER["argv"][1], "\n"; while (true) sleep(1);';
    return ['php', '-r', $code, '--', $file, (string) $seconds];
}

test('programs: kept running, replaced by a reload, ended with the server', function () {
    $config = fn(array $programs) => ['workers' => 1, 'stop-timeout' => 5, 'pid-file' => 'pid', 'programs' => $programs];
    $server = new Server(config: $config(['one' => program('one'), 'two' => ['command' => program('two'), 'processes' => 2], 'tick' => ['command' => 'echo tick >> ticks', 'every' => 1]]));
    $lines  = fn(string $file, string $what) => preg_match_all("/^$what (\d+)/m", (string) @file_get_contents("$server->dir/$file"), $m) ? $m[1] : [];
    check(until(fn() => count($lines('one', 'start')) === 1 && count($lines('two', 'start')) === 2), 'all have started');
    check(str_contains($server->log(), 'hello from one'), 'the output is in the log');

    [$first] = $lines('one', 'start');
    same([], array_values(array_filter(scandir("/proc/$first/fd"), fn($fd) => str_contains((string) @readlink("/proc/$first/fd/$fd"), 'socket:'))), 'sockets of the server in the program');
    posix_kill((int) $first, SIGKILL);
    check(until(fn() => count($lines('one', 'start')) === 2), 'started again after a kill');
    check(str_contains($server->log(), 'Program one ended (signal 9)'), 'the log says so', $server->log());

    // Longer than stop-timeout: a reload waits, and never runs two at once.
    $server->config($config(['one' => program('one', 0.5), 'two' => program('two')]));
    posix_kill($server->pid, SIGHUP);
    check(until(fn() => count($lines('one', 'start')) === 3 && count($lines('two', 'start')) === 3), 'new ones after the reload', $server->log());
    same(['start', 'start', 'end', 'start'], array_map(fn($line) => explode(' ', $line)[0], file("$server->dir/one")), 'one after the other');
    same(2, count($lines('two', 'end')), 'both of the second have ended');
    check(count(file("$server->dir/ticks")) >= 1, 'every second', @file("$server->dir/ticks"));

    // Broken code: the workers stay, and so do the programs.
    touch("$server->dir/broken");
    posix_kill($server->pid, SIGHUP);
    sleep(1);
    same(3, count($lines('one', 'start')), 'after a reload that failed');
    unlink("$server->dir/broken");

    posix_kill($server->pid, SIGTERM);
    check(until(fn() => !$server->running(), 8), 'the server has ended');
    same([2, 3], [count($lines('one', 'end')), count($lines('two', 'end'))], 'they could finish');
});

test('programs: none runs twice after the server was killed', function () {
    $server = new Server(config: ['workers' => 1, 'stop-timeout' => 4, 'programs' => ['one' => program('one', 1.5)]]);
    $file   = "$server->dir/one";
    check(until(fn() => is_file($file)), 'started');
    posix_kill($server->pid, SIGKILL);
    $server->again();
    check(until(fn() => count(file($file)) === 3, 8), 'started again', $server->log());
    same(['start', 'end', 'start'], array_map(fn($line) => explode(' ', $line)[0], file($file)), 'one after the other');

    // Even the process that looks after them is gone.
    foreach ($server->processes() as $pid) if (str_contains((string) @file_get_contents("/proc/$pid/cmdline"), "\0--programs\0")) posix_kill($pid, SIGKILL);
    check(until(fn() => count(file($file)) === 5, 8), 'once more', $server->log());
    same(['start', 'end', 'start', 'end', 'start'], array_map(fn($line) => explode(' ', $line)[0], file($file)), 'still one after the other');
    check(str_contains($server->log(), 'Program one still runs without a server'), 'the log says why', $server->log());
});

test('programs: one that fails is not started in a tight loop', function () {
    $server = new Server(config: ['workers' => 1, 'stop-timeout' => 1, 'programs' => ['bad' => 'no-such-command --x', 'deaf' => ['php', '-r', 'pcntl_signal(SIGTERM, SIG_IGN); touch("deaf"); while (true) sleep(1);']]]);
    sleep(3);
    $count = substr_count($server->log(), 'Program bad ended (exit code 127)');
    check($count >= 2 && $count <= 3, 'starts in three seconds', $count);
    same(200, $server->get('/info')->status, 'the server');
    posix_kill($server->pid, SIGTERM);
    check(until(fn() => !$server->running(), 4), 'the server ends although one does not');
    check(str_contains($server->log(), 'Program deaf does not end, killing it'), 'the log says so', $server->log());
});

test('server.json: mistakes are named', function () {
    global $server;
    $file = tempnam(sys_get_temp_dir(), 'server-test-') . '.json';
    foreach (['{"worker": 2}' => 'unknown option "worker"', '{"workers": [2]}' => '"workers" wants', '{' => 'not valid JSON', '{"dir": "/no/such"}' => 'does not exist', '{"app": "no.php"}' => 'does not exist',
        '{"programs": ["x"]}' => 'wants an object', '{"programs": {"a": ""}}' => '"a" wants a command', '{"programs": {"a": {"command": "x", "evry": 1}}}' => 'unknown option "evry"', '{"programs": {"a": {"command": "x", "processes": 0}}}' => '"processes" wants'] as $json => $expected) {
        file_put_contents($file, $json);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($server) . " $file 2>&1", $output, $status);
        same(2, $status, "exit code for $json");
        check(str_contains(implode("\n", $output), $expected), "message for $json", $output);
        $output = [];
    }
    unlink($file);
    unlink(substr($file, 0, -5));
});

test('no memory growth over many requests', function () {
    $server = new Server(1);
    $round  = function (int $count) use ($server) {
        $socket = null;
        for ($i = 0; $i < $count; $i++) {
            if (!$socket) $socket = $server->connect();
            send($socket, $i % 10 ? "/echo?i=$i" : "/state?who=$i", ['Cookie: PHPSESSID=memory', "X-$i: 1"]);
            $response = receive($socket);
            check($response->complete, "request $i");
            if (!str_contains($response->head, 'keep-alive')) $socket = null;
        }
        return $server->get('/info')->json['memory'];
    };
    $first  = $round(1000);
    $growth = $round(10000) - $first;
    check($growth < 20000, 'bytes after 10000 more requests', $growth);
});

// ----------------------------------------------------------------

$failed = 0;
foreach ($tests as $name => $run) {
    if ($filter !== '' && !str_contains($name, $filter)) continue;
    $start = microtime(true);
    try {
        $run();
        $result = 'ok    ';
        $why    = '';
    } catch (Throwable $e) {
        $result = 'FAILED';
        $why    = "\n         " . $e->getMessage();
        $failed++;
    }
    Server::stopAll();
    printf("%s  %s (%.1f s)%s\n", $result, $name, microtime(true) - $start, $why);
}
echo $failed ? "$failed failed\n" : "all ok\n";
exit($failed ? 1 : 0);
