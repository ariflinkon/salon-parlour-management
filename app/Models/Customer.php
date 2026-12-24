<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['is_blocked' => 'boolean'];

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    /** Paid before the service and not used yet. What was paid for a bridal file is kept for that file. */
    public function advance(?int $file = null): int
    {
        return (int) AdvanceMove::where('customer_id', $this->id)->where('bridal_file_id', $file)->sum('amount');
    }
}
