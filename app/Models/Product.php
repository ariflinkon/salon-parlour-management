<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['price' => 'integer', 'is_active' => 'boolean'];

    public function moves(): HasMany
    {
        return $this->hasMany(StockMove::class);
    }
}
