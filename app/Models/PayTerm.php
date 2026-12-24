<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

/** What somebody earns a month, from a day on. */
class PayTerm extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['starts_on' => 'date:Y-m-d', 'salary' => 'integer', 'overtime' => 'integer', 'board' => 'integer', 'cut_absent' => 'boolean'];
}
