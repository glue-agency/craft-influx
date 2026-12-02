<?php

namespace GlueAgency\Influx\Tests\unit\targets;

use Codeception\Test\Unit;
use craft\elements\User;
use craft\models\UserGroup;
use GlueAgency\Influx\models\Link;
use GlueAgency\Influx\schema\MappableField;
use GlueAgency\Influx\schema\MappingSlots;
use GlueAgency\Influx\services\AssetUploadService;
use GlueAgency\Influx\sync\item\RemoteItem;
use GlueAgency\Influx\sync\SyncContext;
use GlueAgency\Influx\targets\UserTarget;
use GlueAgency\Influx\Tests\unit\Support\FakeLink;

/**
 * UserTarget: the two capability refusals, and the four handles it reconciles
 * itself because no element save can carry them.
 *
 * The reconciliation itself mostly calls the Users service, which needs a booted
 * Craft — so what's pinned here is the DECIDING: which handles are claimed, which
 * groups a user ends up in, when a photo is worth re-downloading, and which
 * activation policy applies to whom. The service calls are behind `protected`
 * methods a subclass records instead of performing.
 */
class UserTargetTest extends Unit
{
    public function testUsersAreGlobalAndNeverSwept(): void
    {
        // A user link always runs once against a single endpoint, and "every user
        // this link owns" would be every user in the system.
        $this->assertFalse(UserTarget::supportsMultiSite());
        $this->assertFalse(UserTarget::supportsSweeping());
        $this->assertSame([], UserTarget::criteriaKeys());
        $this->assertSame([], UserTarget::criteriaSchema());
    }

    public function testUsersCanBeCreated(): void
    {
        $this->assertTrue(UserTarget::supportsCreating());
    }

    public function testTheFourOutOfBandHandlesAreClaimed(): void
    {
        // Claimed = the mapping applier must not treat them as attributes; each is
        // reconciled after the commit instead.
        $target = new UserTarget();
        $link = $this->link();

        foreach (['groups', 'photo', 'suspended', 'activation'] as $handle) {
            $this->assertTrue($target->ownsAttribute($link, $handle), "{$handle} should be target-owned");
        }

        // newPassword is an ordinary attribute the element save hashes and persists.
        $this->assertFalse($target->ownsAttribute($link, 'newPassword'));
        $this->assertFalse($target->ownsAttribute($link, 'email'));
    }

    public function testAPhotoIsSkippedWhenTheCurrentFileAlreadyHasThatName(): void
    {
        // Otherwise every nightly sync re-downloads and re-crops every avatar.
        $target = $this->target();
        $user = $this->user(photoFilename: 'jane.jpg');

        $target->reconcile($this->context(), $user, new RemoteItem(['avatar' => 'https://example.test/u/jane.jpg']));

        $this->assertSame(0, $target->downloads);
        $this->assertSame([], $target->photosSaved);
    }

    public function testAChangedPhotoUrlIsFetchedAndSaved(): void
    {
        $target = $this->target();
        $user = $this->user(photoFilename: 'jane.jpg');

        $target->reconcile($this->context(), $user, new RemoteItem(['avatar' => 'https://example.test/u/jane-2024.jpg']));

        $this->assertSame(1, $target->downloads);
        $this->assertSame(['jane-2024.jpg'], $target->photosSaved);
    }

    public function testClearingThePhotoDeletesIt(): void
    {
        // The feed is authoritative: an addressed-but-empty photo means "no photo".
        $target = $this->target();
        $user = $this->user(photoFilename: 'jane.jpg');

        $target->reconcile($this->context(), $user, new RemoteItem(['avatar' => null]));

        $this->assertSame(1, $target->photosDeleted);
        $this->assertSame(0, $target->downloads);
    }

    public function testAnUnmappedPhotoIsLeftEntirelyAlone(): void
    {
        $target = $this->target();
        $user = $this->user(photoFilename: 'jane.jpg');

        $target->reconcile($this->context(mappings: []), $user, new RemoteItem([]));

        $this->assertSame(0, $target->photosDeleted);
        $this->assertSame(0, $target->downloads);
    }

    public function testActivationAppliesToTheInactiveUserASyncCreates(): void
    {
        // A bare new User() is saved neither pending nor active: Craft's INACTIVE.
        $target = $this->target();
        $user = $this->user();
        $target->reconcile($this->activationContext('activate'), $user, new RemoteItem([]), isNew: true);

        $this->assertSame(User::STATUS_INACTIVE, $user->getStatus());
        $this->assertSame(1, $target->activations);
    }

    public function testActivationOnlyAppliesToANewInactiveOrPendingUser(): void
    {
        $context = $this->activationContext('activate');

        $target = $this->target();
        $target->reconcile($context, $this->user(pending: true), new RemoteItem([]), isNew: true);
        $this->assertSame(1, $target->activations);

        // An existing user isn't re-activated on every sync.
        $target = $this->target();
        $target->reconcile($context, $this->user(), new RemoteItem([]), isNew: false);
        $this->assertSame(0, $target->activations);

        // Nor is one already active.
        $target = $this->target();
        $target->reconcile($context, $this->user(active: true), new RemoteItem([]), isNew: true);
        $this->assertSame(0, $target->activations);

        // Nor one the feed suspended.
        $target = $this->target();
        $target->reconcile($context, $this->user(suspended: true), new RemoteItem([]), isNew: true);
        $this->assertSame(0, $target->activations);
    }

    public function testTheActivationEmailIsTheOtherWayIn(): void
    {
        $target = $this->target();
        $target->reconcile(
            $this->activationContext('email'),
            $this->user(),
            new RemoteItem([]),
            isNew: true,
        );

        $this->assertSame(0, $target->activations);
        $this->assertSame(1, $target->activationEmails);
    }

    public function testTheDefaultLeavesANewUserInactive(): void
    {
        // Explicitly a choice, not an oversight: the operator has to pick a way in.
        $target = $this->target();
        $target->reconcile(
            $this->context(mappings: ['activation' => ['options' => []]]),
            $this->user(),
            new RemoteItem([]),
            isNew: true,
        );

        $this->assertSame(0, $target->activations);
        $this->assertSame(0, $target->activationEmails);
    }

    public function testSuspensionOnlyMovesWhenTheStateActuallyDiffers(): void
    {
        // Both service calls fire events and destroy the user's sessions, so an
        // already-correct state must not be rewritten.
        $context = $this->context(mappings: ['suspended' => ['node' => 'blocked']]);

        $target = $this->target();
        $target->reconcile($context, $this->user(suspended: false), new RemoteItem(['blocked' => 'yes']));
        $this->assertSame([true], $target->suspensions);

        $target = $this->target();
        $target->reconcile($context, $this->user(suspended: true), new RemoteItem(['blocked' => 'yes']));
        $this->assertSame([], $target->suspensions);

        $target = $this->target();
        $target->reconcile($context, $this->user(suspended: true), new RemoteItem(['blocked' => 'no']));
        $this->assertSame([false], $target->suspensions);
    }

    // -- groups ---------------------------------------------------------------

    public function testTheGroupsRowTakesASourceNodeAndDefaultGroups(): void
    {
        $groups = null;

        foreach ($this->target()->natives() as $field) {
            if ($field->handle === 'groups') {
                $groups = $field;
            }
        }

        $this->assertNotNull($groups);

        $mapping = $groups->toArray()['mapping'];
        $this->assertSame(['source', 'default', 'extra'], array_keys($mapping));
        $this->assertSame('multiSelect', $mapping['default'][0]['type']);
        $this->assertSame(
            [['value' => 'members', 'label' => 'Members'], ['value' => 'staff', 'label' => 'Staff'], ['value' => 'alumni', 'label' => 'Alumni']],
            $mapping['default'][0]['options'],
        );

        // So the save keeps the node, the default and the flags, and drops a
        // toggle per group, which the row no longer has.
        $this->assertSame(
            ['node' => 'user_groups', 'default' => ['staff'], 'options' => ['groupsUpdate' => true]],
            MappingSlots::prune(
                ['node' => 'user_groups', 'default' => ['staff'], 'options' => ['staff' => true, 'groupsUpdate' => true]],
                $groups->getMapping(),
            ),
        );
    }

    public function testANewUserGetsTheGroupsTheFeedNames(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(), $this->user(), new RemoteItem(['groups' => ['members', 'staff']]), isNew: true);

        $this->assertSame([[1, 2]], $target->assignments);
    }

    public function testAGroupIsMatchedByItsHandleOnly(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(), $this->user(), new RemoteItem(['groups' => [3, 'Staff', 'members']]), isNew: true);

        $this->assertSame([[1]], $target->assignments);
    }

    public function testASingleValueNamesOneGroup(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(), $this->user(), new RemoteItem(['groups' => 'alumni']), isNew: true);

        $this->assertSame([[3]], $target->assignments);
    }

    public function testAnExistingUserIsLeftAloneWithoutUpdate(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(), $this->user(groupIds: [3]), new RemoteItem(['groups' => 'members']));

        $this->assertSame([], $target->assignments);
    }

    public function testTheFeedsGroupsAreAddedToAnExistingUsersOwn(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(['groupsUpdate' => true]), $this->user(groupIds: [3]), new RemoteItem(['groups' => 'members']));

        $this->assertSame([[3, 1]], $target->assignments);
    }

    public function testRemoveMakesTheFeedsGroupsAuthoritative(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(['groupsUpdate' => true, 'groupsRemove' => true]), $this->user(groupIds: [3]), new RemoteItem(['groups' => 'members']));

        $this->assertSame([[1]], $target->assignments);
    }

    public function testTheDefaultAppliesWhenTheNodeNamesNone(): void
    {
        $context = $this->groupsContext(['groupsUpdate' => true, 'groupsRemove' => true], default: ['staff']);

        $target = $this->target();
        $target->reconcile($context, $this->user(groupIds: [3]), new RemoteItem(['groups' => '']));
        $this->assertSame([[2]], $target->assignments);

        // A node that names groups wins: the default doesn't add to them.
        $target = $this->target();
        $target->reconcile($context, $this->user(groupIds: [3]), new RemoteItem(['groups' => 'members']));
        $this->assertSame([[1]], $target->assignments);
    }

    public function testTheDefaultAloneAppliesToEveryUser(): void
    {
        $context = $this->context(mappings: ['groups' => ['useDefault' => true, 'default' => ['staff', 'members']]]);

        $target = $this->target();
        $target->reconcile($context, $this->user(), new RemoteItem([]), isNew: true);
        $this->assertSame([[2, 1]], $target->assignments);
    }

    public function testAnAbsentNodeLeavesTheGroupsAlone(): void
    {
        // The rule every field follows: a node the item doesn't carry isn't the
        // feed saying anything, so the default doesn't apply on this item either.
        $target = $this->target();
        $target->reconcile($this->groupsContext(['groupsUpdate' => true], default: ['staff']), $this->user(groupIds: [3]), new RemoteItem(['email' => 'a@example.test']));

        $this->assertSame([], $target->assignments);
    }

    public function testAnEmptyValueNeverStripsAUsersGroups(): void
    {
        foreach (['', null, []] as $empty) {
            $target = $this->target();
            $target->reconcile($this->groupsContext(['groupsUpdate' => true, 'groupsRemove' => true]), $this->user(groupIds: [3]), new RemoteItem(['groups' => $empty]));
            $this->assertSame([], $target->assignments);
        }
    }

    public function testAValueNamingNoGroupNeverStripsAUsersGroups(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(['groupsUpdate' => true, 'groupsRemove' => true]), $this->user(groupIds: [3]), new RemoteItem(['groups' => ['Ghosts']]));

        $this->assertSame([], $target->assignments);
    }

    public function testAPartlyMatchedValueIsStillAuthoritative(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(['groupsUpdate' => true, 'groupsRemove' => true]), $this->user(groupIds: [3]), new RemoteItem(['groups' => ['members', 'Ghosts']]));

        $this->assertSame([[1]], $target->assignments);
    }

    public function testARowWithoutNodeOrDefaultDoesNothing(): void
    {
        $target = $this->target();
        $target->reconcile($this->context(mappings: ['groups' => ['options' => ['groupsUpdate' => true, 'groupsRemove' => true]]]), $this->user(groupIds: [3]), new RemoteItem([]));

        $this->assertSame([], $target->assignments);
    }

    public function testAnUnchangedMembershipIsNotRewritten(): void
    {
        $target = $this->target();
        $target->reconcile($this->groupsContext(['groupsUpdate' => true, 'groupsRemove' => true]), $this->user(groupIds: [2, 1]), new RemoteItem(['groups' => ['staff', 'members']]));

        $this->assertSame([], $target->assignments);
    }

    // -- fixtures -------------------------------------------------------------

    protected function link(array $mappings = []): Link
    {
        return FakeLink::make([
            'elementType' => User::class,
            'match'       => ['attribute' => 'email'],
            'mappings'    => $mappings,
        ]);
    }

    /**
     * A run whose link maps the photo by default — the mapping set most of these
     * cases care about.
     */
    protected function context(?array $mappings = null): SyncContext
    {
        return new SyncContext(
            link: $this->link($mappings ?? ['photo' => ['node' => 'avatar']]),
            target: new UserTarget(),
        );
    }

    /**
     * A run whose link maps the user's groups from the `groups` node.
     *
     * @param list<string>|null $default
     */
    protected function groupsContext(array $options = [], ?array $default = null): SyncContext
    {
        return $this->context(mappings: ['groups' => array_filter(['node' => 'groups', 'default' => $default, 'options' => $options])]);
    }

    protected function activationContext(string $policy): SyncContext
    {
        return $this->context(mappings: ['activation' => ['options' => ['activation' => $policy]]]);
    }

    /** @param list<int> $groupIds */
    protected function user(
        ?string $photoFilename = null,
        bool $pending = false,
        bool $suspended = false,
        bool $active = false,
        array $groupIds = [],
    ): User {
        $user = new class() extends User {
            public ?string $photoFilenameStub = null;

            /** @var list<int> */
            public array $groupIdsStub = [];

            public function __construct()
            {
                // Skip User::init()'s Craft dependencies.
            }

            public function getGroups(): array
            {
                return array_map(static function(int $id): UserGroup {
                    $group = new UserGroup();
                    $group->id = $id;

                    return $group;
                }, $this->groupIdsStub);
            }

            public function getPhoto(): ?\craft\elements\Asset
            {
                if ($this->photoFilenameStub === null) {
                    return null;
                }

                $asset = new class() extends \craft\elements\Asset {
                    public function __construct()
                    {
                    }
                };
                $asset->setFilename($this->photoFilenameStub);

                return $asset;
            }
        };

        $user->id = 5;
        $user->photoFilenameStub = $photoFilename;
        $user->photoId = $photoFilename === null ? null : 99;
        $user->pending = $pending;
        $user->suspended = $suspended;
        $user->active = $active;
        $user->groupIdsStub = $groupIds;

        return $user;
    }

    /**
     * A target recording what it would have asked the Users service to do, over
     * three user groups and a stub download service. `reconcile()` is a public
     * shim onto `afterCommit()` so the cases read as one call.
     */
    protected function target(): object
    {
        return new class() extends UserTarget {
            /** @var list<list<int>> */
            public array $assignments = [];

            public int $downloads = 0;

            /** @var list<string> */
            public array $photosSaved = [];

            public int $photosDeleted = 0;

            public int $activations = 0;

            public int $activationEmails = 0;

            /** @var list<bool> */
            public array $suspensions = [];

            public function reconcile(SyncContext $context, User $user, RemoteItem $item, bool $isNew = false): void
            {
                $this->afterCommit($context, $user, $item, $isNew);
            }

            /** @return list<MappableField> */
            public function natives(): array
            {
                return $this->nativeFieldDefinitions()->toArray();
            }

            protected function userGroups(): array
            {
                $groups = [];

                foreach ([1 => ['members', 'Members'], 2 => ['staff', 'Staff'], 3 => ['alumni', 'Alumni']] as $id => [$handle, $name]) {
                    $group = new UserGroup();
                    $group->id = $id;
                    $group->handle = $handle;
                    $group->name = $name;
                    $groups[] = $group;
                }

                return $groups;
            }

            protected function assignGroups(User $user, array $groupIds): void
            {
                $this->assignments[] = $groupIds;
            }

            protected function savePhoto(User $user, string $tempPath, string $filename): void
            {
                $this->photosSaved[] = $filename;
            }

            protected function deletePhoto(User $user): void
            {
                $this->photosDeleted++;
            }

            protected function setSuspended(User $user, bool $suspended): void
            {
                $this->suspensions[] = $suspended;
            }

            protected function activate(User $user): void
            {
                $this->activations++;
            }

            protected function sendActivationEmail(User $user): void
            {
                $this->activationEmails++;
            }

            protected function uploads(): AssetUploadService
            {
                $owner = $this;

                return new class($owner) extends AssetUploadService {
                    protected object $owner;

                    public function __construct(object $owner)
                    {
                        // Skip AssetUploadService::init()'s Guzzle client.
                        $this->owner = $owner;
                    }

                    public function downloadToTemp(string $url): string
                    {
                        $this->owner->downloads++;

                        return '/tmp/influx-' . $this->filenameFor($url);
                    }

                    /**
                     * The real one runs Craft's own name sanitiser, which needs a
                     * booted app; the basename is the part this spec is about.
                     */
                    public function filenameFor(string $url): string
                    {
                        return basename(parse_url($url, PHP_URL_PATH) ?: '');
                    }
                };
            }
        };
    }
}
