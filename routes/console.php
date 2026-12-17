<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Raspored posla. Na cPanel-u cron poziva `php artisan schedule:run` svake minute (vidi docs/CPANEL.md).
 * Svaki posao je idempotentan: ponovno pokretanje ne pravi duple zapise.
 */
Schedule::command('documents:ocr-run --limit=10')->everyFiveMinutes()->withoutOverlapping()->runInBackground();
Schedule::command('mail:ingest')->everyTenMinutes()->when(fn () => in_array(config('mail_ingest.driver'), ['graph', 'maildir'], true))->withoutOverlapping();
Schedule::command('db:backup')->dailyAt('05:30')->timezone('Europe/Sarajevo')->when(fn () => config('database.default') === 'sqlite')->withoutOverlapping();
Schedule::command('reconciliation:run')->hourlyAt(10)->between('6:00', '23:00')->timezone('Europe/Sarajevo')->withoutOverlapping();
Schedule::command('tax:sync')->dailyAt('06:20')->timezone('Europe/Sarajevo')->withoutOverlapping();
Schedule::command('treasury:snapshot')->dailyAt('06:30')->timezone('Europe/Sarajevo')->withoutOverlapping();
Schedule::command('queue:work --stop-when-empty --max-time=240')->everyFiveMinutes()->withoutOverlapping();
