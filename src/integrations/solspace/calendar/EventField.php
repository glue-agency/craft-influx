<?php

namespace GlueAgency\Influx\integrations\solspace\calendar;

use craft\elements\db\ElementQueryInterface;
use craft\fields\BaseRelationField;
use GlueAgency\Influx\fields\Relation;
use GlueAgency\Influx\schema\NativeAttributes;
use GlueAgency\Influx\sync\FieldContext;
use Solspace\Calendar\Calendar;
use Solspace\Calendar\Elements\Event;
use Solspace\Calendar\Models\CalendarModel;

/**
 * Relation strategy for Solspace Calendar's Event field
 * (`Solspace\Calendar\FieldTypes\EventFieldType`), a `BaseRelationField` over
 * {@see Event}s. Matches on an event's id, title or slug, or a custom field of
 * the calendars the field's sources allow, which also supply the sub-field card.
 *
 * Filed under the field's class STRING, like the other integrations' strategies:
 * with Calendar uninstalled or disabled Craft loads no such field, so the key is
 * never reached. The Calendar classes are named in bodies and `use` statements
 * only, never in an overridden signature, for the reason {@see EventTarget}
 * gives, so this file loads on a site without the plugin.
 *
 * No create-on-the-fly. A Calendar event needs a calendar and a start and end
 * date (`Event::rules()`), and a feed's reference to an event carries neither
 * date: `Event::create()` would seed both with the current hour, publishing an
 * event at a time nobody chose. Feed Me's own Calendar Events field doesn't
 * create either.
 *
 * Every lookup turns occurrence expansion off. `EventQuery::one()` otherwise
 * hands back an occurrence of a recurring event with its dates moved, and a
 * sub-field write would save that occurrence's start date over the event's own
 * (see {@see EventTarget::scopeToLink()}). Calendar's field does the same in its
 * `normalizeValue()`.
 *
 * Change detection compares the related ids as a set. An `EventQuery` returns
 * events in Calendar's own order (single events, then recurring ones), not the
 * relation's, so the stored order can't be read back: an ordered comparison would
 * read every multi-event field as changed and re-save its element on every run.
 *
 * A source is `calendar:<id>`, keyed by the calendar's id rather than a UID
 * (`Event::defineSources()`), so the id is read straight off the key.
 */
class EventField extends Relation
{
    public static function craftFieldClass(): ?string
    {
        return 'Solspace\Calendar\FieldTypes\EventFieldType';
    }

    protected function elementType(): string
    {
        return Event::class;
    }

    protected function supportsCreating(): bool
    {
        return false;
    }

    protected function valueDiffers(FieldContext $context, mixed $current, mixed $incoming): bool
    {
        $currentIds = array_map('intval', $this->relatedIds($current));
        $incomingIds = array_map('intval', is_array($incoming) ? $incoming : []);

        sort($currentIds);
        sort($incomingIds);

        return $currentIds !== $incomingIds;
    }

    protected function nativeMatchAttributes(BaseRelationField $field): array
    {
        return NativeAttributes::eventMatchable($this->anyCalendarShowsTitle($this->sourceCalendars($field)));
    }

    protected function nativeWritableAttributes(BaseRelationField $field): array
    {
        return NativeAttributes::eventWritable($this->anyCalendarShowsTitle($this->sourceCalendars($field)));
    }

    protected function sourceFieldLayouts(BaseRelationField $field): iterable
    {
        foreach ($this->sourceCalendars($field) as $calendar) {
            yield $calendar->getFieldLayout();
        }
    }

    protected function scopeBySources(FieldContext $context, ElementQueryInterface $query): void
    {
        /** @var \Solspace\Calendar\Elements\Db\EventQuery $query */
        $query->setLoadOccurrences(false);

        $ids = $this->sourceCalendarIds($context->craftField->sources ?? '*');

        if (! empty($ids)) {
            $query->setCalendarId($ids);
        }
    }

    /**
     * The calendars a field relates: every calendar for an unrestricted field,
     * otherwise the ones its sources name that still exist.
     *
     * @return list<CalendarModel>
     */
    protected function sourceCalendars(BaseRelationField $field): array
    {
        $ids = $this->sourceCalendarIds($field->sources ?? '*');

        if ($ids === null) {
            return $this->allCalendars();
        }

        $calendars = [];

        foreach ($ids as $id) {
            $calendar = $this->calendarById($id);

            if ($calendar) {
                $calendars[] = $calendar;
            }
        }

        return $calendars;
    }

    /**
     * Calendar ids from a source list, or null for no restriction (`'*'`, or a
     * setting that isn't a list).
     *
     * @return ?list<int>
     */
    protected function sourceCalendarIds(mixed $sources): ?array
    {
        if (! is_array($sources)) {
            return null;
        }

        $ids = [];

        foreach ($sources as $source) {
            $id = $this->sourceUid($source, 'calendar:');

            if ($id !== null && ctype_digit($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * Unresolvable calendars gate nothing, the same lenience the entry-type gates
     * take ({@see NativeAttributes::entryMatchable()}).
     *
     * @param list<CalendarModel> $calendars
     */
    protected function anyCalendarShowsTitle(array $calendars): bool
    {
        if (empty($calendars)) {
            return true;
        }

        foreach ($calendars as $calendar) {
            if ($calendar->hasTitleField) {
                return true;
            }
        }

        return false;
    }

    /** @return list<CalendarModel> */
    protected function allCalendars(): array
    {
        return array_values(Calendar::getInstance()?->calendars->getAllCalendars() ?? []);
    }

    protected function calendarById(int $id): ?CalendarModel
    {
        return Calendar::getInstance()?->calendars->getCalendarById($id);
    }
}
