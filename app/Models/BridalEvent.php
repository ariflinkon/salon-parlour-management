<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BridalEvent extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['starts_at' => 'datetime', 'ready_at' => 'datetime', 'at_home' => 'boolean', 'address' => 'encrypted', 'charge' => 'integer'];

    public function file(): BelongsTo
    {
        return $this->belongsTo(BridalFile::class, 'bridal_file_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BridalItem::class)->orderBy('id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** The bill of this event, if there is one that stands. */
    public function bill(): ?Bill
    {
        return $this->booking?->bills->firstWhere('status', 'issued');
    }

    /** What the services cost before the discount. */
    public function gross(): int
    {
        return (int) $this->items->sum('price');
    }
}
