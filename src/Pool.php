<?php

/**
 * Parent of the workers: forks them, replaces the ones that end, and stops them when the master
 * says so or is gone. SIGUSR1: a reload, requests with a limit of their own may go on. SIGUSR2: the end. It never loads the application, so a new worker always boots it itself.
 */
final class Pool
{
    /** How often to look whether connections wait for a worker, and how long none may before one is let go. */
    private const LOOK_US      = 50_000;
    private const CALM_SECONDS = 10;
    private const WATCH_US     = 200_000;
    /** Parts of the memory that stay free: none are started below the first, and some let go below the second. */
    private const KEEP_FREE = 0.15;
    private const TOO_FULL  = 0.05;
    /** What a worker is doing: "<until when> <seconds> <1: its own limit> <since when> <request>", or "0 <requests so far>". */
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
    private bool $final     = false; // told to end, not only to make room for new workers
    private float $timedAt  = 0;
    /** @var array<string, string> with "watch": file => what it looked like, and directory => its files */
    private array $files    = [];
    private array $folders  = [];
    private array $hashes   = [];
    private float $watchAt  = 0;
    private bool $changed   = false;

    public function __construct(private array $options)
    {
        // Opened by the master and passed on as descriptors 3 and 4.
        $this->listener = fopen('php://fd/3', 'r+');
        $this->master   = fopen('php://fd/4', 'w');
        if (!$this->listener || !$this->master) usage_error('--pool is internal, start the server without it');

        $this->reportPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($this->reportPair[0], false);

        $this->limit = min($options['max-workers'], $this->files());
        $this->elastic = $this->limit > $options['workers'];
        for ($i = 0; $i < $options['workers']; $i++) $this->addSlot();
        $this->cleanOld();
    }

    /** Two files stay open here for every worker, and many systems allow 1024 unless one asks for more. Returns for how many workers they last. */
    private function files(): int
    {
        if (!function_exists('posix_getrlimit')) return PHP_INT_MAX;
        $wanted = max($this->options['workers'], $this->options['max-workers']) * 2 + 32;
        $limits = posix_getrlimit();
        $soft   = $limits['soft openfiles'] ?? 'unlimited';
        $hard   = $limits['hard openfiles'] ?? 'unlimited';
        if ($soft === 'unlimited' || $soft >= $wanted) return PHP_INT_MAX;
        if ($hard !== 'unlimited') $wanted = min($wanted, $hard);
        if (function_exists('posix_setrlimit') && @posix_setrlimit(POSIX_RLIMIT_NOFILE, $wanted, $hard === 'unlimited' ? -1 : $hard)) $soft = $wanted; // from PHP 8.3
        $fit = max(1, intdiv($soft - 32, 2));
        if ($fit < max($this->options['workers'], $this->options['max-workers'])) server_log("Only $soft files may be open, enough for $fit workers: raise LimitNOFILE");
        return $fit;
    }

    /** "stop" is our end of a socket pair. The worker stops when it closes, which it also does if we die. */
    private function addSlot(): void
    {
        for ($number = 0; isset($this->slots[$number]); $number++);
        $this->slots[$number] = (object) ['pid' => 0, 'ready' => false, 'failures' => 0, 'startAt' => 0.0, 'stop' => null, 'record' => null];
    }

    /** Returns in every worker, right after the fork. The pool itself ends in here. */
    public function run(): Worker
    {
        pcntl_async_signals(true);
        // The master decides. Ctrl-C reaches the whole process group and must not end us before it.
        foreach ([SIGTERM, SIGINT, SIGHUP, SIGCHLD] as $signal) pcntl_signal($signal, function () {});

        $stop = false;
        pcntl_signal(SIGUSR1, function () use (&$stop) { $stop = true; });
        pcntl_signal(SIGUSR2, function () use (&$stop) { $stop = $this->final = true; });
        $master = posix_getppid();
        $stdin  = [STDIN];

        while (!$stop && posix_getppid() === $master) {
            foreach ($this->slots as $number => $slot) {
                if (!$slot->pid && microtime(true) >= $slot->startAt && $worker = $this->fork($number, $slot)) return $worker;
            }

            $read = [...$stdin, $this->reportPair[0]];
            $none = null;
            if (@stream_select($read, $none, $none, $this->elastic || $this->options['watch'] ? 0 : 1, $this->elastic ? self::LOOK_US : self::WATCH_US) && in_array(STDIN, $read, true)) {
                $stdin = []; // the master has died or is new, see Master::handOver(); its process id tells
                usleep(20_000);
            }

            // Reports first: they say whether an exit was planned.
            $this->readReports();
            $this->reap();
            if ($this->elastic && $this->reported) $this->resize();
            $this->endLate();
            if ($this->options['watch']) $this->watch($master);
        }

        // Killed, and perhaps started again already: free the address. Requests that run go on, but the workers would hold it until then.
        if (!$stop) @stream_socket_shutdown($this->listener, STREAM_SHUT_RDWR);

        $this->stop($master);
        exit(0);
    }

    private function fork(int $number, object $slot): ?Worker
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        [$slot->record, $log] = $this->record();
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
        foreach ([...$this->slots, ...$this->leaving] as $other) {
            if (is_resource($other->stop)) fclose($other->stop);
            if (is_resource($other->record)) fclose($other->record);
        }
        fclose($this->reportPair[0]);
        fclose($this->master);
        fclose(STDIN);
        $this->master = fopen('/dev/null', 'r'); // takes descriptor 0, so the application cannot read our control pipe
        define('WORKER_ID', $number);
        // select() knows only numbers below 1024, and with hundreds of workers ours is above. A copy takes the lowest free one.
        $stop = self::lowest($pair[1]) ?? $pair[1];
        // When the memory is gone, the kernel should take a worker and not one of the two that replace it.
        @file_put_contents('/proc/self/oom_score_adj', '500');
        return new Worker($this->options, $this->listener, $stop, $this->reportPair[1], function (string $what) use ($log) {
            if (!$log) return;
            fseek($log, 0);
            @fwrite($log, str_pad(substr($what, 0, self::RECORD - 1), self::RECORD - 1) . "\n");
        });
    }

    private static function lowest($stream)
    {
        $inode = fstat($stream)['ino'];
        foreach (@scandir('/proc/self/fd') ?: [] as $number) {
            if ((int) $number > 900 && (@stat("/proc/self/fd/$number")['ino'] ?? 0) === $inode) return @fopen("php://fd/$number", 'r+') ?: null;
        }
        return null;
    }

    /** A file for one worker, opened to read and to write. It has no name any more: nothing is left behind, and nobody can delete it. */
    private function record(): array
    {
        foreach (['/dev/shm', sys_get_temp_dir()] as $dir) {
            if (!is_writable($dir) || !$path = @tempnam($dir, 'app-server-')) continue;
            $read  = @fopen($path, 'r');
            $write = @fopen($path, 'r+');
            @unlink($path);
            if (!$read || !$write) continue;
            stream_set_read_buffer($read, 0);
            stream_set_write_buffer($write, 0);
            if (@fwrite($write, str_pad($this->options['request-timeout'] > 0 ? '0 0' : '', self::RECORD)) !== self::RECORD) continue; // the disk is full
            return [$read, $write];
        }
        server_log('No temporary file can be written, so there is no time limit for the requests of this worker');
        return [null, null];
    }

    /** [until when, seconds, whether it has asked for them itself, the request], null while there is no limit to look at. */
    private static function doing(object $slot): ?array
    {
        if (!is_resource($slot->record)) return null;
        fseek($slot->record, 0);
        $parts = explode(' ', trim((string) fread($slot->record, self::RECORD)), 5);
        return count($parts) === 5 ? [(float) $parts[0], (int) $parts[1], $parts[2] === '1', $parts[4]] : null;
    }

    /** Kills the workers whose request takes too long. They cannot do it: PHP does not get to it while it waits for a database. */
    private function endLate(): void
    {
        $now = microtime(true);
        if ($now < $this->timedAt) return;
        $this->timedAt = $now + 1;
        foreach ([...$this->slots, ...$this->leaving] as $slot) {
            if (!$slot->pid) continue;
            [$until, $seconds, , $what] = self::doing($slot) ?? [0, 0, false, ''];
            if (!$until || $now <= $until) continue;
            server_log("$what takes longer than $seconds s, ending its worker");
            posix_kill($slot->pid, SIGKILL);
        }
    }

    private function readReports(): void
    {
        while ($line = fgets($this->reportPair[0])) {
            [$what, $pid] = explode(' ', trim($line), 2);
            if ($what === 'file' || $what === 'boot') {
                $this->files[$pid] ??= self::look($pid);
                // Read at the start, so a new one beside it may belong to it: a route, a provider.
                if ($what === 'boot' && !str_contains($pid, '/vendor/')) $this->folders[dirname($pid)] ??= self::list(dirname($pid));
                continue;
            }
            if ($what === 'limit') {
                $this->limit = max($this->options['workers'], min($this->limit, (int) $pid));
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

    /** Asks for a reload when a file has changed, once nothing changes any more: an editor or git writes several. */
    private function watch(int $master): void
    {
        $start = microtime(true);
        if ($start < $this->watchAt || !$this->reported) return;
        clearstatcache();
        if ($this->options['config'] !== null) $this->files[$this->options['config']] ??= self::look($this->options['config']);
        $changed = null;
        foreach ($this->files as $path => $before) {
            $now = self::look($path);
            if ($now === '') continue; // about to be replaced, or not needed any more
            if ($now === $before) {
                // The time counts in seconds: a second change within one shows in the content only.
                if ((int) $now < time() - 2) continue;
                $hash = md5_file($path);
                if ($hash === ($this->hashes[$path] ??= $hash)) continue;
            }
            $this->hashes[$path] = md5_file($path);
            $this->files[$path] = $now;
            $changed            = $path;
        }
        foreach ($this->folders as $path => $before) {
            $now = self::list($path);
            if ($now === $before) continue;
            $this->folders[$path] = $now;
            $changed              = "$path/";
        }
        if ($changed !== null) {
            server_log("Changed: $changed");
            $this->changed = true;
        } elseif ($this->changed) {
            $this->changed = false;
            posix_kill($master, SIGHUP);
        }
        $now           = microtime(true);
        $this->watchAt = $now + max(self::WATCH_US / 1e6, ($now - $start) * 5); // a slow disk, /mnt/c in WSL
    }

    private static function look(string $path): string
    {
        $stat = @stat($path);
        return $stat ? "$stat[mtime] $stat[size] $stat[ino]" : '';
    }

    private static function list(string $folder): string
    {
        return implode('/', glob("$folder/*.php") ?: []);
    }

    /** A worker that was killed or ran out of memory leaves its uploads behind, and they may be big. */
    private function clean(int $pid, int $status): void
    {
        if (!pcntl_wifsignaled($status) && pcntl_wexitstatus($status) === 0) return;
        foreach (glob(upload_dir() . "/php_upload_{$pid}_*") ?: [] as $path) @unlink($path);
    }

    /** The same after a crash that nobody was left to clean up. Only old files: another container may share the directory, with process ids of its own. */
    private function cleanOld(): void
    {
        foreach (glob(upload_dir() . '/php_upload_*_*') ?: [] as $path) {
            if (preg_match('/php_upload_(\d+)_/', $path, $m) && !file_exists("/proc/$m[1]") && @filemtime($path) < time() - 3600 && @fileowner($path) === posix_geteuid()) @unlink($path);
        }
    }

    private function reap(): void
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            $this->clean($pid, $status);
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

    private function stop(int $master): void
    {
        foreach ($this->slots as $slot) if (is_resource($slot->stop)) fclose($slot->stop);
        $deadline = microtime(true) + $this->options['stop-timeout'];
        $told     = $this->final;
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) !== -1) {
            if ($pid > 0) {
                $this->clean($pid, $status);
                // Gone: neither late nor to be killed, the number may belong to somebody else soon.
                unset($this->leaving[$pid]);
                foreach ($this->slots as $slot) if ($slot->pid === $pid) $slot->pid = 0;
                continue;
            }
            // Nobody needs the reports now, but unread they fill the socket: from some 280 workers on, the rest could not say that it leaves.
            stream_get_contents($this->reportPair[0]);
            if (posix_getppid() !== $master) $this->final = true;
            if ($this->final && !$told) {
                $told     = true;
                $deadline = microtime(true) + $this->options['stop-timeout'];
            }
            if (microtime(true) > $deadline) {
                foreach ([...$this->slots, ...$this->leaving] as $slot) {
                    if ($slot->pid && ($this->final || !(self::doing($slot)[2] ?? false))) posix_kill($slot->pid, SIGKILL);
                }
            }
            $this->endLate();
            usleep(microtime(true) > $deadline ? 200_000 : 10_000); // SIGCHLD ends it early
        }
    }
}
