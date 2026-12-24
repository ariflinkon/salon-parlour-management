<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** The wages of one person for one month. Once approved it can only become void. */
class PaySlip extends Model
{
    use BelongsToSalon;

    /** Every part of a slip and which way it counts. */
    public const PARTS = ['salary' => 1, 'absent' => -1, 'overtime' => 1, 'commission' => 1, 'target' => 1, 'tips' => 1, 'board' => 1, 'bonus' => 1, 'extra' => 1, 'cut' => -1, 'advance' => -1, 'carried' => 1];

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['live' => 'boolean', 'facts' => 'array', 'voided_at' => 'datetime', 'number' => 'integer', 'salary' => 'integer', 'absent' => 'integer', 'overtime' => 'integer', 'commission' => 'integer', 'target' => 'integer', 'tips' => 'integer', 'board' => 'integer',
        'bonus' => 'integer', 'extra' => 'integer', 'cut' => 'integer', 'advance' => 'integer', 'carried' => 'integer', 'net' => 'integer'];

    protected static function booted(): void
    {
        static::updating(function (PaySlip $slip): void {
            if (array_diff(array_keys($slip->getDirty()), ['live', 'voided_by', 'voided_at', 'void_reason', 'updated_at']) !== [] || ! $slip->getOriginal('live')) {
                throw new LogicException('A pay slip cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('A pay slip cannot be deleted.'));
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(StaffPayment::class)->orderBy('id');
    }

    public function due(): int
    {
        return $this->live ? $this->net - (int) $this->payments->sum('amount') : 0;
    }
}
