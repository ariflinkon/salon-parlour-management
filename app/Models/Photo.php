<?php

namespace App\Models;

use App\Exceptions\Refused;
use App\Models\Concerns\BelongsToSalon;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Photo extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['consent_at' => 'datetime', 'day' => 'date:Y-m-d', 'is_shown' => 'boolean'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Refuses another picture when the package has no room left. */
    public static function checkRoom(): void
    {
        $most = Tenant::salon()->allows('storage_gb');
        if ($most !== null && self::sum('bytes') + Paper::sum('bytes') >= $most * 1024 ** 3) {
            throw new Refused('STORAGE_FULL', 'প্যাকেজের ছবি রাখার জায়গা শেষ। পুরোনো ছবি মুছুন অথবা প্যাকেজ বাড়ান।', 'The picture storage of your package is full. Delete old pictures or upgrade.', 403);
        }
    }
}
