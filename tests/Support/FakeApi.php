<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Support;

use Closure;
use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Flags\Context\Context;

/**
 * An API that works or fails. The rules of each load have a flag `color`, whose value is the number of that load.
 */
final class FakeApi implements ApiClientInterface
{
    /** How often the rules were asked for. */
    public int $asked = 0;

    /** What a load throws, or null when the API works. */
    public ?\Throwable $error = null;

    /** @var array<string, mixed>|null the rules file of each load from now on, instead of its own */
    public ?array $file = null;

    /** Runs during each load, before it ends. */
    public ?Closure $during = null;

    public function getRules(): RulesResponse
    {
        $number = ++$this->asked;
        $error = $this->error;

        if ($this->during !== null) {
            ($this->during)($number);
        }

        if ($error !== null) {
            throw $error;
        }

        return RulesResponse::fromArray($this->file ?? self::file((string) $number));
    }

    public function reportUsage(string $flagKey, ?Context $context = null, mixed $defaultValue = null): void
    {
    }

    public function fail(): void
    {
        $this->error = new FetchRulesException('Failed to fetch rules from API after 3 attempts', 0, new \RuntimeException('500 Internal Server Error'));
    }

    public function work(): void
    {
        $this->error = null;
    }

    /**
     * A rules file whose flag `color` has this value.
     *
     * @param list<array<string, mixed>> $rules the rules of the flag
     *
     * @return array<string, mixed>
     */
    public static function file(string $color, array $rules = []): array
    {
        return [
            'version' => 'v1',
            'flags' => [[
                'version' => 'fla_1',
                'type' => 'string',
                'key' => 'color',
                'name' => 'Color',
                'target' => ['version' => 'tar_1', 'value' => ['version' => 'val_1', 'value' => ['string' => $color]]],
                'rules' => $rules,
            ]],
        ];
    }
}
