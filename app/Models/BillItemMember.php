<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillItemMember extends Model
{
    use BelongsToSalon;

    protected $table = 'bill_item_member';

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['share' => 'integer'];

    public $timestamps = false;

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
