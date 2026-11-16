<?php

use App\Models\UserNotification;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Tareas programadas. En el servidor basta una entrada de cron:
|   * * * * * cd /ruta/vexi_web && php artisan schedule:run >> /dev/null 2>&1
*/

// Novedades de la campana: las leídas a los 90 días, todas al año (§14.4).
Schedule::command('model:prune', ['--model' => [UserNotification::class]])->dailyAt('03:15');
