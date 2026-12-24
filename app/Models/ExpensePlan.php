<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something that is paid every month, like the rent. */
class ExpensePlan extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['amount' => 'integer', 'is_active' => 'boolean'];

    public function kind(): BelongsTo
    {
        return $this->belongsTo(ExpenseKind::class, 'expense_kind_id');
    }
}
