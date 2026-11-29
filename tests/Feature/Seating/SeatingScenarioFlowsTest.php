<?php

use App\Http\Services\AppServices\Seating\SeatingBoard;
use App\Http\Services\Assistant\AssistantDetectors;
use App\Http\Services\Assistant\AssistantFactsLoader;
use App\Models\Events;
use App\Models\Guest;
use App\Models\Seating\Table;
use App\Models\Seating\TableAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Demo\DemoSeeder;
use Database\Seeders\Demo\SeatingScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DemoSeeder::class);
    $this->seed(SeatingScenarioSeeder::class);
    $this->event = Events::where('custom_url_slug', 'xv-de-valentina')->firstOrFail();
    $this->api = "/api/v1/app/event/{$this->event->id}";
    $this->owner = User::where('email', 'marisol@cwm.test')->firstOrFail();
    $this->guest = fn (string $name) => Guest::where('event_id', $this->event->id)->where('name', $name)->value('id');
    $this->table = fn (string $name) => Table::where('event_id', $this->event->id)->where('name', $name)->value('id');
});

it('the scenario seeder is idempotent and leaves the base demo guests alone', function () {
    $guests = Guest::where('event_id', $this->event->id)->count();

    $this->seed(SeatingScenarioSeeder::class);

    expect(Table::where('event_id', $this->event->id)->count())->toBe(4)->and(TableAssignment::count())->toBe(32)->and(Guest::where('event_id', $this->event->id)->count())->toBe($guests);
});

it('the scenario seeder refuses to run outside local and testing, or without the demo event', function () {
    $this->app['env'] = 'production';
    (new SeatingScenarioSeeder)->run();
    expect(TableAssignment::count())->toBe(32);

    $this->app['env'] = 'testing';
    TableAssignment::query()->delete();
    $this->event->update(['custom_url_slug' => 'other-slug']);
    (new SeatingScenarioSeeder)->run();
    expect(TableAssignment::count())->toBe(0);
});

it('seating Ricardo and Marta at the general table is one operation (mock post-assign-party-ok)', function () {
    $board = $this->actingAs($this->owner)->getJson("{$this->api}/seating")->json('data');
    $ricardo = ($this->guest)('Ricardo Peña');

    $r = $this->actingAs($this->owner)->postJson("{$this->api}/seating/assign", ['party_id' => $ricardo, 'table_id' => ($this->table)('Mesa general'), 'version' => $board['version']])->assertOk();

    expect($r->json('meta.seated_guest_ids'))->toBe([$ricardo, ($this->guest)('Marta Peña')])
        ->and($r->json('data.summary'))->toMatchArray(['seated' => 34, 'unseated' => 3, 'free_seats' => 14]);
});

it('two people cannot take a table that has one free seat (spec 4)', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/seating/assign", ['party_id' => ($this->guest)('Ricardo Peña'), 'table_id' => ($this->table)('Amigos de Valentina')])
        ->assertStatus(409)->assertJsonPath('code', 'capacity_exceeded');
    expect(TableAssignment::count())->toBe(32);
});

it('reuniting Hector moves Elena and Mateo to the honor table and the split parties drop from 7 to 6', function () {
    $version = $this->actingAs($this->owner)->getJson("{$this->api}/seating")->json('data.version');
    $hector = ($this->guest)('Héctor Fernández');

    $r = $this->actingAs($this->owner)->postJson("{$this->api}/seating/reunite", ['party_id' => $hector, 'version' => $version])->assertOk();

    expect($r->json('meta'))->toMatchArray(['table_id' => ($this->table)('Mesa de Honor'), 'moved_guest_ids' => [($this->guest)('Elena Marrero'), ($this->guest)('Mateo Fernández')]])
        ->and($r->json('data.warnings_summary.party_split'))->toBe(6);
});

it('removing Andres from the full friends table frees the seat Miguel Angel needs', function () {
    $board = $this->actingAs($this->owner)->getJson("{$this->api}/seating")->json('data');
    $miguel = collect($board['unseated_parties'])->firstWhere('party_id', ($this->guest)('Miguel Ángel Torres'));
    // Rule 3 sends him to the general table (the honor table is for VIP parties); the hints explain the full table.
    expect($miguel['suggested_table_id'])->toBe(($this->table)('Mesa general'))->and(collect($miguel['hints'])->pluck('code')->all())->toBe(['party_member_seated_table_full', 'free_by_removing_not_attending']);

    $r = $this->actingAs($this->owner)->postJson("{$this->api}/seating/unassign", ['guest_ids' => [($this->guest)('Andrés Castillo')], 'version' => $board['version']])->assertOk();
    $miguel = collect($r->json('data.unseated_parties'))->firstWhere('party_id', ($this->guest)('Miguel Ángel Torres'));

    expect($miguel)->toMatchArray(['suggested_table_id' => ($this->table)('Amigos de Valentina'), 'suggestion_reason' => 'party_already_there', 'hints' => []])
        ->and($r->json('data.summary'))->toMatchArray(['seated' => 31, 'seated_not_attending' => 0, 'not_attending' => 3]);
});

it('the assistant counts seated people like the board does, and the seating step waits for the last person', function () {
    $facts = app(AssistantFactsLoader::class)->load($this->event, CarbonImmutable::now());
    $counts = SeatingBoard::counts($this->event);
    $detect = fn ($f) => (new AssistantDetectors)->evaluate('seating', $f);

    expect([$facts->seatedGuests, $facts->unseatedGuests, $facts->totalGuests])->toBe([$counts['seated'], $counts['unseated'], $counts['total_people']])->toBe([32, 5, 39])
        ->and($detect($facts))->toBeFalse();

    // Everybody who attends or may attend has a table, and an away guest is still seated: done.
    $this->actingAs($this->owner)->postJson("{$this->api}/seating/assign", ['table_id' => ($this->table)('Mesa general'), 'guest_ids' => [($this->guest)('Fernando Vidal'), ($this->guest)('Miguel Ángel Torres'), ($this->guest)('Mariana Lozano')]])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/seating/assign", ['table_id' => ($this->table)('Mesa de Honor'), 'party_id' => ($this->guest)('Ricardo Peña')])->assertOk();
    $facts = app(AssistantFactsLoader::class)->load($this->event->fresh(), CarbonImmutable::now());

    expect($facts->unseatedGuests)->toBe(0)->and($facts->seatedGuests)->toBe(37)->and($detect($facts))->toBeTrue();
});

it('the seating step of the assistant reports "32 of 39 seated, 5 to go" with its params, in both languages', function () {
    $url = "{$this->api}/assistant";
    $find = fn (array $plan) => collect($plan['phases'])->flatMap(fn ($p) => $p['tasks'])->firstWhere('key', 'seating_chart');

    $es = $find($this->actingAs($this->owner)->getJson("$url/plan?lang=es")->assertOk()->json('data'));
    $en = $find($this->actingAs($this->owner)->getJson("$url/plan?lang=en")->json('data'));

    expect($es['reasonParams'])->toMatchArray(['seated' => 32, 'unseated' => 5, 'total' => 39])
        ->and($es['reason'])->toContain('32 de 39 personas sentadas; faltan 5 por sentar.')->and($es['state'])->not->toBe('done')
        ->and($en['reason'])->toContain('32 of 39 people seated; 5 still to seat.');

    $next = $this->actingAs($this->owner)->getJson("$url/next")->json('data.steps');
    foreach (collect($next)->where('key', 'seating_chart') as $step) {
        expect($step['reasonParams'])->toMatchArray(['seated' => 32, 'unseated' => 5, 'total' => 39]);
    }
});

it('the seating step says "falta 1" with one person left, and handles zero seated', function () {
    $task = fn (int $seated, int $unseated) => collect($this->actingAs($this->owner)->getJson("{$this->api}/assistant/plan?lang=es")->json('data.phases'))->flatMap(fn ($p) => $p['tasks'])->firstWhere('key', 'seating_chart');

    TableAssignment::query()->delete();
    $zero = $task(0, 0);
    expect($zero['reasonParams'])->toMatchArray(['seated' => 0, 'unseated' => 36, 'total' => 39]);

    $tables = Table::where('event_id', $this->event->id)->pluck('id', 'name');
    $people = Guest::where('event_id', $this->event->id)->where('rsvp_status', '!=', 'not-attending')->pluck('id')->all();
    foreach (array_slice($people, 0, 35) as $i => $id) {
        TableAssignment::create(['table_id' => $tables['Mesa general'], 'guest_id' => $id, 'seat_number' => (string) ($i + 1), 'assigned_by' => $this->owner->id]);
    }
    Table::where('id', $tables['Mesa general'])->update(['capacity' => 40]);
    expect($task(35, 1)['reason'])->toContain('falta 1 por sentar');
});
