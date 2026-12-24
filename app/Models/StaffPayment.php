<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money that went to somebody who works here. */
class StaffPayment extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['amount' => 'integer', 'day' => 'date:Y-m-d'];

    public function slip(): BelongsTo
    {
        return $this->belongsTo(PaySlip::class, 'pay_slip_id');
    }
}
