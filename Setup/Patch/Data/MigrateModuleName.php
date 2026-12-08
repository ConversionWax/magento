<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Setup\Patch\Data;

use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * 1.0.0 renamed the module from Cwax_Banner (Cwax\Banner) to ConversionWax_Connector. Rewrites the old name
 * where a store keeps it: widgets, widget placements, content with widget directives, admin role rules.
 */
class MigrateModuleName implements DataPatchInterface
{
    private const OLD_MODULE = 'Cwax_Banner';

    // Old => new. The doubled backslash form is how a class name sits in JSON.
    private const NAMES = [
        'Cwax\\\\Banner\\\\' => 'ConversionWax\\\\Connector\\\\',
        'Cwax\\Banner\\' => 'ConversionWax\\Connector\\',
        'Cwax_Banner::' => 'ConversionWax_Connector::',
    ];

    // Table => columns. A table that is not there (Commerce only, for example) is skipped.
    private const COLUMNS = [
        'widget_instance' => ['instance_type', 'widget_parameters'],
        'layout_update' => ['xml'],
        'cms_page' => ['content', 'layout_update_xml', 'custom_layout_update_xml'],
        'cms_block' => ['content'],
        'catalog_category_entity_text' => ['value'],
        'catalog_product_entity_text' => ['value'],
        'email_template' => ['template_text'],
        'core_config_data' => ['value'],
        'magento_banner_content' => ['banner_content'],
        'authorization_rule' => ['resource_id'],
    ];

    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();

        foreach (self::COLUMNS as $name => $columns) {
            $table = $this->moduleDataSetup->getTable($name);
            if (!$connection->isTableExists($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (!$connection->tableColumnExists($table, $column)) {
                    continue;
                }
                // REPLACE in SQL needs no primary key, which differs between Open Source and Commerce.
                $field = $connection->quoteIdentifier($column);
                $value = $field;
                $matches = [];
                foreach (self::NAMES as $old => $new) {
                    $value = sprintf('REPLACE(%s, %s, %s)', $value, $connection->quote($old), $connection->quote($new));
                    $matches[] = sprintf('INSTR(%s, %s) > 0', $field, $connection->quote($old));
                }
                $connection->update($table, [$column => new Expression($value)], implode(' OR ', $matches));
            }
        }

        $connection->delete(
            $this->moduleDataSetup->getTable('setup_module'),
            ['module = ?' => self::OLD_MODULE]
        );

        return $this;
    }

    /**
     * The same rewrite apply() runs in SQL.
     *
     * @param string $value
     * @return string
     */
    public function rename(string $value): string
    {
        foreach (self::NAMES as $old => $new) {
            $value = str_replace($old, $new, $value);
        }

        return $value;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases()
    {
        return [];
    }
}
