<?php

namespace GlueAgency\Influx\Tests\unit\fields;

use Codeception\Test\Unit;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface as CraftFieldInterface;
use craft\elements\db\ElementQueryInterface;
use craft\fields\Entries as CraftEntriesField;
use GlueAgency\Influx\fields\Relation;
use GlueAgency\Influx\models\FieldMapping;
use GlueAgency\Influx\sync\FieldContext;
use GlueAgency\Influx\sync\item\RemoteItem;
use GlueAgency\Influx\Tests\unit\Support\FakeLink;

/**
 * Behaviour spec for the sites a relation lookup tries ({@see Relation::lookupSites()}),
 * which follow the Craft field's own settings: a site it relates from, the
 * element's site for a relation kept per site, and otherwise the element's site
 * and then any site, so a site the related element doesn't exist on still finds
 * it rather than clearing the relation all sites share.
 */
class RelationSiteScopeTest extends Unit
{
    public function testARelationSharedBySitesTriesTheElementsSiteThenAnySite(): void
    {
        $this->assertSame([2, '*'], $this->strategy()->sites($this->context($this->relationField(localized: false), siteId: 2)));
    }

    public function testARelationKeptPerSiteTriesOnlyTheElementsSite(): void
    {
        $this->assertSame([2], $this->strategy()->sites($this->context($this->relationField(localized: true), siteId: 2)));
    }

    public function testAFieldThatRelatesFromOneSiteTriesOnlyThatSite(): void
    {
        $this->assertSame([5], $this->strategy(targetSiteId: 5)->sites($this->context($this->relationField(localized: false), siteId: 2)));
    }

    public function testWithoutAnElementSiteItTriesAnySite(): void
    {
        $this->assertSame(['*'], $this->strategy()->sites($this->context($this->relationField(localized: true), siteId: null)));
    }

    public function testWithoutARelationFieldItTriesTheElementsSite(): void
    {
        $this->assertSame([2], $this->strategy()->sites($this->context(null, siteId: 2)));
    }

    public function testARelationWithoutSitesSetsNoSite(): void
    {
        $this->assertSame([null], $this->strategy(scopesBySite: false)->sites($this->context($this->relationField(localized: false), siteId: 2)));
    }

    public function testATargetSiteNeedsARelationField(): void
    {
        $this->assertNull($this->strategy()->exposedTargetSiteId($this->createMock(CraftFieldInterface::class)));
        $this->assertNull($this->strategy()->exposedTargetSiteId(null));
    }

    public function testTheElementsSiteWinsWhenItHasAMatch(): void
    {
        $strategy = $this->strategy(found: [2 => 'nl']);

        $this->assertSame('nl', $strategy->find($this->context($this->relationField(localized: false), siteId: 2))?->title);
        $this->assertSame([2], $strategy->triedSites);
    }

    public function testAnySiteIsTriedWhenTheElementsSiteHasNone(): void
    {
        $strategy = $this->strategy(found: ['*' => 'fr']);

        $this->assertSame('fr', $strategy->find($this->context($this->relationField(localized: false), siteId: 2))?->title);
        $this->assertSame([2, '*'], $strategy->triedSites);
    }

    public function testNothingFoundOnAnySiteIsNull(): void
    {
        $strategy = $this->strategy(found: []);

        $this->assertNull($strategy->find($this->context($this->relationField(localized: false), siteId: 2)));
        $this->assertSame([2, '*'], $strategy->triedSites);
    }

    /**
     * A query that records the site it is given and finds what the strategy's
     * `found` map holds for that site.
     */
    public function fakeQuery(Relation $strategy): ElementQueryInterface
    {
        $query = $this->createMock(ElementQueryInterface::class);
        $state = new \ArrayObject(['site' => null]);

        $query->method('siteId')->willReturnCallback(function($siteId) use ($state, $strategy, $query) {
            $state['site'] = $siteId;
            $strategy->triedSites[] = $siteId;

            return $query;
        });

        $query->method('one')->willReturnCallback(function() use ($state, $strategy) {
            if (! isset($strategy->found[$state['site']])) {
                return null;
            }

            $element = $this->createMock(Element::class);
            $element->title = $strategy->found[$state['site']];

            return $element;
        });

        return $query;
    }

    protected function relationField(bool $localized): CraftEntriesField
    {
        $field = $this->createMock(CraftEntriesField::class);
        $field->localizeRelations = $localized;

        return $field;
    }

    protected function context(?CraftFieldInterface $field, ?int $siteId): FieldContext
    {
        $element = $this->createMock(Element::class);
        $element->siteId = $siteId;

        return new FieldContext(
            craftField: $field,
            handle: 'related',
            mapping: FieldMapping::fromConfig('related', ['node' => 'ref']),
            item: new RemoteItem(['ref' => 'abc']),
            link: FakeLink::make(),
            element: $element,
        );
    }

    /**
     * @param array<int|string, string> $found site => the title of the element a query on it finds
     */
    protected function strategy(?int $targetSiteId = null, bool $scopesBySite = true, array $found = []): Relation
    {
        $test = $this;

        return new class($test, $targetSiteId, $scopesBySite, $found) extends Relation {
            public RelationSiteScopeTest $test;

            public ?int $fixedTargetSiteId = null;

            public bool $bySite = true;

            public array $found = [];

            public array $triedSites = [];

            public function __construct(RelationSiteScopeTest $test, ?int $fixedTargetSiteId, bool $bySite, array $found)
            {
                $this->test = $test;
                $this->fixedTargetSiteId = $fixedTargetSiteId;
                $this->bySite = $bySite;
                $this->found = $found;
            }

            public function sites(FieldContext $context): array
            {
                return $this->lookupSites($context);
            }

            public function find(FieldContext $context): ?ElementInterface
            {
                return $this->findOne($context, 'slug', 'abc');
            }

            public function exposedTargetSiteId(?CraftFieldInterface $field): ?int
            {
                return parent::targetSiteId($field);
            }

            protected function elementType(): string
            {
                return \craft\elements\Entry::class;
            }

            protected function targetSiteId(?CraftFieldInterface $field): ?int
            {
                return $this->fixedTargetSiteId;
            }

            protected function scopesBySite(): bool
            {
                return $this->bySite;
            }

            protected function lookupQuery(FieldContext $context, string $match, mixed $value): ElementQueryInterface
            {
                return $this->test->fakeQuery($this);
            }
        };
    }
}
