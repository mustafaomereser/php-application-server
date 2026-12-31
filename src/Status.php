<?php

/**
 * `server.php --status`: what the servers on this machine are doing, read from /proc. The server
 * itself takes no part in it, so it also answers when all workers are busy.
 */
final class Status
{
    /** @param int $only the process id of one server, 0 for all */
    public static function show(int $only = 0): int
    {
        if (!is_dir('/proc/self/fd')) {
            fwrite(STDERR, "--status needs /proc, which only Linux has.\n");
            return 2;
        }

        $children = $pools = $keepers = [];
        foreach (scandir('/proc') as $pid) {
            if (!ctype_digit($pid) || !$stat = self::stat((int) $pid)) continue;
            $children[$stat['parent']][] = (int) $pid;
            // The pool, and its workers, which are forks and have the same command line.
            $command = self::command((int) $pid);
            if (in_array('--pool', $command, true)) $pools[(int) $pid] = $stat['parent'];
            elseif (in_array('--programs', $command, true)) $keepers[(int) $pid] = $stat['parent'];
        }
        $servers = [];
        foreach ($pools as $pid => $parent) if (!isset($pools[$parent]) && (!$only || $only === $parent)) $servers[$parent][] = $pid;
        if (!$servers) {
            echo "No server is running" . ($only ? " as process $only" : '') . ".\n";
            return 1;
        }

        foreach ($servers as $master => $ownPools) {
            $rows   = [];
            $memory = self::memory($master);
            $hidden = false;
            sort($ownPools);
            foreach ($ownPools as $pool) {
                $memory += self::memory($pool);
                foreach ($children[$pool] ?? [] as $pid) {
                    $size    = self::memory($pid);
                    $memory += $size;
                    $doing   = self::doing($pid);
                    $hidden  = $hidden || $doing === null;
                    $rows[]  = [$pid, $size, $pool === end($ownPools) ? '' : 'old', $doing];
                }
            }
            $busy = count(array_filter($rows, fn($row) => ($row[3]['request'] ?? '') !== ''));
            usort($rows, fn($a, $b) => ($b[3]['seconds'] ?? -1) <=> ($a[3]['seconds'] ?? -1));

            printf("Server %d, running for %s\n", $master, self::duration(self::stat($master)['age'] ?? 0));
            printf("Workers: %d, %s at work   Memory: %d MB\n\n", count($rows), $hidden ? '?' : $busy, $memory >> 20);
            printf("%8s  %8s  %9s  %8s  %s\n", 'process', 'memory', 'requests', 'time', 'request');
            foreach ($rows as [$pid, $size, $old, $doing]) {
                $time = isset($doing['seconds']) ? self::duration($doing['seconds']) : '';
                $what = $doing === null ? '?' : ($doing['request'] ?: '-') . ($doing['limit'] === '' ? '' : " ({$doing['limit']})");
                printf("%8d  %5d MB  %9s  %8s  %s\n", $pid, $size >> 20, $doing['requests'] ?? '', $time, $what . ($old ? '  [from before the reload]' : ''));
            }
            $programs = array_merge(...array_map(fn($keeper) => $children[$keeper] ?? [], array_keys($keepers, $master, true)), ...[[]]);
            if ($programs) printf("\n%8s  %8s  %9s  %8s  %s\n", 'process', 'memory', '', 'since', 'program');
            foreach ($programs as $pid) printf("%8d  %5d MB  %9s  %8s  %s\n", $pid, self::memory($pid) >> 20, '', self::duration(self::stat($pid)['age'] ?? 0), trim(implode(' ', self::command($pid))));
            if ($hidden) echo "\n?: not known. Use the user of the server or root, and set request-timeout.\n";
            echo "\n";
        }
        return 0;
    }

    /** What the worker has written for the pool, see Pool::RECORD. null: nothing there, or not ours to read. */
    private static function doing(int $pid): ?array
    {
        foreach (@scandir("/proc/$pid/fd") ?: [] as $number) {
            if (!str_contains((string) @readlink("/proc/$pid/fd/$number"), '/app-server-')) continue;
            // The file has no name any more, and PHP opens files by name only.
            $line = trim((string) shell_exec("cat /proc/$pid/fd/$number 2>/dev/null"));
            if ($line === '') return null;
            $parts = explode(' ', $line, 5);
            if (count($parts) < 5) return ['request' => '', 'limit' => '', 'requests' => $parts[1] ?? ''];
            [, $limit, $own, $began, $request] = $parts;
            // It is what a visitor has sent, and goes to a terminal.
            $request = preg_replace('/[^\x20-\x7e]/', '?', $request);
            return ['request' => $request, 'seconds' => max(0, microtime(true) - (float) $began), 'limit' => $own !== '1' ? '' : ($limit === '0' ? 'no limit' : "limit $limit s")];
        }
        return null;
    }

    private static function stat(int $pid): ?array
    {
        $stat = (string) @file_get_contents("/proc/$pid/stat");
        if ($stat === '') return null;
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        if ($fields[0] === 'Z') return null;
        // Since the start of the system, in hundredths of a second.
        return ['parent' => (int) $fields[1], 'age' => (float) @file_get_contents('/proc/uptime') - (int) $fields[19] / 100];
    }

    private static function command(int $pid): array
    {
        return explode("\0", (string) @file_get_contents("/proc/$pid/cmdline"));
    }

    /** Memory that several processes share counts in parts, so that the sum is right. */
    private static function memory(int $pid): int
    {
        return preg_match('/^Pss:\s+(\d+)/m', (string) @file_get_contents("/proc/$pid/smaps_rollup"), $m) ? $m[1] * 1024 : 0;
    }

    private static function duration(float $seconds): string
    {
        if ($seconds < 10) return sprintf('%.1f s', $seconds);
        if ($seconds < 120) return sprintf('%d s', $seconds);
        if ($seconds < 7200) return sprintf('%d min', $seconds / 60);
        return $seconds < 172800 ? sprintf('%d h', $seconds / 3600) : sprintf('%d days', $seconds / 86400);
    }
}
