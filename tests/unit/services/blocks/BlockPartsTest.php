<?php

namespace site7\studio\tests\unit\services\blocks;

use Codeception\Test\Unit;
use site7\studio\services\blocks\BlockParts;

/**
 * Block parts (engine docs/25 step 4): a package's template.twig is the block
 * with its parts written in, the theme's part first, then the base's.
 */
class BlockPartsTest extends Unit
{
    protected \UnitTester $tester;

    private string $tmp = '';

    protected function _before(): void
    {
        $this->tmp = sys_get_temp_dir() . '/blockparts-' . bin2hex(random_bytes(4));
    }

    protected function _after(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            \yii\helpers\FileHelper::removeDirectory($this->tmp);
        }
    }

    private function write(string $relative, string $content): string
    {
        $file = "{$this->tmp}/{$relative}";
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $content);

        return $file;
    }

    public function testATemplateWithoutPartsComesBackUnchanged(): void
    {
        $file = $this->write('base/_blocks/plain.twig', "<div>{{ block.title }}</div>\n{% include '_components/button' %}\n");

        $this->assertSame((string)file_get_contents($file), BlockParts::flatten($file, ["{$this->tmp}/base"]));
        $this->assertSame(hash_file('sha256', $file), BlockParts::checksum($file, ["{$this->tmp}/base"]));
    }

    public function testPartsAreWrittenInAndTheThemesPartWins(): void
    {
        $file = $this->write('base/_blocks/cta.twig', "<section>\n\t{% include '_blocks/cta/parts/content' %}\n\t{% include \"_blocks/cta/parts/media.twig\" %}\n</section>\n");
        $this->write('base/_blocks/cta/parts/content.twig', "<h2>base</h2>\n");
        $this->write('base/_blocks/cta/parts/media.twig', "<img>{% include '_blocks/cta/parts/caption' %}\n");
        $this->write('base/_blocks/cta/parts/caption.twig', "<p>caption</p>\n");
        $this->write('theme/_blocks/cta/parts/content.twig', "<h2>theme</h2>\n");

        $this->assertSame(
            "<section>\n\t<h2>theme</h2>\n\t<img><p>caption</p>\n</section>\n",
            BlockParts::flatten($file, ["{$this->tmp}/theme", "{$this->tmp}/base"]),
        );
        $this->assertSame("<section>\n\t<h2>base</h2>\n\t<img><p>caption</p>\n</section>\n", BlockParts::flatten($file, ["{$this->tmp}/base"]));
        $this->assertSame(['_blocks/cta/parts/content', '_blocks/cta/parts/media'], BlockParts::includes((string)file_get_contents($file)));
    }

    public function testIncludesWithVariablesOrOtherTemplatesAreLeftAlone(): void
    {
        $content = "{% include '_blocks/cta/parts/content' with { a: 1 } %}\n{% include '_blocks/cta/parts/content' only %}\n{% include '_blocks/cta' %}\n";
        $file = $this->write('base/_blocks/x.twig', $content);

        $this->assertSame($content, BlockParts::flatten($file, ["{$this->tmp}/base"]));
    }

    public function testAMissingPartIsAnError(): void
    {
        $file = $this->write('base/_blocks/cta.twig', "{% include '_blocks/cta/parts/gone' %}");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('_blocks/cta/parts/gone.twig');
        BlockParts::flatten($file, ["{$this->tmp}/base"]);
    }

    public function testPartsAreLookedForNextToTheTemplateFirst(): void
    {
        $file = $this->write('site/templates/_blocks/cta.twig', 'x');

        $this->assertSame("{$this->tmp}/site/templates", BlockParts::dirsFor($file)[0]);
    }
}
