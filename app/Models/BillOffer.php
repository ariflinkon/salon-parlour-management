<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

class BillOffer extends Model
{
    use BelongsToSalon;

    public $timestamps = false;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['amount' => 'integer'];
}
