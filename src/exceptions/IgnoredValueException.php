<?php

namespace GlueAgency\Influx\exceptions;

/**
 * A feed value, or part of one, that a strategy can't write and that isn't an
 * error either: a value none of an option field's options carries. The applier
 * writes what is left ({@see $remaining}) or, with nothing left, leaves the field
 * as it is; the message goes on the item's log row, and the item still saves.
 */
class IgnoredValueException extends InfluxException
{
    /** What the strategy can still write; null leaves the field as it is. */
    public mixed $remaining = null;

    public function __construct(string $message, mixed $remaining = null)
    {
        parent::__construct($message);

        $this->remaining = $remaining;
    }
}
