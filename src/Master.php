<?php

/**
 * The process you start and signal. It opens the listening socket once and keeps it open, so a
 * connection that arrives during a reload waits in the queue and is not refused.
 *
 * SIGTERM, SIGINT: graceful stop. SIGHUP, SIGUSR2: graceful reload.
 */
final class Master
{
    private const START_TIMEOUT = 60;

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
        $this->listen();

        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) pcntl_signal($signal, function () { $this->stop = true; });
        foreach ([SIGHUP, SIGUSR2] as $signal) pcntl_signal($signal, function () { $this->reload = true; });
        pcntl_signal(SIGCHLD, function () {}); // only to wake up the select below

        $workers = $this->options['workers'] . ($this->options['max-workers'] > $this->options['workers'] ? " to {$this->options['max-workers']}" : '');
        server_log("Listening on {$this->options['listen']} (workers: $workers, max requests: {$this->options['max-requests']})");
        $limit = (int) @file_get_contents('/proc/sys/net/core/somaxconn');
        if ($limit && $limit < $this->options['backlog']) server_log("The kernel lets only $limit connections wait, not {$this->options['backlog']}: see net.core.somaxconn in the README");
        if ($this->options['pid-file'] !== '') file_put_contents($this->options['pid-file'], getmypid() . "\n");
        $this->startPool();

        while (true) {
            $read = array_map(fn($pool) => $pool->status, $this->pools);
            $none = null;
            if ($read) @stream_select($read, $none, $none, 1);
            else usleep(100_000);

            foreach ($this->pools as $id => $pool) $this->check($id, $pool);

            if ($this->stop) {
                foreach ($this->pools as $pool) $this->stopPool($pool);
                if (!$this->pools) break;
                continue;
            }
            if ($this->reload) {
                $this->reload = false;
                server_log('Reload: starting new workers');
                // One that is still starting has read older files than this reload is about.
                foreach ($this->pools as $pool) if ($pool->state === 'starting') $this->stopPool($pool);
                $this->startPool();
            }
            if (!array_filter($this->pools, fn($pool) => $pool->state !== 'stopping') && microtime(true) >= $this->startAt) $this->startPool();
        }

        if ($path = $this->socketPath()) @unlink($path);
        if ($this->options['pid-file'] !== '') @unlink($this->options['pid-file']);
        server_log('Stopped');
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
            if (@stream_socket_client("unix://$path", $errno, $error, 1)) usage_error("Another server is listening on $path");
            unlink($path); // left behind by a server that was killed
        }

        $umask          = umask(0777 & ~octdec($this->options['socket-mode']));
        $context        = stream_context_create(['socket' => ['backlog' => $this->options['backlog']]]);
        $this->listener = @stream_socket_server($path !== null ? "unix://$path" : "tcp://{$this->options['listen']}", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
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
        $command = [PHP_BINARY, ...$this->configFlags(), ...$this->phpFlags(), $script, '--pool', ...array_slice($this->argv, 1)];

        // stdin: closes when this process stops the pool, or dies. 3: the listener. 4: the pool reports here.
        $process = proc_open($command, [0 => ['pipe', 'r'], 3 => $this->listener, 4 => ['pipe', 'w']], $pipes);
        if (!$process) {
            server_log('Cannot start a php process, trying again');
            $this->startAt = microtime(true) + 1;
            return;
        }
        stream_set_blocking($pipes[4], false);

        $this->pools[] = (object) [
            'process'  => $process,
            'control'  => $pipes[0],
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

    private function stopPool(object $pool): void
    {
        if ($pool->state === 'stopping') return;
        $pool->state    = 'stopping';
        $pool->deadline = microtime(true) + $this->options['stop-timeout'] + 5;
        fclose($pool->control);
    }

    private function check(int $id, object $pool): void
    {
        $report = $pool->state === 'stopping' ? '' : (string) fgets($pool->status);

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
        if ($pool->state === 'stopping' && $late) proc_terminate($pool->process, SIGKILL);

        if (!proc_get_status($pool->process)['running']) {
            if ($pool->state !== 'stopping') server_log('The worker pool died');
            proc_close($pool->process);
            unset($this->pools[$id]);
        }
    }
}
