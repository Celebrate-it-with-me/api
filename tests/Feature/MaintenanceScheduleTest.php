<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

function scheduledEvent(string $command): ?Event
{
    return collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains($e->command, " $command"));
}

it('schedules each maintenance command exactly once (Kernel), without overlap and on one server', function (string $command, string $expression) {
    $event = scheduledEvent($command);
    $count = collect(app(Schedule::class)->events())->filter(fn (Event $e) => str_contains($e->command, " $command"))->count();

    expect($count)->toBe(1)
        ->and($event)->not->toBeNull()
        ->and($event->expression)->toBe($expression)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
})->with([
    'invites' => ['invites:expire', '0 1 * * *'],
    'impersonation' => ['impersonation:close-expired', '* * * * *'],
    'audit' => ['admin:audit-prune', '0 3 * * *'],
    'overrides' => ['modules:prune-overrides', '30 3 * * *'],
]);

it('only schedules commands that exist', function () {
    foreach (['invites:expire', 'impersonation:close-expired', 'admin:audit-prune', 'modules:prune-overrides'] as $name) {
        expect(array_key_exists($name, Artisan::all()))->toBeTrue();
    }
});
