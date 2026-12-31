<?php

/**
 * What an application may ask of the server while it answers a request.
 *
 * With PHP-FPM or on the command line it does what PHP itself can do there, so code that uses it
 * runs everywhere the package is installed.
 */
final class AppServer
{
    private static ?Closure $server = null;
    private static ?int $default    = null;

    /**
     * How long the request may take from here on, whatever `request-timeout` says.
     *
     *   AppServer::timeout(0);          no limit; a reload waits for it too
     *   AppServer::timeout(1800);       half an hour from now
     *   AppServer::timeout('default');  the normal limit again, from now
     *
     * It ends with the request, the next one starts with the normal limit.
     */
    public static function timeout(int|string $seconds): void
    {
        if ($seconds !== 'default' && (!is_numeric($seconds) || $seconds < 0)) throw new InvalidArgumentException("AppServer::timeout() wants seconds, 0 or 'default', not '$seconds'");
        $seconds = $seconds === 'default' ? null : (int) $seconds;

        if (self::$server) {
            (self::$server)($seconds);
            return;
        }
        self::$default ??= (int) ini_get('max_execution_time');
        @set_time_limit($seconds ?? self::$default); // may be forbidden by disable_functions
    }

    /** @internal The worker, which knows how to pass it on. */
    public static function attach(Closure $server): void
    {
        self::$server = $server;
    }
}
