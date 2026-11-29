<?php

use App\Models\Events;
use App\Models\Guest;
use App\Models\Seating\Table;
use App\Models\User;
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
});

/** Replaces ids by names so the golden file (written with other ids) can be compared with this database. */
function scnNormalize(array $board, array $names, array $tables): array
{
    $walk = function ($value, ?string $key = null) use (&$walk, $names, $tables) {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $walk($v, is_string($k) ? $k : $key);
            }

            return $out;
        }
        if (is_int($value)) {
            if (in_array($key, ['guest_ids', 'guest_id', 'party_id', 'party_ids', 'companion_of'], true)) {
                return $names[$value] ?? $value;
            }
            if (in_array($key, ['table_id', 'id', 'suggested_table_id'], true) && isset($tables[$value])) {
                return $tables[$value];
            }
        }

        return $value;
    };

    return $walk($board);
}

/** Key order is not part of the contract: sort the keys of objects, keep the order of lists. */
function scnSortKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    $value = array_map('scnSortKeys', $value);
    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

/** @return array{0: array<int, string>, 1: array<int, string>} guest id => name, table id => name, for the current database */
function scnNames(Events $event): array
{
    return [
        Guest::where('event_id', $event->id)->pluck('name', 'id')->all(),
        Table::where('event_id', $event->id)->pluck('name', 'id')->all(),
    ];
}

it('GET seating of the scenario matches the golden mock (ignoring version and ids)', function () {
    $owner = User::where('email', 'marisol@cwm.test')->firstOrFail();
    $mock = json_decode(file_get_contents(base_path('tests/Fixtures/seating-v15/get-seating.json')), true);
    // The mock was written with the ids of the development database: its names come from its own members.
    $mockNames = [];
    $mockTables = [];
    foreach ($mock['data']['tables'] as $t) {
        $mockTables[$t['id']] = $t['name'];
        foreach ($t['members'] as $m) {
            $mockNames[$m['guest_id']] = $m['name'];
        }
    }
    foreach ($mock['data']['unseated_parties'] as $p) {
        foreach ($p['members'] as $m) {
            $mockNames[$m['guest_id']] = $m['name'];
        }
    }
    foreach ($mock['data']['not_attending'] as $m) {
        $mockNames[$m['guest_id']] = $m['name'];
    }

    $response = $this->actingAs($owner)->getJson("{$this->api}/seating")->assertOk();
    [$names, $tables] = scnNames($this->event);

    $strip = function (array $body) {
        unset($body['data']['version']);
        foreach ($body['data']['tables'] as &$table) {
            unset($table['id']);
        }

        return $body;
    };
    // Members of a table are listed by seat, the other lists by id: ids differ between databases, so compare as sets of names where ids decide the order.
    // Menu ids are database ids: the mock and this database number them differently.
    $menus = function (array $body) {
        array_walk_recursive($body, function (&$value, $key) {
            if ($key === 'menu_id') {
                $value = $value === null ? null : 'menu';
            }
        });

        return $body;
    };
    $canon = fn (array $body, array $n, array $t) => scnSortKeys($strip($menus(scnNormalize($body, $n, $t))));

    $expected = $canon($mock, $mockNames, $mockTables);
    $actual = $canon($response->json(), $names, $tables);

    expect($actual['meta'])->toBe($expected['meta']);
    foreach (['summary', 'warnings_summary', 'tables'] as $key) {
        expect($actual['data'][$key])->toEqual($expected['data'][$key]);
    }
    foreach (['unseated_parties', 'not_attending', 'split_parties'] as $key) {
        $sort = fn (array $rows) => collect($rows)->sortBy(fn ($r) => json_encode($r['party_id'] ?? $r['guest_id']))->values()->all();
        expect($sort($actual['data'][$key]))->toEqual($sort($expected['data'][$key]));
    }
    expect($actual['data']['summary']['seated'] + $actual['data']['summary']['unseated'] + $actual['data']['summary']['not_attending'])->toBe($actual['data']['summary']['total_people']);
});
