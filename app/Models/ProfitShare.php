<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

/** The profit of one month, given to the partners. */
class ProfitShare extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['profit' => 'integer', 'live' => 'boolean'];
}
