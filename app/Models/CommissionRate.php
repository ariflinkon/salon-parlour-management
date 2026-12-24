<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

/** What somebody gets for a service or a product, from a day on. A new rate is a new row, so the past stays as it was. */
class CommissionRate extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['percent' => 'integer', 'flat' => 'integer', 'starts_on' => 'date:Y-m-d'];
}
