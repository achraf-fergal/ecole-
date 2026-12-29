<?php

use Illuminate\Foundation\Inspiring;
use App\Models\VideoPlaybackSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


Schedule::command('model:prune', ['--model' => VideoPlaybackSession::class])
    ->dailyAt('02:15')
    ->withoutOverlapping()
    ->onOneServer();


Schedule::command('assistant:prune-conversations')
    ->dailyAt('02:45')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('assistant:recover-stale-messages')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();
