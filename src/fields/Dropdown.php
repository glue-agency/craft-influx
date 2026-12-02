<?php

namespace GlueAgency\Influx\fields;

use Craft;
use craft\base\FieldInterface as CraftFieldInterface;
use craft\fields\BaseOptionsField;
use GlueAgency\Influx\exceptions\IgnoredValueException;
use GlueAgency\Influx\schema\MappingSchema;
use GlueAgency\Influx\schema\MappingSchemaBuilder;
use GlueAgency\Influx\sync\FieldContext;

/**
 * Option-based fields: Dropdown, RadioButtons, Checkboxes, MultiSelect.
 * Registered against `BaseOptionsField` so all four share this strategy.
 *
 * The one mapping option is `match` — which side of the Craft field's option
 * rows the feed value corresponds to (the same "Match by" vocabulary the
 * relational strategies use):
 *
 *   - `value` (default): the feed already sends stored option values —
 *     pass through unchanged.
 *   - `label`: the feed sends the human-readable labels ('A+', 'Te koop');
 *     each is translated to its option's stored value via a trimmed,
 *     case-insensitive lookup over the field's configured options.
 *
 * A value none of the field's options carries is ignored rather than written,
 * as Feed Me ignored it: Craft refuses it on save, which would cost the item
 * every other field. The field keeps what it had, or on a multi-value field
 * (Checkboxes, MultiSelect) gets the values that do match, and the item's log
 * row names what was left out ({@see IgnoredValueException}). A field that
 * allows custom options takes every value, as Craft does. Multi-value fields
 * receive arrays; each element is translated individually.
 */
class Dropdown extends Field
{
    public static function craftFieldClass(): ?string
    {
        return BaseOptionsField::class;
    }

    public function schema(CraftFieldInterface $field): MappingSchema
    {
        return MappingSchemaBuilder::make()->mapping([
            'source' => true,
            // Half this family holds a LIST (Checkboxes, MultiSelect), so the
            // default does too — a single-value picker could only ever set one of
            // the boxes.
            'default' => fn(MappingSchemaBuilder $b) => $this->isMulti($field)
                ? $b->defaultMultiSelect(['options' => $this->optionRows($field)])
                : $b->defaultSelect(['options' => $this->optionRows($field)]),
            'extra' => fn(MappingSchemaBuilder $b) => $b->matchBy([
                'options' => [
                    ['value' => 'label', 'label' => Craft::t('influx', 'Label')],
                    ['value' => 'value', 'label' => Craft::t('influx', 'Value')],
                ],
                'default' => 'value',
            ]),
        ]);
    }

    /**
     * The field's own options as select rows. Rows without a `value` are optgroup
     * headings — they carry no storable value, so they're skipped (the same rows
     * {@see labelToValueMap()} ignores).
     *
     * @return list<array{value: string, label: string}>
     */
    protected function optionRows(CraftFieldInterface $field): array
    {
        $rows = [];

        /** @var BaseOptionsField $field */
        foreach ($field->options ?? [] as $option) {
            if (! is_array($option) || ! isset($option['value'])) {
                continue;
            }

            $rows[] = [
                'value' => (string) $option['value'],
                'label' => (string) ($option['label'] ?? $option['value']),
            ];
        }

        return $rows;
    }


    /**
     * Whether the field holds a LIST of options. Extracted so the no-boot tests
     * can spec both arities without a real BaseOptionsField.
     */
    protected function isMulti(CraftFieldInterface $field): bool
    {
        return $field instanceof BaseOptionsField && $field->getIsMultiOptionsField();
    }

    public function parse(FieldContext $context): mixed
    {
        $raw = $context->mapping->resolve($context->item);

        if ($raw === null) {
            return null;
        }

        // A default is picked from the field's own options (see schema()),
        // so it already IS a stored value — `match: label` describes feed values
        // and would translate a picked one into nothing.
        if ($context->mapping->usesDefault($context->item)) {
            return $raw;
        }

        if ((string) $context->mapping->option('match', 'value') !== 'label') {
            return $this->withoutUnknownOptions($context, $raw);
        }

        $labelToValue = $this->labelToValueMap($context);

        if (is_array($raw)) {
            return $this->withoutUnknownOptions($context, array_map(
                fn(mixed $value): mixed => $this->translateLabel($value, $labelToValue),
                $raw,
            ));
        }

        return $this->withoutUnknownOptions($context, $this->translateLabel($raw, $labelToValue));
    }

    /**
     * The value, with what none of the field's options carries ignored: the same
     * test Craft's validation applies (`OptionData::$valid`, a strict match on the
     * stored option value), so what passes here is what Craft accepts.
     *
     * @throws IgnoredValueException when a value matches no option
     */
    protected function withoutUnknownOptions(FieldContext $context, mixed $value): mixed
    {
        $known = $this->optionValues($context);

        if ($known === null) {
            return $value;
        }

        $values = is_array($value) ? $value : [$value];
        $unknown = [];
        $remaining = [];

        foreach ($values as $entry) {
            if (is_scalar($entry) && ! in_array((string) $entry, $known, true)) {
                $unknown[] = (string) $entry;

                continue;
            }

            $remaining[] = $entry;
        }

        if (empty($unknown)) {
            return $value;
        }

        $names = "'" . implode("', '", $unknown) . "'";

        if (! is_array($value) || empty($remaining)) {
            $verb = count($unknown) === 1 ? 'is' : 'are';

            throw new IgnoredValueException("{$names} {$verb} not one of the field's options, so the field keeps its value.");
        }

        throw new IgnoredValueException("{$names} left out: not one of the field's options.", $remaining);
    }

    /**
     * The stored values of the field's options, or null when the field takes any
     * value — one that allows custom options, or no option field at all.
     * Extracted so the no-boot tests can spec it without a real BaseOptionsField.
     *
     * @return list<string>|null
     */
    protected function optionValues(FieldContext $context): ?array
    {
        $field = $context->craftField;

        if (! $field instanceof BaseOptionsField || $field->customOptions) {
            return null;
        }

        $values = [];

        foreach ($field->options ?? [] as $option) {
            if (is_array($option) && isset($option['value']) && ! isset($option['optgroup'])) {
                $values[] = (string) $option['value'];
            }
        }

        return $values;
    }

    /**
     * One feed value → stored option value, via the prebuilt label lookup.
     * Non-scalar and unmatched values pass through unchanged.
     *
     * @param array<string, mixed> $labelToValue
     */
    protected function translateLabel(mixed $value, array $labelToValue): mixed
    {
        if (! is_scalar($value)) {
            return $value;
        }

        return $labelToValue[mb_strtolower(trim((string) $value))] ?? $value;
    }

    /**
     * Lowercased/trimmed option label => stored option value for the Craft
     * field's configured options. Extracted so the no-boot tests can drive
     * parse() through an override without a real BaseOptionsField.
     *
     * @return array<string, mixed>
     */
    protected function labelToValueMap(FieldContext $context): array
    {
        $map = [];

        /** @var BaseOptionsField|null $field */
        $field = $context->craftField;

        foreach ($field?->options ?? [] as $opt) {
            if (is_array($opt) && isset($opt['value'])) {
                $label = (string) ($opt['label'] ?? $opt['value']);
                $map[mb_strtolower(trim($label))] = $opt['value'];
            }
        }

        return $map;
    }
}
