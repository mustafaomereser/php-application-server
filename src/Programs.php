<?php

/**
 * Keeps the "programs" of server.json running: queue workers, scheduled commands. A process of its own
 * beside the pools, so that a program inherits neither the listening socket nor the control pipes.
 *
 * SIGUSR1: a reload, programs are told to end and get the time they need. SIGTERM: the end, they get stop-timeout.
 *
 * What runs is noted in a file for each program. So none runs twice: not during a reload, and not
 * when a server is started again whose first process was killed.
 */
final class Programs
{
    private const SHORT_SECONDS = 5;    // one that ends this quickly is not started again at once
    private const TOUCH_SECONDS = 3600; // systems remove old files from /tmp

    /** @var array<string, object> */
    private array $programs = [];
    private bool $stop      = false;
    private bool $final     = false;
    private float $deadline = 0;
    private float $touchAt  = 0;
    private array $setsid   = [];

    public function __construct(private array $options)
    {
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $path) if (!$this->setsid && is_executable($path)) $this->setsid = [$path]; // Ctrl-C is for the server only
        foreach ($options['programs'] as $name => $program) {
            for ($i = 1; $i <= $program['processes']; $i++) {
                $this->programs[$i === 1 ? $name : "$name #$i"] = (object) [
                    'command' => $program['command'], 'every' => $program['every'], 'pid' => 0, 'process' => null, 'started' => 0.0, 'failures' => 0,
                    'startAt' => $program['every'] ? self::next($program['every']) : 0.0, 'told' => false, 'waits' => 0.0,
                ];
            }
        }
    }

    public function run(): never
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, function () { $this->stop = true; });
        foreach ([SIGTERM, SIGINT] as $signal) pcntl_signal($signal, function () { $this->stop = $this->final = true; });
        pcntl_signal(SIGCHLD, function () {}); // only to wake up
        $parent = posix_getppid();

        while (true) {
            if (posix_getppid() !== $parent) $this->stop = $this->final = true; // it was killed
            $this->reap();
            $now = microtime(true);
            if ($this->stop) {
                if (!$this->end($now)) exit(0);
                usleep(100_000);
                continue;
            }
            $next = $now + 1;
            foreach ($this->programs as $name => $program) {
                if (!$program->pid && $now >= $program->startAt) $this->start($name, $program);
                if (!$program->pid) $next = min($next, $program->startAt);
            }
            if ($now >= $this->touchAt) {
                $this->touchAt = $now + self::TOUCH_SECONDS;
                foreach ($this->programs as $name => $program) if ($program->pid) @touch($this->note($name));
            }
            usleep((int) max(10_000, ($next - microtime(true)) * 1e6));
        }
    }

    /** The next full minute for 60, as cron does it. */
    private static function next(int $every): float
    {
        return (intdiv(time(), $every) + 1) * $every;
    }

    private function start(string $name, object $program): void
    {
        $now              = microtime(true);
        $program->startAt = $program->every ? self::next($program->every) : $now + 0.5;

        $note = $this->open($name);
        if ($note && $pid = $this->running($note)) {
            // Of the server before the reload, which waits for it, or left behind by one that was killed.
            fclose($note);
            if ($program->every) return;
            if (!$program->waits) $program->waits = $now;
            $parent = self::stat($pid)['parent'] ?? 0;
            if (!$program->told && !in_array('--programs', explode("\0", (string) @file_get_contents("/proc/$parent/cmdline")), true)) {
                server_log("Program $name still runs without a server, ending it");
                posix_kill($pid, SIGTERM);
                $program->told = true;
            } elseif (!$program->told && $now > $program->waits + $this->options['stop-timeout']) {
                server_log("Program $name from before the reload has not ended yet, waiting for it");
                $program->told = true;
            }
            return;
        }

        $process = @proc_open([...$this->setsid, ...$program->command], [['file', '/dev/null', 'r'], STDERR, STDERR], $pipes);
        if (!$process) {
            server_log("Program $name cannot be started");
            $program->startAt = $now + 30;
            if ($note) fclose($note);
            return;
        }
        $program->process = $process; // PHP waits for the process when this goes
        $program->pid     = proc_get_status($process)['pid'];
        $program->started = $now;
        $program->told    = false;
        $program->waits   = 0.0;
        if ($note) {
            ftruncate($note, 0);
            rewind($note);
            fwrite($note, $program->pid . ' ' . (self::stat($program->pid)['start'] ?? 0));
            fflush($note);
            flock($note, LOCK_UN); // closing is not enough, the program has inherited the file
            fclose($note);
        }
    }

    private function reap(): void
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            foreach ($this->programs as $name => $program) {
                if ($program->pid !== $pid) continue;
                $program->pid     = 0;
                $program->process = null;
                if ($this->stop) continue;
                $how  = pcntl_wifsignaled($status) ? 'signal ' . pcntl_wtermsig($status) : 'exit code ' . pcntl_wexitstatus($status);
                $good = $how === 'exit code 0';
                if ($program->every) {
                    if (!$good) server_log("Program $name failed ($how)");
                    continue;
                }
                $now               = microtime(true);
                $short             = $now - $program->started < self::SHORT_SECONDS;
                $program->failures = $short ? $program->failures + 1 : 0;
                $delay             = $short ? min(30, 2 ** min(5, $program->failures - 1)) : 0;
                $program->startAt  = $now + $delay;
                if (!$good || $short) server_log("Program $name ended ($how), starting it again" . ($delay ? " in $delay s" : ''));
            }
        }
    }

    /** Returns whether some still run. */
    private function end(float $now): bool
    {
        if ($this->final && !$this->deadline) $this->deadline = $now + $this->options['stop-timeout'];
        $running = false;
        foreach ($this->programs as $name => $program) {
            if (!$program->pid) continue;
            $running = true;
            if (!$program->told) {
                // The program alone: what it has started itself may be part of the work it finishes.
                posix_kill($program->pid, SIGTERM);
                $program->told = true;
            } elseif ($this->final && $now > $this->deadline) {
                server_log("Program $name does not end, killing it");
                if (!$this->setsid || !posix_kill(-$program->pid, SIGKILL)) posix_kill($program->pid, SIGKILL);
            }
        }
        return $running;
    }

    private function note(string $name): string
    {
        return sys_get_temp_dir() . '/app-server-program-' . posix_geteuid() . '-' . md5("{$this->options['config']} $name");
    }

    /** Locked while we look and start: there may be two of us for a moment. */
    private function open(string $name)
    {
        $path = $this->note($name);
        $note = @fopen($path, 'c+');
        // In /tmp the name could be somebody else's.
        if (!$note || fstat($note)['uid'] !== posix_geteuid() || !flock($note, LOCK_EX)) {
            server_log("$path cannot be written, program $name may run twice during a reload");
            return null;
        }
        return $note;
    }

    private function running($note): int
    {
        [$pid, $start] = explode(' ', (string) fgets($note)) + ['', ''];
        $stat          = (int) $pid > 0 ? self::stat((int) $pid) : null;
        return $stat && $stat['start'] === $start ? (int) $pid : 0;
    }

    /** With the time of its start a process id cannot be taken for a later process that got the same number. */
    private static function stat(int $pid): ?array
    {
        $stat   = (string) @file_get_contents("/proc/$pid/stat");
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        return $stat === '' || $fields[0] === 'Z' ? null : ['parent' => (int) $fields[1], 'start' => $fields[19]];
    }
}
