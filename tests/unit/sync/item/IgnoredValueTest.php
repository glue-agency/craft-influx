<?php

namespace GlueAgency\Influx\Tests\unit\sync\item;

use Codeception\Test\Unit;
use craft\base\ElementInterface;
use craft\base\FieldInterface as CraftFieldInterface;
use GlueAgency\Influx\enums\ItemAction;
use GlueAgency\Influx\enums\SyncDecision;
use GlueAgency\Influx\exceptions\IgnoredValueException;
use GlueAgency\Influx\fields\Field;
use GlueAgency\Influx\models\FieldMapping;
use GlueAgency\Influx\sync\FieldContext;
use GlueAgency\Influx\sync\item\ItemSyncResult;
use GlueAgency\Influx\sync\item\MappingApplier;
use GlueAgency\Influx\sync\item\MappingResult;
use GlueAgency\Influx\sync\item\RemoteItem;
use GlueAgency\Influx\Tests\unit\Support\FakeLink;

/**
 * Behaviour spec for a value a strategy ignores ({@see IgnoredValueException}):
 * not an error, so the row writes what is left of it, or nothing, and carries
 * the notice the item's log message repeats.
 */
class IgnoredValueTest extends Unit
{
    public function testAnIgnoredValueLeavesTheFieldAsItIs(): void
    {
        $strategy = $this->strategy(new IgnoredValueException("'x' is not one of the field's options, so the field keeps its value."));
        $result = $this->applier($strategy)->row($this->context($strategy));

        $this->assertSame(0, $strategy->applyCalls);
        $this->assertFalse($result->changed);
        $this->assertNull($result->error);
        $this->assertNull($result->parsedValue);
        $this->assertSame("'x' is not one of the field's options, so the field keeps its value.", $result->notice);
    }

    public function testWhatIsLeftOfAnIgnoredValueIsWritten(): void
    {
        $strategy = $this->strategy(new IgnoredValueException("'x' left out: not one of the field's options.", ['a']));
        $result = $this->applier($strategy)->row($this->context($strategy));

        $this->assertSame(1, $strategy->applyCalls);
        $this->assertSame(['a'], $strategy->applied);
        $this->assertSame(['a'], $result->parsedValue);
        $this->assertTrue($result->changed);
        $this->assertNull($result->error);
        $this->assertSame("'x' left out: not one of the field's options.", $result->notice);
    }

    public function testTheLogMessageRepeatsEachNoticeUnderItsHandle(): void
    {
        $result = new ItemSyncResult(
            decision: SyncDecision::UPDATE,
            action: ItemAction::UNCHANGED,
            matchValue: '1',
            element: null,
            isNew: false,
            changed: false,
            mappingResults: [
                new MappingResult(handle: 'city', node: 'city', default: null, native: false, rawValue: 'Gent', changed: false),
                new MappingResult(handle: 'certificate', node: 'cert', default: null, native: false, rawValue: 'x', changed: false, notice: "'x' is not one of the field's options."),
            ],
        );

        $this->assertSame(ItemAction::UNCHANGED, $result->action);
        $this->assertSame("certificate: 'x' is not one of the field's options.", $result->logMessage());
    }

    public function testTheLogMessageKeepsTheItemsOwnMessageFirst(): void
    {
        $result = new ItemSyncResult(
            decision: SyncDecision::UPDATE,
            action: ItemAction::ERROR,
            matchValue: '1',
            element: null,
            isNew: false,
            changed: true,
            mappingResults: [
                new MappingResult(handle: 'certificate', node: 'cert', default: null, native: false, rawValue: 'x', notice: 'Ignored.'),
            ],
            message: 'Craft refused the save.',
        );

        $this->assertSame('Craft refused the save. certificate: Ignored.', $result->logMessage());
    }

    public function testNoMessageWithoutNotices(): void
    {
        $result = new ItemSyncResult(
            decision: SyncDecision::UPDATE,
            action: ItemAction::UNCHANGED,
            matchValue: '1',
            element: null,
            isNew: false,
            changed: false,
        );

        $this->assertNull($result->logMessage());
    }

    protected function strategy(IgnoredValueException $ignored): Field
    {
        return new class($ignored) extends Field {
            public IgnoredValueException $ignored;

            public int $applyCalls = 0;

            public mixed $applied = null;

            public function __construct(IgnoredValueException $ignored)
            {
                $this->ignored = $ignored;
            }

            public function parse(FieldContext $context): mixed
            {
                throw $this->ignored;
            }

            public function hasChanged(FieldContext $context, mixed $incoming): bool
            {
                return true;
            }

            public function apply(FieldContext $context, mixed $value): bool
            {
                $this->applyCalls++;
                $this->applied = $value;

                return true;
            }
        };
    }

    protected function context(Field $strategy): FieldContext
    {
        return new FieldContext(
            craftField: $this->createMock(CraftFieldInterface::class),
            handle: 'certificate',
            mapping: FieldMapping::fromConfig('certificate', ['node' => 'cert']),
            item: new RemoteItem(['cert' => 'x']),
            link: FakeLink::make(),
            element: $this->createMock(ElementInterface::class),
            strategyResolver: static fn(CraftFieldInterface $field): Field => $strategy,
        );
    }

    protected function applier(Field $strategy): MappingApplier
    {
        return new class(static fn(CraftFieldInterface $field): Field => $strategy) extends MappingApplier {
            public function row(FieldContext $context): MappingResult
            {
                return $this->applyCustomField($context);
            }
        };
    }
}
