<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Service extends Model
{
    use BelongsToSalon;

    public const LENGTHS = ['short', 'medium', 'long', 'extra'];

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['price' => 'integer', 'is_online' => 'boolean', 'is_active' => 'boolean', 'work_min' => 'integer', 'wait_min' => 'integer', 'finish_min' => 'integer', 'again_days' => 'integer', 'patch_test' => 'boolean'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ServicePrice::class);
    }

    /** The price for this hair and this person, or null when the salon has not set one. */
    public function priceFor(string $length = '', string $level = ''): ?int
    {
        [$length, $level] = [in_array($this->price_by, ['length', 'both'], true) ? $length : '', in_array($this->price_by, ['level', 'both'], true) ? $level : ''];
        $found = $this->price_by === 'one' ? null : $this->prices->first(fn (ServicePrice $p) => $p->length === $length && $p->level === $level);

        return $found?->price ?? $this->price;
    }

    /** The lowest and the highest price, for a list. @return array{0: int, 1: int}|null */
    public function priceRange(): ?array
    {
        $all = $this->price_by === 'one' ? collect([$this->price]) : $this->prices->pluck('price')->push($this->price);
        $all = $all->filter(fn ($p) => $p !== null);

        return $all->isEmpty() ? null : [$all->min(), $all->max()];
    }

    public function minutes(): int
    {
        return $this->work_min + $this->wait_min + $this->finish_min;
    }
}
