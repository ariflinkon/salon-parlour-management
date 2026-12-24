<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A person who works in the salon. The owner comes with the account of the shop, everybody else with a PIN on a known device. */
class Member extends Model
{
    use BelongsToSalon;

    public const ROLES = ['owner', 'manager', 'reception', 'staff'];

    public const LEVELS = ['junior', 'senior', 'expert'];

    protected $guarded = ['id', 'salon_id'];

    protected $hidden = ['pin'];

    protected $casts = ['hours' => 'array', 'takes_bookings' => 'boolean', 'is_active' => 'boolean', 'pin_locked_until' => 'datetime'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class);
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }
}
