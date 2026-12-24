<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** A bill is written once. Later it can only become void; payments and refunds are rows of their own. */
class Bill extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['day' => 'date:Y-m-d', 'issued_at' => 'datetime', 'voided_at' => 'datetime', 'number' => 'integer', 'list_total' => 'integer', 'subtotal' => 'integer', 'discount' => 'integer',
        'tips' => 'integer', 'vat' => 'integer', 'total' => 'integer', 'was_offline' => 'boolean'];

    protected static function booted(): void
    {
        static::updating(function (Bill $bill): void {
            if (array_diff(array_keys($bill->getDirty()), ['status', 'voided_by', 'voided_at', 'void_reason', 'updated_at']) !== [] || $bill->getOriginal('status') === 'void') {
                throw new LogicException('A bill cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('A bill cannot be deleted.'));
    }

    public function items(): HasMany
    {
        return $this->hasMany(BillItem::class)->orderBy('id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(BillOffer::class)->orderBy('id');
    }

    /** Gift cards that were sold with it. */
    public function cards(): HasMany
    {
        return $this->hasMany(GiftCard::class)->orderBy('id');
    }

    public function tipLines(): HasMany
    {
        return $this->hasMany(BillTip::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('id');
    }

    public function rating(): HasOne
    {
        return $this->hasOne(Rating::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by');
    }

    /** Received for the services and products, tips not counted, less what was given back. */
    public function paid(): int
    {
        return (int) $this->payments->whereNotIn('kind', ['tip', 'void'])->sum('amount');
    }

    public function refunded(): int
    {
        return (int) $this->refunds->sum('amount');
    }

    public function due(): int
    {
        return $this->status === 'void' ? 0 : max(0, $this->total - $this->refunded() - $this->paid());
    }
}
