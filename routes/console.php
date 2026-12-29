<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('careslot:close-responses')->hourly()->withoutOverlapping();
Schedule::command('careslot:send-pending')->hourly()->withoutOverlapping();
