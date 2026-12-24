<?php

namespace App\Models\Concerns;

use LogicException;

/** Rows are added and never changed or deleted. A mistake is put right with a new row. The database has the same lock as triggers. */
trait AppendOnly
{
    protected static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException('This record cannot be changed.'));
        static::deleting(fn () => throw new LogicException('This record cannot be deleted.'));
    }
}
