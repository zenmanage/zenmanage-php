--TEST--
Queued usage reports are sent after the application's shutdown functions, once the response is finished
--FILE--
<?php

require __DIR__ . '/../../../vendor/autoload.php';

// The command line has no fastcgi_finish_request(), so stand in for PHP-FPM's
function fastcgi_finish_request(): bool
{
    echo 'response finished, session ' . (session_status() === PHP_SESSION_ACTIVE ? 'open' : 'closed') . "\n";

    return true;
}

session_start();

$handler = GuzzleHttp\HandlerStack::create(static function () {
    echo "report sent\n";

    return GuzzleHttp\Promise\Create::promiseFor(new GuzzleHttp\Psr7\Response(200));
});
$client = new Zenmanage\Api\ApiClient('srv_test', httpClient: new GuzzleHttp\Client(['handler' => $handler]));
$client->reportUsage('flag-key');

// Registered after the first report, as an application's error page would be
register_shutdown_function(static function (): void {
    echo "application shutdown\n";
});

echo "script done\n";
?>
--EXPECT--
script done
application shutdown
response finished, session closed
report sent
