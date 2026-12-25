<?php

use App\Console\Commands\SendAlerts;
use Illuminate\Support\Facades\Schedule;

Schedule::command(SendAlerts::class)->everyFiveMinutes();
