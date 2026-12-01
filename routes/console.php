<?php

use Illuminate\Support\Facades\Schedule;

// Driven by a single one-minute system cron: `php artisan schedule:run` (see deploy/cron).
Schedule::command('finance:outbox')->everyMinute()->withoutOverlapping(10);
Schedule::command('finance:recurring')->everyMinute()->withoutOverlapping(10);
Schedule::command('finance:maintenance')->hourly()->withoutOverlapping(30);
Schedule::command('finance:reminders')->dailyAt(config('finance.reminders.run_at', '14:00'))->withoutOverlapping(30);
Schedule::command('finance:backups')->hourlyAt(5)->withoutOverlapping(55);
Schedule::command('finance:backups-weekly')->weeklyOn(1, '15:00')->withoutOverlapping(120);
// The IRS usually announces next year's rate in December; check weekly so new rates (and mid-year changes) are picked up.
Schedule::command('finance:mileage-rates')->weeklyOn(2, '13:00')->withoutOverlapping(30);
// IRS inflation adjustments usually publish in Oct–Nov and the SSA wage base in October.
Schedule::command('finance:tax-tables')->weeklyOn(3, '13:00')->withoutOverlapping(30);
// Toll authorities usually change prices in January or July and publish the schedule weeks ahead.
Schedule::command('finance:toll-rates')->weeklyOn(4, '13:00')->withoutOverlapping(30);
