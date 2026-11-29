<?php

use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

function migrationFile(string $name): object
{
    return require base_path("database/migrations/$name.php");
}

it('shape defaults to round and position to null, in the table and for old rows', function () {
    [$event] = svEvent();
    $id = DB::table('tables')->insertGetId(['event_id' => $event->id, 'name' => 'Old', 'capacity' => 4, 'type' => 'general', 'priority' => 1, 'created_at' => now(), 'updated_at' => now()]);

    $row = DB::table('tables')->find($id);

    expect($row->shape)->toBe('round')->and($row->position)->toBeNull()->and(Schema::hasColumns('tables', ['shape', 'position']))->toBeTrue();
});

it('the shape and position migration reverses cleanly', function () {
    $migration = migrationFile('2027_08_01_000001_add_shape_and_position_to_tables');

    $migration->down();
    expect(Schema::hasColumn('tables', 'shape'))->toBeFalse()->and(Schema::hasColumn('tables', 'position'))->toBeFalse();
    $migration->up();
    expect(Schema::hasColumns('tables', ['shape', 'position']))->toBeTrue();
});

it('a guest can sit at one table only: the unique index exists and the migration removes duplicates first', function () {
    [$event] = svEvent();
    $table = svTable($event, 'A', 4);
    $guest = svGuest($event, 'G');
    svSeat($table, $guest);

    expect(fn () => DB::transaction(fn () => svSeat($table, $guest)))->toThrow(QueryException::class);

    // Rebuild the situation before the index existed, then run the migration again.
    $migration = migrationFile('2027_08_01_000002_unique_guest_on_table_assignments');
    $migration->down();
    expect(DB::selectOne("select count(*) as n from pg_indexes where indexname = 'table_assignments_guest_id_unique'")->n)->toBe(0);
    svSeat($table, $guest);
    svSeat($table, $guest);
    expect(DB::table('table_assignments')->count())->toBe(3);

    $migration->up();

    expect(DB::table('table_assignments')->count())->toBe(1)->and(DB::table('table_assignments')->value('seat_number'))->toBe('1')
        ->and(DB::selectOne("select count(*) as n from pg_indexes where indexname = 'table_assignments_guest_id_unique'")->n)->toBe(1);
});

it('the assistant text migration changes only a reason the admin did not edit', function () {
    $migration = migrationFile('2027_08_01_000003_update_seating_chart_assistant_text');
    $migration->down();
    $old = DB::table('assistant_tasks')->where('key', 'seating_chart')->first();
    expect($old->why_es)->toBe('Con los confirmados ya puedes acomodar a todos.')->and($old->why_en)->toBe('With confirmed guests you can seat everyone.');

    DB::table('assistant_tasks')->where('key', 'seating_chart')->update(['why_en' => 'Edited by the admin']);
    $migration->up();

    $new = DB::table('assistant_tasks')->where('key', 'seating_chart')->first();
    expect($new->why_es)->toBe('{seated} de {total} personas sentadas; faltan {unseated} por sentar.')->and($new->why_en)->toBe('Edited by the admin');
});
