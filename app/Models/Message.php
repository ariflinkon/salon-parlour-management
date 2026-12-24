<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSalon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    use BelongsToSalon, HasUuids;

    protected $guarded = ['salon_id'];

    protected $casts = ['parts' => 'integer', 'cost' => 'integer'];
}
