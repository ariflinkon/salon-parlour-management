<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Booking extends Model
{
    use BelongsToSalon;

    /** Only these keep people and chairs taken. A request from the web takes nothing until the salon accepts it. */
    public const HOLDS = ['confirmed', 'serving', 'done'];

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['day' => 'date:Y-m-d', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'reminded_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (Booking $booking): void {
            $booking->uuid ??= (string) Str::uuid();
            $booking->code ??= Str::lower(Str::random(12));
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(BookingItem::class)->orderBy('starts_at')->orderBy('id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(Deposit::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function visit(): HasOne
    {
        return $this->hasOne(HomeVisit::class);
    }

    /** The bridal event this booking was made for. */
    public function event(): HasOne
    {
        return $this->hasOne(BridalEvent::class);
    }

    public function holds(): bool
    {
        return in_array($this->status, self::HOLDS, true);
    }
}
