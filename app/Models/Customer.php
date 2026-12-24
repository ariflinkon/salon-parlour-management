<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Customer extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['is_blocked' => 'boolean', 'wants_offers' => 'boolean', 'care' => 'encrypted:array'];

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function passes(): HasMany
    {
        return $this->hasMany(Pass::class)->orderBy('id');
    }

    public function points(): int
    {
        return (int) PointMove::where('customer_id', $this->id)->sum('points');
    }

    /** Within a week of the birthday, before or after it. */
    public function hasBirthday(Carbon $day): bool
    {
        if ($this->birthday === null) {
            return false;
        }
        foreach ([-1, 0, 1] as $year) {
            $that = Carbon::parse(($day->year + $year).'-'.($this->birthday === '02-29' ? '02-28' : $this->birthday));
            if (abs($that->diffInDays($day->copy()->startOfDay())) <= 7) {
                return true;
            }
        }

        return false;
    }

    /** Paid before the service and not used yet. What was paid for a bridal file is kept for that file. */
    public function advance(?int $file = null): int
    {
        return (int) AdvanceMove::where('customer_id', $this->id)->where('bridal_file_id', $file)->sum('amount');
    }
}
