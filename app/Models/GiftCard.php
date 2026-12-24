<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GiftCard extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['value' => 'integer', 'ends_on' => 'date:Y-m-d'];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function moves(): HasMany
    {
        return $this->hasMany(GiftMove::class)->orderBy('id');
    }

    public function left(): int
    {
        return (int) $this->moves->sum('amount');
    }
}
