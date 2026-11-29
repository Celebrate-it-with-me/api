<?php

use App\Models\EventPlan;
use App\Models\Events;
use App\Models\EventType;
use App\Models\EventUserRole;
use App\Models\Guest;
use App\Models\Seating\Table;
use App\Models\Seating\TableAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/** @return array{0: Events, 1: array<string, User>, 2: string} */
function svEvent(string $plan = 'premium'): array
{
    $event = Events::factory()->draft()->create([
        'event_type_id' => EventType::where('slug', 'quinceanera')->value('id'),
        'event_plan_id' => EventPlan::where('slug', $plan)->value('id'),
    ]);
    $users = [];
    foreach (['owner', 'editor', 'viewer'] as $role) {
        $users[$role] = User::factory()->create();
        EventUserRole::create(['event_id' => $event->id, 'user_id' => $users[$role]->id, 'role_id' => Role::where('name', $role)->value('id')]);
    }
    $users['stranger'] = User::factory()->create();

    return [$event, $users, "/api/v1/app/event/{$event->id}"];
}

function svTable(Events $event, string $name = 'Mesa', int $capacity = 4, array $extra = []): Table
{
    static $priority = 0;

    return Table::create(array_merge(['event_id' => $event->id, 'name' => $name, 'capacity' => $capacity, 'type' => 'general', 'priority' => ++$priority % 10 + 1], $extra));
}

function svGuest(Events $event, string $name, array $extra = []): Guest
{
    return Guest::factory()->create(array_merge(['event_id' => $event->id, 'parent_id' => null, 'name' => $name, 'rsvp_status' => 'attending', 'is_vip' => false], $extra));
}

/** A companion of `$main`. */
function svCompanion(Guest $main, string $name, array $extra = []): Guest
{
    return svGuest(Events::find($main->event_id), $name, array_merge(['parent_id' => $main->id], $extra));
}

function svSeat(Table $table, Guest $guest): TableAssignment
{
    $next = 1 + (int) TableAssignment::withoutGlobalScopes()->where('table_id', $table->id)->max(DB::raw('cast(seat_number as integer)'));

    return TableAssignment::create(['table_id' => $table->id, 'guest_id' => $guest->id, 'seat_number' => (string) $next, 'assigned_by' => User::factory()->create()->id]);
}

/** The board of an event, as the API gives it. */
function svBoard($test, User $user, string $api): array
{
    return $test->actingAs($user)->getJson("$api/seating")->assertOk()->json('data');
}

function svTableOf(array $board, int $id): array
{
    return collect($board['tables'])->firstWhere('id', $id);
}

function svParty(array $board, int $partyId): ?array
{
    return collect($board['unseated_parties'])->firstWhere('party_id', $partyId);
}
