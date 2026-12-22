<?php

namespace site7\studio\tests\unit\services\commerce;

use Codeception\Test\Unit;
use site7\studio\services\commerce\DownloadService;

class DownloadServiceTest extends Unit
{
    protected \UnitTester $tester;

    public function testExportHandleDropsVersionAndTimestamp(): void
    {
        $this->assertSame('rp-craft-theme', DownloadService::exportHandle('rp-craft-theme-1.12.1-20261221220020.s7pkg'));
        $this->assertSame('design-harbor', DownloadService::exportHandle('design-harbor-0.8.4-20261209041858.s7pkg'));
        $this->assertSame('design-meadow', DownloadService::exportHandle('design-meadow-1.0.0-beta.2-20261209041858.s7pkg'));
    }

    public function testAnOddFileNameStaysAsItIs(): void
    {
        $this->assertSame('notes.s7pkg', DownloadService::exportHandle('notes.s7pkg'));
    }
}
