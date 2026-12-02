<?php

namespace GlueAgency\Influx\Tests\unit\migrations;

use Codeception\Test\Unit;
use GlueAgency\Influx\migrations\m261202_000000_user_groups_default as Migration;

/**
 * Behaviour spec for the move of a users link's group toggles into its groups
 * row's default ({@see Migration::upgradeGroups()}).
 */
class UserGroupsDefaultMigrationTest extends Unit
{
    public function testToggledGroupsBecomeTheDefaultForEveryUser(): void
    {
        $this->assertSame(
            ['options' => ['groupsUpdate' => true], 'default' => ['members'], 'useDefault' => true],
            Migration::upgradeGroups(['options' => ['groupsUpdate' => true, 'members' => true]]),
        );
    }

    public function testAToggleSwitchedOffIsDropped(): void
    {
        $this->assertSame(
            ['default' => ['staff'], 'useDefault' => true],
            Migration::upgradeGroups(['options' => ['members' => false, 'staff' => true]]),
        );
    }

    public function testARowWithANodeKeepsItAndGetsTheDefault(): void
    {
        $this->assertSame(
            ['node' => 'groups', 'options' => ['groupsRemove' => true], 'default' => ['members']],
            Migration::upgradeGroups(['node' => 'groups', 'options' => ['groupsRemove' => true, 'members' => true]]),
        );
    }

    public function testOnlySwitchedOffTogglesLeaveNoDefault(): void
    {
        $this->assertSame(['options' => ['groupsUpdate' => true]], Migration::upgradeGroups(['options' => ['groupsUpdate' => true, 'members' => false]]));
    }

    public function testARowWithoutTogglesIsLeftAlone(): void
    {
        $this->assertNull(Migration::upgradeGroups(['node' => 'groups', 'options' => ['groupsUpdate' => true]]));
        $this->assertNull(Migration::upgradeGroups(['useDefault' => true, 'default' => ['members']]));
        $this->assertNull(Migration::upgradeGroups(null));
    }
}
