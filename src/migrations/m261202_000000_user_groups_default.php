<?php

namespace GlueAgency\Influx\migrations;

use Craft;
use craft\db\Migration;
use craft\elements\User;
use GlueAgency\Influx\services\LinksService;

/**
 * Before 1.0.0-rc.7 a users link named fixed groups with a toggle per group in
 * the groups row's extras. Those groups are now the row's default, which the row
 * applies to every user when it has no node, so each toggled group moves there.
 *
 * Gated on the schema version in the incoming project config, so the change is
 * made once, where the migration first runs, and reaches other environments
 * through the YAML.
 */
class m261202_000000_user_groups_default extends Migration
{
    protected const FLAGS = ['groupsUpdate', 'groupsRemove'];

    public function safeUp(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $schemaVersion = (string) $projectConfig->get('plugins.influx.schemaVersion', true);

        if (version_compare($schemaVersion, '1.0.1', '>=')) {
            return true;
        }

        foreach ((array) $projectConfig->get(LinksService::CONFIG_LINKS_KEY) as $uid => $link) {
            if (! is_array($link) || ltrim((string) ($link['elementType'] ?? ''), '\\') !== User::class) {
                continue;
            }

            $groups = static::upgradeGroups($link['mappings']['groups'] ?? null);

            if ($groups !== null) {
                $projectConfig->set(LinksService::CONFIG_LINKS_KEY . ".{$uid}.mappings.groups", $groups, 'Move a users link’s group toggles into its default');
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261202_000000_user_groups_default cannot be reverted.\n";

        return false;
    }

    /**
     * The groups row with its toggled groups moved into its default, or null when
     * it has no toggles to move.
     */
    public static function upgradeGroups(mixed $groups): ?array
    {
        if (! is_array($groups) || ! is_array($groups['options'] ?? null)) {
            return null;
        }

        $options = [];
        $toggled = [];

        foreach ($groups['options'] as $handle => $on) {
            if (in_array($handle, self::FLAGS, true)) {
                $options[$handle] = $on;

                continue;
            }

            if (! empty($on)) {
                $toggled[] = (string) $handle;
            }
        }

        if (count($options) === count($groups['options'])) {
            return null;
        }

        $groups['options'] = $options;

        if (empty($options)) {
            unset($groups['options']);
        }

        if (! empty($toggled)) {
            $groups['default'] = array_values(array_unique(array_merge((array) ($groups['default'] ?? []), $toggled)));

            if (empty($groups['node'])) {
                $groups['useDefault'] = true;
            }
        }

        return $groups;
    }
}
