<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The cash was counted. */
class Closing extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['expected' => 'integer', 'counted' => 'integer', 'diff' => 'integer', 'taken' => 'integer', 'is_first' => 'boolean', 'notes' => 'array', 'day' => 'date:Y-m-d'];

    public function maker(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by');
    }
}
