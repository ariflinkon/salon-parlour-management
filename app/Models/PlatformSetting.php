<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One setting of the product itself, for all salons. Read through App\Support\Platform. */
class PlatformSetting extends Model
{
    protected $primaryKey = 'name';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
