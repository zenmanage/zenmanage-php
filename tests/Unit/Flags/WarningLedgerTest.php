<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Flags;

use PHPUnit\Framework\TestCase;
use Zenmanage\Flags\WarningLedger;

final class WarningLedgerTest extends TestCase
{
    public function testAKeyIsFirstOnlyOnce(): void
    {
        $ledger = new WarningLedger();

        $this->assertTrue($ledger->isFirst('identifier_hash'));
        $this->assertFalse($ledger->isFirst('identifier_hash'));
        $this->assertFalse($ledger->isFirst('identifier_hash'));
    }

    public function testKeysAreKeptApart(): void
    {
        $ledger = new WarningLedger();

        $this->assertTrue($ledger->isFirst('one'));
        $this->assertTrue($ledger->isFirst('two'));
    }
}
