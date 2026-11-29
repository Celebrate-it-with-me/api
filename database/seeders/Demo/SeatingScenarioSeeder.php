<?php

namespace Database\Seeders\Demo;

use App\Models\Events;
use App\Models\Guest;
use App\Models\Seating\Table;
use App\Models\Seating\TableAssignment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The seating scenario of the Mesas 1.5 spec on top of the demo event "Los XV de Valentina": 4 tables, 32 people seated,
 * 7 parties split across tables, an away guest sitting at a full table, 5 people left to seat. It is NOT part of
 * DatabaseSeeder (the base demo seats its own way); run it by hand, local or testing only:
 *
 *   php artisan db:seed --class="Database\Seeders\Demo\SeatingScenarioSeeder"
 *
 * Idempotent: in one transaction it deletes the tables and assignments of that event and recreates them. Guests and other
 * events are never touched. It uses the configured connection, never an environment override of the database name.
 */
class SeatingScenarioSeeder extends Seeder
{
    public const SLUG = 'xv-de-valentina';

    /** name => [type, capacity, priority] */
    public const TABLES = [
        'Mesa de Honor' => ['vip', 10, 1],
        'Familia Fernández' => ['family', 12, 2],
        'Amigos de Valentina' => ['friends', 12, 3],
        'Mesa general' => ['general', 14, 4],
    ];

    /** table => guests in seat order (seat 1..n) */
    public const SEATS = [
        'Mesa de Honor' => ['Rosa Fernández', 'Héctor Fernández', 'Teresa Pérez'],
        'Familia Fernández' => ['Jorge Fernández', 'Mateo Fernández', 'Pablo Fernández', 'Emma Fernández', 'Iván Duarte', 'Diego Salazar', 'Tomás Ibarra', 'Esteban Roldán'],
        'Amigos de Valentina' => ['Sofía Rivas', 'Gabriel Ortega', 'Natalia Ortega', 'Daniela Soto', 'Isabel Cabrera', 'Rubén Cabrera', 'Patricia Herrera', 'Valeria Guerra', 'Óscar Delgado', 'Claudia Ibarra', 'Andrés Castillo', 'Camila Torres'],
        'Mesa general' => ['Elena Marrero', 'Ana María Pérez', 'Luis Alberto Gómez', 'Carolina Mesa', 'Lorena Duarte', 'Verónica Salazar', 'Alejandra Núñez', 'Sebastián Guerra', 'Natalia Fonseca'],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->abort('This scenario only runs in the local or testing environment.');

            return;
        }

        $event = Events::query()->where('custom_url_slug', self::SLUG)->first();
        if (! $event) {
            $this->abort('The demo event "' . self::SLUG . '" does not exist: run DemoEventSeeder first.');

            return;
        }

        $owner = User::query()->where('email', 'marisol@cwm.test')->value('id');
        $guests = Guest::query()->where('event_id', $event->id)->pluck('id', 'name');

        DB::transaction(function () use ($event, $owner, $guests) {
            $old = Table::query()->where('event_id', $event->id)->pluck('id');
            TableAssignment::withoutGlobalScopes()->whereIn('table_id', $old)->delete();
            Table::query()->whereIn('id', $old)->delete();

            foreach (self::TABLES as $name => [$type, $capacity, $priority]) {
                $table = Table::create(['event_id' => $event->id, 'name' => $name, 'type' => $type, 'capacity' => $capacity, 'priority' => $priority, 'shape' => 'round']);
                foreach (self::SEATS[$name] as $i => $guest) {
                    TableAssignment::create([
                        'table_id' => $table->id,
                        'guest_id' => $guests[$guest] ?? throw new \RuntimeException("Guest not found in the demo event: $guest"),
                        'seat_number' => (string) ($i + 1),
                        'assigned_at' => now(),
                        'assigned_by' => $owner,
                    ]);
                }
            }
        });

        $this->command?->info('Seating scenario ready: 4 tables, 32 people seated, 7 split parties.');
    }

    private function abort(string $message): void
    {
        $this->command?->error($message);
    }
}
