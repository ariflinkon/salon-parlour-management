<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

class Offer extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['percent' => 'integer', 'amount' => 'integer', 'min_total' => 'integer', 'service_ids' => 'array', 'from_day' => 'date:Y-m-d', 'to_day' => 'date:Y-m-d', 'weekdays' => 'array', 'from_min' => 'integer', 'to_min' => 'integer', 'is_online' => 'boolean', 'is_active' => 'boolean'];
}
