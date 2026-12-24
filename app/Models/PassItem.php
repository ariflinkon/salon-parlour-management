<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PassItem extends Model
{
    use BelongsToSalon;

    public $timestamps = false;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['qty' => 'integer', 'value' => 'integer'];

    public function pass(): BelongsTo
    {
        return $this->belongsTo(Pass::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function moves(): HasMany
    {
        return $this->hasMany(PassMove::class)->orderBy('id');
    }
}
