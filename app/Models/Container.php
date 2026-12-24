<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A pack that was opened. */
class Container extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['opened_on' => 'date:Y-m-d', 'use_by' => 'date:Y-m-d', 'finished_on' => 'date:Y-m-d', 'size' => 'integer', 'number' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }

    public function moves(): HasMany
    {
        return $this->hasMany(StockMove::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'opened_by');
    }
}
