<?php

/**
 * The process you start and signal. It opens the listening socket once and keeps it open, so a
 * connection that arrives during a reload waits in the queue and is not refused.
 *
 * SIGTERM, SIGINT: graceful stop. SIGHUP, SIGUSR2: graceful reload.
 *
 * A reload replaces this process as well, by exec(): the process id, the socket and the running
 * workers stay, the code and all options are new.
 */
final class Master
{
    private const START_TIMEOUT = 60;
    private const HANDOVER      = 'PHP_APPLICATION_SERVER_HANDOVER';
    private const SIGNALS       = [SIGTERM, SIGINT, SIGHUP, SIGUSR2];

    /** @var array<int, object> pools that are starting, serving or finishing their last requests */
    private array $pools = [];
    private $listener;
    private bool $stop     = false;
    private bool $reload   = false;
    private float $startAt = 0;

    public function __construct(private array $options, private array $argv)
    {
    }

    public function run(): void
    {
        $handover = json_decode((string) getenv(self::HANDOVER), true);
        putenv(self::HANDOVER);
        $handover ? $this->takeOver($handover) : $this->listen();

        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) pcntl_signal($signal, function () { $this->stop = true; });
        foreach ([SIGHUP, SIGUSR2] as $signal) pcntl_signal($signal, function () { $this->reload = true; });
        pcntl_signal(SIGCHLD, function () {}); // only to wake up the select below
        pcntl_sigprocmask(SIG_UNBLOCK, self::SIGNALS); // blocked by handOver()

        $workers = $this->options['workers'] . ($this->options['max-workers'] > $this->options['workers'] ? " to {$this->options['max-workers']}" : '');
        server_log("Listening on {$this->options['listen']} (workers: $workers, max requests: {$this->options['max-requests']})");
        $limit = (int) @file_get_contents('/proc/sys/net/core/somaxconn');
        if ($limit && $limit < $this->options['backlog']) server_log("The kernel lets only $limit connections wait, not {$this->options['backlog']}: see net.core.somaxconn in the README");
        if ($this->options['pid-file'] !== '') file_put_contents($this->options['pid-file'], getmypid() . "\n");
        $this->startPool();

        while (true) {
            $read = array_filter(array_map(fn($pool) => $pool->status, $this->pools)); // none after a reload, SIGCHLD wakes us
            $none = null;
            if ($read) @stream_select($read, $none, $none, 1);
            else usleep(100_000);

            foreach ($this->pools as $id => $pool) $this->check($id, $pool);

            if ($this->stop) {
                foreach ($this->pools as $pool) $this->stopPool($pool, true);
                if (!$this->pools) break;
                continue;
            }
            if ($this->reload) {
                $this->reload = false;
                if (!$this->handOver()) continue;
                // Only without /proc: the process stays, and with it its own code and options.
                server_log('Reload: starting new workers');
                // One that is still starting has read older files than this reload is about.
                foreach ($this->pools as $pool) if ($pool->state === 'starting') $this->stopPool($pool);
                $this->startPool();
            }
            if (!array_filter($this->pools, fn($pool) => in_array($pool->state, ['starting', 'serving'], true)) && microtime(true) >= $this->startAt) $this->startPool();
        }

        if ($path = $this->socketPath()) @unlink($path);
        if ($this->options['pid-file'] !== '') @unlink($this->options['pid-file']);
        server_log('Stopped');
    }

    /**
     * Starts this process anew in its place. Returns true when that is not possible here and the
     * workers have to be replaced without it, false when the new code cannot be used.
     */
    private function handOver(): bool
    {
        if (!function_exists('pcntl_exec') || !$this->listenerToStdin()) return true;

        // A mistake there would end the server, so it is tried in another process.
        $flags   = $this->phpFlags();
        $process = proc_open([PHP_BINARY, ...$flags, $this->argv[0], '--try', ...array_slice($this->argv, 1)], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], STDERR], $pipes);
        if (!$process || proc_close($process) !== 0) {
            server_log('Reload failed, see above. The old workers keep serving.');
            return false;
        }

        $pools = array_map(fn($pool) => ['pid' => $pool->pid, 'state' => $pool->state, 'deadline' => $pool->deadline], array_values($this->pools));
        $state = json_encode(['listen' => $this->options['listen'], 'pid-file' => $this->options['pid-file'], 'pools' => $pools]);

        // A signal that arrives before the new code has its handlers waits, instead of ending the process.
        pcntl_sigprocmask(SIG_BLOCK, self::SIGNALS);
        // The shell closes what exec() would leave open: PHP keeps the file it runs, one more with every reload.
        @pcntl_exec('/bin/sh', ['-c', 'exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; exec "$@"', 'sh', PHP_BINARY, ...$flags, ...$this->argv], [self::HANDOVER => $state] + getenv());
        pcntl_sigprocmask(SIG_UNBLOCK, self::SIGNALS);
        server_log('exec failed: ' . pcntl_strerror(pcntl_get_last_error()));
        return true;
    }

    /**
     * The one descriptor that has to survive exec(), as number 0. PHP can use any inherited number,
     * but closes only 0, 1 and 2: another one would stay open for ever, and one more with every reload.
     */
    private function listenerToStdin(): bool
    {
        if ($this->listener === STDIN) return true;
        $inode = fstat($this->listener)['ino'];
        foreach (@scandir('/proc/self/fd') ?: [] as $number) {
            if (!ctype_digit($number) || (@stat("/proc/self/fd/$number")['ino'] ?? 0) !== $inode) continue;
            if (is_resource(STDIN)) fclose(STDIN);
            $copy = fopen("php://fd/$number", 'r+'); // takes the lowest free number
            if (!$copy || (@stat('/proc/self/fd/0')['ino'] ?? 0) !== $inode) return false;
            fclose($this->listener);
            $this->listener = $copy;
            return true;
        }
        return false;
    }

    /** The other side of handOver(). */
    private function takeOver(array $state): void
    {
        if ($state['listen'] === $this->options['listen']) {
            $this->listener = STDIN;
            socket_listen(socket_import_stream(STDIN), $this->options['backlog']); // it may have changed
            if ($path = $this->socketPath()) chmod($path, octdec($this->options['socket-mode']));
        } else {
            fclose(STDIN);
            fopen('/dev/null', 'r');
            $this->listen();
            if (str_starts_with($state['listen'], 'unix:')) @unlink(substr($state['listen'], 5));
        }
        if ($state['pid-file'] !== '' && $state['pid-file'] !== $this->options['pid-file']) @unlink($state['pid-file']);

        server_log('Reload: starting new workers');
        foreach ($state['pools'] as $pool) {
            $this->pools[] = $pool = (object) ($pool + ['process' => null, 'control' => null, 'status' => null]);
            // One that is still starting has read older files than this reload is about.
            if ($pool->state === 'starting') $this->stopPool($pool);
        }
    }

    private function socketPath(): ?string
    {
        return str_starts_with($this->options['listen'], 'unix:') ? substr($this->options['listen'], 5) : null;
    }

    private function listen(): void
    {
        $path = $this->socketPath();
        if ($path !== null && file_exists($path)) {
            if (filetype($path) !== 'socket') usage_error("$path exists and is not a socket");
            for ($i = 0; $i < 15 && $used = @stream_socket_client("unix://$path", $errno, $error, 1); $i++) usleep(100_000); // the workers of one that was killed
            if ($used) usage_error("Another server is listening on $path");
            @unlink($path); // left behind by a server that was killed
        }

        $umask          = umask(0777 & ~octdec($this->options['socket-mode']));
        $context        = stream_context_create(['socket' => ['backlog' => $this->options['backlog']]]);
        for ($i = 0; $i < 15; $i++) {
            $this->listener = @stream_socket_server($path !== null ? "unix://$path" : "tcp://{$this->options['listen']}", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
            if ($this->listener || !str_contains($error, posix_strerror(SOCKET_EADDRINUSE))) break; // $errno stays 0
            usleep(100_000);
        }
        umask($umask);
        if (!$this->listener) {
            fwrite(STDERR, "Cannot listen on {$this->options['listen']}: $error\n");
            exit(1);
        }
    }

    /**
     * A new php process and not a fork: opcache memory is shared with forks, and with
     * validate_timestamps=0 it would hand the old code to the new workers.
     */
    private function startPool(): void
    {
        $script  = $this->argv[0][0] === '/' ? $this->argv[0] : getcwd() . '/' . $this->argv[0];
        // opcache leaves out files younger than two seconds, and takes the start of the process for the time: what a deploy
        // has written right before the reload would never be cached, and compiled again by every request that includes it.
        $command = [PHP_BINARY, '-d', 'opcache.file_update_protection=0', ...$this->configFlags(), ...$this->phpFlags(), $script, '--pool', ...array_slice($this->argv, 1)];

        // stdin: closes when this process dies, or on exec(). 3: the listener. 4: the pool reports here.
        $process = proc_open($command, [0 => ['pipe', 'r'], 3 => $this->listener, 4 => ['pipe', 'w']], $pipes);
        if (!$process) {
            server_log('Cannot start a php process, trying again');
            $this->startAt = microtime(true) + 1;
            return;
        }
        stream_set_blocking($pipes[4], false);

        $this->pools[] = (object) [
            'process'  => $process, // only to keep it: PHP waits for the process when this goes
            'pid'      => proc_get_status($process)['pid'],
            'control'  => $pipes[0], // only to keep it open
            'status'   => $pipes[4],
            'state'    => 'starting',
            'deadline' => microtime(true) + self::START_TIMEOUT,
        ];
        $this->startAt = microtime(true) + 1; // the earliest time for another one if this one dies
    }

    /** "php" of server.json. Read again for every reload; the pool reads the rest of the file itself. */
    private function configFlags(): array
    {
        if ($this->options['config'] !== null) {
            try {
                $this->options['php'] = read_config($this->options['config'])['php'];
            } catch (RuntimeException $e) {
                server_log($e->getMessage());
            }
        }
        $flags = [];
        foreach ($this->options['php'] as $name => $value) array_push($flags, '-d', "$name=$value");
        return $flags;
    }

    /** The -d and -c flags this process was started with; PHP does not expose them. */
    private function phpFlags(): array
    {
        $line = @file_get_contents('/proc/self/cmdline');
        if (!$line) return []; // macOS: settings have to be in php.ini
        $flags = array_slice(explode("\0", substr($line, 0, -1)), 1, -count($this->argv));
        if (end($flags) === '-f') array_pop($flags);
        return $flags;
    }

    /**
     * "retiring" after a reload: it ends when its last request does, and that one may have asked for more
     * time with AppServer::timeout(). "stopping" when the server ends: then nobody gets more than stop-timeout.
     */
    private function stopPool(object $pool, bool $final = false): void
    {
        if ($pool->state === 'stopping' || (!$final && $pool->state === 'retiring')) return;
        $pool->state    = $final ? 'stopping' : 'retiring';
        $pool->deadline = $final ? microtime(true) + $this->options['stop-timeout'] + 5 : 0;
        if ($final) posix_kill($pool->pid, SIGUSR2);
        posix_kill($pool->pid, SIGUSR1); // a pool of version 1.2 knows only this one
    }

    private function check(int $id, object $pool): void
    {
        $report = !in_array($pool->state, ['starting', 'serving'], true) || !$pool->status ? '' : (string) fgets($pool->status);

        if ($report === "ready\n") {
            $pool->state = 'serving';
            foreach ($this->pools as $other) if ($other !== $pool) $this->stopPool($other);
            server_log('Workers ready');
        }

        $late = microtime(true) > $pool->deadline;
        if ($pool->state === 'starting' && ($late || $report === "failed\n")) {
            // Without older workers to fall back on, the pool keeps trying by itself.
            if (array_filter($this->pools, fn($other) => $other->state === 'serving')) {
                server_log('Reload failed: the new workers do not start. The old ones keep serving.');
                $this->stopPool($pool);
            }
        }
        if ($pool->state === 'stopping' && $late) posix_kill($pool->pid, SIGKILL);

        if (pcntl_waitpid($pool->pid, $status, WNOHANG) !== 0) {
            if (in_array($pool->state, ['starting', 'serving'], true)) server_log('The worker pool died');
            unset($this->pools[$id]);
        }
    }
}
