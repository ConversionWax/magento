<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Setup\Patch\Data;

use ConversionWax\Connector\Setup\Patch\Data\MigrateHyvaSupportSetting;
use ConversionWax\Connector\Setup\Patch\Data\MigrateModuleName;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;

class MigrateModuleNameTest extends TestCase
{
    private function patch(): MigrateModuleName
    {
        return new MigrateModuleName($this->createMock(ModuleDataSetupInterface::class));
    }

    public function testRewritesTheOldNameInStoredValues(): void
    {
        $patch = $this->patch();

        $this->assertSame(
            '{{widget type="ConversionWax\Connector\Block\Widget\Banner" banner_div="x"}}',
            $patch->rename('{{widget type="Cwax\Banner\Block\Widget\Banner" banner_div="x"}}')
        );
        $this->assertSame(
            '{"type":"ConversionWax\\\\Connector\\\\Block\\\\Widget\\\\Banner"}',
            $patch->rename('{"type":"Cwax\\\\Banner\\\\Block\\\\Widget\\\\Banner"}')
        );
        $this->assertSame(
            'ConversionWax_Connector::lastmile_config',
            $patch->rename('Cwax_Banner::lastmile_config')
        );
    }

    public function testLeavesOtherValuesAlone(): void
    {
        $value = 'cwax_banner_widget Cwax\Other\Block X-Cwax-Visitor-Id';

        $this->assertSame($value, $this->patch()->rename($value));
    }

    public function testHyvaPatchKeepsItsOldNameAsAnAlias(): void
    {
        $patch = new MigrateHyvaSupportSetting($this->createMock(ModuleDataSetupInterface::class));

        $this->assertSame(['Cwax\Banner\Setup\Patch\Data\MigrateHyvaSupportSetting'], $patch->getAliases());
    }
}
