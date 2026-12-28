<?php

/*
 * One of the processes of ManyProcessesTest. It evaluates and refreshes at random, at times in a new manager as another
 * request would, and prints what it was served. Its API is a file: the number of the newest rules, and whether it works.
 */

declare(strict_types=1);

use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Rules\RuleEngine;
use Zenmanage\Tests\Support\FakeApi;

require __DIR__ . '/../../../vendor/autoload.php';

$directory = (string) getenv('TEST_DIRECTORY');
$apiFile = (string) getenv('TEST_API_FILE');
$ttl = (int) getenv('TEST_TTL');
$end = (float) getenv('TEST_END');

$api = new class ($apiFile) implements ApiClientInterface {
    public function __construct(private readonly string $file)
    {
    }

    public function getRules(): RulesResponse
    {
        [$number, $works] = explode(' ', (string) file_get_contents($this->file));
        usleep(random_int(0, 5000));

        if ($works === 'no' && random_int(0, 1) === 0) {
            throw new FetchRulesException('The API failed');
        }

        return RulesResponse::fromArray(FakeApi::file($number));
    }

    public function reportUsage(string $flagKey, ?Context $context = null, mixed $defaultValue = null): void
    {
    }
};

$newManager = static fn (): FlagManager => new FlagManager($api, new FileSystemCache($directory), new RuleEngine(), $ttl);
$manager = $newManager();

while (microtime(true) < $end) {
    $action = random_int(1, 20);

    if ($action === 1) {
        try {
            $manager->refreshRules();
        } catch (FetchRulesException) {
            // The API failed
        }
    } elseif ($action <= 5) {
        $manager = $newManager();
    }

    $time = microtime(true);
    echo sprintf('%.6F', $time), ' ', $manager->single('color', 'default')->asString(), PHP_EOL;
    usleep(random_int(0, 3000));
}
