<?php

namespace App\Http\Services\AppServices\Seating;

use App\Models\Events;
use App\Models\Guest;

/**
 * The seating board of an event (Seating 1.5, docs/plans/seating-v15-contract.md): one read-only calculation that the
 * screen, the assistant, the catering export and the mutations all share, so a number or a warning is never computed
 * twice in two ways. Warnings, suggestions and hints travel as codes with parameters, never as text.
 */
class SeatingBoard
{
    public function build(Events $event, ?SeatingState $state = null): array
    {
        return $this->fromState($state ?? SeatingState::load($event));
    }

    public function version(Events $event): string
    {
        return $this->versionOf(SeatingState::load($event));
    }

    /**
     * Version of the board: the first 16 hex of sha1 over the tables, the live assignments and the live guests (name,
     * RSVP and parent included), each kind in id order. Anything that changes the board changes it, even an RSVP.
     */
    public function versionOf(SeatingState $s): string
    {
        $lines = [];
        foreach ($s->tables as $t) {
            $lines[] = implode('|', ['T', $t['id'], $t['name'], $t['capacity'], $t['type'], $t['shape'], $t['position'] === null ? 'null' : json_encode($t['position'])]);
        }
        foreach ($s->assignments as $a) {
            if (isset($s->guests[$a['guest_id']])) {
                $lines[] = implode('|', ['A', $a['table_id'], $a['guest_id'], $a['raw_seat']]);
            }
        }
        foreach ($s->guests as $g) {
            $lines[] = implode('|', ['G', $g['id'], $g['parent_id'] ?? '', $g['rsvp'], $g['name']]);
        }

        return substr(sha1(implode("\n", $lines)), 0, 16);
    }

    /**
     * The headline numbers only (no board): what the assistant reads, so Dashboard and Tables never disagree.
     *
     * @return array{total_people: int, seated: int, seated_confirmed: int, seated_pending: int, seated_not_attending: int, unseated: int, not_attending: int}
     */
    public static function counts(Events $event): array
    {
        $rows = Guest::query()->where('event_id', $event->id)
            ->selectRaw('guests.rsvp_status as rsvp, exists (select 1 from table_assignments ta where ta.guest_id = guests.id) as seated, count(*) as n')
            ->groupBy('rsvp', 'seated')->get();

        $c = ['total_people' => 0, 'seated' => 0, 'seated_confirmed' => 0, 'seated_pending' => 0, 'seated_not_attending' => 0, 'unseated' => 0, 'not_attending' => 0];
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $c['total_people'] += $n;
            if ($row->seated) {
                $c['seated'] += $n;
                $c[match ($row->rsvp) {
                    'attending' => 'seated_confirmed',
                    SeatingState::AWAY => 'seated_not_attending',
                    default => 'seated_pending',
                }] += $n;
            } elseif ($row->rsvp === SeatingState::AWAY) {
                $c['not_attending'] += $n;
            } else {
                $c['unseated'] += $n;
            }
        }

        return $c;
    }

    /** @return array<string, mixed> */
    public function fromState(SeatingState $s): array
    {
        $split = $s->splitPartyIds();
        $splitSet = array_fill_keys($split, true);

        // For every person of a split party: the other tables where the party sits.
        $splitInfo = [];
        foreach ($split as $party) {
            $byTable = $s->seatedByTable($party);
            foreach ($byTable as $tableId => $ids) {
                foreach ($ids as $id) {
                    $others = [];
                    foreach ($byTable as $otherId => $otherIds) {
                        if ($otherId !== $tableId) {
                            $others[] = ['table_id' => $otherId, 'name' => $s->tables[$otherId]['name'], 'guest_ids' => $otherIds];
                        }
                    }
                    $splitInfo[$id] = ['other_tables' => $others];
                }
            }
        }

        $tables = [];
        $overCapacity = 0;
        $capacityTotal = 0;
        foreach ($this->orderedTables($s) as $t) {
            $capacityTotal += $t['capacity'];
            $ids = $s->tableMembers[$t['id']];
            $members = array_map(fn (int $id) => $this->member($s, $id) + [
                'party_split' => $splitInfo[$id] ?? null,
                'not_attending_seated' => $s->isAway($id),
            ], $ids);

            $warnings = [];
            $splitIds = array_values(array_filter($ids, fn (int $id) => isset($splitInfo[$id])));
            sort($splitIds);
            if ($splitIds !== []) {
                $parties = array_values(array_unique(array_map(fn (int $id) => $s->partyOf[$id], $splitIds)));
                sort($parties);
                $warnings[] = ['type' => 'party_split', 'guest_ids' => $splitIds, 'params' => ['party_ids' => $parties]];
            }
            $away = array_values(array_filter($ids, fn (int $id) => $s->isAway($id)));
            sort($away);
            if ($away !== []) {
                $warnings[] = ['type' => 'not_attending', 'guest_ids' => $away, 'params' => ['free_if_removed' => count($away)]];
            }
            if (count($ids) > $t['capacity']) {
                $overCapacity++;
                $warnings[] = ['type' => 'over_capacity', 'guest_ids' => [], 'params' => ['over' => count($ids) - $t['capacity']]];
            }

            $tables[] = [
                'id' => $t['id'], 'name' => $t['name'], 'type' => $t['type'], 'shape' => $t['shape'], 'position' => $t['position'],
                'priority' => $t['priority'], 'capacity' => $t['capacity'], 'occupied' => count($ids), 'free' => $t['capacity'] - count($ids),
                'members' => $members, 'warnings' => $warnings,
            ];
        }

        $counts = self::countsOf($s);
        $splitPeople = 0;
        $splitParties = [];
        foreach ($split as $party) {
            $byTable = $s->seatedByTable($party);
            $guestIds = array_merge(...array_values($byTable));
            sort($guestIds);
            $splitPeople += count($guestIds);
            [$suggested] = [$s->suggestReunite($party)];
            $splitParties[] = [
                'party_id' => $party, 'label' => $s->label($party), 'guest_ids' => $guestIds,
                'tables' => array_map(fn (int $tableId) => ['table_id' => $tableId, 'guest_ids' => $byTable[$tableId]], array_keys($byTable)),
                'reunite_options' => $s->reuniteOptions($party),
                'suggested_table_id' => $suggested, 'suggestion_reason' => $suggested !== null ? 'party_already_there' : 'none_fits',
            ];
        }

        return [
            'version' => $this->versionOf($s),
            'summary' => $counts + [
                'invitations' => count($s->partyMembers), 'capacity_total' => $capacityTotal,
                'free_seats' => $capacityTotal - $counts['seated'], 'tables' => count($s->tables),
            ],
            'warnings_summary' => [
                'party_split' => count($split), 'party_split_people' => $splitPeople,
                'not_attending_seated' => $counts['seated_not_attending'], 'over_capacity' => $overCapacity,
            ],
            'tables' => $tables,
            'unseated_parties' => $this->unseatedParties($s),
            'not_attending' => $this->notAttending($s),
            'split_parties' => $splitParties,
        ];
    }

    /** @return array<string, int> */
    private static function countsOf(SeatingState $s): array
    {
        $c = ['total_people' => count($s->guests), 'seated' => 0, 'seated_confirmed' => 0, 'seated_pending' => 0, 'seated_not_attending' => 0, 'unseated' => 0, 'not_attending' => 0];
        foreach ($s->guests as $id => $g) {
            if ($s->isSeated($id)) {
                $c['seated']++;
                $c[match ($g['rsvp']) {
                    'attending' => 'seated_confirmed',
                    SeatingState::AWAY => 'seated_not_attending',
                    default => 'seated_pending',
                }]++;
            } elseif ($g['rsvp'] === SeatingState::AWAY) {
                $c['not_attending']++;
            } else {
                $c['unseated']++;
            }
        }

        return $c;
    }

    /** Priority (high first), then name, as the table list has always been. @return list<array> */
    private function orderedTables(SeatingState $s): array
    {
        $tables = array_values($s->tables);
        usort($tables, fn (array $a, array $b) => [$b['priority'], $a['name'], $a['id']] <=> [$a['priority'], $b['name'], $b['id']]);

        return $tables;
    }

    /** @return array<string, mixed> */
    private function member(SeatingState $s, int $id): array
    {
        $party = $s->partyOf[$id];

        return [
            'guest_id' => $id, 'name' => $s->guests[$id]['name'], 'party_id' => $party,
            'is_companion' => $party !== $id, 'companion_of' => $party !== $id ? $party : null,
            'rsvp' => $s->guests[$id]['rsvp'], 'menu_id' => $s->guests[$id]['menu_id'],
            'seat' => $s->seatOf[$id]['seat'] ?? null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function unseatedParties(SeatingState $s): array
    {
        $out = [];
        $parties = array_keys($s->partyMembers);
        sort($parties);
        foreach ($parties as $party) {
            $need = $s->toSeat($party);
            if ($need === []) {
                continue;
            }

            $members = [];
            $seated = [];
            $summary = ['attending' => 0, 'pending' => 0];
            foreach ($s->partyMembers[$party] as $id) {
                if ($s->isSeated($id)) {
                    $seated[] = ['guest_id' => $id, 'table_id' => $s->seatOf[$id]['table_id']];

                    continue;
                }
                $members[] = $this->member($s, $id);
                if (isset($summary[$s->guests[$id]['rsvp']])) {
                    $summary[$s->guests[$id]['rsvp']]++;
                }
            }

            [$suggested, $reason] = $s->suggest($party, count($need));
            $out[] = [
                'party_id' => $party, 'label' => $s->label($party), 'size' => count($need),
                'members' => $members, 'seated_members' => $seated, 'rsvp_summary' => $summary,
                'suggested_table_id' => $suggested, 'suggestion_reason' => $reason,
                'hints' => $this->hints($s, $seated, count($need)),
            ];
        }

        return $out;
    }

    /**
     * Hints for a party that still needs `$need` seats, by code: a member already sits at a full table
     * (`party_member_seated_table_full`), and somebody who is away there would free the seat (`free_by_removing_not_attending`).
     *
     * @param  list<array{guest_id: int, table_id: int}>  $seated
     * @return list<array<string, int|string>>
     */
    private function hints(SeatingState $s, array $seated, int $need): array
    {
        $hints = [];
        $tablesDone = [];
        foreach ($seated as $member) {
            $tableId = $member['table_id'];
            if ($s->isAway($member['guest_id']) || $s->free($tableId) > 0) {
                continue;
            }
            $hints[] = ['code' => 'party_member_seated_table_full', 'guest_id' => $member['guest_id'], 'table_id' => $tableId];
            if (isset($tablesDone[$tableId])) {
                continue;
            }
            $tablesDone[$tableId] = true;

            $away = array_values(array_filter($s->tableMembers[$tableId], fn (int $id) => $s->isAway($id)));
            sort($away);
            if ($away !== [] && $s->free($tableId) + count($away) >= $need) {
                foreach ($away as $id) {
                    $hints[] = ['code' => 'free_by_removing_not_attending', 'guest_id' => $id, 'table_id' => $tableId];
                }
            }
        }

        return $hints;
    }

    /** @return list<array<string, mixed>> */
    private function notAttending(SeatingState $s): array
    {
        $out = [];
        foreach ($s->guests as $id => $g) {
            if ($s->isAway($id)) {
                $out[] = [
                    'guest_id' => $id, 'name' => $g['name'], 'party_id' => $s->partyOf[$id],
                    'seated' => $s->isSeated($id), 'table_id' => $s->seatOf[$id]['table_id'] ?? null,
                ];
            }
        }

        return $out;
    }
}
