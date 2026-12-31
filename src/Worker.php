<?php

final class Connection
{
    public string $in      = '';    // received and not used yet
    public string $out     = '';    // not sent yet
    public int $sent       = 0;     // how much of $out is gone
    public ?object $head   = null;  // the parsed head while the body is still arriving
    public bool $close     = false; // close once $out is sent
    public bool $drain     = false; // answered early: throw away what the client is still sending
    public bool $continued = false; // "100 Continue" went out
    public bool $fresh     = true;  // nothing has arrived yet
    public float $deadline = 0;

    public function __construct(public Socket $socket, public string $peer, public bool $trusted)
    {
    }
}

/**
 * Serves one request at a time and takes a new connection only when it is free. All workers wait on
 * the same listening socket, so a request always goes to a worker that has nothing to do.
 *
 * What waits for the client and not for PHP (half a request, a slow reader) stays in $connections
 * and does not keep the worker from serving others.
 */
final class Worker
{
    /** A client usually writes right after connecting. Waiting this long for it keeps a fresh connection from being parked. */
    private const FIRST_BYTES_US = 5000;
    /** An upload arrives in many pieces. As long as they follow at once it is not parked, up to this long. */
    private const FIRST_READ_SECONDS = 0.1;
    /** How long an idle worker waits in accept() before it looks whether it has to stop, and after how many connections. */
    private const ACCEPT_WAIT_US  = 200_000;
    private const ACCEPTS_IN_ROW  = 16;
    private const MAX_CONNECTIONS = 200; // select() can watch 1024 descriptors
    private const DRAIN_SECONDS   = 2;
    private const FINISH_SECONDS  = 5;   // for half received requests when the worker ends
    private const GROWN_BYTES     = 16 << 20; // a request that needed this much more does not leave it to a quiet moment
    private const FRESH_SECONDS   = 1;   // for the first bytes of a new connection when the worker ends

    /** The worker this process is. */
    public static self $self;

    private object $app;
    private Socket $listener;
    private Socket $stopSocket;
    private int $port  = 80;
    private bool $unix = false;
    private int $outputLevel = 0;
    private bool $waitInAccept;
    private int $accepts = 0;

    /** @var array<int, Connection> */
    private array $connections = [];
    /** The one open connection without a request. Kept only until the worker has something else to do. */
    private ?Connection $idle    = null;
    private ?Connection $current = null;
    private array $uploads       = [];
    private bool $hadSession     = false;
    private int $requests        = 0;
    private int $maxRequests;
    private int $held   = 0;     // memory after the last purge
    private bool $clean = true;  // no request since then
    private bool $timed     = false; // the pool knows a time limit for the current request
    private string $what    = '';    // the current request
    private float $began    = 0;     // when it did, if anybody has to know
    private bool $ownLimit  = false; // it has called AppServer::timeout()
    private bool $begun     = false; // a part of its response is with the client already
    private int $watched    = 0;     // files the pool knows to look at
    private bool $asksLimit = false; // the application has a maxWorkers() that has not answered yet
    private bool $signalled = false;
    private bool $ending    = false;
    private float $endsAt   = 0;

    /** The streams stay referenced here, their descriptors close with them. */
    public function __construct(private array $options, private $listenerStream, private $stopStream, private $reports, private Closure $doing)
    {
        $this->listener   = socket_import_stream($listenerStream);
        $this->stopSocket = socket_import_stream($stopStream);
        socket_getsockname($this->listener, $address, $port);
        $this->unix = $port === null;
        $this->port = $port ?? 80;

        // Only Linux is known to end accept() after SO_RCVTIMEO.
        $this->waitInAccept = PHP_OS_FAMILY === 'Linux' && @socket_set_option($this->listener, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => self::ACCEPT_WAIT_US]);
        if ($this->waitInAccept) socket_set_block($this->listener);
        else socket_set_nonblock($this->listener);

        // Not all workers should reach the limit in the same moment.
        $this->maxRequests = $options['max-requests'] - random_int(0, intdiv($options['max-requests'], 10));
    }

    /** Before the application is loaded. */
    public function prepare(): void
    {
        // The pool stops us through $stopSocket, because a signal would cut short a sleep() or a
        // query wait in the application. These handlers are for signals from elsewhere (Ctrl-C, kill).
        foreach ([SIGTERM, SIGINT] as $signal) pcntl_signal($signal, function () { $this->signalled = true; });
        pcntl_signal(SIGCHLD, SIG_DFL);
        AppServer::attach(function (?int $seconds) {
            $this->ownLimit = $seconds !== null;
            $this->limit($seconds ?? $this->options['request-timeout'], $this->ownLimit);
        });

        register_shutdown_function($this->died(...));
        $this->catchOutput();
    }

    public function run(): void
    {
        // Created here, after the fork: a database connection it opens belongs to this worker alone.
        $this->app         = new App();
        $this->outputLevel = ob_get_level();
        $this->asksLimit   = method_exists($this->app, 'maxWorkers') && $this->options['max-workers'] > $this->options['workers'];
        // The application's error handler must not see the server's own warnings, some throw on them.
        set_error_handler(null);
        $this->purge();
        if ($this->options['watch']) $this->reportFiles('boot');
        fwrite($this->reports, 'ready ' . getmypid() . "\n");

        while (!$this->ending || $this->connections) $this->tick();
    }

    private function tick(): void
    {
        // An idle worker waits in accept(): for a new connection the kernel wakes one worker there, but all that
        // wait in select(). Now and then it has to go on to the select, which also watches the stop socket.
        if ($this->waitInAccept && !$this->connections && !$this->ending && $this->accepts++ < self::ACCEPTS_IN_ROW) {
            if (!$this->accept()) {
                $this->accepts = self::ACCEPTS_IN_ROW;
                if (!$this->clean) $this->purge();
            }
            return;
        }
        $this->accepts = 0;

        $read = $write = [];
        if (!$this->ending) $read = ['stop' => $this->stopSocket, 'listener' => $this->listener];
        foreach ($this->connections as $id => $connection) {
            if ($connection->out !== '') $write[$id] = $connection->socket;
            else $read[$id] = $connection->socket;
        }

        $none = null;
        if (!@socket_select($read, $write, $none, $this->waitInAccept && !$this->connections ? 0 : 1)) $read = $write = [];
        if (isset($read['stop']) || $this->signalled) $this->end();

        foreach ($write as $id => $_) {
            if (isset($this->connections[$id])) $this->send($this->connections[$id]);
            if (isset($this->connections[$id])) $this->serve($this->connections[$id]); // what it sent after that request
        }
        foreach ($read as $id => $_) {
            if (isset($this->connections[$id])) $this->receive($this->connections[$id]);
        }
        if ($this->connections) $this->closeLate();

        if (isset($read['listener']) && !$this->ending) $this->accept();
    }

    private function accept(): bool
    {
        // With connections to look after it must not wait here if another worker is quicker. The flag belongs to
        // the socket and not to this process; a worker that sees it by accident just tries again.
        $mayWait = !$this->connections;
        if ($this->idle) {
            // Another worker may be entirely free: let it go first, and do not drop our client for nothing.
            $read = [$this->idle->socket];
            $none = null;
            if (@socket_select($read, $none, $none, 0, 1000)) return false;
        }

        if ($this->waitInAccept && !$mayWait) socket_set_nonblock($this->listener);
        $socket = @socket_accept($this->listener);
        if ($this->waitInAccept && !$mayWait) socket_set_block($this->listener);
        if (!$socket) return false; // another worker took it, or none came

        if (count($this->connections) >= self::MAX_CONNECTIONS) $this->close(reset($this->connections));

        $peer = '';
        if (!$this->unix && !@socket_getpeername($socket, $peer)) return true; // gone already
        $connection           = new Connection($socket, $peer, is_trusted($peer, $this->options['trusted-proxies']));
        $connection->deadline = microtime(true) + $this->options['read-timeout'];

        $this->connections[spl_object_id($socket)] = $connection;

        // Parked, it would have to wait for whatever this worker takes next.
        $until = microtime(true) + self::FIRST_READ_SECONDS;
        while ($this->receive($connection, true) && !$connection->close && ($connection->head || $connection->in !== '')) {
            if (microtime(true) > $until) break;
        }
        return true;
    }

    /** Returns whether something arrived. */
    private function receive(Connection $connection, bool $fresh = false): bool
    {
        $length = @socket_recv($connection->socket, $data, 65536, MSG_DONTWAIT);
        if ($length === false && $fresh) {
            $read = [$connection->socket];
            $none = null;
            if (!@socket_select($read, $none, $none, 0, self::FIRST_BYTES_US)) return false;
            $length = @socket_recv($connection->socket, $data, 65536, MSG_DONTWAIT);
        }
        if ($length === false && in_array(socket_last_error($connection->socket), [SOCKET_EAGAIN, SOCKET_EINTR], true)) {
            socket_clear_error($connection->socket);
            return false;
        }
        if (!$length) {
            $this->close($connection);
            return false;
        }
        $connection->fresh = false;
        if ($connection->drain) return true;

        if ($connection === $this->idle) {
            $this->idle           = null;
            $connection->deadline = microtime(true) + $this->options['read-timeout'];
        }
        if ($connection->head) $connection->deadline = microtime(true) + $this->options['read-timeout'];

        $connection->in .= $data;
        $this->serve($connection);
        return true;
    }

    /** Answers every complete request in the buffer; a client may send several at once. */
    private function serve(Connection $connection): void
    {
        try {
            while ($connection->out === '' && !$connection->close && ($raw = $this->nextRequest($connection))) $this->answer($connection, $raw);
        } catch (HttpError $e) {
            $this->refuse($connection, $e->getCode());
        }
    }

    /** Takes one complete request out of the buffer, or null when more has to arrive. */
    private function nextRequest(Connection $connection): ?object
    {
        $head = $connection->head;
        if (!$head) {
            if ($connection->in === '') return null;
            if ($connection->in[0] === "\r" || $connection->in[0] === "\n") $connection->in = ltrim($connection->in, "\r\n");

            $end = strpos($connection->in, "\r\n\r\n");
            if (($end === false ? strlen($connection->in) : $end) > $this->options['max-head']) throw new HttpError('head', 431);
            if ($end === false) return null;

            $head           = parse_head(substr($connection->in, 0, $end));
            $connection->in = substr($connection->in, $end + 4);
            $head->form     = Multipart::of($head, $this->options['max-body']);
            $head->max      = $this->options[$head->form ? 'max-upload' : 'max-body'];
            if ($head->length > $head->max) throw new HttpError('body', 413);

            $connection->head     = $head;
            $connection->deadline = microtime(true) + $this->options['read-timeout'];
        }

        if ($head->chunked) {
            if (!read_chunks($connection->in, $head, $this->options['max-head'])) return $this->wantBody($connection);
        } elseif ($head->form) {
            $rest = $head->length - $head->size;
            if (strlen($connection->in) <= $rest) {
                [$data, $connection->in] = [$connection->in, ''];
            } else {
                $data           = substr($connection->in, 0, $rest);
                $connection->in = substr($connection->in, $rest);
            }
            if ($data !== '') take_body($head, $data);
            if ($head->size < $head->length) return $this->wantBody($connection);
        } elseif ($head->length > 0) {
            if (strlen($connection->in) < $head->length) return $this->wantBody($connection);
            $head->body     = substr($connection->in, 0, $head->length);
            $connection->in = substr($connection->in, $head->length);
        }

        $connection->head      = null;
        $connection->continued = false;
        return $head;
    }

    private function wantBody(Connection $connection): null
    {
        if (!$connection->continued && strcasecmp($connection->head->headers['expect'] ?? '', '100-continue') === 0) {
            $connection->continued = true;
            @socket_send($connection->socket, "HTTP/1.1 100 Continue\r\n\r\n", 25, MSG_DONTWAIT);
        }
        return null;
    }

    private function answer(Connection $connection, object $raw): void
    {
        $this->current = $connection;
        $this->what    = "$raw->method $raw->target";
        if ($this->options['request-timeout'] > 0) $this->limit($this->options['request-timeout'], false);
        if ($this->idle) $this->closeIdle();

        $wanted    = strtolower($raw->headers['connection'] ?? '');
        $keepAlive = $this->options['keep-alive'] > 0 && !$this->ending
            && (str_contains($wanted, 'keep-alive') || ($raw->version === '1.1' && !str_contains($wanted, 'close')));

        $this->requests++;
        $last = $this->options['max-requests'] > 0 && $this->requests >= $this->maxRequests;
        $slow = $this->options['slow-log'];
        if ($slow) [$start, $computed, $parts] = [microtime(true), self::computed(), false];

        restore_error_handler(); // back to the one the application has set
        try {
            $request = build_request($raw, $connection->peer, $connection->trusted, $this->port, $this->uploads);
            if ($this->hadSession) $this->takeSessionId();
            if (isset($request->query['_close'])) $keepAlive = false;
            $response = $this->app->handle($request, $keepAlive);
            if (!is_string($response)) {
                if ($last) $keepAlive = false;
                $parts = true;
                $this->stream($connection, $response, $raw, $keepAlive);
                $response = null;
            }
        } catch (Throwable $e) {
            server_log("$raw->method $raw->target: $e");
            $response = $this->begun ? null : plain_response(500);
            if ($this->begun) $keepAlive = false; // the end is missing, and only a closed connection says so
        } finally {
            set_error_handler(null);
        }
        // One that has asked for more time, or answers in parts, is meant to take long.
        if ($slow && !$parts && !$this->ownLimit && ($took = microtime(true) - $start) >= $slow) {
            server_log(sprintf('Slow: %s took %.1f s, %.1f s of it computing', $this->what, $took, self::computed() - $computed));
        }

        if ($response !== null) {
            if ($keepAlive && ($last || $this->mustGo())) $keepAlive = false;
            $connection->out = $this->finish($response, $raw->method, $keepAlive);
        }
        $this->begun         = false;
        $connection->close   = !$keepAlive;
        $this->current       = null;
        $this->send($connection);

        $this->reset();
        $this->what = '';
        if ($this->timed) ($this->doing)("0 $this->requests");
        $this->timed = $this->ownLimit = false;
        $this->began = 0;
        $this->clean = false;
        if (memory_get_usage(true) > $this->held + self::GROWN_BYTES) $this->purge();
        if ($this->options['watch']) $this->reportFiles('file');
        if ($last) $this->end();
    }

    /** Seconds of CPU time so far. The rest of a request is waiting, for a database for example. */
    private static function computed(): float
    {
        $usage = getrusage();
        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }

    /** With "watch" the pool looks at the files that are in use here: a change to any other needs no reload. */
    private function reportFiles(string $what): void
    {
        $files = get_included_files();
        foreach (array_slice($files, $this->watched) as $file) @fwrite($this->reports, "$what $file\n");
        $this->watched = count($files);
    }

    /** The pool watches the time: PHP does not get to it while it waits for a database. 0: no limit. */
    private function limit(int $seconds, bool $own): void
    {
        if ($this->what === '') return; // not in a request
        $this->timed = true;
        $now         = microtime(true);
        if (!$this->began) $this->began = $now;
        ($this->doing)(($seconds ? sprintf('%.3F', $now + $seconds) : '0') . " $seconds " . (int) $own . sprintf(' %.3F ', $this->began) . $this->what);
    }

    /**
     * A response in parts: the first holds the complete head, the rest is body. Each part is with the client
     * before the application makes the next one, so a file of any size needs the memory of one part.
     */
    private function stream(Connection $connection, iterable $parts, object $raw, bool &$keepAlive): void
    {
        $limit = $this->options['request-timeout'];
        $renew = 0;
        $gone  = $chunked = false;
        $left  = null; // bytes that Content-Length still promises
        foreach ($parts as $part) {
            $part = (string) $part;
            if (!$this->begun) {
                $end = strpos($part, "\r\n\r\n");
                if ($end === false || !str_starts_with($part, 'HTTP/1.')) throw new UnexpectedValueException('The first part of a response has to hold its complete head');
                $head    = substr($part, 0, $end);
                $part    = substr($part, $end + 4);
                $status  = (int) substr($head, 9, 3);
                $noBody  = $raw->method === 'HEAD' || $status === 204 || $status === 304;
                $left    = preg_match('/^content-length:\s*(\d+)\s*$/mi', $head, $m) ? (int) $m[1] : null;
                $chunked = !$noBody && $left === null && $raw->version === '1.1';
                if ($chunked) $head .= "\r\nTransfer-Encoding: chunked";
                elseif (!$noBody && $left === null) $keepAlive = false; // HTTP/1.0: the end of the connection is the end of the body
                if ($keepAlive && $this->mustGo()) $keepAlive = false;

                $head        = $this->finish("$head\r\n\r\n", 'HEAD', $keepAlive);
                $this->begun = true;
                $gone        = !$this->write($connection, $head);
                if ($noBody) return;
            }
            if ($left !== null) {
                $part  = substr($part, 0, $left);
                $left -= strlen($part);
            }
            if (!$gone && $part !== '') $gone = !$this->write($connection, $chunked ? dechex(strlen($part)) . "\r\n$part\r\n" : $part);
            if ($gone && !ignore_user_abort()) break;

            // It gets on, so it does not hang. A reload lets it finish.
            if (!$this->ownLimit && microtime(true) >= $renew) {
                $this->limit($limit, true);
                $renew = microtime(true) + 1;
            }
        }
        if (!$this->begun) throw new UnexpectedValueException('The response has no parts');
        if ($chunked && !$gone) $gone = !$this->write($connection, "0\r\n\r\n");
        if ($gone || $left) $keepAlive = false;
    }

    /** Waits until the client has taken all of it. false: it is gone, or has stopped reading. */
    private function write(Connection $connection, string $data): bool
    {
        for ($sent = 0, $total = strlen($data); $sent < $total;) {
            $length = @socket_send($connection->socket, $sent ? substr($data, $sent, 1048576) : $data, min($total - $sent, 1048576), MSG_DONTWAIT);
            if ($length !== false) {
                $sent += $length;
                continue;
            }
            if (!in_array(socket_last_error($connection->socket), [SOCKET_EAGAIN, SOCKET_EINTR], true)) return false;
            socket_clear_error($connection->socket);
            $none  = null;
            $until = microtime(true) + $this->options['write-timeout'];
            do {
                $write = [$connection->socket];
                $ready = @socket_select($none, $write, $none, 1);
            } while (!$ready && microtime(true) < $until);
            if (!$ready) return false;
        }
        return true;
    }

    /** An idle connection must not wait behind the request we are about to run. */
    private function closeIdle(): void
    {
        $read = [$this->idle->socket];
        $none = null;
        if (@socket_select($read, $none, $none, 0)) $this->idle = null; // its next request is here already
        else $this->close($this->idle);
    }

    /** Somebody waits for a free worker, or this one is told to stop: no time for an idle connection. */
    private function mustGo(): bool
    {
        if ($this->signalled) return true;
        $read = [$this->listener, $this->stopSocket];
        $none = null;
        return (bool) @socket_select($read, $none, $none, 0);
    }

    /** Makes the application's response fit the request. $keepAlive becomes false if the connection cannot stay open. */
    private function finish(string $response, string $method, bool &$keepAlive): string
    {
        $end = strpos($response, "\r\n\r\n");
        if ($end === false || !str_starts_with($response, 'HTTP/1.')) {
            server_log('App::handle() did not return an HTTP response');
            $keepAlive = false;
            return plain_response(500);
        }

        $head   = substr($response, 0, $end);
        $status = (int) substr($head, 9, 3);
        $noBody = $method === 'HEAD' || $status === 204 || $status === 304;

        if ($keepAlive) {
            // Without a length only the end of the connection tells the client where the body ends.
            if (stripos($head, "\r\nconnection: close") !== false) $keepAlive = false;
            elseif (!$noBody && stripos($head, "\r\ncontent-length:") === false && stripos($head, "\r\ntransfer-encoding:") === false) $keepAlive = false;
        }
        if (!$keepAlive && stripos($head, "\r\nconnection: keep-alive") !== false) {
            $head = preg_replace('/^(?:Connection|Keep-Alive):.*\r?\n?/mi', '', "$head\r\n") . 'Connection: close';
            return $head . ($noBody ? "\r\n\r\n" : substr($response, $end));
        }
        return $noBody ? "$head\r\n\r\n" : $response;
    }

    private function send(Connection $connection): void
    {
        $total = strlen($connection->out);
        while ($connection->sent < $total) {
            // The slice is limited: with a slow reader, copying all of the rest every time would add up.
            $part = $connection->sent === 0 && $total <= 1048576 ? $connection->out : substr($connection->out, $connection->sent, 1048576);
            $sent = @socket_send($connection->socket, $part, strlen($part), MSG_DONTWAIT);
            if ($sent === false) {
                if (in_array(socket_last_error($connection->socket), [SOCKET_EAGAIN, SOCKET_EINTR], true)) {
                    socket_clear_error($connection->socket);
                    if ($connection->sent === 0) $connection->deadline = microtime(true) + $this->options['write-timeout'];
                    return; // the rest goes out when the client has read some
                }
                $this->close($connection);
                return;
            }
            $connection->sent    += $sent;
            $connection->deadline = microtime(true) + $this->options['write-timeout'];
        }
        $connection->out  = '';
        $connection->sent = 0;

        if ($connection->drain) {
            @socket_shutdown($connection->socket, 1);
            $connection->deadline = microtime(true) + self::DRAIN_SECONDS;
        } elseif ($connection->close) {
            $this->close($connection);
        } elseif ($connection->in === '') {
            $this->idle           = $connection;
            $connection->deadline = microtime(true) + $this->options['keep-alive'];
        } else {
            $connection->deadline = microtime(true) + $this->options['read-timeout'];
        }
    }

    /** Answers without the application. Closing at once could destroy the answer while the client is still sending. */
    private function refuse(Connection $connection, int $status): void
    {
        $connection->in    = '';
        $connection->head  = null;
        $connection->out   = plain_response($status);
        $connection->drain = $connection->close = true;
        $this->send($connection);
    }

    private function close(Connection $connection): void
    {
        unset($this->connections[spl_object_id($connection->socket)]);
        if ($this->idle === $connection) $this->idle = null;
        $connection->close = true;
        $connection->head  = null; // an upload that has not arrived whole: its files go
        socket_close($connection->socket);
    }

    private function closeLate(): void
    {
        $now = microtime(true);
        foreach ($this->connections as $connection) {
            // A big upload gets as long as a running request does.
            $endsAt = $this->endsAt + ($connection->head?->form ? $this->options['stop-timeout'] : 0);
            if ($this->ending && $connection->out === '' && !$connection->drain && $now > $endsAt) $this->close($connection);
            elseif ($now <= $connection->deadline) continue;
            elseif ($connection->out === '' && !$connection->drain && ($connection->in !== '' || $connection->head)) $this->refuse($connection, 408);
            else $this->close($connection);
        }
    }

    /** No new connections from now on; run() returns when the ones with a request in progress are done. */
    private function end(): void
    {
        if ($this->ending) return;
        $this->ending = true;
        $this->endsAt = microtime(true) + self::FINISH_SECONDS;
        @fwrite($this->reports, 'leaving ' . getmypid() . "\n");
        foreach ($this->connections as $connection) {
            // Its request may be on the way, and closing now would lose it. An idle one had its answer.
            if ($connection->fresh) $connection->deadline = min($connection->deadline, microtime(true) + self::FRESH_SECONDS);
            elseif ($connection->in === '' && $connection->out === '' && !$connection->head && !$connection->drain) $this->close($connection);
        }
    }

    /**
     * PHP keeps what a request has freed, and objects that point at each other until there are 10,000.
     * Both go back to the system when the worker has nothing to do, the client has its answer.
     */
    private function purge(): void
    {
        restore_error_handler();
        try {
            gc_collect_cycles(); // may run destructors of the application
        } catch (Throwable $e) {
            server_log("A destructor failed: $e");
        } finally {
            set_error_handler(null);
        }
        gc_mem_caches();
        $this->held  = memory_get_usage(true);
        $this->clean = true;
    }

    /** Nothing of a request may be left for the next one, which is somebody else's. */
    private function reset(): void
    {
        foreach ($this->uploads as $path) if (is_file($path)) unlink($path);
        $this->uploads = [];
        $_GET = $_POST = $_FILES = $_COOKIE = $_REQUEST = $_SERVER = [];

        restore_error_handler();
        try {
            $this->app->reset();
            if ($this->asksLimit && ($limit = $this->app->maxWorkers()) !== null) {
                $this->asksLimit = false;
                @fwrite($this->reports, 'limit ' . (int) $limit . "\n");
            }
        } catch (Throwable $e) {
            // What is left in the application is unknown now, a new worker is the safe answer.
            server_log("App::reset() failed, replacing this worker: $e");
            $this->end();
        } finally {
            set_error_handler(null);
        }

        // PHP does this by itself at the end of a normal request.
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (session_id() !== '') {
            session_id('');
            $this->hadSession = true;
        }
        unset($_SESSION);
        header_remove();
        http_response_code(200);
        while (ob_get_level() > $this->outputLevel) ob_end_clean(); // left open by an exception in a view
        if (ob_get_level() === 0) $this->catchOutput();
    }

    /** session_start() looks at the cookie only until the first session of a process, later it keeps the id it has. */
    private function takeSessionId(): void
    {
        $id = $_COOKIE[session_name()] ?? '';
        session_id(is_string($id) && preg_match('/^[-,a-zA-Z0-9]{1,256}$/D', $id) ? $id : '');
    }

    /** What the application echoes outside of its own buffers goes to the log, see server_log(). */
    private function catchOutput(): void
    {
        ob_start(function (string $output) {
            if (trim($output) !== '') server_log('Output outside of the response: ' . trim($output));
            return '';
        }, 1);
    }

    /** Runs when the application called exit() or hit a fatal error. */
    private function died(): void
    {
        if (!$this->current) return;
        server_log("The application ended the worker during {$_SERVER['REQUEST_METHOD']} {$_SERVER['REQUEST_URI']}");
        $response = plain_response(500);
        if (!$this->begun) @socket_send($this->current->socket, $response, strlen($response), MSG_DONTWAIT);
        foreach ($this->uploads as $path) @unlink($path);
    }
}
