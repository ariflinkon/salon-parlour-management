<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Rental extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['from_day' => 'date:Y-m-d', 'to_day' => 'date:Y-m-d', 'out_at' => 'datetime', 'back_at' => 'datetime', 'charge' => 'integer', 'deposit' => 'integer', 'number' => 'integer'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RentalLine::class)->orderBy('id');
    }

    public function moves(): HasMany
    {
        return $this->hasMany(RentalMove::class)->orderBy('id');
    }
}
