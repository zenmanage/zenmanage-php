<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Exception\InvalidRulesException;

final class RulesResponseTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function loadFixture(): array
    {
        $fixturePath = __DIR__ . '/../../Fixtures/rules.json';
        $contents = file_get_contents($fixturePath) ?: '[]';

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = [];
        }

        return $decoded;
    }

    public function testParsesFlagsAndRetrievesByKey(): void
    {
        $response = RulesResponse::fromArray($this->loadFixture());

        $this->assertSame('2026-01-15', $response->getVersion());
        $flag = $response->getFlagByKey('test-feature');
        $this->assertNotNull($flag);
        $this->assertSame('test-feature', $flag->getKey());
        $this->assertNull($response->getFlagByKey('missing-flag'));
    }

    public function testThrowsWhenVersionMissing(): void
    {
        $this->expectException(InvalidRulesException::class);
        $this->expectExceptionMessage('Rules response missing "version" field');

        RulesResponse::fromArray(['flags' => []]);
    }

    public function testThrowsWhenFlagsMissing(): void
    {
        $this->expectException(InvalidRulesException::class);
        $this->expectExceptionMessage('Rules response missing or invalid "flags" field');

        RulesResponse::fromArray(['version' => '1.0.0']);
    }

    public function testAFileWithoutTheMarkerHasNoIdentifierHash(): void
    {
        $this->assertNull(RulesResponse::fromArray($this->loadFixture())->getIdentifierHash());
    }

    public function testReadsTheIdentifierHashMarkerWithTheFlags(): void
    {
        $data = $this->loadFixture();
        $data['identifier_hash'] = ['algorithm' => 'sha256', 'salt' => '0123456789abcdef0123456789abcdef'];

        $hash = RulesResponse::fromArray($data)->getIdentifierHash();

        $this->assertNotNull($hash);
        $this->assertSame('sha256', $hash->getAlgorithm());
        $this->assertSame('0123456789abcdef0123456789abcdef', $hash->getSalt());
        $this->assertTrue($hash->isUsable());
    }

    public function testAMarkerThatIsNotAnObjectDoesNotFailTheFile(): void
    {
        $data = $this->loadFixture();
        $data['identifier_hash'] = 'sha256';

        $response = RulesResponse::fromArray($data);

        $this->assertNotNull($response->getFlagByKey('test-feature'));
        $this->assertNotNull($response->getIdentifierHash());
        $this->assertFalse($response->getIdentifierHash()->isUsable());
    }

    public function testANullMarkerMeansNoMarker(): void
    {
        $data = $this->loadFixture();
        $data['identifier_hash'] = null;

        $this->assertNull(RulesResponse::fromArray($data)->getIdentifierHash());
    }
}
