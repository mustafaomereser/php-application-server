<?php

/**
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
    'max-requests'    => ['1000', 'a worker is replaced after this many requests, 0 = never'],
    'listen'          => ['', 'host:port or unix:/path, instead of the port'],
    'socket-mode'     => ['0660', 'file mode of the unix socket'],
    'backlog'         => ['4096', 'connections that may wait for a free worker; the kernel caps it at somaxconn'],
    'app'             => ['', 'file with the App class, default App.php'],
    'max-head'        => ['16K', 'largest request line + headers, above it 431'],
    'max-body'        => ['16M', 'largest request body, above it 413'],
    'read-timeout'    => ['30', 'seconds for the headers to arrive, and for a pause in the body'],
    'write-timeout'   => ['30', 'seconds a client may stop reading the response'],
    'keep-alive'      => ['5', 'seconds an idle connection is kept, 0 = close after each response'],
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

function read_options(array $args): array
{
    $options    = array_map(fn($option) => $option[0], OPTIONS);
    $positional = ['port', 'workers', 'max-requests'];

    foreach ($args as $arg) {
        if ($arg === '--help') {
            echo "php server.php [port] [workers] [maxRequests] [--name=value ...]\n\n";
            foreach (OPTIONS as $name => [$default, $help]) printf("  --%-16s %s%s\n", $name, $help, $default === '' ? '' : " ($default)");
            exit(0);
        }
        if (str_starts_with($arg, '--')) {
            [$name, $value] = explode('=', substr($arg, 2), 2) + [1 => ''];
            if (!isset(OPTIONS[$name])) usage_error("Unknown option --$name");
        } else {
            $value = $arg;
            $name  = array_shift($positional) ?? usage_error("Unexpected argument $arg");
        }
        $options[$name] = $value;
    }

    foreach (['max-head', 'max-body'] as $name) {
        if (!preg_match('/^(\d+)([KMG]?)$/i', $options[$name], $m)) usage_error("--$name wants a size like 512K or 16M");
        $options[$name] = $m[1] * ['' => 1, 'K' => 1 << 10, 'M' => 1 << 20, 'G' => 1 << 30][strtoupper($m[2])];
    }
    foreach (['port', 'workers', 'max-requests', 'backlog', 'read-timeout', 'write-timeout', 'keep-alive', 'stop-timeout'] as $name) {
        if (!ctype_digit($options[$name])) usage_error("--$name wants a number");
        $options[$name] = (int) $options[$name];
    }
    if ($options['workers'] < 1) usage_error('--workers wants at least 1');
    if (!preg_match('/^[0-7]{3,4}$/', $options['socket-mode'])) usage_error('--socket-mode wants an octal mode like 0660');

    if ($options['listen'] === '') $options['listen'] = '127.0.0.1:' . $options['port'];
    if ($options['app'] === '') $options['app'] = is_file('App.php') ? getcwd() . '/App.php' : __DIR__ . '/App.php';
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
    require __DIR__ . '/src/Worker.php';
    require __DIR__ . '/src/Pool.php';
    $options = read_options(array_slice($args, 1));

    Worker::$self = (new Pool($options))->run();
    Worker::$self->prepare();
    // In the worker, so a reload gets the new code. In the global scope, because the file may define global variables.
    require $options['app'];
    Worker::$self->run();
} else {
    (new Master(read_options($args), $argv))->run();
}
