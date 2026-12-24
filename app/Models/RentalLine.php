<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RentalLine extends Model
{
    use BelongsToSalon;

    public $timestamps = false;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['price' => 'integer'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(RentalItem::class, 'rental_item_id');
    }
}
