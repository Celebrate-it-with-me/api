<?php

namespace App\Http\Services\AppServices\Seating;

use App\Models\Events;
use App\Models\Guest;
use App\Models\Seating\Table;
use App\Models\Seating\TableAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Everything the seating of one event is made of, read once (tables, live assignments, live guests, padrinos) and
 * indexed so the board, the version, the suggestions and the mutations all reason over the same snapshot. Plain
 * arrays on purpose: the numbers stay cheap for a few hundred guests and nothing here touches the database again.
 *
 * Vocabulary: a *party* is an invitation (the main guest plus the companions); its id is the id of the main guest.
 * "Away" means a guest who answered not-attending.
 */
final class SeatingState
{
    public const AWAY = 'not-attending';

    /** @var array<int, array{id: int, name: string, capacity: int, type: string, shape: string, position: ?array, priority: int}> keyed by id, in id order */
    public array $tables = [];

    /** @var list<array{id: int, table_id: int, guest_id: int, seat: ?int, raw_seat: string}> in assignment id order */
    public array $assignments = [];

    /** @var array<int, array{id: int, parent_id: ?int, name: string, rsvp: string, menu_id: ?int, is_vip: bool}> keyed by id, in id order */
    public array $guests = [];

    /** @var array<int, true> guest ids that are also padrinos */
    public array $padrinos = [];

    /** @var array<int, int> guest id => party id */
    public array $partyOf = [];

    /** @var array<int, list<int>> party id => guest ids (ascending) */
    public array $partyMembers = [];

    /** @var array<int, array{table_id: int, seat: ?int, assignment_id: int}> guest id => where they sit */
    public array $seatOf = [];

    /** @var array<int, list<int>> table id => guest ids in seat order */
    public array $tableMembers = [];

    public static function load(Events $event): self
    {
        $state = new self;

        foreach (Table::query()->where('event_id', $event->id)->orderBy('id')->get() as $table) {
            $state->tables[$table->id] = [
                'id' => $table->id,
                'name' => (string) $table->name,
                'capacity' => (int) $table->capacity,
                'type' => (string) $table->type,
                'shape' => (string) ($table->shape ?? 'round'),
                'position' => $table->position,
                'priority' => (int) $table->priority,
            ];
        }

        // The default scope of the model drops the assignments of deleted guests.
        foreach (TableAssignment::query()->whereIn('table_id', array_keys($state->tables))->orderBy('id')->get(['id', 'table_id', 'guest_id', 'seat_number']) as $row) {
            $state->assignments[] = [
                'id' => $row->id,
                'table_id' => (int) $row->table_id,
                'guest_id' => (int) $row->guest_id,
                'seat' => preg_match('/(\d+)\s*$/', (string) $row->seat_number, $m) === 1 ? (int) $m[1] : null,
                'raw_seat' => (string) $row->seat_number,
            ];
        }

        foreach (Guest::query()->where('event_id', $event->id)->orderBy('id')->get(['id', 'parent_id', 'name', 'rsvp_status', 'assigned_menu_id', 'is_vip']) as $guest) {
            $state->guests[$guest->id] = [
                'id' => $guest->id,
                'parent_id' => $guest->parent_id !== null ? (int) $guest->parent_id : null,
                'name' => (string) $guest->name,
                'rsvp' => (string) $guest->rsvp_status,
                'menu_id' => $guest->assigned_menu_id !== null ? (int) $guest->assigned_menu_id : null,
                'is_vip' => (bool) $guest->is_vip,
            ];
        }

        $state->padrinos = array_fill_keys(DB::table('padrinos')->where('event_id', $event->id)->whereNotNull('guest_id')->pluck('guest_id')->map(fn ($id) => (int) $id)->all(), true);

        return $state->index();
    }

    private function index(): self
    {
        foreach ($this->guests as $id => $guest) {
            $party = $this->rootOf($id);
            $this->partyOf[$id] = $party;
            $this->partyMembers[$party][] = $id;
        }

        foreach ($this->tables as $id => $_) {
            $this->tableMembers[$id] = [];
        }

        // An assignment whose guest is not a live guest of this event cannot be seen (the model scope removes them).
        $bySeat = [];
        foreach ($this->assignments as $row) {
            if (! isset($this->guests[$row['guest_id']])) {
                continue;
            }
            $this->seatOf[$row['guest_id']] = ['table_id' => $row['table_id'], 'seat' => $row['seat'], 'assignment_id' => $row['id']];
            $bySeat[$row['table_id']][] = $row;
        }
        foreach ($bySeat as $tableId => $rows) {
            usort($rows, fn (array $a, array $b) => [$a['seat'] ?? PHP_INT_MAX, $a['id']] <=> [$b['seat'] ?? PHP_INT_MAX, $b['id']]);
            $this->tableMembers[$tableId] = array_column($rows, 'guest_id');
        }

        return $this;
    }

    /** The main guest of the invitation. A companion whose main guest is gone becomes the head of her own party. */
    private function rootOf(int $id): int
    {
        $seen = [];
        while (($parent = $this->guests[$id]['parent_id']) !== null && isset($this->guests[$parent]) && ! isset($seen[$id])) {
            $seen[$id] = true;
            $id = $parent;
        }

        return $id;
    }

    public function isAway(int $guestId): bool
    {
        return $this->guests[$guestId]['rsvp'] === self::AWAY;
    }

    public function isSeated(int $guestId): bool
    {
        return isset($this->seatOf[$guestId]);
    }

    public function occupied(int $tableId): int
    {
        return count($this->tableMembers[$tableId] ?? []);
    }

    /** Free seats; negative when a table somehow holds more people than its capacity. */
    public function free(int $tableId): int
    {
        return $this->tables[$tableId]['capacity'] - $this->occupied($tableId);
    }

    /** A party counts as VIP when any of its people is marked VIP or is a padrino. */
    public function isVipParty(int $partyId): bool
    {
        foreach ($this->partyMembers[$partyId] ?? [] as $id) {
            if ($this->guests[$id]['is_vip'] || isset($this->padrinos[$id])) {
                return true;
            }
        }

        return false;
    }

    /** People of the party who would still need a seat: not away and without a table. @return list<int> */
    public function toSeat(int $partyId): array
    {
        return array_values(array_filter($this->partyMembers[$partyId] ?? [], fn (int $id) => ! $this->isSeated($id) && ! $this->isAway($id)));
    }

    /**
     * Seated people of the party who are not away, by table. Only these count for "the group is apart".
     *
     * @return array<int, list<int>> table id => guest ids (ascending), tables in id order
     */
    public function seatedByTable(int $partyId): array
    {
        $byTable = [];
        foreach ($this->partyMembers[$partyId] ?? [] as $id) {
            if ($this->isSeated($id) && ! $this->isAway($id)) {
                $byTable[$this->seatOf[$id]['table_id']][] = $id;
            }
        }
        ksort($byTable);

        return $byTable;
    }

    /** @return list<int> ids of the parties apart: people who are not away seated at two or more tables, ascending */
    public function splitPartyIds(): array
    {
        $ids = array_values(array_filter(array_keys($this->partyMembers), fn (int $party) => count($this->seatedByTable($party)) >= 2));
        sort($ids);

        return $ids;
    }

    /**
     * Where to seat the people of a party who still need `$need` seats together (decision D2):
     * 1. a table where the party already has someone and the rest fit; most people there, then most free, then lowest id;
     * 2. only for a VIP party: the `vip` table with most free seats;
     * 3. the table with most free seats where everybody fits (a `vip` table is never offered to a party that is not VIP).
     * "Free" is what is free now: nothing here reserves seats between parties.
     *
     * @return array{0: ?int, 1: string} [table id, reason]
     */
    public function suggest(int $partyId, int $need): array
    {
        $fits = fn (int $id) => $this->free($id) >= $need;
        $present = array_map('count', $this->seatedByTable($partyId));

        $already = array_filter(array_keys($present), $fits);
        if ($already !== []) {
            usort($already, fn (int $a, int $b) => [$present[$b], $this->free($b), $a] <=> [$present[$a], $this->free($a), $b]);

            return [$already[0], 'party_already_there'];
        }

        $vip = $this->isVipParty($partyId);
        if ($vip) {
            $best = $this->mostFree(array_filter(array_keys($this->tables), fn (int $id) => $fits($id) && $this->tables[$id]['type'] === 'vip'));
            if ($best !== null) {
                return [$best, 'vip_table'];
            }
        }

        $best = $this->mostFree(array_filter(array_keys($this->tables), fn (int $id) => $fits($id) && ($vip || $this->tables[$id]['type'] !== 'vip')));

        return $best !== null ? [$best, 'most_free'] : [null, 'none_fits'];
    }

    /** @param array<int, int> $ids */
    private function mostFree(array $ids): ?int
    {
        $ids = array_values($ids);
        usort($ids, fn (int $a, int $b) => [$this->free($b), $a] <=> [$this->free($a), $b]);

        return $ids[0] ?? null;
    }

    /**
     * Tables where a split party could be reunited (those where somebody already sits) with what each one needs.
     *
     * @return list<array{table_id: int, present: int, needed: int, free: int, fits: bool}> in table id order
     */
    public function reuniteOptions(int $partyId): array
    {
        $byTable = $this->seatedByTable($partyId);
        $total = array_sum(array_map('count', $byTable));
        $options = [];
        foreach ($byTable as $tableId => $ids) {
            $needed = $total - count($ids);
            $free = $this->free($tableId);
            $options[] = ['table_id' => $tableId, 'present' => count($ids), 'needed' => $needed, 'free' => $free, 'fits' => $free >= $needed];
        }

        return $options;
    }

    /** The reunite table the server picks: the option that fits with most people there, then most free, then lowest id. */
    public function suggestReunite(int $partyId): ?int
    {
        $fitting = array_values(array_filter($this->reuniteOptions($partyId), fn (array $o) => $o['fits']));
        usort($fitting, fn (array $a, array $b) => [$b['present'], $b['free'], $a['table_id']] <=> [$a['present'], $a['free'], $b['table_id']]);

        return $fitting[0]['table_id'] ?? null;
    }

    /** Label of a party: the name of its main guest. */
    public function label(int $partyId): string
    {
        return $this->guests[$partyId]['name'] ?? '';
    }
}
