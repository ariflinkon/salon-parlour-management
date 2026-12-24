<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('salon:messages')->everyMinute()->withoutOverlapping(10);
Schedule::command('salon:night')->dailyAt('00:20')->withoutOverlapping(60);
