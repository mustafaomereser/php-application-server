<?php

/**
 * Parent of the workers: forks them, replaces the ones that end, and stops them when the master
 * closes our stdin. It never loads the application, so a new worker always boots it itself.
 */
final class Pool
{
    private $listener;
    private $master;

    /** Workers hold the second end; when ours closes, all of them stop. It also closes if we die. */
    private array $stopPair;
    /** Workers write "ready <pid>" and "leaving <pid>" to the second end. */
    private array $reportPair;

    /** @var array<int, object> one entry per worker number */
    private array $slots = [];
    /** @var array<int, int> pid => pid, workers that finish their last connections, already replaced */
    private array $leaving = [];
    private bool $reported = false;

    public function __construct(private array $options)
    {
        // Opened by the master and passed on as descriptors 3 and 4.
        $this->listener = fopen('php://fd/3', 'r+');
        $this->master   = fopen('php://fd/4', 'w');
        if (!$this->listener || !$this->master) usage_error('--pool is internal, start the server without it');

        stream_set_blocking($this->listener, false);
        $this->stopPair   = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->reportPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($this->reportPair[0], false);

        for ($i = 0; $i < $options['workers']; $i++) $this->slots[$i] = (object) ['pid' => 0, 'ready' => false, 'failures' => 0, 'startAt' => 0.0];
    }

    /** Returns in every worker, right after the fork. The pool itself ends in here. */
    public function run(): Worker
    {
        pcntl_async_signals(true);
        // The master decides. Ctrl-C reaches the whole process group and must not end us before it.
        foreach ([SIGTERM, SIGINT, SIGHUP, SIGUSR2, SIGCHLD] as $signal) pcntl_signal($signal, function () {});

        while (true) {
            foreach ($this->slots as $number => $slot) {
                if (!$slot->pid && microtime(true) >= $slot->startAt && $worker = $this->fork($number, $slot)) return $worker;
            }

            $read = [STDIN, $this->reportPair[0]];
            $none = null;
            if (@stream_select($read, $none, $none, 1) && in_array(STDIN, $read, true)) break;

            // Reports first: they say whether an exit was planned.
            $this->readReports();
            $this->reap();
        }

        $this->stop();
        exit(0);
    }

    private function fork(int $number, object $slot): ?Worker
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            server_log('fork failed, trying again');
            $slot->startAt = microtime(true) + 1;
            return null;
        }
        if ($pid > 0) {
            $slot->pid   = $pid;
            $slot->ready = false;
            return null;
        }

        // The worker. Our end of the stop pair must not live on in it.
        fclose($this->stopPair[0]);
        fclose($this->reportPair[0]);
        fclose($this->master);
        fclose(STDIN);
        $this->master = fopen('/dev/null', 'r'); // takes descriptor 0, so the application cannot read our control pipe
        define('WORKER_ID', $number);
        return new Worker($this->options, $this->listener, $this->stopPair[1], $this->reportPair[1]);
    }

    private function readReports(): void
    {
        while ($line = fgets($this->reportPair[0])) {
            [$what, $pid] = explode(' ', trim($line));
            foreach ($this->slots as $slot) {
                if ($slot->pid !== (int) $pid) continue;
                if ($what === 'ready') {
                    $slot->ready    = true;
                    $slot->failures = 0;
                } else {
                    $this->leaving[$slot->pid] = $slot->pid;
                    $slot->pid                 = 0;
                }
            }
        }

        if (!$this->reported && !array_filter($this->slots, fn($slot) => !$slot->ready)) $this->report('ready');
    }

    private function report(string $state): void
    {
        $this->reported = $state === 'ready';
        @fwrite($this->master, "$state\n");
    }

    private function reap(): void
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            if (isset($this->leaving[$pid])) {
                unset($this->leaving[$pid]);
                continue;
            }
            foreach ($this->slots as $number => $slot) {
                if ($slot->pid !== $pid) continue;
                $slot->pid = 0;
                $how       = pcntl_wifsignaled($status) ? 'signal ' . pcntl_wtermsig($status) : 'exit code ' . pcntl_wexitstatus($status);
                if ($slot->ready) {
                    server_log("Worker #$number died ($how), replacing it");
                    continue;
                }
                // It did not even start. Trying again at once would be a tight fork loop.
                $delay         = min(30, 2 ** min(5, $slot->failures++));
                $slot->startAt = microtime(true) + $delay;
                server_log("Worker #$number did not start ($how), next try in {$delay} s");
                if (!$this->reported) $this->report('failed');
            }
        }
    }

    private function stop(): void
    {
        fclose($this->stopPair[0]);
        $deadline = microtime(true) + $this->options['stop-timeout'];
        while (pcntl_waitpid(-1, $status, WNOHANG) !== -1) {
            if (microtime(true) > $deadline) {
                foreach ([...array_column($this->slots, 'pid'), ...$this->leaving] as $pid) if ($pid) posix_kill($pid, SIGKILL);
            }
            usleep(10_000); // SIGCHLD ends it early
        }
    }
}
