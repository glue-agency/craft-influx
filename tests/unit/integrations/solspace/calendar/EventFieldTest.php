<?php

namespace GlueAgency\Influx\Tests\unit\integrations\solspace\calendar;

use Codeception\Test\Unit;
use craft\base\ElementInterface;
use craft\base\FieldInterface as CraftFieldInterface;
use craft\elements\db\ElementQueryInterface;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use GlueAgency\Influx\integrations\solspace\calendar\EventField;
use GlueAgency\Influx\models\FieldMapping;
use GlueAgency\Influx\schema\MappingSlots;
use GlueAgency\Influx\sync\FieldContext;
use GlueAgency\Influx\sync\item\RemoteItem;
use GlueAgency\Influx\Tests\unit\Support\FakeLink;
use Solspace\Calendar\Elements\Db\EventQuery;
use Solspace\Calendar\Elements\Event;
use Solspace\Calendar\FieldTypes\EventFieldType;
use Solspace\Calendar\Models\CalendarModel;

require_once __DIR__ . '/CalendarStubs.php';

/**
 * EventField: Calendar's Event field as a relation — matched on the event's own
 * identifiers or a custom field of the calendars its sources allow, looked up
 * with occurrence expansion off, compared as a set, and never created.
 *
 * Calendar's classes come from {@see CalendarStubs}; the two calendar reads go
 * through the strategy's own seams, answered here from a fixed id => calendar map.
 */
class EventFieldTest extends Unit
{
    public function testItCoversCalendarsEventField(): void
    {
        $this->assertSame(EventFieldType::class, EventField::craftFieldClass());
        $this->assertFalse(EventField::matchable());
    }

    public function testTheRowMatchesOnTheEventsIdentifiersAndItsCalendarsFields(): void
    {
        $extra = $this->extra(['calendar:1', 'calendar:2'], [
            1 => $this->calendar(1, true, ['venue']),
            2 => $this->calendar(2, false, ['venue', 'level']),
        ]);

        $groups = $this->node($extra, 'match')['options'];
        $this->assertSame(['id', 'title', 'slug'], array_column($groups[0]['options'], 'value'));
        $this->assertSame(['venue', 'level'], array_column($groups[1]['options'], 'value'));

        $this->assertSame(
            ['title', 'slug', 'venue', 'level'],
            array_column($this->node($extra, 'nativeFields')['subFields'], 'handle'),
        );
    }

    public function testTheTitleIsLeftOutWhenNoCalendarShowsOne(): void
    {
        // Calendar renders such a title from the calendar's titleFormat on every
        // save, so neither a match on it nor a write to it means anything.
        $extra = $this->extra(['calendar:2'], [2 => $this->calendar(2, false, [])]);

        $this->assertSame(['id', 'slug'], array_column($this->node($extra, 'match')['options'][0]['options'], 'value'));
        $this->assertSame(['slug'], array_column($this->node($extra, 'nativeFields')['subFields'], 'handle'));
    }

    public function testAnUnrestrictedFieldWalksEveryCalendar(): void
    {
        $extra = $this->extra('*', [
            1 => $this->calendar(1, false, ['venue']),
            2 => $this->calendar(2, false, ['level']),
        ]);

        $this->assertSame(['venue', 'level'], array_column($this->node($extra, 'match')['options'][1]['options'], 'value'));
    }

    public function testASourceNamingNoCalendarHereIsSkipped(): void
    {
        $extra = $this->extra(['calendar:9', 'calendar:1', 'section:abc'], [1 => $this->calendar(1, true, ['venue'])]);

        $this->assertSame(['venue'], array_column($this->node($extra, 'match')['options'][1]['options'], 'value'));
    }

    public function testNoCreateToggleIsOffered(): void
    {
        // An event needs a start and end date a reference doesn't carry, and
        // Event::create() would seed both with the current hour.
        $extra = $this->extra('*', [1 => $this->calendar(1, true, [])]);

        $this->assertNotContains('create', array_column($extra, 'handle'));
    }

    public function testTheDefaultCellPicksAnEvent(): void
    {
        $default = $this->strategy([])->schema($this->field('*'))->toArray()['default'];

        $this->assertSame('element', $default[0]['type']);
        $this->assertSame(Event::class, $default[0]['elementType']);
    }

    public function testAStoredCreateOptionNeverCreates(): void
    {
        $strategy = $this->strategy([]);

        $parsed = $strategy->parse($this->context(['node' => 'events', 'options' => ['match' => 'slug', 'create' => true]], ['events' => ['intro-day']]));

        $this->assertNull($parsed);
        $this->assertSame([['slug', 'intro-day']], $strategy->lookups);
        $this->assertSame(0, $strategy->creates);
    }

    public function testAMatchedEventIsRelatedById(): void
    {
        $strategy = $this->strategy([]);
        $strategy->found = $this->createMock(ElementInterface::class);
        $strategy->found->id = 42;

        $this->assertSame([42], $strategy->parse($this->context(['node' => 'event', 'options' => ['match' => 'slug']], ['event' => 'intro-day'])));
    }

    public function testEveryLookupTurnsOccurrencesOff(): void
    {
        // Otherwise one() hands back an occurrence of a recurring event with its
        // dates moved, and a sub-field write saves those dates over the event's.
        $query = new EventQuery();
        $this->strategy([])->scope($this->context([], [], $this->field('*')), $query);

        $this->assertFalse($query->loadOccurrences);
        $this->assertNull($query->calendarIds);
    }

    public function testALookupIsScopedToTheFieldsCalendars(): void
    {
        $query = new EventQuery();
        $this->strategy([])->scope($this->context([], [], $this->field(['calendar:1', 'calendar:3'])), $query);

        $this->assertFalse($query->loadOccurrences);
        $this->assertSame([1, 3], $query->calendarIds);
    }

    public function testTheRelatedEventsAreComparedAsASet(): void
    {
        // An EventQuery hands its ids back in Calendar's own order, never the
        // relation's, so a feed listing the same events differently isn't a change.
        $strategy = $this->strategy([]);
        $stored = $this->storedIds([5, 3]);
        $context = $this->context([], []);

        $this->assertFalse($strategy->differs($context, $stored, [3, 5]));
        $this->assertTrue($strategy->differs($context, $stored, [3]));
        $this->assertTrue($strategy->differs($context, $stored, [3, 5, 8]));
        $this->assertTrue($strategy->differs($context, $stored, null));
        $this->assertFalse($strategy->differs($context, $this->storedIds([]), null));
    }

    public function testTheSavePruneKeepsTheMatchAndDropsAStoredCreate(): void
    {
        $regions = $this->strategy([1 => $this->calendar(1, true, [])])->schema($this->field('*'))->toArray();

        $this->assertSame(
            ['node' => 'events', 'options' => ['match' => 'slug']],
            MappingSlots::prune(['node' => 'events', 'options' => ['match' => 'slug', 'create' => true]], $regions),
        );
    }

    // -- fixtures -------------------------------------------------------------

    /**
     * The field's current value as the comparison reads it: anything answering
     * `ids()`, the way an eager-loaded relation does.
     *
     * @param list<int> $ids
     */
    protected function storedIds(array $ids): object
    {
        return new class($ids) {
            /** @var list<int> */
            public array $stored = [];

            public function __construct(array $ids)
            {
                $this->stored = $ids;
            }

            public function ids(): array
            {
                return $this->stored;
            }
        };
    }

    /**
     * @param string|list<string> $sources
     * @param array<int, CalendarModel> $calendars
     * @return list<array>
     */
    protected function extra(string|array $sources, array $calendars): array
    {
        return $this->strategy($calendars)->schema($this->field($sources))->toArray()['extra'] ?? [];
    }

    /**
     * @param list<array> $nodes
     */
    protected function node(array $nodes, string $handle): array
    {
        foreach ($nodes as $node) {
            if (($node['handle'] ?? null) === $handle) {
                return $node;
            }
        }

        $this->fail("The row offers no '{$handle}' control.");
    }

    /** @param string|list<string> $sources */
    protected function field(string|array $sources): EventFieldType
    {
        $field = $this->createMock(EventFieldType::class);
        $field->sources = $sources;

        return $field;
    }

    /** @param list<string> $handles */
    protected function calendar(int $id, bool $hasTitleField, array $handles): CalendarModel
    {
        $calendar = new CalendarModel();
        $calendar->id = $id;
        $calendar->handle = 'calendar' . $id;
        $calendar->hasTitleField = $hasTitleField;
        $calendar->fieldLayout = $this->fakeLayout($handles);

        return $calendar;
    }

    /** @param list<string> $handles */
    protected function fakeLayout(array $handles): FieldLayout
    {
        $customFields = array_map(function(string $handle): CraftFieldInterface {
            $field = $this->createMock(PlainText::class);
            $field->handle = $handle;
            $field->name = ucfirst($handle);

            return $field;
        }, $handles);

        $layout = $this->createMock(FieldLayout::class);
        $layout->method('getCustomFields')->willReturn($customFields);

        return $layout;
    }

    protected function context(array $mapping, array $feed, ?EventFieldType $field = null): FieldContext
    {
        return new FieldContext(
            craftField: $field,
            handle: 'events',
            mapping: FieldMapping::fromConfig('events', $mapping),
            item: new RemoteItem($feed),
            link: FakeLink::make(),
            element: $this->createMock(ElementInterface::class),
        );
    }

    /**
     * A strategy whose calendar seams answer from `$calendars`, recording its
     * lookups and any create it's asked for instead of querying.
     *
     * @param array<int, CalendarModel> $calendars
     */
    protected function strategy(array $calendars): object
    {
        return new class($calendars) extends EventField {
            /** @var array<int, CalendarModel> */
            public array $calendars = [];

            /** @var list<array{string, mixed}> */
            public array $lookups = [];

            public ?ElementInterface $found = null;

            public int $creates = 0;

            public function __construct(array $calendars)
            {
                $this->calendars = $calendars;
            }

            public function scope(FieldContext $context, ElementQueryInterface $query): void
            {
                $this->scopeBySources($context, $query);
            }

            public function differs(FieldContext $context, mixed $current, mixed $incoming): bool
            {
                return $this->valueDiffers($context, $current, $incoming);
            }

            protected function allCalendars(): array
            {
                return array_values($this->calendars);
            }

            protected function calendarById(int $id): ?CalendarModel
            {
                return $this->calendars[$id] ?? null;
            }

            protected function childRowFor(CraftFieldInterface $craftField): array
            {
                return ['default' => ['type' => 'text'], 'extra' => []];
            }

            protected function findOne(FieldContext $context, string $match, mixed $value): ?ElementInterface
            {
                $this->lookups[] = [$match, $value];

                return $this->found;
            }

            protected function createMissing(FieldContext $context, mixed $value): ?ElementInterface
            {
                $this->creates++;

                return null;
            }
        };
    }
}
