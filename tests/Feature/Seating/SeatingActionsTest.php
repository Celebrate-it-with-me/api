<?php

use App\Models\Guest;
use App\Models\Seating\Table;
use App\Models\Seating\TableAssignment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

/** A party of three split over three tables, plus fillers. */
function actSplit(array $capacities = [5, 5, 5]): array
{
    [$event, $u, $api] = svEvent();
    $tables = [];
    foreach ($capacities as $i => $cap) {
        $tables[] = svTable($event, 'T' . ($i + 1), $cap);
    }
    $main = svGuest($event, 'Main');
    $kid = svCompanion($main, 'Kid');
    $teen = svCompanion($main, 'Teen');
    svSeat($tables[0], $main);
    svSeat($tables[1], $kid);
    svSeat($tables[2], $teen);

    return [$event, $u, $api, $tables, $main, $kid, $teen];
}

// ---------------------------------------------------------------- reunite

it('reunite: the server picks the table with most of the party and moves the rest, renumbering the origins', function () {
    [$event, $u, $api, $t, $main, $kid, $teen] = actSplit();
    $other = svGuest($event, 'Other');
    svSeat($t[1], $other);   // T2 seat 2
    TableAssignment::where('guest_id', $kid->id)->update(['seat_number' => '2']);
    TableAssignment::where('guest_id', $other->id)->update(['seat_number' => '1']);
    svSeat($t[0], svGuest($event, 'Pad'));
    $version = svBoard($this, $u['owner'], $api)['version'];

    $r = $this->actingAs($u['owner'])->postJson("$api/seating/reunite", ['party_id' => $main->id, 'version' => $version], ['X-Locale' => 'es'])->assertOk();

    // All three tables hold one member and fit; the one with most free seats and lowest id decides: T3 (5 free) vs T1 (3) vs T2 (3).
    expect($r->json('meta.table_id'))->toBe($t[2]->id)->and($r->json('meta.moved_guest_ids'))->toBe([$main->id, $kid->id])
        ->and($r->json('message'))->toBe('Grupo reunido en T3.')
        ->and($r->json('data.warnings_summary.party_split'))->toBe(0)
        ->and(TableAssignment::where('guest_id', $other->id)->value('seat_number'))->toBe('1');
    expect(TableAssignment::where('table_id', $t[0]->id)->pluck('seat_number')->all())->toBe(['1']);
    expect(TableAssignment::where('table_id', $t[2]->id)->pluck('seat_number')->sort()->values()->all())->toBe(['1', '2', '3']);
});

it('reunite: with a table given, and no-op when the party is already together', function () {
    [$event, $u, $api, $t, $main, $kid, $teen] = actSplit();
    $post = fn (array $body) => $this->actingAs($u['owner'])->postJson("$api/seating/reunite", $body + ['version' => svBoard($this, $u['owner'], $api)['version']]);

    // A table where nobody of the party sits is allowed too.
    $empty = svTable($event, 'Empty', 3);
    $post(['party_id' => $main->id, 'table_id' => $empty->id])->assertOk()->assertJsonPath('meta.moved_guest_ids', [$main->id, $kid->id, $teen->id]);

    $again = $post(['party_id' => $main->id])->assertOk();
    expect($again->json('meta'))->toMatchArray(['table_id' => $empty->id, 'moved_guest_ids' => []]);
    $post(['party_id' => $main->id, 'table_id' => $empty->id])->assertOk()->assertJsonPath('meta.moved_guest_ids', []);
});

it('reunite: capacity, no_table_fits and the version rules', function () {
    [$event, $u, $api, $t, $main, $kid, $teen] = actSplit([1, 1, 1]);
    $v = fn () => svBoard($this, $u['owner'], $api)['version'];
    $post = fn (array $body) => $this->actingAs($u['owner'])->postJson("$api/seating/reunite", $body);

    $post(['party_id' => $main->id, 'table_id' => $t[0]->id, 'version' => $v()])->assertStatus(409)
        ->assertJson(['code' => 'capacity_exceeded', 'context' => ['table_id' => $t[0]->id, 'needed' => 2, 'free' => 0]]);
    $post(['party_id' => $main->id, 'version' => $v()])->assertStatus(409)
        ->assertJson(['code' => 'no_table_fits', 'context' => ['needed' => 2, 'best_table_id' => $t[0]->id, 'best_free' => 0]]);
    $post(['party_id' => $main->id])->assertStatus(422)->assertJson(['code' => 'version_required', 'errors' => ['version' => ['required']]]);
    $post(['party_id' => $main->id, 'version' => 'nope'])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    expect(TableAssignment::pluck('table_id')->sort()->values()->all())->toBe(collect($t)->pluck('id')->sort()->values()->all());
});

it('reunite: people who are away are ignored and stay where they are', function () {
    [$event, $u, $api, $t, $main, $kid] = actSplit();
    $away = svCompanion($main, 'Away', ['rsvp_status' => 'not-attending']);
    svSeat($t[2], $away);

    $r = $this->actingAs($u['owner'])->postJson("$api/seating/reunite", ['party_id' => $main->id, 'table_id' => $t[0]->id, 'version' => svBoard($this, $u['owner'], $api)['version']])->assertOk();

    expect($r->json('meta.ignored_not_attending_guest_ids'))->toBe([$away->id])->and(TableAssignment::where('guest_id', $away->id)->value('table_id'))->toBe($t[2]->id);
});

it('reunite: permissions and foreign ids', function () {
    [$event, $u, $api, $t, $main] = actSplit();
    $body = ['party_id' => $main->id, 'table_id' => $t[0]->id, 'version' => svBoard($this, $u['owner'], $api)['version']];
    [$other] = svEvent();

    $this->actingAs($u['viewer'])->postJson("$api/seating/reunite", $body)->assertForbidden();
    $this->actingAs($u['stranger'])->postJson("$api/seating/reunite", $body)->assertNotFound();
    $this->actingAs($u['owner'])->postJson("$api/seating/reunite", ['table_id' => $t[0]->id] + $body)->assertOk();
    $this->actingAs($u['owner'])->postJson("$api/seating/reunite", ['party_id' => svGuest($other, 'X')->id] + $body)->assertStatus(422);
    $foreign = svTable($other, 'F');
    $this->actingAs($u['owner'])->postJson("$api/seating/reunite", ['table_id' => $foreign->id, 'version' => svBoard($this, $u['owner'], $api)['version']] + $body)->assertNotFound();
});

// ---------------------------------------------------------------- unassign

it('unassign: people, one table and all, renumbering the seats', function () {
    [$event, $u, $api, $t, $main, $kid, $teen] = actSplit();
    $extra = svGuest($event, 'Extra');
    svSeat($t[0], $extra);
    $v = fn () => svBoard($this, $u['owner'], $api)['version'];
    $post = fn (array $body) => $this->actingAs($u['owner'])->postJson("$api/seating/unassign", $body);

    $r = $post(['guest_ids' => [$main->id, $teen->id, svGuest($event, 'Never seated')->id]])->assertOk();
    expect($r->json('meta.removed_guest_ids'))->toBe([$main->id, $teen->id])->and($r->json('data.summary.seated'))->toBe(2)
        ->and(TableAssignment::where('guest_id', $extra->id)->value('seat_number'))->toBe('1');

    $post(['table_id' => $t[1]->id, 'version' => $v()])->assertOk()->assertJsonPath('meta.removed_guest_ids', [$kid->id]);
    $r = $post(['all' => true, 'version' => $v()])->assertOk();
    expect($r->json('meta.removed_guest_ids'))->toBe([$extra->id])->and(TableAssignment::count())->toBe(0);
});

it('unassign: exactly one form, version mandatory for a table or all, and permissions', function () {
    [$event, $u, $api, $t, $main] = actSplit();
    $post = fn (array $body, string $role = 'owner') => $this->actingAs($u[$role])->postJson("$api/seating/unassign", $body);

    $post([])->assertStatus(422);
    $post(['guest_ids' => [$main->id], 'all' => true])->assertStatus(422);
    $post(['guest_ids' => [$main->id], 'table_id' => $t[0]->id])->assertStatus(422);
    $post(['table_id' => $t[0]->id])->assertStatus(422)->assertJsonPath('code', 'version_required');
    $post(['all' => true])->assertStatus(422)->assertJsonPath('code', 'version_required');
    $post(['all' => true, 'version' => 'stale'])->assertStatus(409)->assertJsonPath('code', 'version_conflict')->assertJsonStructure(['data' => ['tables']]);
    $post(['table_id' => 999999, 'version' => svBoard($this, $u['owner'], $api)['version']])->assertNotFound();
    $post(['guest_ids' => [$main->id]], 'viewer')->assertForbidden();
    expect(TableAssignment::count())->toBe(3);
});

it('unassign all also removes the ghost rows of deleted guests', function () {
    [$event, $u, $api, $t, $main] = actSplit();
    Guest::query()->where('id', $main->id)->update(['deleted_at' => now()]);

    $this->actingAs($u['owner'])->postJson("$api/seating/unassign", ['all' => true, 'version' => svBoard($this, $u['owner'], $api)['version']])->assertOk();

    expect(TableAssignment::withoutGlobalScopes()->count())->toBe(0);
});

// ---------------------------------------------------------------- move

it('move: several people at once, all or nothing, and the old body is unchanged', function () {
    [$event, $u, $api, $t, $main, $kid, $teen] = actSplit([2, 5, 5]);
    $post = fn (array $body) => $this->actingAs($u['owner'])->postJson("$api/seating/move", $body);

    $post(['guest_ids' => [$kid->id, $teen->id], 'to_table_id' => $t[0]->id])->assertStatus(409)->assertJson(['code' => 'capacity_exceeded', 'context' => ['needed' => 2, 'free' => 1]]);
    expect(TableAssignment::where('guest_id', $kid->id)->value('table_id'))->toBe($t[1]->id);

    $r = $post(['guest_ids' => [$kid->id, $main->id], 'to_table_id' => $t[2]->id, 'version' => svBoard($this, $u['owner'], $api)['version']])->assertOk();
    expect($r->json('meta.moved_guest_ids'))->toBe([$kid->id, $main->id])->and($r->json('data.tables'))->toBeArray();

    $post(['guest_ids' => [$kid->id], 'to_table_id' => $t[2]->id])->assertStatus(422)->assertJsonPath('code', 'same_table');
    $post(['guest_ids' => [svGuest($event, 'Nobody')->id], 'to_table_id' => $t[2]->id])->assertStatus(422)->assertJsonPath('code', 'guest_not_seated');
    $post(['guest_ids' => [$kid->id], 'to_table_id' => $t[1]->id, 'version' => 'old'])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    $old = $post(['guest_id' => $teen->id, 'to_table_id' => $t[1]->id])->assertOk();
    expect($old->json('data.from.id'))->toBe($t[2]->id)->and($old->json('data'))->toHaveKeys(['from', 'to']);
    $this->actingAs($u['viewer'])->postJson("$api/seating/move", ['guest_ids' => [$kid->id], 'to_table_id' => $t[1]->id])->assertForbidden();
});

// ---------------------------------------------------------------- tables CRUD

it('tables: shape and position are saved, validated and answered with the board', function () {
    [$event, $u, $api] = svEvent();
    $post = fn (array $body) => $this->actingAs($u['owner'])->postJson("$api/tables", $body + ['name' => 'Nueva', 'capacity' => 8, 'type' => 'family', 'priority' => 2]);

    $r = $post([])->assertCreated();
    expect($r->json('data.shape'))->toBe('round')->and($r->json('data.position'))->toBeNull()->and($r->json('meta.board.tables.0.name'))->toBe('Nueva');

    $id = $post(['shape' => 'imperial', 'position' => ['x' => 10.5, 'y' => 20]])->assertCreated()->assertJsonPath('data.shape', 'imperial')->assertJsonPath('data.position.x', 10.5)->json('data.id');
    $post(['shape' => 'hexagon'])->assertStatus(422)->assertJsonValidationErrors('shape');
    $post(['position' => ['x' => 1]])->assertStatus(422)->assertJsonValidationErrors('position.y');
    $post(['position' => ['x' => 'a', 'y' => 1]])->assertStatus(422);
    $post(['position' => ['x' => 1, 'y' => 1, 'z' => 1]])->assertStatus(422);

    $put = fn (array $body) => $this->actingAs($u['owner'])->putJson("$api/tables/$id", $body);
    $put(['shape' => 'rectangular', 'position' => null])->assertOk()->assertJsonPath('data.shape', 'rectangular')->assertJsonPath('data.position', null)->assertJsonPath('meta.board.version', fn ($v) => is_string($v));
    $put(['shape' => null])->assertStatus(422);
    $put(['name' => 'Kept'])->assertOk()->assertJsonPath('data.shape', 'rectangular');
    expect(Table::find($id)->position)->toBeNull();

    $this->actingAs($u['owner'])->getJson("$api/tables")->assertOk()->assertJsonPath('data.0.shape', fn ($s) => in_array($s, ['round', 'rectangular', 'imperial'], true));
});

it('tables: the version of an edit is checked, capacity never drops under the seated people', function () {
    [$event, $u, $api] = svEvent();
    $table = svTable($event, 'A', 4);
    svSeat($table, svGuest($event, 'One'));
    svSeat($table, svGuest($event, 'Two'));
    $put = fn (array $body) => $this->actingAs($u['owner'])->putJson("$api/tables/{$table->id}", $body);

    $put(['capacity' => 1])->assertStatus(422)->assertJsonValidationErrors('capacity');
    $put(['name' => 'B', 'version' => 'stale'])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    expect($table->fresh()->name)->toBe('A');
    $put(['name' => 'B', 'version' => svBoard($this, $u['owner'], $api)['version']])->assertOk();
    $put(['name' => 'C'])->assertOk();
    $this->actingAs($u['viewer'])->putJson("$api/tables/{$table->id}", ['name' => 'D'])->assertForbidden();
});

it('tables: deleting one with people needs the version and answers with the board', function () {
    [$event, $u, $api] = svEvent();
    $full = svTable($event, 'Full', 4);
    $empty = svTable($event, 'Empty', 4);
    svSeat($full, svGuest($event, 'One'));

    $this->actingAs($u['owner'])->deleteJson("$api/tables/{$full->id}")->assertStatus(422)->assertJsonPath('code', 'version_required');
    $this->actingAs($u['owner'])->deleteJson("$api/tables/{$full->id}?version=stale")->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    $this->actingAs($u['owner'])->deleteJson("$api/tables/{$empty->id}")->assertOk()->assertJsonPath('meta.guests_unassigned', 0);
    $r = $this->actingAs($u['owner'])->deleteJson("$api/tables/{$full->id}?version=" . svBoard($this, $u['owner'], $api)['version'])->assertOk();
    expect($r->json('meta.guests_unassigned'))->toBe(1)->and($r->json('meta.board.tables'))->toBe([])->and($r->json('meta.board.summary.unseated'))->toBe(1);
});
