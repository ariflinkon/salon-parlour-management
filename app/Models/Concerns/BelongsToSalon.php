<?php

namespace App\Models\Concerns;

use App\Models\Salon;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Every query of this model is limited to the salon of the request, and fails when there is none. */
trait BelongsToSalon
{
    protected static function bootBelongsToSalon(): void
    {
        static::addGlobalScope('salon', fn (Builder $query) => $query->where($query->qualifyColumn('salon_id'), Tenant::id()));
        static::creating(function ($model): void {
            $model->salon_id = Tenant::id();
        });
    }

    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }
}
