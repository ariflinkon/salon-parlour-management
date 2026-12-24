<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HomeVisit extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['address' => 'encrypted', 'contact' => 'encrypted', 'kit' => 'array', 'charge' => 'integer', 'travel_min' => 'integer'];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function checks(): HasMany
    {
        return $this->hasMany(VisitCheck::class)->orderBy('at');
    }
}
