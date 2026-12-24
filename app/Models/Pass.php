<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Pass extends Model
{
    use BelongsToSalon;

    protected $table = 'passes';

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['price' => 'integer', 'discount' => 'integer', 'products_too' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PassItem::class)->orderBy('id');
    }

    public function moves(): HasMany
    {
        return $this->hasMany(PassMove::class)->orderBy('id');
    }

    /** Paid and not yet earned: a debt of the salon. */
    public function left(): int
    {
        return (int) $this->moves->sum('amount');
    }

    public function isGood(Carbon $day): bool
    {
        return $this->status === 'live' && $this->starts_on->lte($day) && ($this->ends_on === null || $this->ends_on->gte($day->copy()->startOfDay()));
    }
}
