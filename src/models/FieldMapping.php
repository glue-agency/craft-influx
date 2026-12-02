<?php

namespace GlueAgency\Influx\models;

use Cake\Utility\Hash;
use GlueAgency\Influx\sync\item\RemoteItem;

/**
 * One entry of a link's `mappings` config, typed. The persisted shape stays
 * the plain array on {@see Link::$mappings} (Project Config round-trips it);
 * this is the runtime view every consumer reads instead of `??`-chaining
 * into nested arrays. Treat instances as read-only — they're rebuilt from
 * config whenever the raw array changes.
 *
 * Owns THE canonical node → default resolution rule ({@see resolve()}),
 * which used to exist three times with subtly different semantics across
 * the field strategies, the element targets, and the sub-element walker.
 */
class FieldMapping
{
    /** The element field/attribute handle this mapping writes to. */
    public string $handle = '';

    /** Hash dot-path into the remote item, or null when only a default is set. */
    public ?string $node = null;

    /** Fallback value when the node is missing or empty. */
    public mixed $default = null;

    /**
     * Apply the default even with no node mapped (the "— use default —"
     * choice in the builder). Without it, a node-less mapping resolves to
     * null — a typed-but-unactivated default must not write anything.
     */
    public bool $useDefault = false;

    /** Per-field-type options (`match`, `format`, `create`, ...). */
    public array $options = [];

    /**
     * Sub-mappings the OWNING field strategy interprets, keyed by whatever that
     * strategy addresses its parts by: a related element's custom-field handles
     * for a relation, a Table field's column ids ({@see \GlueAgency\Influx\fields\Table}).
     */
    protected array $fields = [];

    /** Recursive sub-mappings for a related element's native attributes. */
    protected array $nativeFields = [];

    /**
     * Per-block-type sub-mapping trees for a Matrix field, keyed by block-type
     * handle; each entry is itself a FieldMapping-shaped config (fields /
     * nativeFields). Mirrors Feed Me's stored shape
     * (`'blocks' => ['text' => ['fields' => [...]]]`).
     */
    protected array $blocks = [];

    protected function __construct(
        string $handle,
        ?string $node,
        mixed $default,
        bool $useDefault,
        array $options,
        array $fields,
        array $nativeFields,
        array $blocks,
    ) {
        $this->handle = $handle;
        $this->node = $node;
        $this->default = $default;
        $this->useDefault = $useDefault;
        $this->options = $options;
        $this->fields = $fields;
        $this->nativeFields = $nativeFields;
        $this->blocks = $blocks;
    }

    public static function fromConfig(string $handle, array $config): self
    {
        $node = $config['node'] ?? null;

        return new self(
            handle: $handle,
            node: is_string($node) && $node !== '' ? $node : null,
            default: $config['default'] ?? null,
            useDefault: ! empty($config['useDefault']),
            options: is_array($config['options'] ?? null) ? $config['options'] : [],
            fields: is_array($config['fields'] ?? null) ? $config['fields'] : [],
            nativeFields: is_array($config['nativeFields'] ?? null) ? $config['nativeFields'] : [],
            blocks: is_array($config['blocks'] ?? null) ? $config['blocks'] : [],
        );
    }

    /**
     * The producing counterpart of {@see fromConfig()} — build a mapping from
     * resolved parts instead of parsing one. For writers that derive a mapping
     * from somewhere other than stored config (the Feed Me import), so the
     * config shape is emitted by {@see toConfig()} in one place rather than
     * hand-assembled per writer.
     *
     * Sub-mapping channels stay plain config arrays, exactly as the stored shape
     * nests them (see {@see subMappings()} / {@see blockMappings()}).
     */
    public static function make(
        string $handle,
        ?string $node = null,
        mixed $default = null,
        bool $useDefault = false,
        array $options = [],
        array $fields = [],
        array $nativeFields = [],
        array $blocks = [],
    ): self {
        return new self(
            handle: $handle,
            node: $node,
            default: $default,
            useDefault: $useDefault,
            options: $options,
            fields: $fields,
            nativeFields: $nativeFields,
            blocks: $blocks,
        );
    }

    /**
     * This mapping as its stored config shape — the inverse of
     * {@see fromConfig()}, and THE producer of the
     * `{node, default, useDefault, options, fields, nativeFields, blocks}` shape
     * every writer used to hand-assemble.
     *
     * A slot carrying nothing is omitted, by the one stored-config empty rule
     * ({@see Link::isEmptyConfigValue()}): no node, an empty default, an off
     * `useDefault`, an empty sub-map. Key order is fixed — source first, then the
     * default it falls back to, then options, then the sub-mapping channels — so
     * two writers producing the same mapping produce the same YAML.
     */
    public function toConfig(): array
    {
        $config = [
            'node'         => $this->node,
            'useDefault'   => $this->useDefault,
            'default'      => $this->default,
            'options'      => $this->options,
            'fields'       => $this->fields,
            'nativeFields' => $this->nativeFields,
            'blocks'       => $this->blocks,
        ];

        return array_filter($config, static fn(mixed $value): bool => ! Link::isEmptyConfigValue($value));
    }

    /**
     * Resolve the value this mapping yields for one remote item:
     *
     *   - node mapped:    read it, falling back to `default` when the node
     *                     is missing or empty;
     *   - no node:        `default` applies only when the user explicitly
     *                     chose "— use default —" ({@see $useDefault}) —
     *                     otherwise the mapping yields nothing;
     *   - empty results normalize to null ("no data — leave the field
     *     untouched").
     *
     * Note the deliberate semantic: an empty-string default resolves to null,
     * not '' (the old fetchSimpleValue let '' through; the target-side
     * resolveValue didn't — this rule standardizes on the latter).
     *
     * String values come back {@see trimmed()}, so a value that is only
     * whitespace counts as empty and falls back to the default.
     */
    public function resolve(RemoteItem $item): mixed
    {
        if ($this->node !== null) {
            $value = static::trimmed($item->get($this->node));

            if ($value === null || $value === '') {
                $value = static::trimmed($this->default);
            }

            return ($value === null || $value === '') ? null : $value;
        }

        if (! $this->useDefault) {
            return null;
        }

        $default = static::trimmed($this->default);

        return ($default === null || $default === '') ? null : $default;
    }

    /**
     * A string without its surrounding whitespace, or a list with each of its
     * strings trimmed; anything else as it is. Feed Me trims every value it reads,
     * and a feed's stray spaces otherwise read as a change on every run against
     * a field Craft trims on save (Plain Text), re-saving the element each time.
     */
    public static function trimmed(mixed $value): mixed
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (is_array($value) && array_is_list($value)) {
            return array_map(static fn(mixed $entry): mixed => is_string($entry) ? trim($entry) : $entry, $value);
        }

        return $value;
    }

    /**
     * Read the node value with NO default fallback. Match values must come
     * from the feed itself — falling back to a configured default would make
     * every item match the same element.
     */
    public function rawValue(RemoteItem $item): mixed
    {
        return $this->node !== null ? $item->get($this->node) : null;
    }

    /**
     * Per-field-type option, supporting dot paths (`group.section`).
     * Returns `$default` when the option is absent or null.
     */
    public function option(string $key, mixed $default = null): mixed
    {
        return Hash::get($this->options, $key) ?? $default;
    }

    /**
     * Whether this mapping is actually wired to a source — a source node, or
     * an explicit "— use default —" ({@see $useDefault}). A handle with
     * neither isn't mapped, so its (always-null) value must never overwrite
     * the field: the sync walker leaves such fields untouched rather than
     * clearing them. Everything else — an empty feed value, or a non-empty
     * value that no longer resolves — is written through as empty (the feed is
     * authoritative). The single source of truth for that distinction, shared
     * by {@see \GlueAgency\Influx\sync\item\MappingApplier} and the field strategies.
     */
    public function isActive(): bool
    {
        return $this->node !== null || $this->useDefault;
    }

    /**
     * Whether the feed actually addresses this field for the given item — a
     * node it provides a value for, or an explicit default. A configured node
     * that is simply absent from this item (and has no default) is NOT
     * addressed: the feed isn't saying "make this empty", it just doesn't
     * mention the field, so the sync leaves it untouched.
     *
     * Distinct from {@see isActive()} (which is item-independent): a node the
     * item carries as an empty string or `null` IS addressed — the feed is
     * explicitly providing empty, so the field gets cleared (or takes the
     * default). Only a node the item doesn't carry is left alone, which is why
     * this asks {@see RemoteItem::has()}: {@see rawValue()} is null both ways.
     */
    public function addressedBy(RemoteItem $item): bool
    {
        return $this->useDefault || ($this->node !== null && $item->has($this->node));
    }

    /**
     * Whether the value this mapping applies for the given item comes from its
     * configured default rather than the feed — either the explicit "— use
     * default —" ({@see $useDefault}, no node) or a mapped node whose value is
     * missing/empty in this item, so {@see resolve()} falls back to the
     * default. Gated on {@see addressedBy()} so it's mutually exclusive with the
     * "left untouched" state, and false for an empty-string default (which
     * resolves to null — no value written).
     */
    public function usesDefault(RemoteItem $item): bool
    {
        if (! $this->addressedBy($item)) {
            return false;
        }

        if ($this->default === null || $this->default === '') {
            return false;
        }

        if ($this->node === null) {
            return true;
        }

        $raw = static::trimmed($this->rawValue($item));

        return $raw === null || $raw === '';
    }

    public function hasSubMappings(): bool
    {
        return ! empty($this->fields) || ! empty($this->nativeFields);
    }

    /**
     * The flat `fields` channel — the sub-mappings the owning strategy owns the
     * meaning of: a related element's custom fields (the relation strategies,
     * plus {@see \GlueAgency\Influx\sync\item\MappingApplier::applySubMappings()}),
     * or a Table field's columns ({@see \GlueAgency\Influx\fields\Table::parse()}).
     */
    public function subMappings(): MappingCollection
    {
        return MappingCollection::fromConfig($this->fields);
    }

    /** Sub-mappings for the related element's native attributes (`nativeFields`). */
    public function nativeSubMappings(): MappingCollection
    {
        return MappingCollection::fromConfig($this->nativeFields);
    }

    /**
     * The per-block-type sub-mapping trees, keyed by block-type handle. Each
     * entry is built via {@see fromConfig()} so the per-type tree reuses
     * {@see subMappings()} / {@see nativeSubMappings()} verbatim — a block
     * type's config is just a node-less FieldMapping with fields / nativeFields.
     * Non-array entries are skipped defensively.
     *
     * @return array<string, FieldMapping>
     */
    public function blockMappings(): array
    {
        $built = [];

        foreach ($this->blocks as $typeHandle => $entry) {
            if (! is_string($typeHandle) || ! is_array($entry)) {
                continue;
            }
            $built[$typeHandle] = self::fromConfig($typeHandle, $entry);
        }

        return $built;
    }
}
