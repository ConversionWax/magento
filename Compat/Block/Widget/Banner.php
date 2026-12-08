<?php

declare(strict_types=1);

namespace Cwax\Banner\Block\Widget;

/**
 * The widget class name before 0.9.0. Setup/Patch/Data/MigrateModuleName rewrites stored widget directives;
 * this keeps one rendering when it sits somewhere the patch does not reach, such as a third-party table.
 * Composer installs only.
 */
class Banner extends \ConversionWax\Connector\Block\Widget\Banner
{
    // Magento derives the module from the class name, so the template needs its module spelled out.
    protected $_template = 'ConversionWax_Connector::widget/banner.phtml';
}
