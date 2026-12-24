<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

/** The shift of one person on one day, or a day off. It goes before the usual week. */
class Roster extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];

    protected $casts = ['day' => 'date:Y-m-d', 'from' => 'integer', 'to' => 'integer'];

    public $timestamps = false;
}
