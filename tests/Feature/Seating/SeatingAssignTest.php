<?php

use App\Models\Seating\TableAssignment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

/** A 3-person party plus a lone guest and two tables (3 free seats, 1 free seat). */
function asgSetup(): array
{
    [$event, $u, $api] = svEvent();
    $big = svTable($event, 'Big', 3);
    $small = svTable($event, 'Small', 1);
    $main = svGuest($event, 'Main', ['rsvp_status' => 'pending']);
    $kid = svCompanion($main, 'Kid');
    $away = svCompanion($main, 'Away', ['rsvp_status' => 'not-attending']);
    $lone = svGuest($event, 'Lone');

    return [$event, $u, $api, $big, $small, $main, $kid, $away, $lone];
}

it('assign: seats a whole party together, skipping the one who is away, and returns the board', function () {
    [$event, $u, $api, $big, $small, $main, $kid, $away] = asgSetup();

    $r = $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $main->id, 'table_id' => $big->id], ['X-Locale' => 'es'])->assertOk();

    expect($r->json('meta'))->toBe([
        'can_edit' => true, 'seated_guest_ids' => [$main->id, $kid->id], 'already_seated_guest_ids' => [],
        'skipped_not_attending_guest_ids' => [$away->id], 'not_attending_guest_ids' => [],
    ])->and($r->json('message'))->toBe('Sentados en Big.')
        ->and(svTableOf($r->json('data'), $big->id))->toMatchArray(['occupied' => 2, 'free' => 1])
        ->and(collect(svTableOf($r->json('data'), $big->id)['members'])->pluck('seat')->all())->toBe([1, 2])
        ->and($r->json('data.version'))->toBe(svBoard($this, $u['owner'], $api)['version']);
});

it('assign: a party that does not fit is rejected as a whole and nothing is written', function () {
    [$event, $u, $api, $big, $small, $main] = asgSetup();

    $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $main->id, 'table_id' => $small->id])
        ->assertStatus(409)->assertJson(['success' => false, 'code' => 'capacity_exceeded', 'context' => ['table_id' => $small->id, 'needed' => 2, 'free' => 1]]);

    expect(TableAssignment::count())->toBe(0);
});

it('assign: party_id ignores people already seated and a list of ids seats them all or none', function () {
    [$event, $u, $api, $big, $small, $main, $kid, $away, $lone] = asgSetup();
    svSeat($small, $kid);

    $r = $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $main->id, 'table_id' => $big->id])->assertOk();
    expect($r->json('meta.seated_guest_ids'))->toBe([$main->id])->and($r->json('meta.already_seated_guest_ids'))->toBe([$kid->id]);

    // Manual list: the away guest can be seated on purpose (and is reported); one already seated rejects everything.
    $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['guest_ids' => [$lone->id, $kid->id], 'table_id' => $big->id])
        ->assertStatus(409)->assertJsonPath('code', 'guest_already_seated')->assertJsonPath('context.guest_ids', [$kid->id]);
    expect(TableAssignment::where('guest_id', $lone->id)->exists())->toBeFalse();

    $r = $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['guest_ids' => [$away->id, $lone->id], 'table_id' => $big->id])->assertOk();
    expect($r->json('meta.not_attending_guest_ids'))->toBe([$away->id]);
});

it('assign: nothing to seat answers 422 nothing_to_seat', function () {
    [$event, $u, $api, $big, $small, $main, $kid, $away] = asgSetup();
    svSeat($big, $main);
    svSeat($big, $kid);

    $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $main->id, 'table_id' => $small->id])
        ->assertStatus(422)->assertJson(['code' => 'nothing_to_seat']);
});

it('assign: an old version is a conflict that carries the current board; no version still works', function () {
    [$event, $u, $api, $big, $small, $main] = asgSetup();
    $current = svBoard($this, $u['owner'], $api)['version'];

    $r = $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $main->id, 'table_id' => $big->id, 'version' => 'deadbeefdeadbeef'])->assertStatus(409);
    expect($r->json('code'))->toBe('version_conflict')->and($r->json('context.current_version'))->toBe($current)->and($r->json('data.version'))->toBe($current)
        ->and($r->json('meta.can_edit'))->toBeTrue()->and(TableAssignment::count())->toBe(0);

    $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $main->id, 'table_id' => $big->id, 'version' => $current])->assertOk();
});

it('assign: validation, foreign ids and permissions', function () {
    [$event, $u, $api, $big, $small, $main] = asgSetup();
    [$other, , ] = svEvent();
    $stranger = svGuest($other, 'Elsewhere');
    $foreignTable = svTable($other, 'Foreign');
    $post = fn (array $body, string $role = 'owner') => $this->actingAs($u[$role])->postJson("$api/seating/assign", $body);

    $post(['table_id' => $big->id])->assertStatus(422);
    $post(['table_id' => $big->id, 'party_id' => $main->id, 'guest_ids' => [$main->id]])->assertStatus(422);
    $post(['table_id' => $big->id, 'guest_ids' => []])->assertStatus(422);
    $post(['table_id' => $big->id, 'guest_ids' => [$stranger->id]])->assertStatus(422);
    $post(['table_id' => $big->id, 'party_id' => $stranger->id])->assertStatus(422);
    $post(['party_id' => $main->id])->assertStatus(422);
    $post(['table_id' => $foreignTable->id, 'party_id' => $main->id])->assertNotFound();
    $post(['table_id' => $big->id, 'party_id' => $main->id], 'viewer')->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->actingAs($u['stranger'])->postJson("$api/seating/assign", ['table_id' => $big->id, 'party_id' => $main->id])->assertNotFound();
    $post(['table_id' => $big->id, 'party_id' => $main->id], 'editor')->assertOk();
});

it('assign: the last seat cannot be taken twice (the lock and the capacity are checked under it)', function () {
    [$event, $u, $api] = svEvent();
    $table = svTable($event, 'Last', 1);
    [$a, $b] = [svGuest($event, 'A'), svGuest($event, 'B')];
    $locks = 0;
    DB::listen(function ($q) use (&$locks) {
        $locks += str_contains(strtolower($q->sql), 'for update') && str_contains($q->sql, '"tables"') ? 1 : 0;
    });

    // Both requests were prepared with the same view of the board (one free seat): the second one loses.
    $version = svBoard($this, $u['owner'], $api)['version'];
    $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $a->id, 'table_id' => $table->id, 'version' => $version])->assertOk();
    $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $b->id, 'table_id' => $table->id, 'version' => $version])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    // And without a version the capacity under the lock still says no.
    $this->actingAs($u['owner'])->postJson("$api/seating/assign", ['party_id' => $b->id, 'table_id' => $table->id])->assertStatus(409)->assertJsonPath('code', 'capacity_exceeded');

    expect(TableAssignment::count())->toBe(1)->and($locks)->toBeGreaterThan(0);
});
