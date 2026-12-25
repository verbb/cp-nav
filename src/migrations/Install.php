<?php
namespace verbb\cpnav\migrations;

use verbb\cpnav\CpNav;
use verbb\cpnav\models\Layout;
use verbb\cpnav\services\Layouts;

use Craft;
use craft\db\Migration;

class Install extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createTables();
        $this->insertDefaultData();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropProjectConfig();
        $this->removeTables();

        return true;
    }

    public function createTables(): void
    {
        $this->archiveTableIfExists('{{%cpnav_layout}}');
        $this->createTable('{{%cpnav_layout}}', [
            'id' => $this->primaryKey(),
            'name' => $this->string(255),
            'isDefault' => $this->boolean()->defaultValue(false),
            'permissions' => $this->text(),
            'sortOrder' => $this->smallInteger()->unsigned(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    public function insertDefaultData(): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $installed = ($projectConfig->get('plugins.cp-nav', true) !== null);
        $configExists = ($projectConfig->get('cp-nav', true) !== null);

        // Craft doesn't apply pending project config files when installing a plugin, and replaces them afterwards.
        foreach ($projectConfig->get(Layouts::CONFIG_LAYOUT_KEY, true) ?? [] as $uid => $config) {
            // The database can still have them after a forced uninstall, and Craft ignores unchanged values.
            $projectConfig->remove(Layouts::CONFIG_LAYOUT_KEY . '.' . $uid);
            $projectConfig->set(Layouts::CONFIG_LAYOUT_KEY . '.' . $uid, $config);
        }

        // Don't make the same config changes twice
        if (!$installed && !$configExists) {
            $layout = new Layout([
                'name' => 'Default',
                'isDefault' => true,
            ]);

            CpNav::$plugin->getLayouts()->saveLayout($layout);
        }
    }

    public function removeTables(): void
    {
        $this->dropTableIfExists('{{%cpnav_layout}}');
    }

    public function dropProjectConfig(): void
    {
        Craft::$app->getProjectConfig()->remove('cp-nav');
    }
}
