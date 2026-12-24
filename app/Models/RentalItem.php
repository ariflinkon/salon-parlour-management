<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

class RentalItem extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['price' => 'integer', 'deposit' => 'integer', 'value' => 'integer', 'is_active' => 'boolean'];
}
