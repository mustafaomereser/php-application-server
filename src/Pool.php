<?php

/**
 * Parent of the workers: forks them, replaces the ones that end, and stops them when the master
 * sends SIGUSR1 or is gone. It never loads the application, so a new worker always boots it itself.
 */
final class Pool
{
    /** How often to look whether connections wait for a worker, and how long none may before one is let go. */
    private const LOOK_US      = 50_000;
    private const CALM_SECONDS = 10;
    /** Parts of the memory that stay free: none are started below the first, and some let go below the second. */
    private const KEEP_FREE = 0.15;
    private const TOO_FULL  = 0.05;
    /** What a worker is doing, one record for each: when the request began, and which it is. */
    private const RECORD = 256;

    private $listener;
    private $master;

    /** Workers write "ready <pid>" and "leaving <pid>" to the second end. */
    private array $reportPair;

    /** @var array<int, object> one entry per worker number */
    private array $slots = [];
    /** @var array<int, object> pid => its slot of before, workers that finish their last connections, already replaced */
    private array $leaving = [];
    private bool $reported = false;
    private bool $elastic;
    private bool $waited    = false; // connections were waiting at the last look
    private float $growAt   = 0;     // not before this time
    private float $shrinkAt = 0;
    private int $limit;              // max-workers, or less if the application says so
    private bool $full      = false; // no memory for more, already logged
    private $records        = null;
    private string $recordsPath = '';
    private float $timedAt  = 0;

    public function __construct(private array $options)
    {
        // Opened by the master and passed on as descriptors 3 and 4.
        $this->listener = fopen('php://fd/3', 'r+');
        $this->master   = fopen('php://fd/4', 'w');
        if (!$this->listener || !$this->master) usage_error('--pool is internal, start the server without it');

        $this->reportPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($this->reportPair[0], false);

        $this->limit = $options['max-workers'];
        if ($options['request-timeout'] > 0) {
            $this->recordsPath = tempnam(sys_get_temp_dir(), 'app-server-');
            $this->records     = fopen($this->recordsPath, 'r+');
            stream_set_read_buffer($this->records, 0);
        }
        $this->elastic = $options['max-workers'] > $options['workers'];
        for ($i = 0; $i < $options['workers']; $i++) $this->addSlot();
    }

    /** "stop" is our end of a socket pair. The worker stops when it closes, which it also does if we die. */
    private function addSlot(): void
    {
        for ($number = 0; isset($this->slots[$number]); $number++);
        $this->slots[$number] = (object) ['pid' => 0, 'ready' => false, 'failures' => 0, 'startAt' => 0.0, 'stop' => null, 'record' => 0];
    }

    /** Returns in every worker, right after the fork. The pool itself ends in here. */
    public function run(): Worker
    {
        pcntl_async_signals(true);
        // The master decides. Ctrl-C reaches the whole process group and must not end us before it.
        foreach ([SIGTERM, SIGINT, SIGHUP, SIGUSR2, SIGCHLD] as $signal) pcntl_signal($signal, function () {});

        $stop = false;
        pcntl_signal(SIGUSR1, function () use (&$stop) { $stop = true; });
        $master = posix_getppid();
        $stdin  = [STDIN];

        while (!$stop && posix_getppid() === $master) {
            foreach ($this->slots as $number => $slot) {
                if (!$slot->pid && microtime(true) >= $slot->startAt && $worker = $this->fork($number, $slot)) return $worker;
            }

            $read = [...$stdin, $this->reportPair[0]];
            $none = null;
            if (@stream_select($read, $none, $none, $this->elastic ? 0 : 1, $this->elastic ? self::LOOK_US : 0) && in_array(STDIN, $read, true)) {
                $stdin = []; // the master has died or is new, see Master::handOver(); its process id tells
                usleep(20_000);
            }

            // Reports first: they say whether an exit was planned.
            $this->readReports();
            $this->reap();
            if ($this->elastic && $this->reported) $this->resize();
            if ($this->records) $this->endLate();
        }

        $this->stop();
        exit(0);
    }

    private function fork(int $number, object $slot): ?Worker
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        // Not the number of the slot: the worker that leaves it may still be at work.
        $taken = array_column([...array_filter($this->slots, fn($other) => $other->pid), ...$this->leaving], 'record');
        for ($record = 0; in_array($record, $taken, true); $record++);
        $slot->record = $record;
        if ($this->records) $this->write($this->records, $record, '0');

        $pid = $pair ? pcntl_fork() : -1;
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
        $log = null;
        if ($this->records) {
            // Opened anew: a copy would share its position with ours and with the other workers.
            $log = fopen($this->recordsPath, 'r+');
            stream_set_write_buffer($log, 0);
            fclose($this->records);
        }
        return new Worker($this->options, $this->listener, $pair[1], $this->reportPair[1], $log ? fn(string $what) => self::write($log, $record, $what) : null);
    }

    private static function write($file, int $record, string $what): void
    {
        fseek($file, $record * self::RECORD);
        fwrite($file, str_pad(substr($what, 0, self::RECORD - 1), self::RECORD - 1) . "\n");
    }

    /** Kills the workers whose request takes too long. They cannot do it: PHP does not get to it while it waits for a database. */
    private function endLate(): void
    {
        $now = microtime(true);
        if ($now < $this->timedAt) return;
        $this->timedAt = $now + 1;
        foreach ([...$this->slots, ...$this->leaving] as $slot) {
            if (!$slot->pid) continue;
            fseek($this->records, $slot->record * self::RECORD);
            [$began, $what] = explode(' ', trim((string) fread($this->records, self::RECORD)), 2) + ['0', ''];
            if (!(float) $began || $now - (float) $began <= $this->options['request-timeout']) continue;
            server_log("$what takes longer than {$this->options['request-timeout']} s, ending its worker");
            posix_kill($slot->pid, SIGKILL);
        }
    }

    private function readReports(): void
    {
        while ($line = fgets($this->reportPair[0])) {
            [$what, $pid] = explode(' ', trim($line));
            if ($what === 'limit') {
                $this->limit = max($this->options['workers'], min($this->options['max-workers'], (int) $pid));
                continue;
            }
            foreach ($this->slots as $slot) {
                if ($slot->pid !== (int) $pid) continue;
                if ($what === 'ready') {
                    $slot->ready    = true;
                    $slot->failures = 0;
                } else {
                    $this->leaving[$slot->pid] = clone $slot;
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

        if ($before && $this->waited && $now >= $this->growAt && $count < $this->limit && $this->workersWait()) {
            foreach ($this->slots as $slot) if (!$slot->ready) return; // the last ones are still starting
            $more = min(max(2, intdiv($count, 2)), $this->limit - $count, $this->room());
            if ($more < 1) {
                if (!$this->full) server_log("All $count workers are waiting, but there is no memory for more");
                $this->full   = true;
                $this->growAt = $now + 1;
                return;
            }
            $this->full = false;
            server_log('All workers are waiting, starting ' . $more . ' more (' . $count + $more . ')');
            while ($more--) $this->addSlot();
        } elseif ($count > $this->options['workers'] && ($now >= $this->shrinkAt || $count > $this->limit || $this->tooFull($now))) {
            // A few at a time: when they are missed, connections wait again and this ends.
            $less = min(max(1, intdiv($count, 10)), $count - $this->options['workers']);
            foreach (array_slice(array_keys($this->slots), -$less) as $number) {
                $slot = $this->slots[$number];
                if ($slot->pid) $this->leaving[$slot->pid] = $slot;
                if (is_resource($slot->stop)) fclose($slot->stop);
                unset($this->slots[$number]);
            }
            $this->shrinkAt = $now + 1;
            if (count($this->slots) === $this->options['workers']) server_log("Back to {$this->options['workers']} workers");
        }
    }

    /** How many more workers fit into the memory. */
    private function room(): int
    {
        [$free, $total] = self::memory();
        if (!$total) return PHP_INT_MAX;

        // What one has for itself; code and opcache are shared.
        $size = 0;
        foreach (array_slice($this->slots, 0, 4) as $slot) {
            preg_match_all('/^Private_\w+:\s+(\d+)/m', (string) @file_get_contents("/proc/$slot->pid/smaps_rollup"), $m);
            $size = max($size, array_sum($m[1]) * 1024);
        }
        return max(0, (int) (($free - $total * self::KEEP_FREE) / max($size, 8 << 20)));
    }

    private function tooFull(float $now): bool
    {
        static $next = 0, $full = false;
        if ($now >= $next) {
            [$free, $total] = self::memory();
            $full = $total && $free < $total * self::TOO_FULL;
            $next = $now + 1;
            if ($full) server_log('The memory is nearly full, letting workers go');
            return $full;
        }
        return false;
    }

    /** [free, all] in bytes, of the machine or of the control group (systemd, Docker) where less is left. 0: unknown. */
    private static function memory(): array
    {
        if (!preg_match('/^MemTotal:\s+(\d+).*^MemAvailable:\s+(\d+)/ms', (string) @file_get_contents('/proc/meminfo'), $m)) return [0, 0];
        $least = [$m[2] * 1024, $m[1] * 1024];

        if (preg_match('~^0::(/.*)$~m', (string) @file_get_contents('/proc/self/cgroup'), $m)) {
            for ($group = rtrim($m[1], '/'); ; $group = dirname($group)) {
                $path = '/sys/fs/cgroup' . rtrim($group, '/');
                $max  = trim((string) @file_get_contents("$path/memory.max"));
                if (ctype_digit($max)) {
                    // Files in the cache are given back when somebody needs the memory.
                    preg_match('/^inactive_file (\d+)/m', (string) @file_get_contents("$path/memory.stat"), $cache);
                    $free = $max - (int) @file_get_contents("$path/memory.current") + ($cache[1] ?? 0);
                    if ($free < $least[0]) $least = [$free, (int) $max];
                }
                if (strlen($group) <= 1) break;
            }
        }
        return $least;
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
                foreach ([...array_column($this->slots, 'pid'), ...array_keys($this->leaving)] as $pid) if ($pid) posix_kill($pid, SIGKILL);
            }
            usleep(10_000); // SIGCHLD ends it early
        }
        if ($this->records) @unlink($this->recordsPath);
    }
}
