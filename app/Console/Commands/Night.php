<?php

namespace App\Console\Commands;

use App\Models\Salon;
use App\Services\Club;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Every night, for every salon: what memberships earned, and packages and gift cards that ran out. */
class Night extends Command
{
    protected $signature = 'salon:night';

    protected $description = 'Brings the accounts of packages, memberships and gift cards up to today';

    public function handle(Club $club): int
    {
        Salon::lazyById()->each(fn (Salon $salon) => Tenant::for($salon, fn () => $club->earn()));

        return self::SUCCESS;
    }
}
