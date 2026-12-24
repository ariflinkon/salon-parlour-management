<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatchTest extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['day' => 'date:Y-m-d', 'note' => 'encrypted'];

    /** How the last test of this customer went, or "none". Null when none of the services needs one. @param array<int|null> $services */
    public static function needed(?Customer $customer, array $services): ?string
    {
        if ($customer === null || ! Service::whereKey(array_filter($services))->where('patch_test', true)->exists()) {
            return null;
        }

        return self::where('customer_id', $customer->id)->orderByDesc('day')->orderByDesc('id')->value('result') ?? 'none';
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by');
    }
}
