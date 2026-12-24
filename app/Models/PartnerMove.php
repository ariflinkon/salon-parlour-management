<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Plus is what the salon owes the partner: money they put in and their part of the profit. */
class PartnerMove extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['amount' => 'integer', 'day' => 'date:Y-m-d'];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }
}
