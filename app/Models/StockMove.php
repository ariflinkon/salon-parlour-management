<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMove extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['qty' => 'integer', 'cost' => 'integer'];

    public function maker(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by');
    }
}
