<?php

declare(strict_types=1);

namespace Zenmanage\Api;

/**
 * Keeps track of the API clients that hold unsent usage reports, and sends those reports when the script ends.
 *
 * PHP has no background threads, so this is how a report stays out of the way of the evaluation that caused it.
 *
 * @internal
 */
final class PendingUsageReports
{
    /** @var array<int, ApiClient> */
    private static array $clients = [];

    private static bool $shutdownRegistered = false;

    public static function add(ApiClient $client): void
    {
        self::$clients[spl_object_id($client)] = $client;

        if (self::$shutdownRegistered === false) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'onShutdown']);
        }
    }

    public static function remove(ApiClient $client): void
    {
        unset(self::$clients[spl_object_id($client)]);
    }

    public static function flush(): void
    {
        foreach (self::$clients as $client) {
            $client->flushUsageReports();
        }
    }

    /**
     * A function registered during shutdown runs after all those registered before it, so the application's
     * own shutdown functions can still write to the response before it is closed.
     */
    public static function onShutdown(): void
    {
        register_shutdown_function([self::class, 'sendAtShutdown']);
    }

    public static function sendAtShutdown(): void
    {
        self::$shutdownRegistered = false;

        if (self::$clients === []) {
            return;
        }

        self::finishResponse();
        self::flush();
    }

    /**
     * Hand the response to the web server, where PHP can, so the visitor doesn't wait for the reports.
     */
    private static function finishResponse(): void
    {
        $finish = null;

        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $function) {
            if (function_exists($function) === true) {
                $finish = $function;

                break;
            }
        }

        if ($finish === null) {
            return;
        }

        // An open session would keep the visitor's next request waiting for the reports.
        if (function_exists('session_status') === true && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $finish();
    }
}
