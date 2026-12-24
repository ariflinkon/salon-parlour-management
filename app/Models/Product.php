<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use App\Support\Texts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use BelongsToSalon;

    protected $attributes = ['purpose' => 'sale', 'unit' => 'piece', 'pack' => 1];

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['price' => 'integer', 'is_active' => 'boolean', 'pack' => 'integer', 'open_days' => 'integer', 'min_qty' => 'integer'];

    /** "60 g", "2". @param int $qty thousandths of a unit */
    public function amount(int $qty, bool $bn = true): string
    {
        $n = rtrim(rtrim(number_format($qty / 1000, 3, '.', ''), '0'), '.');

        return ($bn ? Texts::digits($n) : $n).' '.($bn ? ['piece' => 'টি', 'g' => 'গ্রাম', 'ml' => 'মিলি'] : ['piece' => 'pcs', 'g' => 'g', 'ml' => 'ml'])[$this->unit ?? 'piece'];
    }

    public function moves(): HasMany
    {
        return $this->hasMany(StockMove::class);
    }
}
