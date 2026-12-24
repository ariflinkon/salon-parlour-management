<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class Counter
{
    /** The next number of a row without gaps or doubles. Call it inside the transaction that uses the number. */
    public static function next(string $name): int
    {
        DB::table('counters')->insertOrIgnore(['salon_id' => Tenant::id(), 'name' => $name, 'value' => 0]);
        $value = 1 + (int) DB::table('counters')->where(['salon_id' => Tenant::id(), 'name' => $name])->lockForUpdate()->value('value');
        DB::table('counters')->where(['salon_id' => Tenant::id(), 'name' => $name])->update(['value' => $value]);

        return $value;
    }
}
