<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('salon:messages')->everyMinute()->withoutOverlapping(10);
