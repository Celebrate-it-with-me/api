<?php

namespace App\Http\Services\AppServices\Seating;

use App\Exceptions\SeatingBoardException;
use App\Models\Events;
use App\Models\Guest;
use App\Models\Seating\Table;
use App\Models\Seating\TableAssignment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The all-or-nothing changes of the Seating 1.5 board: assign a party or a list, reunite a party, move several people,
 * take people off their tables. Every one runs in a transaction that locks all the event's tables (lowest id first) and
 * then its guests, the same order the rest of the module uses, so nothing deadlocks and a seat is never taken twice. A
 * `version` the client sends is compared once the locks are held; a mismatch answers with the current board.
 *
 * Each method returns the board as it is after the change plus the `meta` facts of the call.
 */
class SeatingMutations
{
    public function __construct(private SeatingBoard $board) {}

    /**
     * Seats a whole party (`$partyId`: those without a table and not away; the others are reported) or an explicit
     * list (`$guestIds`: everybody or the call fails).
     *
     * @param  list<int>|null  $guestIds
     * @return array{board: array, meta: array<string, mixed>, table: array}
     */
    public function assign(Events $event, int $assignedBy, int $tableId, ?int $partyId, ?array $guestIds, ?string $version): array
    {
        return DB::transaction(function () use ($event, $assignedBy, $tableId, $partyId, $guestIds, $version) {
            $s = $this->locked($event, $version);
            $this->table($s, $tableId);

            $already = [];
            $skipped = [];
            if ($partyId !== null) {
                $party = $s->partyOf[$partyId] ?? throw new ModelNotFoundException;
                $toSeat = $s->toSeat($party);
                $already = array_values(array_filter($s->partyMembers[$party], fn (int $id) => $s->isSeated($id)));
                $skipped = array_values(array_filter($s->partyMembers[$party], fn (int $id) => ! $s->isSeated($id) && $s->isAway($id)));
                if ($toSeat === []) {
                    throw SeatingBoardException::conflict('nothing_to_seat', [], [], 422);
                }
            } else {
                $toSeat = array_values(array_unique($guestIds ?? []));
                foreach ($toSeat as $id) {
                    if (! isset($s->guests[$id])) {
                        throw new ModelNotFoundException;
                    }
                }
                $seated = array_values(array_filter($toSeat, fn (int $id) => $s->isSeated($id)));
                if ($seated !== []) {
                    throw SeatingBoardException::conflict('guest_already_seated', [], ['guest_ids' => $seated]);
                }
            }

            $this->requireRoom($s, $tableId, count($toSeat));
            $this->seat($s, $tableId, $toSeat, $assignedBy);

            return [
                'board' => $this->board->build($event),
                'table' => $s->tables[$tableId],
                'meta' => [
                    'seated_guest_ids' => $toSeat,
                    'already_seated_guest_ids' => $already,
                    'skipped_not_attending_guest_ids' => $skipped,
                    'not_attending_guest_ids' => array_values(array_filter($toSeat, fn (int $id) => $s->isAway($id))),
                ],
            ];
        });
    }

    /**
     * Brings the seated people of a party who are not away to one table. Without `$tableId` the server picks it (D2);
     * people who are away stay where they are. Nothing happens when the party is already together.
     *
     * @return array{board: array, meta: array<string, mixed>, table: ?array}
     */
    public function reunite(Events $event, int $assignedBy, int $partyId, ?int $tableId, string $version): array
    {
        return DB::transaction(function () use ($event, $assignedBy, $partyId, $tableId, $version) {
            $s = $this->locked($event, $version);
            $party = $s->partyOf[$partyId] ?? throw new ModelNotFoundException;
            $byTable = $s->seatedByTable($party);

            if ($tableId === null) {
                if (count($byTable) < 2) {
                    return $this->reuniteResult($event, $s, array_key_first($byTable), [], $party);
                }
                $tableId = $s->suggestReunite($party);
                if ($tableId === null) {
                    $best = collect($s->reuniteOptions($party))->sortBy([['free', 'desc'], ['table_id', 'asc']])->first();
                    throw SeatingBoardException::conflict('no_table_fits', [], ['needed' => $best['needed'], 'best_table_id' => $best['table_id'], 'best_free' => $best['free']]);
                }
            }
            $this->table($s, $tableId);

            $moving = [];
            foreach ($byTable as $from => $ids) {
                if ($from !== $tableId) {
                    array_push($moving, ...$ids);
                }
            }
            sort($moving);
            $this->requireRoom($s, $tableId, count($moving));
            $this->move($s, $tableId, $moving, $assignedBy);

            return $this->reuniteResult($event, $s, $tableId, $moving, $party);
        });
    }

    /**
     * Moves several people to one table, all or none. People already there are left alone.
     *
     * @param  list<int>  $guestIds
     * @return array{board: array, meta: array<string, mixed>, table: array}
     */
    public function moveMany(Events $event, int $assignedBy, array $guestIds, int $toTableId, ?string $version): array
    {
        return DB::transaction(function () use ($event, $assignedBy, $guestIds, $toTableId, $version) {
            $s = $this->locked($event, $version);
            $this->table($s, $toTableId);

            $guestIds = array_values(array_unique($guestIds));
            $unseated = array_values(array_filter($guestIds, fn (int $id) => ! $s->isSeated($id)));
            if ($unseated !== []) {
                throw SeatingBoardException::conflict('guest_not_seated', [], ['guest_ids' => $unseated], 422);
            }
            $moving = array_values(array_filter($guestIds, fn (int $id) => $s->seatOf[$id]['table_id'] !== $toTableId));
            if ($moving === []) {
                throw SeatingBoardException::conflict('same_table', [], [], 422);
            }

            $this->requireRoom($s, $toTableId, count($moving));
            $this->move($s, $toTableId, $moving, $assignedBy);

            return [
                'board' => $this->board->build($event),
                'table' => $s->tables[$toTableId],
                'meta' => [
                    'moved_guest_ids' => $moving,
                    'seated_guest_ids' => $moving,
                    'already_seated_guest_ids' => [],
                    'skipped_not_attending_guest_ids' => [],
                    'not_attending_guest_ids' => array_values(array_filter($moving, fn (int $id) => $s->isAway($id))),
                ],
            ];
        });
    }

    /**
     * Takes people off their tables: `$guestIds` (those who sit), one table, or every table of the event.
     *
     * @param  list<int>|null  $guestIds
     * @return array{board: array, meta: array<string, mixed>}
     */
    public function unassign(Events $event, ?array $guestIds, ?int $tableId, bool $all, ?string $version): array
    {
        return DB::transaction(function () use ($event, $guestIds, $tableId, $all, $version) {
            $s = $this->locked($event, $version);

            $query = TableAssignment::withoutGlobalScopes()->whereIn('table_id', array_keys($s->tables));
            if ($tableId !== null) {
                $this->table($s, $tableId);
                $query->where('table_id', $tableId);
            } elseif (! $all) {
                $query->whereIn('guest_id', $guestIds ?? []);
            }

            $rows = $query->get(['id', 'table_id', 'guest_id']);
            TableAssignment::withoutGlobalScopes()->whereIn('id', $rows->pluck('id'))->delete();
            foreach ($rows->pluck('table_id')->unique() as $id) {
                $this->renumber((int) $id);
            }

            return [
                'board' => $this->board->build($event),
                'meta' => ['removed_guest_ids' => $rows->pluck('guest_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all()],
            ];
        });
    }

    /**
     * Runs `$change` with every table and guest of the event locked, after checking `$version`. For the table CRUD:
     * the same lock and the same conflict, around a change that is not a seating move.
     *
     * @template T
     *
     * @param  callable(SeatingState): T  $change
     * @return array{0: T, 1: array} the result and the board after it
     */
    public function guarded(Events $event, ?string $version, callable $change): array
    {
        return DB::transaction(function () use ($event, $version, $change) {
            $result = $change($this->locked($event, $version));

            return [$result, $this->board->build($event)];
        });
    }

    /** Locks the event's tables (id order) and guests, loads the state and checks the version under the locks. */
    public function locked(Events $event, ?string $version): SeatingState
    {
        Table::query()->where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id']);
        Guest::query()->where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id']);

        $s = SeatingState::load($event);
        if ($version !== null && $version !== $this->board->versionOf($s)) {
            throw SeatingBoardException::conflict('version_conflict', [], ['current_version' => $this->board->versionOf($s)], 409, $this->board->fromState($s));
        }

        return $s;
    }

    private function table(SeatingState $s, int $tableId): void
    {
        if (! isset($s->tables[$tableId])) {
            throw new ModelNotFoundException;
        }
    }

    private function requireRoom(SeatingState $s, int $tableId, int $needed): void
    {
        $free = $s->free($tableId);
        if ($needed > $free) {
            throw SeatingBoardException::conflict('capacity_exceeded', ['table' => $s->tables[$tableId]['name'], 'free' => max($free, 0)], ['table_id' => $tableId, 'needed' => $needed, 'free' => max($free, 0)]);
        }
    }

    /** @param list<int> $guestIds */
    private function seat(SeatingState $s, int $tableId, array $guestIds, int $assignedBy): void
    {
        $next = $this->nextSeat($tableId);
        foreach ($guestIds as $id) {
            TableAssignment::create(['table_id' => $tableId, 'guest_id' => $id, 'seat_number' => (string) $next++, 'assigned_at' => now(), 'assigned_by' => $assignedBy]);
        }
    }

    /** @param list<int> $guestIds seated somewhere else */
    private function move(SeatingState $s, int $tableId, array $guestIds, int $assignedBy): void
    {
        $next = $this->nextSeat($tableId);
        $from = [];
        foreach ($guestIds as $id) {
            $from[$s->seatOf[$id]['table_id']] = true;
            TableAssignment::where('id', $s->seatOf[$id]['assignment_id'])->update([
                'table_id' => $tableId, 'seat_number' => (string) $next++, 'assigned_at' => now(), 'assigned_by' => $assignedBy,
            ]);
        }
        foreach (array_keys($from) as $id) {
            $this->renumber($id);
        }
    }

    private function nextSeat(int $tableId): int
    {
        return 1 + (int) TableAssignment::withoutGlobalScopes()->where('table_id', $tableId)->pluck('seat_number')
            ->map(fn ($seat) => preg_match('/(\d+)\s*$/', (string) $seat, $m) === 1 ? (int) $m[1] : 0)->max();
    }

    /** Seats of a table back to 1..n in their current order. */
    private function renumber(int $tableId): void
    {
        $rows = TableAssignment::withoutGlobalScopes()->where('table_id', $tableId)->get(['id', 'seat_number'])
            ->sortBy(fn ($a) => [preg_match('/(\d+)\s*$/', (string) $a->seat_number, $m) === 1 ? (int) $m[1] : PHP_INT_MAX, $a->id])->values();
        foreach ($rows as $i => $row) {
            if ($row->seat_number !== (string) ($i + 1)) {
                TableAssignment::withoutGlobalScopes()->where('id', $row->id)->update(['seat_number' => (string) ($i + 1)]);
            }
        }
    }

    /** @param list<int> $moved */
    private function reuniteResult(Events $event, SeatingState $s, ?int $tableId, array $moved, int $party): array
    {
        $ignored = [];
        foreach ($s->partyMembers[$party] as $id) {
            if ($s->isSeated($id) && $s->isAway($id) && $s->seatOf[$id]['table_id'] !== $tableId) {
                $ignored[] = $id;
            }
        }

        return [
            'board' => $this->board->build($event),
            'table' => $tableId !== null ? $s->tables[$tableId] : null,
            'meta' => ['table_id' => $tableId, 'moved_guest_ids' => $moved, 'ignored_not_attending_guest_ids' => $ignored],
        ];
    }
}
