<?php

use App\Jobs\CheckForUpdates;
use App\Services\AppSettings;
use App\Services\UpdateChecker;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

it('clears old alerts and week-old failed jobs during the day, since PRism is rarely open at midnight', function (string $command) {
    $this->travelTo('2026-11-18 14:00:00');

    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, $command));

    expect($event)->not->toBeNull()
        ->and($event->isDue(app()))->toBeTrue();
})->with([
    'old alerts' => 'model:prune',
    'failed jobs older than a week' => 'queue:prune-failed --hours=168',
]);

it('checks for updates six hours after the last check, whatever the time of day', function (?int $hoursSinceLastCheck, bool $checks) {
    $this->travelTo('2026-11-18 13:15:00');
    app(AppSettings::class)->set(UpdateChecker::CHECKED_AT, $hoursSinceLastCheck === null ? null : now()->subHours($hoursSinceLastCheck)->toIso8601String());

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === CheckForUpdates::class);

    expect($event->isDue(app()) && $event->filtersPass(app()))->toBe($checks);
})->with([
    'never checked' => [null, true],
    'checked this morning' => [7, true],
    'checked an hour ago' => [1, false],
]);
