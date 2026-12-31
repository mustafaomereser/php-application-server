<?php

/**
 * php server.php server.json [--name=value ...]
 * php server.php [port] [workers] [maxRequests] [--name=value ...]
 *
 * This process holds the listening socket and nothing of the application. The workers live under a
 * second php process (src/Pool.php) so that a reload can start a fresh one: new code, empty opcache.
 */

require __DIR__ . '/src/Master.php';

const OPTIONS = [
    // name           => [default, help]
    'port'            => ['8080', 'TCP port on 127.0.0.1'],
    'workers'         => ['20', 'number of worker processes = requests served at the same time'],
    'max-workers'     => ['0', 'start more workers, up to this many, while all of them wait for something; 0 = never'],
    'max-requests'    => ['1000', 'a worker is replaced after this many requests, 0 = never'],
    'listen'          => ['', 'host:port or unix:/path, instead of the port'],
    'socket-mode'     => ['0660', 'file mode of the unix socket'],
    'backlog'         => ['16384', 'connections that may wait for a free worker; the kernel caps it at somaxconn'],
    'dir'             => ['', 'working directory of the application, default: where server.json is, else the current one'],
    'app'             => ['', 'file with the App class, default App.php'],
    'pid-file'        => ['', 'write the process id here'],
    'max-head'        => ['16K', 'largest request line + headers, above it 431'],
    'max-body'        => ['16M', 'largest request body, above it 413; it is held in memory'],
    'max-upload'      => ['0', 'the same for forms with files, which go to the disk; 0 = max-body'],
    'read-timeout'    => ['30', 'seconds for the headers to arrive, and for a pause in the body'],
    'write-timeout'   => ['30', 'seconds a client may stop reading the response'],
    'keep-alive'      => ['5', 'seconds an idle connection is kept, 0 = close after each response'],
    'request-timeout' => ['0', 'seconds a request may take, then its worker is killed and replaced; 0 = no limit'],
    'slow-log'        => ['0', 'log requests that take longer than this many seconds; 0 = none'],
    'watch'           => ['0', 'for development: 1 = reload by itself when a file of the application changes'],
    'stop-timeout'    => ['30', 'seconds a running request gets to finish on stop and reload'],
    'trusted-proxies' => ['127.0.0.0/8,::1,unix', 'peers whose X-Real-IP / X-Forwarded-* are believed'],
];

function server_log(string $message): void
{
    // Not STDOUT: one byte there and PHP considers the headers sent, for the whole life of the worker.
    fwrite(STDERR, date('[Y-m-d H:i:s]') . ' [' . getmypid() . "] $message\n");
}

function usage_error(string $message): never
{
    fwrite(STDERR, "$message\nSee: php server.php --help\n");
    exit(2);
}

/** One of "programs" as [command, processes, every]. A command without quotes, variables or the like needs no shell. */
function read_program(string $name, mixed $program): array
{
    if (!is_array($program) || array_is_list($program)) $program = ['command' => $program];
    if ($unknown = array_diff(array_keys($program), ['command', 'processes', 'every'])) throw new RuntimeException("\"programs\": \"$name\": unknown option \"" . reset($unknown) . '"');
    $command = $program['command'] ?? null;
    if (is_string($command) && trim($command) !== '') $command = preg_match('~^[\w./:=,@%+ -]+$~D', $command) && !preg_match('~^\S*=~', trim($command)) ? preg_split('/ +/', trim($command)) : ['/bin/sh', '-c', $command];
    if (!is_array($command) || !$command || array_filter($command, fn($word) => !is_string($word)) || $command[0] === '') throw new RuntimeException("\"programs\": \"$name\" wants a command");
    if ($command[0] === 'php') $command[0] = PHP_BINARY;
    foreach (['processes' => 1, 'every' => 0] as $option => $default) {
        $$option = $program[$option] ?? $default;
        if (!is_int($$option) || $$option < $default) throw new RuntimeException("\"programs\": \"$name\": \"$option\" wants a number");
    }
    return ['command' => $command, 'processes' => $processes, 'every' => $every];
}

/** The names are those of the options, plus "php": settings for the workers, as with php -d, and "programs". */
function read_config(string $file): array
{
    $json = @file_get_contents($file);
    if ($json === false) throw new RuntimeException("Cannot read $file");
    $config = json_decode($json, true);
    if (!is_array($config)) throw new RuntimeException("$file is not valid JSON: " . json_last_error_msg());

    $php = $config['php'] ?? [];
    $programs = $config['programs'] ?? [];
    unset($config['php'], $config['programs']);
    if (!is_array($programs) || ($programs && array_is_list($programs))) throw new RuntimeException("$file: \"programs\" wants an object");
    try {
        foreach ($programs as $name => $program) $programs[$name] = read_program((string) $name, $program);
    } catch (RuntimeException $e) {
        throw new RuntimeException("$file: {$e->getMessage()}");
    }
    if (!is_array($php)) throw new RuntimeException("$file: \"php\" wants an object");
    foreach ($php as $name => $value) {
        if (!is_scalar($value)) throw new RuntimeException("$file: \"php\": \"$name\" wants one value");
        $php[$name] = is_bool($value) ? (string) (int) $value : (string) $value;
    }

    foreach ($config as $name => $value) {
        if (!isset(OPTIONS[$name])) throw new RuntimeException("$file: unknown option \"$name\"");
        if ($name === 'trusted-proxies' && is_array($value)) $value = implode(',', $value);
        if ($name === 'watch' && is_bool($value)) $value = (int) $value;
        if ($name === 'slow-log' && is_float($value)) $value = (string) $value;
        if (!is_string($value) && !is_int($value)) throw new RuntimeException("$file: \"$name\" wants a text or a number");
        $config[$name] = (string) $value;
    }
    return $config + ['php' => $php, 'programs' => $programs];
}

function absolute_path(string $path, string $dir): string
{
    if ($path === '.') return $dir;
    return $path === '' || $path[0] === '/' ? $path : "$dir/$path";
}

/** Paths in server.json start at its "dir", the ones on the command line at the current directory. */
function absolute_paths(array $options, string $dir): array
{
    foreach (['app', 'pid-file'] as $name) if (isset($options[$name])) $options[$name] = absolute_path($options[$name], $dir);
    if (str_starts_with($options['listen'] ?? '', 'unix:')) $options['listen'] = 'unix:' . absolute_path(substr($options['listen'], 5), $dir);
    return $options;
}

function read_options(array $args): array
{
    $options    = array_map(fn($option) => $option[0], OPTIONS);
    $positional = ['port', 'workers', 'max-requests'];
    $given      = [];
    $config     = is_file('server.json') ? 'server.json' : null;

    foreach ($args as $arg) {
        if ($arg === '--help') {
            echo "php server.php server.json [--name=value ...]\nphp server.php [port] [workers] [maxRequests] [--name=value ...]\n\n"
                . "Without a file, server.json of the current directory is read if there is one.\n\n";
            foreach (OPTIONS as $name => [$default, $help]) printf("  --%-16s %s%s\n", $name, $help, $default === '' ? '' : " ($default)");
            exit(0);
        }
        if (str_ends_with($arg, '.json') && !str_starts_with($arg, '--')) {
            $config = $arg;
            continue;
        }
        if (str_starts_with($arg, '--')) {
            [$name, $value] = explode('=', substr($arg, 2), 2) + [1 => ''];
            if (!isset(OPTIONS[$name])) usage_error("Unknown option --$name");
            if ($name === 'watch' && $value === '') $value = '1';
        } else {
            $value = $arg;
            $name  = array_shift($positional) ?? usage_error("Unexpected argument $arg");
        }
        $given[$name] = $value;
    }

    $here              = getcwd();
    $options['dir']    = $here;
    $options['php']    = $options['programs'] = [];
    $options['config'] = $config === null ? null : absolute_path($config, $here);
    if ($config !== null) {
        try {
            $read = read_config($options['config']);
        } catch (RuntimeException $e) {
            usage_error($e->getMessage());
        }
        $read['dir'] = absolute_path($read['dir'] ?? '.', dirname($options['config']));
        $options     = absolute_paths($read, $read['dir']) + $options;
        // A port on the command line has to win over the file's "listen".
        if (isset($given['port'])) $options['listen'] = '';
    }
    if (isset($given['dir'])) $given['dir'] = absolute_path($given['dir'], $here);
    $options = absolute_paths($given, $here) + $options;
    if (!is_dir($options['dir'])) usage_error("The directory {$options['dir']} does not exist");

    foreach (['max-head', 'max-body', 'max-upload'] as $name) {
        if (!preg_match('/^(\d+)([KMG]?)$/i', $options[$name], $m)) usage_error("--$name wants a size like 512K or 16M");
        $options[$name] = $m[1] * ['' => 1, 'K' => 1 << 10, 'M' => 1 << 20, 'G' => 1 << 30][strtoupper($m[2])];
    }
    $options['max-upload'] = max($options['max-body'], $options['max-upload']);
    foreach (['port', 'workers', 'max-workers', 'max-requests', 'backlog', 'read-timeout', 'write-timeout', 'keep-alive', 'request-timeout', 'stop-timeout', 'watch'] as $name) {
        if (!ctype_digit($options[$name])) usage_error("--$name wants a number");
        $options[$name] = (int) $options[$name];
    }
    if (!preg_match('/^\d+(\.\d+)?$/D', $options['slow-log'])) usage_error('--slow-log wants a number');
    $options['slow-log'] = (float) $options['slow-log'];
    if ($options['workers'] < 1) usage_error('--workers wants at least 1');
    if ($options['max-workers'] > 1000) usage_error('--max-workers wants at most 1000');
    $options['max-workers'] = max($options['workers'], $options['max-workers']);
    if (!preg_match('/^[0-7]{3,4}$/', $options['socket-mode'])) usage_error('--socket-mode wants an octal mode like 0660');

    if ($options['listen'] === '') $options['listen'] = '127.0.0.1:' . $options['port'];
    if ($options['app'] === '') $options['app'] = is_file("{$options['dir']}/App.php") ? "{$options['dir']}/App.php" : __DIR__ . '/App.php';
    if (!is_file($options['app'])) usage_error("The application file {$options['app']} does not exist");
    $options['trusted-proxies'] = array_filter(array_map('trim', explode(',', $options['trusted-proxies'])));

    return $options;
}

foreach (['pcntl', 'posix', 'sockets'] as $extension) {
    if (!extension_loaded($extension)) usage_error("The PHP extension '$extension' is required.");
}

$args = array_slice($argv, 1);

// The parent starts this same file again with --pool, see Master::startPool().
if (($args[0] ?? '') === '--pool') {
    require __DIR__ . '/src/Http.php';
    require __DIR__ . '/src/AppServer.php'; // before the application, whose autoloader knows it too
    require __DIR__ . '/src/Worker.php';
    require __DIR__ . '/src/Pool.php';
    $options = read_options(array_slice($args, 1));
    chdir($options['dir']);

    Worker::$self = (new Pool($options))->run();
    Worker::$self->prepare();
    // In the worker, so a reload gets the new code. In the global scope, because the file may define global variables.
    require $options['app'];
    Worker::$self->run();
} elseif (($args[0] ?? '') === '--programs') {
    require __DIR__ . '/src/Programs.php';
    $options = read_options(array_slice($args, 1));
    chdir($options['dir']);
    (new Programs($options))->run();
} elseif (($args[0] ?? '') === '--status') {
    require __DIR__ . '/src/Status.php';
    $file = isset($args[1]) ? read_options(array_slice($args, 1))['pid-file'] : '';
    $pid  = $file === '' ? 0 : (int) @file_get_contents($file);
    if ($file !== '' && $pid < 1) {
        echo "No server is running, there is no $file.\n";
        exit(1);
    }
    exit(Status::show($pid));
} elseif (($args[0] ?? '') === '--try') {
    // Before a reload: whether this file, the others and server.json can be read.
    foreach (['Http', 'AppServer', 'Worker', 'Pool', 'Programs'] as $class) require __DIR__ . "/src/$class.php";
    read_options(array_slice($args, 1));
} else {
    (new Master(read_options($args), $argv))->run();
}
