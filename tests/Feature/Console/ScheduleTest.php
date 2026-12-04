<?php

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
