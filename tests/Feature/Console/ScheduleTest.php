<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

it('clears failed background jobs older than a week, once a day', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'queue:prune-failed'));

    expect($event)->not->toBeNull()
        ->and($event->command)->toContain('--hours=168')
        ->and($event->expression)->toBe('0 0 * * *');
});
