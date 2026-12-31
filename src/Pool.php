<?php

/**
 * Parent of the workers: forks them, replaces the ones that end, and stops them when the master
 * closes our stdin. It never loads the application, so a new worker always boots it itself.
 */
final class Pool
{
    /** How often to look whether connections wait for a worker, and how long none may before one is let go. */
    private const LOOK_US      = 50_000;
    private const CALM_SECONDS = 10;

    private $listener;
    private $master;

    /** Workers write "ready <pid>" and "leaving <pid>" to the second end. */
    private array $reportPair;

    /** @var array<int, object> one entry per worker number */
    private array $slots = [];
    /** @var array<int, int> pid => pid, workers that finish their last connections, already replaced */
    private array $leaving = [];
    private bool $reported = false;
    private bool $elastic;
    private bool $waited    = false; // connections were waiting at the last look
    private float $growAt   = 0;     // not before this time
    private float $shrinkAt = 0;

    public function __construct(private array $options)
    {
        // Opened by the master and passed on as descriptors 3 and 4.
        $this->listener = fopen('php://fd/3', 'r+');
        $this->master   = fopen('php://fd/4', 'w');
        if (!$this->listener || !$this->master) usage_error('--pool is internal, start the server without it');

        $this->reportPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($this->reportPair[0], false);

        $this->elastic = $options['max-workers'] > $options['workers'];
        for ($i = 0; $i < $options['workers']; $i++) $this->addSlot();
    }

    /** "stop" is our end of a socket pair. The worker stops when it closes, which it also does if we die. */
    private function addSlot(): void
    {
        for ($number = 0; isset($this->slots[$number]); $number++);
        $this->slots[$number] = (object) ['pid' => 0, 'ready' => false, 'failures' => 0, 'startAt' => 0.0, 'stop' => null];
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
            if (@stream_select($read, $none, $none, $this->elastic ? 0 : 1, $this->elastic ? self::LOOK_US : 0) && in_array(STDIN, $read, true)) break;

            // Reports first: they say whether an exit was planned.
            $this->readReports();
            $this->reap();
            if ($this->elastic && $this->reported) $this->resize();
        }

        $this->stop();
        exit(0);
    }

    private function fork(int $number, object $slot): ?Worker
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid  = $pair ? pcntl_fork() : -1;
        if ($pid === -1) {
            server_log('fork failed, trying again');
            $slot->startAt = microtime(true) + 1;
            return null;
        }
        if ($pid > 0) {
            $slot->pid   = $pid;
            $slot->ready = false;
            $slot->stop  = $pair[0]; // replaces the one of a worker that is gone or leaving
            return null;
        }

        // The worker. Our ends of the stop pairs must not live on in it, not those of the others either.
        fclose($pair[0]);
        foreach ($this->slots as $other) if (is_resource($other->stop)) fclose($other->stop);
        fclose($this->reportPair[0]);
        fclose($this->master);
        fclose(STDIN);
        $this->master = fopen('/dev/null', 'r'); // takes descriptor 0, so the application cannot read our control pipe
        define('WORKER_ID', $number);
        return new Worker($this->options, $this->listener, $pair[1], $this->reportPair[1]);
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
                if ($this->reported && count($this->slots) > $this->options['workers']) {
                    server_log("Worker #$number did not start ($how)");
                    unset($this->slots[$number]);
                    $this->growAt = microtime(true) + 30;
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

    /**
     * More workers while connections wait although the workers do nothing but wait themselves, for a
     * database or another service. Workers that compute are short of CPU, and more of them would not help.
     */
    private function resize(): void
    {
        $now    = microtime(true);
        $before = $this->waited;
        if ($this->waited = $this->connectionsWait()) $this->shrinkAt = $now + self::CALM_SECONDS;
        $count = count($this->slots);

        if ($before && $this->waited && $now >= $this->growAt && $count < $this->options['max-workers'] && $this->workersWait()) {
            foreach ($this->slots as $slot) if (!$slot->ready) return; // the last ones are still starting
            $more = min(max(2, intdiv($count, 2)), $this->options['max-workers'] - $count);
            server_log('All workers are waiting, starting ' . $more . ' more (' . $count + $more . ')');
            while ($more--) $this->addSlot();
        } elseif ($count > $this->options['workers'] && $now >= $this->shrinkAt) {
            // A few at a time: when they are missed, connections wait again and this ends.
            $less = min(max(1, intdiv($count, 10)), $count - $this->options['workers']);
            foreach (array_slice(array_keys($this->slots), -$less) as $number) {
                $slot = $this->slots[$number];
                if ($slot->pid) $this->leaving[$slot->pid] = $slot->pid;
                if (is_resource($slot->stop)) fclose($slot->stop);
                unset($this->slots[$number]);
            }
            $this->shrinkAt = $now + 1;
            if (count($this->slots) === $this->options['workers']) server_log("Back to {$this->options['workers']} workers");
        }
    }

    /** A connection a free worker is about to take does not count, so one look is not enough. */
    private function connectionsWait(): bool
    {
        for ($i = 0; $i < 5; $i++) {
            if ($i) usleep(2000);
            $read = [$this->listener];
            $none = null;
            if (!@stream_select($read, $none, $none, 0)) return false;
        }
        return true;
    }

    /** Whether most workers sleep. In the queue of connections of a busy server there are no idle ones. */
    private function workersWait(): bool
    {
        $asleep = $looked = 0;
        foreach ($this->slots as $slot) {
            $stat = @file_get_contents("/proc/$slot->pid/stat");
            if (!$stat) continue;
            $looked++;
            if (($stat[strrpos($stat, ')') + 2] ?? '') !== 'R') $asleep++;
        }
        return $asleep * 2 >= $looked;
    }

    private function stop(): void
    {
        foreach ($this->slots as $slot) if (is_resource($slot->stop)) fclose($slot->stop);
        $deadline = microtime(true) + $this->options['stop-timeout'];
        while (pcntl_waitpid(-1, $status, WNOHANG) !== -1) {
            if (microtime(true) > $deadline) {
                foreach ([...array_column($this->slots, 'pid'), ...$this->leaving] as $pid) if ($pid) posix_kill($pid, SIGKILL);
            }
            usleep(10_000); // SIGCHLD ends it early
        }
    }
}
