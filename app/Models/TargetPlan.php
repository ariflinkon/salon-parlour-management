<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

/** More for whoever sells more in a month, by steps. */
class TargetPlan extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['slabs' => 'array', 'whole' => 'boolean', 'starts_on' => 'date:Y-m-d'];
}
