<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Rules;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zenmanage\Rules\IdentifierHash;

final class IdentifierHashTest extends TestCase
{
    /**
     * The shared vectors of the hashed identifier format (tests/Fixtures/hashed-identifier-vectors.json is a copy of
     * harness/hashed/vectors.json in sdk-integration-tests): the digest of each identifier for its salt.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function vectors(): array
    {
        $contents = file_get_contents(__DIR__ . '/../../Fixtures/hashed-identifier-vectors.json');
        $file = json_decode($contents === false ? '' : $contents, true, 512, JSON_THROW_ON_ERROR);
        $vectors = is_array($file) === true && is_array($file['vectors'] ?? null) === true ? $file['vectors'] : [];
        $cases = [];

        foreach ($vectors as $index => $vector) {
            $salt = is_array($vector) === true ? ($vector['salt'] ?? null) : null;
            $identifier = is_array($vector) === true ? ($vector['identifier'] ?? null) : null;
            $digest = is_array($vector) === true ? ($vector['digest'] ?? null) : null;
            $note = is_array($vector) === true ? ($vector['note'] ?? '') : '';

            if (is_string($salt) === false || is_string($identifier) === false || is_string($digest) === false) {
                continue;
            }

            $cases[$index . ': ' . (is_string($note) === true ? $note : '')] = [$salt, $identifier, $digest];
        }

        return $cases;
    }

    #[DataProvider('vectors')]
    public function testDigestMatchesTheSharedVectors(string $salt, string $identifier, string $digest): void
    {
        $this->assertSame($digest, (new IdentifierHash('sha256', $salt))->digest($identifier));
    }

    public function testDigestIsSixtyFourLowercaseHexCharacters(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (new IdentifierHash('sha256', 'salt'))->digest('user-1'));
    }

    public function testASaltThatLooksLikeHexIsUsedAsText(): void
    {
        $text = new IdentifierHash('sha256', 'ABCDEF0123456789ABCDEF0123456789');
        $decoded = new IdentifierHash('sha256', (string) hex2bin('ABCDEF0123456789ABCDEF0123456789'));

        $this->assertNotSame($decoded->digest('user-123'), $text->digest('user-123'));
        $this->assertSame('7d5c99ed6aa1', substr($text->digest('user-123'), 0, 12));
    }

    public function testFromMarkerReadsTheAlgorithmAndSalt(): void
    {
        $hash = IdentifierHash::fromMarker(['algorithm' => 'sha256', 'salt' => 'abc', 'unknown' => 'field']);

        $this->assertNotNull($hash);
        $this->assertSame('sha256', $hash->getAlgorithm());
        $this->assertSame('abc', $hash->getSalt());
        $this->assertTrue($hash->isUsable());
        $this->assertSame(['algorithm' => 'sha256', 'salt' => 'abc'], $hash->jsonSerialize());
    }

    public function testNoMarkerMeansTheIdentifiersAreNotHashed(): void
    {
        $this->assertNull(IdentifierHash::fromMarker(null));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableMarkers(): array
    {
        return [
            'an unknown algorithm' => [['algorithm' => 'sha512', 'salt' => 'abc']],
            'an algorithm in capitals' => [['algorithm' => 'SHA256', 'salt' => 'abc']],
            'an algorithm that is not a string' => [['algorithm' => 256, 'salt' => 'abc']],
            'no algorithm' => [['salt' => 'abc']],
            'no salt' => [['algorithm' => 'sha256']],
            'an empty salt' => [['algorithm' => 'sha256', 'salt' => '']],
            'a numeric salt' => [['algorithm' => 'sha256', 'salt' => 123]],
            'an array salt' => [['algorithm' => 'sha256', 'salt' => ['abc']]],
            'an empty marker' => [[]],
            'a string' => ['sha256'],
            'a number' => [1],
            'a boolean' => [true],
        ];
    }

    #[DataProvider('unusableMarkers')]
    public function testAMarkerThatCannotBeUsedIsStillAMarker(mixed $marker): void
    {
        $hash = IdentifierHash::fromMarker($marker);

        $this->assertNotNull($hash);
        $this->assertFalse($hash->isUsable());
    }

    public function testAMarkerThatCannotBeUsedSerializesToOneThatStillCannot(): void
    {
        $hash = IdentifierHash::fromMarker(['algorithm' => 'sha256', 'salt' => 123]);
        $this->assertNotNull($hash);

        $again = IdentifierHash::fromMarker($hash->jsonSerialize());

        $this->assertNotNull($again);
        $this->assertFalse($again->isUsable());
    }
}
