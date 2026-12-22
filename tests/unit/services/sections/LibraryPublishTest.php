<?php

namespace site7\studio\tests\unit\services\sections;

use Codeception\Test\Unit;
use site7\studio\services\sections\LibraryMakers;
use site7\studio\services\sections\PackageCheck;
use site7\studio\services\sections\PackageVersion;

class LibraryPublishTest extends Unit
{
    protected \UnitTester $tester;

    public function testTheMakersListTakesEmailsAndDomains(): void
    {
        $this->assertSame(['@team.example', 'one@other.example'], LibraryMakers::parse(' @Team.example, one@other.example ,, '));
        $this->assertSame([], LibraryMakers::parse(''));
    }

    public function testAnEmailMatchesItselfOrItsDomain(): void
    {
        $list = ['@team.example', 'one@other.example'];
        $this->assertTrue(LibraryMakers::matches('Dev@Team.Example', $list));
        $this->assertTrue(LibraryMakers::matches('one@other.example', $list));
        $this->assertFalse(LibraryMakers::matches('two@other.example', $list));
        $this->assertFalse(LibraryMakers::matches('dev@notteam.example.com', $list));
        $this->assertFalse(LibraryMakers::matches('dev@xteam.example', ['@team.example']));
    }

    public function testNobodyWithoutAList(): void
    {
        $this->assertFalse(LibraryMakers::matches('dev@team.example', []));
        $this->assertFalse(LibraryMakers::matches('', ['@team.example']));
    }

    public function testTheVersionGoesUpByAPatch(): void
    {
        $this->assertSame('1.0.1', PackageVersion::next('1.0.0'));
        $this->assertSame('2.3.10', PackageVersion::next('2.3.9'));
        $this->assertSame('1.0.0', PackageVersion::next(null));
        $this->assertSame('1.0.0', PackageVersion::next('beta'));
    }

    public function testANewVersionMustBeAfterTheOldOne(): void
    {
        $this->assertTrue(PackageVersion::newer('1.0.1', '1.0.0'));
        $this->assertTrue(PackageVersion::newer('1.10.0', '1.9.0'));
        $this->assertFalse(PackageVersion::newer('1.0.0', '1.0.0'));
        $this->assertFalse(PackageVersion::newer('0.9.0', '1.0.0'));
        $this->assertFalse(PackageVersion::newer('1.0', '1.0.0'));
    }

    public function testLinksThatPointNowhereAreCounted(): void
    {
        $content = ['rows' => [[
            'type' => 'builderContainer',
            'fields' => [],
            'children' => ['builderElements' => [
                ['type' => 'elButton', 'fields' => ['linkUrl' => ['type' => 'url', 'value' => '#', 'label' => 'Go']]],
                ['type' => 'elButton', 'fields' => ['linkUrl' => ['type' => 'url', 'value' => 'https://example.com']]],
                ['type' => 'elText', 'fields' => ['editorFull' => '<p><a href="#">here</a> and <a href=\'#\'>there</a> <a href="#top">top</a></p>']],
            ]],
        ]]];
        $this->assertSame(3, PackageCheck::nowhereLinks($content));
    }
}
