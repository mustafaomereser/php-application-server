<?php

/** Application used by tests/run.php. It runs in a temporary directory, next to the files the tests change. */
class App
{
    private int $bornIn;
    private string $version;
    private int $calls = 0;

    public function __construct()
    {
        echo "booted\n";
        file_put_contents('boots', getmypid() . "\n", FILE_APPEND);
        if (is_file('broken')) throw new Exception('broken on purpose');
        $this->bornIn  = getmypid();
        $this->version = require 'version.php';
    }

    public function handle(object $req, bool $keepAlive): string|iterable
    {
        $this->calls++;
        switch ($req->uri) {
            case '/sleep':
                for ($end = microtime(true) + $req->query['ms'] / 1000; ($left = $end - microtime(true)) > 0;) usleep((int) ($left * 1e6));
                return $this->answer('slept', $keepAlive);
            case '/slow':
                if (isset($req->query['limit'])) AppServer::timeout($req->query['limit']);
                usleep((int) $req->query['ms'] * 1000);
                if (isset($req->query['then'])) AppServer::timeout($req->query['then']);
                usleep((int) ($req->query['more'] ?? 0) * 1000);
                return $this->answer('slow', $keepAlive);
            case '/parts':
                return $this->parts($req);
            case '/cached':
                include 'version.php';
                return $this->answer(json_encode(opcache_is_script_cached(realpath('version.php'))), $keepAlive);
            case '/burn':
                for ($end = microtime(true) + $req->query['ms'] / 1000; microtime(true) < $end;) md5('x');
                return $this->answer('burned', $keepAlive);
            case '/eat':
                // Rings of objects: gone for the application, kept by PHP. Fewer than its garbage collector waits for.
                for ($i = 0; $i < $req->query['mb'] * 10; $i++) {
                    $ring       = new stdClass;
                    $ring->self = $ring;
                    $ring->data = str_repeat('x', 100_000);
                }
                return $this->answer('eaten', $keepAlive);
            case '/info':
                return $this->answer(json_encode(['pid' => getmypid(), 'bornIn' => $this->bornIn, 'version' => $this->version, 'memory' => memory_get_usage(), 'limit' => ini_get('memory_limit'), 'dir' => getcwd()]), $keepAlive);
            case '/echo':
                $files = $_FILES;
                array_walk_recursive($files, function (&$value, $key) { if (is_string($value) && str_contains($value, 'php_upload_')) $value = file_get_contents($value); });
                return $this->answer(json_encode([
                    'method' => $req->method, 'get' => $_GET, 'post' => $_POST, 'files' => $files, 'cookie' => $_COOKIE,
                    'server' => $_SERVER, 'headers' => $req->headers, 'size' => strlen($req->body), 'md5' => md5($req->body),
                ], JSON_THROW_ON_ERROR), $keepAlive);
            case '/upload':
                usleep((int) ($req->query['ms'] ?? 0) * 1000);
                $file = $_FILES['f'] ?? ['size' => 0, 'error' => -1, 'tmp_name' => ''];
                return $this->answer(json_encode(['post' => $_POST, 'size' => $file['size'], 'error' => $file['error'], 'md5' => $file['tmp_name'] === '' ? '' : md5_file($file['tmp_name']), 'peak' => memory_get_peak_usage()]), $keepAlive);
            case '/big':
                return $this->answer(str_repeat('0123456789abcdef', $req->query['kb'] * 64), $keepAlive);
            case '/state':
                // What a page may do in PHP: all of it has to be gone in the next request.
                $before = [http_response_code(), headers_list(), session_id(), headers_sent()];
                echo 'stray output';
                header('X-Private: 1');
                http_response_code(404);
                ini_set('session.save_path', getcwd());
                ini_set('session.cache_limiter', '');
                session_start(['use_cookies' => 1, 'use_strict_mode' => 0]);
                $_SESSION['who'] ??= $req->query['who'] ?? 'nobody';
                return $this->answer(json_encode([$before, $_SESSION['who'], session_id()]), $keepAlive);
            case '/throw':
                ob_start();
                throw new Exception('secret password');
            case '/exit':
                exit;
        }
        return $this->answer('404', $keepAlive, 404);
    }

    private function answer(string $body, bool $keepAlive, int $status = 200): string
    {
        return "HTTP/1.1 $status X\r\nContent-Type: text/plain\r\nConnection: " . ($keepAlive ? 'keep-alive' : 'close') . "\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body";
    }

    private function parts(object $req): Generator
    {
        $q = $req->query;
        if (isset($q['early'])) throw new RuntimeException('before the head');
        yield "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nConnection: keep-alive\r\n" . (isset($q['length']) ? "Content-Length: $q[length]\r\n" : '') . "\r\n";
        try {
            for ($i = 1; $i <= (int) ($q['n'] ?? 3); $i++) {
                yield isset($q['kb']) ? str_repeat(chr(64 + $i % 26), $q['kb'] * 1024) : "part $i\n";
                if (isset($q['throw'])) throw new RuntimeException('after the head');
                if (isset($q['exit'])) exit;
                if (isset($q['stay'])) ignore_user_abort(true);
                usleep((int) ($q['ms'] ?? 0) * 1000);
            }
            if (isset($q['mark'])) touch($q['mark']);
        } finally {
            ignore_user_abort(false);
            file_put_contents('ended', "$i");
        }
    }

    public function reset(): void
    {
    }

    public function maxWorkers(): ?int
    {
        return is_file('limit') ? (int) file_get_contents('limit') : null;
    }
}
