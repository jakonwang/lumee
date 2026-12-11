<?php

use Illuminate\Support\Facades\Schedule;

// Heartbeats: the scheduler stamps its own, and a tiny queued job proves a worker is running (GET /internal/health)
Schedule::call(fn () => \App\Support\Heartbeat::beat('schedule'))->everyMinute()->name('heartbeat')->withoutOverlapping();
Schedule::job(new \App\Jobs\QueueHeartbeat)->everyMinute();

// Clean up images uploaded in the product editor but never saved to a product.
// Requires the scheduler: `php artisan schedule:work` (dev) or a cron entry for `schedule:run`.
Schedule::command('lumee:prune-images')->dailyAt('03:30');

// Exchange rates for storefront currency conversion (display only — payments use the store currency).
Schedule::command('lumee:exchange-rates')->dailyAt('04:10');

// Test-and-learn verdicts (hot / cold / …) for every active product
Schedule::command('lumee:test-and-learn')->dailyAt('04:40');

// Platform billing: daily renewals/expiry/reminders; transaction fees invoiced on the 1st of each month.
Schedule::command('lumee:billing-daily')->dailyAt('02:30');
Schedule::command('lumee:bill-fees')->monthlyOn(1, '05:00');

// Abandoned checkout reminders (each store picks its delay; one email per checkout).
Schedule::command('lumee:recover-checkouts')->everyFifteenMinutes()->withoutOverlapping();

// Package tracking fallback (17TRACK also pushes updates to /webhooks/17track).
Schedule::command('lumee:tracking-sync')->hourly()->withoutOverlapping();

// Automated email flows: welcome, post-purchase, win-back.
Schedule::command('lumee:run-flows')->everyTenMinutes()->withoutOverlapping();

// Scheduled email campaigns (the sending itself runs on the queue in batches).
Schedule::command('lumee:send-campaigns')->everyMinute()->withoutOverlapping();

// Review requests a few days after shipping (each store picks the delay).
Schedule::command('lumee:review-requests')->hourly()->withoutOverlapping();

// Subscribe-and-save renewals (charges saved cards; failed charges retry every 3 days).
Schedule::command('lumee:renew-subscriptions')->hourly()->withoutOverlapping();

// B2B: remind buyers once when an on-account (Net terms) order becomes overdue.
Schedule::command('lumee:payment-reminders')->dailyAt('09:00');

// App subscriptions (charges merchants approved for third-party apps), billed every 30 days.
Schedule::command('lumee:bill-app-charges')->dailyAt('05:30');

// Developer payouts: last month's paid marketplace earnings (apps + themes), on the 2nd.
Schedule::command('lumee:partner-payouts')->monthlyOn(2, '06:00');

// Campaign designs: go live / come down on time; daily, prepare versions for upcoming shopping events (stores that turned it on)
Schedule::command('lumee:theme-schedules')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('lumee:theme-schedules --prepare')->dailyAt('05:20')->withoutOverlapping();

// Weekly look at each market's numbers: findings and AI design suggestions (Mondays)
Schedule::command('lumee:design-insights')->weeklyOn(1, '06:00')->withoutOverlapping();

// Old assistant questions and price history
Schedule::command('lumee:housekeeping')->dailyAt('03:50')->withoutOverlapping();

// Online payments never completed: release their stock
Schedule::command('lumee:expire-unpaid-orders')->hourlyAt(25)->withoutOverlapping();

// Which markets each product suits: storefront ranking per country (after test-and-learn has run)
Schedule::command('lumee:market-fit')->dailyAt('04:55')->withoutOverlapping();

// Outreach sequences: one email per store per run (each store's own pace and daily limit), replies every 10 minutes
Schedule::command('lumee:outreach')->everyMinute()->withoutOverlapping();

// Social videos: check Klipmill image-to-video tasks and keep the finished videos
Schedule::command('lumee:social-videos')->everyMinute()->withoutOverlapping();
Schedule::command('lumee:social-posts')->everyMinute()->withoutOverlapping();
Schedule::command('lumee:outreach --replies')->everyTenMinutes()->withoutOverlapping();

// Lead searches set to repeat every day
Schedule::command('lumee:repeat-lead-searches')->dailyAt('06:10')->withoutOverlapping();

// Comment opportunities: new videos for the keywords stores watch
Schedule::command('lumee:comment-radar')->dailyAt('06:25')->withoutOverlapping();

// AI store manager (AI 店长): each store's daily run at its chosen hour (store time zone), within its limits
Schedule::command('lumee:operator')->hourlyAt(\App\Http\Controllers\Admin\OperatorController::RUN_MINUTE)->withoutOverlapping();

// The owner's morning email: yesterday's orders and profit, the AI manager's work, what waits for them (8:00 store time)
Schedule::command('lumee:owner-digest')->hourlyAt(15)->withoutOverlapping();

// Supplier watch: products whose supplier page is gone or whose cost now eats the margin go back to draft
Schedule::command('lumee:supplier-watch')->dailyAt('05:20')->withoutOverlapping();

// Self-check (上线自检): can each store take orders, is the automation healthy; repairs stuck runs, emails the owner
Schedule::command('lumee:doctor')->hourlyAt(50)->withoutOverlapping();
