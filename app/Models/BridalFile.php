<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BridalFile extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['terms' => 'array', 'discount' => 'integer', 'valid_until' => 'date:Y-m-d', 'booked_at' => 'datetime', 'cancelled_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (BridalFile $file): void {
            $file->code ??= Str::lower(Str::random(20));
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(BridalEvent::class)->orderBy('starts_at')->orderBy('id');
    }

    public function dues(): HasMany
    {
        return $this->hasMany(BridalDue::class)->orderBy('day')->orderBy('id');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(BridalCheck::class)->orderBy('id');
    }

    public function accepts(): HasMany
    {
        return $this->hasMany(BridalAccept::class)->orderByDesc('id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class)->orderBy('id');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(BridalPackage::class, 'bridal_package_id');
    }

    /** Paid for this file and not used by a bill yet. */
    public function held(): int
    {
        return (int) AdvanceMove::where('bridal_file_id', $this->id)->sum('amount');
    }
}
