<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['amount' => 'integer', 'is_vat' => 'boolean', 'day' => 'date:Y-m-d'];

    public function kind(): BelongsTo
    {
        return $this->belongsTo(ExpenseKind::class, 'expense_kind_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ExpensePlan::class, 'expense_plan_id');
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by');
    }
}
