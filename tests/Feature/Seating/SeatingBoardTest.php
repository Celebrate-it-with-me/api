<?php

use App\Http\Services\AppServices\Seating\SeatingBoard;
use App\Models\Events;
use App\Models\Guest;
use App\Models\Seating\TableAssignment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

// ---------------------------------------------------------------- parties and summary

it('derives the party from the main guest and ignores deleted guests', function () {
    [$event, $u, $api] = svEvent();
    $table = svTable($event, 'A', 10);
    $main = svGuest($event, 'Main');
    $kid = svCompanion($main, 'Kid');
    $gone = svCompanion($main, 'Gone');
    $orphan = svGuest($event, 'Orphan', ['parent_id' => $gone->id]);
    foreach ([$main, $kid, $gone, $orphan] as $g) {
        svSeat($table, $g);
    }
    $gone->delete();

    $board = svBoard($this, $u['owner'], $api);
    $members = collect($board['tables'][0]['members'])->keyBy('guest_id');

    expect($members->keys()->all())->toBe([$main->id, $kid->id, $orphan->id])
        ->and($members[$kid->id])->toMatchArray(['party_id' => $main->id, 'is_companion' => true, 'companion_of' => $main->id])
        ->and($members[$main->id])->toMatchArray(['party_id' => $main->id, 'is_companion' => false, 'companion_of' => null])
        // The orphan's parent is gone: she heads her own party.
        ->and($members[$orphan->id])->toMatchArray(['party_id' => $orphan->id, 'is_companion' => false])
        ->and($board['summary']['total_people'])->toBe(3)->and($board['summary']['invitations'])->toBe(2);
});

it('keeps the summary invariants with a pending and an away guest seated', function () {
    [$event, $u, $api] = svEvent();
    $table = svTable($event, 'A', 5);
    $yes = svGuest($event, 'Yes');
    $maybe = svGuest($event, 'Maybe', ['rsvp_status' => 'pending']);
    $no = svGuest($event, 'No', ['rsvp_status' => 'not-attending']);
    svGuest($event, 'Waiting', ['rsvp_status' => 'pending']);
    svGuest($event, 'Declined', ['rsvp_status' => 'not-attending']);
    foreach ([$yes, $maybe, $no] as $g) {
        svSeat($table, $g);
    }

    $s = svBoard($this, $u['owner'], $api)['summary'];

    expect($s)->toMatchArray([
        'total_people' => 5, 'seated' => 3, 'seated_confirmed' => 1, 'seated_pending' => 1, 'seated_not_attending' => 1,
        'unseated' => 1, 'not_attending' => 1, 'capacity_total' => 5, 'free_seats' => 2, 'tables' => 1,
    ])->and($s['seated'] + $s['unseated'] + $s['not_attending'])->toBe($s['total_people']);
    // The headline numbers of the assistant come from the same place.
    expect(SeatingBoard::counts($event))->toBe(collect($s)->only(['total_people', 'seated', 'seated_confirmed', 'seated_pending', 'seated_not_attending', 'unseated', 'not_attending'])->all());
});

it('an empty event has an empty board', function () {
    [$event, $u, $api] = svEvent();

    $board = svBoard($this, $u['owner'], $api);

    expect($board['summary']['total_people'])->toBe(0)->and($board['tables'])->toBe([])->and($board['split_parties'])->toBe([]);
});

// ---------------------------------------------------------------- warnings

it('flags a split party on every person who is not away and counts parties and people', function () {
    [$event, $u, $api] = svEvent();
    [$a, $b, $c] = [svTable($event, 'A', 6), svTable($event, 'B', 6), svTable($event, 'C', 6)];
    $main = svGuest($event, 'Main');
    $kid = svCompanion($main, 'Kid');
    $away = svCompanion($main, 'Away', ['rsvp_status' => 'not-attending']);
    svSeat($a, $main);
    svSeat($b, $kid);
    svSeat($c, $away);
    $solo = svGuest($event, 'Solo');
    svSeat($a, $solo);

    $board = svBoard($this, $u['owner'], $api);
    $ta = svTableOf($board, $a->id);
    $member = collect($ta['members'])->firstWhere('guest_id', $main->id);

    expect($board['warnings_summary'])->toMatchArray(['party_split' => 1, 'party_split_people' => 2, 'not_attending_seated' => 1, 'over_capacity' => 0])
        ->and($member['party_split'])->toBe(['other_tables' => [['table_id' => $b->id, 'name' => 'B', 'guest_ids' => [$kid->id]]]])
        ->and(collect($ta['members'])->firstWhere('guest_id', $solo->id)['party_split'])->toBeNull()
        ->and($ta['warnings'])->toBe([['type' => 'party_split', 'guest_ids' => [$main->id], 'params' => ['party_ids' => [$main->id]]]])
        // The away companion is not part of the split: she gets her own warning, not the amber ring.
        ->and(collect(svTableOf($board, $c->id)['members'])->firstWhere('guest_id', $away->id))->toMatchArray(['party_split' => null, 'not_attending_seated' => true])
        ->and($board['split_parties'][0])->toMatchArray(['party_id' => $main->id, 'guest_ids' => [$main->id, $kid->id], 'label' => 'Main']);
});

it('warns about away guests and over capacity per table', function () {
    [$event, $u, $api] = svEvent();
    $table = svTable($event, 'A', 2);
    $away = svGuest($event, 'Away', ['rsvp_status' => 'not-attending']);
    foreach ([$away, svGuest($event, 'One'), svGuest($event, 'Two')] as $g) {
        svSeat($table, $g);
    }

    $board = svBoard($this, $u['owner'], $api);
    $t = svTableOf($board, $table->id);

    expect($t['occupied'])->toBe(3)->and($t['free'])->toBe(-1)
        ->and($t['warnings'])->toBe([
            ['type' => 'not_attending', 'guest_ids' => [$away->id], 'params' => ['free_if_removed' => 1]],
            ['type' => 'over_capacity', 'guest_ids' => [], 'params' => ['over' => 1]],
        ])->and($board['warnings_summary']['over_capacity'])->toBe(1);
});

// ---------------------------------------------------------------- D2 suggestion

it('D2 rule 1: suggests the table where the party already is, then most people there, most free, lowest id', function () {
    [$event, $u, $api] = svEvent();
    [$a, $b, $c] = [svTable($event, 'A', 10), svTable($event, 'B', 10), svTable($event, 'C', 10)];
    $main = svGuest($event, 'Main', ['rsvp_status' => 'pending']);
    [$k1, $k2, $k3] = [svCompanion($main, 'K1'), svCompanion($main, 'K2'), svCompanion($main, 'K3', ['rsvp_status' => 'pending'])];
    svSeat($a, $k1);
    svSeat($b, $k2);
    svSeat($b, $k3);
    $p = fn () => svParty(svBoard($this, $u['owner'], $api), $main->id);

    // More people at B than at A.
    expect($p())->toMatchArray(['suggested_table_id' => $b->id, 'suggestion_reason' => 'party_already_there', 'size' => 1]);

    // Tie on people (1 each): most free wins, then the lowest id.
    TableAssignment::where('guest_id', $k3->id)->delete();
    svSeat($a, svGuest($event, 'Filler'));
    expect($p()['suggested_table_id'])->toBe($b->id);
    svSeat($b, svGuest($event, 'Filler 2'));
    expect($p()['suggested_table_id'])->toBe($a->id);
    svSeat($a, svGuest($event, 'Filler 3'));
    expect($p()['suggested_table_id'])->toBe($b->id);
});

it('D2 rule 2: a VIP table only for a party with a VIP guest or a padrino', function () {
    [$event, $u, $api] = svEvent();
    $vip = svTable($event, 'Honor', 10, ['type' => 'vip']);
    $general = svTable($event, 'General', 6);
    svSeat($general, svGuest($event, 'F1'));
    svSeat($general, svGuest($event, 'F2'));
    $plain = svGuest($event, 'Plain');
    $star = svGuest($event, 'Star', ['is_vip' => true]);
    $sponsor = svGuest($event, 'Sponsor');
    DB::table('padrinos')->insert(['event_id' => $event->id, 'guest_id' => $sponsor->id, 'name' => 'Sponsor', 'created_at' => now(), 'updated_at' => now()]);
    $starsKid = svCompanion($star, 'Kid of the star', ['is_vip' => false]);

    $board = svBoard($this, $u['owner'], $api);

    // Honor has the most free seats (10 vs 4), yet the plain party is never sent there.
    expect(svParty($board, $plain->id))->toMatchArray(['suggested_table_id' => $general->id, 'suggestion_reason' => 'most_free'])
        ->and(svParty($board, $star->id))->toMatchArray(['suggested_table_id' => $vip->id, 'suggestion_reason' => 'vip_table', 'size' => 2])
        ->and(svParty($board, $sponsor->id))->toMatchArray(['suggested_table_id' => $vip->id, 'suggestion_reason' => 'vip_table']);
    expect($starsKid->id)->toBeInt();
});

it('D2 rule 3 and none_fits: only the tables where the whole party fits', function () {
    [$event, $u, $api] = svEvent();
    $vip = svTable($event, 'Honor', 10, ['type' => 'vip']);
    $small = svTable($event, 'Small', 2);
    $main = svGuest($event, 'Main');
    $kids = [svCompanion($main, 'K1'), svCompanion($main, 'K2'), svCompanion($main, 'K3')];

    // Four people: Small is too small and the only table left is the VIP one, which a plain party never gets.
    $board = svBoard($this, $u['owner'], $api);
    expect(svParty($board, $main->id))->toMatchArray(['suggested_table_id' => null, 'suggestion_reason' => 'none_fits', 'size' => 4]);

    $lone = svGuest($event, 'Lone');
    expect(svParty(svBoard($this, $u['owner'], $api), $lone->id))->toMatchArray(['suggested_table_id' => $small->id, 'suggestion_reason' => 'most_free'])
        ->and($vip->id)->toBeInt()->and($kids)->toHaveCount(3);
});

it('lists a partly seated party with its hints, by code', function () {
    [$event, $u, $api] = svEvent();
    $full = svTable($event, 'Full', 2);
    $other = svTable($event, 'Other', 4);
    $main = svGuest($event, 'Main', ['rsvp_status' => 'pending']);
    $seatedKid = svCompanion($main, 'Seated kid');
    $away = svGuest($event, 'Away', ['rsvp_status' => 'not-attending']);
    svSeat($full, $seatedKid);
    svSeat($full, $away);

    $party = svParty(svBoard($this, $u['owner'], $api), $main->id);

    expect($party['members'])->toHaveCount(1)->and($party['seated_members'])->toBe([['guest_id' => $seatedKid->id, 'table_id' => $full->id]])
        ->and($party['rsvp_summary'])->toBe(['attending' => 0, 'pending' => 1])
        ->and($party['hints'])->toBe([
            ['code' => 'party_member_seated_table_full', 'guest_id' => $seatedKid->id, 'table_id' => $full->id],
            ['code' => 'free_by_removing_not_attending', 'guest_id' => $away->id, 'table_id' => $full->id],
        ])->and($party['suggested_table_id'])->toBe($other->id);
});

it('an away guest alone is not a party to seat', function () {
    [$event, $u, $api] = svEvent();
    svTable($event, 'A', 4);
    $main = svGuest($event, 'Main');
    svCompanion($main, 'Away kid', ['rsvp_status' => 'not-attending']);

    $party = svParty(svBoard($this, $u['owner'], $api), $main->id);

    expect($party['size'])->toBe(1)->and($party['members'])->toHaveCount(2)->and(collect(svBoard($this, $u['owner'], $api)['not_attending'])->pluck('seated')->all())->toBe([false]);
});

// ---------------------------------------------------------------- version

it('the version is stable on reads and changes with any change that matters', function () {
    [$event, $u, $api] = svEvent();
    $table = svTable($event, 'A', 4);
    $guest = svGuest($event, 'Guest');
    $second = svGuest($event, 'Second');
    $version = fn () => svBoard($this, $u['owner'], $api)['version'];

    $v0 = $version();
    expect($version())->toBe($v0)->and($v0)->toMatch('/^[0-9a-f]{16}$/');

    svSeat($table, $guest);
    $v1 = $version();
    $table->update(['name' => 'Renamed']);
    $v2 = $version();
    $second->update(['rsvp_status' => 'not-attending']);
    $v3 = $version();
    $table->update(['shape' => 'imperial']);
    $v4 = $version();
    $table->update(['position' => ['x' => 1, 'y' => 2]]);
    $v5 = $version();
    $guest->delete();
    $v6 = $version();

    expect(array_unique([$v0, $v1, $v2, $v3, $v4, $v5, $v6]))->toHaveCount(7);
});

// ---------------------------------------------------------------- GET seating

it('GET seating: owner and editor can edit, a viewer cannot, a stranger gets 404', function () {
    [$event, $u, $api] = svEvent();
    svTable($event);

    foreach (['owner' => true, 'editor' => true, 'viewer' => false] as $role => $can) {
        $this->actingAs($u[$role])->getJson("$api/seating")->assertOk()->assertJsonPath('meta.can_edit', $can)->assertJsonPath('success', true);
    }
    $this->actingAs($u['stranger'])->getJson("$api/seating")->assertNotFound();
});

it('GET seating answers 304 to a matching ETag, with a different tag for a read-only user', function () {
    [$event, $u, $api] = svEvent();
    svTable($event);

    $first = $this->actingAs($u['owner'])->getJson("$api/seating")->assertOk();
    $etag = $first->headers->get('ETag');
    $version = $first->json('data.version');

    expect($etag)->toBe('"' . $version . '"');
    $this->actingAs($u['owner'])->getJson("$api/seating", ['If-None-Match' => $etag])->assertStatus(304);
    $viewer = $this->actingAs($u['viewer'])->getJson("$api/seating", ['If-None-Match' => $etag])->assertOk();
    expect($viewer->headers->get('ETag'))->toBe('"' . $version . '-ro"');
    $this->actingAs($u['viewer'])->getJson("$api/seating", ['If-None-Match' => $viewer->headers->get('ETag')])->assertStatus(304);

    svGuest($event, 'New');
    $this->actingAs($u['owner'])->getJson("$api/seating", ['If-None-Match' => $etag])->assertOk();
});

it('GET seating is locked on a plan without the module', function () {
    [$event, $u, $api] = svEvent('basic');

    $this->actingAs($u['owner'])->getJson("$api/seating")->assertForbidden()->assertJsonPath('code', 'module_locked')->assertJsonPath('module', 'seating');
    $this->actingAs($u['owner'])->postJson("$api/seating/assign", [])->assertForbidden()->assertJsonPath('code', 'module_locked');
});

it('GET seating is one cheap read', function () {
    [$event, $u, $api] = svEvent();
    $table = svTable($event, 'A', 30);
    foreach (range(1, 40) as $i) {
        $g = svGuest($event, "Guest $i");
        $i <= 25 && svSeat($table, $g);
    }
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    $this->actingAs($u['owner'])->getJson("$api/seating")->assertOk();

    // Authentication, event access, permissions and module checks come on top of the five board queries.
    expect($queries)->toBeLessThan(40);
});
