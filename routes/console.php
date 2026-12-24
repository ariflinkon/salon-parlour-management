<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('salon:messages')->everyMinute()->withoutOverlapping(10);
Schedule::command('salon:night')->dailyAt('00:20')->withoutOverlapping(60);
Schedule::command('salon:backup')->dailyAt('03:10')->withoutOverlapping(120);
