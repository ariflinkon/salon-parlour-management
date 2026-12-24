<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The ledger of commission. What a bill earned is taken back by a row with a minus. */
class CommissionLine extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['sale' => 'integer', 'base' => 'integer', 'percent' => 'integer', 'flat' => 'integer', 'amount' => 'integer', 'day' => 'date:Y-m-d'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(BillItem::class, 'bill_item_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
