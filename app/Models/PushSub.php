<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Model;

class PushSub extends Model
{
    use BelongsToSalon;

    protected $guarded = ['id', 'salon_id'];
}
