<?php

namespace App\Models;

use App\Support\Defaults;
use Illuminate\Database\Eloquent\Model;

/** A tenant: one business with its own data. */
class Salon extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['settings' => 'array', 'access' => 'array', 'access_checked_at' => 'datetime', 'is_demo' => 'boolean'];

    /** A setting of this salon, or the one every salon starts with. */
    public function setting(string $key): mixed
    {
        return $this->settings[$key] ?? Defaults::SETTINGS[$key] ?? null;
    }

    /** New entries are possible while the package runs, and in the days after it. Everything stays readable later. */
    public function isRunning(): bool
    {
        return $this->is_demo || in_array($this->access['status'] ?? null, ['active', 'grace'], true);
    }

    /** What the package allows. null: no limit; a key the package does not have: 0 or no. */
    public function allows(string $key): mixed
    {
        if ($this->is_demo) {
            return null;
        }
        $all = $this->access['entitlements'] ?? null;

        return is_array($all) ? ($all[$key] ?? (array_key_exists($key, $all) ? null : 0)) : null;
    }

    /** Whether the package has this part of the product. */
    public function has(string $key): bool
    {
        $value = $this->allows($key);

        return $value === null || (bool) $value;
    }

    public function logoUrl(): ?string
    {
        return $this->logo ? url('media/'.$this->uuid.'/'.basename($this->logo)) : null;
    }
}
