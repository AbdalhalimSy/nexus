<?php

use Illuminate\Support\Facades\Schedule;

// Optional: only runs if the host's cron calls `php artisan schedule:run` every few minutes.
// Approval expiry also runs lazily during requests; audit/cache/upload pruning only happens here.
Schedule::command('nexus:housekeeping')->hourly()->withoutOverlapping(30);
