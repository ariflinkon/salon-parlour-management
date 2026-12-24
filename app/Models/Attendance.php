<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attendance extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['day' => 'date:Y-m-d', 'in_at' => 'datetime', 'out_at' => 'datetime', 'overtime_min' => 'integer'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
