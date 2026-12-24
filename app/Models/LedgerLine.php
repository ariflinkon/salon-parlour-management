<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

class LedgerLine extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $table = 'ledger';

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['amount' => 'integer', 'day' => 'date:Y-m-d'];
}
