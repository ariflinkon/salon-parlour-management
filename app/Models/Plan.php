<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['price' => 'integer', 'days' => 'integer', 'items' => 'array', 'discount' => 'integer', 'products_too' => 'boolean', 'is_active' => 'boolean'];
}
