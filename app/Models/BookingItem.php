<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class BookingItem extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['starts_at' => 'datetime', 'price' => 'integer'];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /** The line of the bridal file this was booked for. */
    public function bridal(): HasOne
    {
        return $this->hasOne(BridalItem::class);
    }

    /** The end, with the waiting time in it. */
    public function endsAt(): Carbon
    {
        return $this->starts_at->copy()->addMinutes($this->work_min + $this->wait_min + $this->finish_min);
    }
}
