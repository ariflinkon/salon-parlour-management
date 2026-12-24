<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillItem extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['qty' => 'integer', 'unit_price' => 'integer', 'list_price' => 'integer', 'discount' => 'integer', 'total' => 'integer', 'vat' => 'integer', 'added' => 'integer'];

    /** Lines that are paid now and served later. */
    public const PREPAID = ['pass', 'member', 'gift'];

    /** What the customer pays for this line, with the VAT that came on top. */
    public function worth(): int
    {
        return $this->total + $this->added;
    }

    public function shares(): HasMany
    {
        return $this->hasMany(BillItemMember::class);
    }

    public function redos(): HasMany
    {
        return $this->hasMany(Redo::class)->orderBy('id');
    }

    public function uses(): HasMany
    {
        return $this->hasMany(ProductUse::class)->orderBy('id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
