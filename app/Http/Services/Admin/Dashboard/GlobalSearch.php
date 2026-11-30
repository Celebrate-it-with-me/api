<?php

namespace App\Http\Services\Admin\Dashboard;

use App\Http\Services\Admin\Events\EventDirectory;
use App\Http\Services\Admin\Revenue\RevenueDirectory;
use App\Http\Services\Admin\Users\AdminUserService;
use App\Models\Events;
use App\Models\User;

/**
 * The admin's search box (GET admin/search): a few matches of each kind, only of the kinds the person may open. The
 * listing services do the matching (they escape LIKE wildcards); `q` is never logged, it can be an email address.
 */
class GlobalSearch
{
    public const PER_GROUP = 5;

    public function __construct(private readonly AdminUserService $users, private readonly EventDirectory $events, private readonly RevenueDirectory $revenue) {}

    public function run(User $actor, string $q): array
    {
        $internal = array_flip(DashboardScope::allInternalUserIds());
        $out = [];

        if ($actor->can('admin.users.view')) {
            $out['users'] = collect($this->users->paginate(['search' => $q, 'internal' => true, 'perPage' => self::PER_GROUP, 'page' => 1])->items())
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'internal' => isset($internal[$u->id])])->values()->all();
        }
        if ($actor->can('admin.events.view')) {
            $rows = $this->events->list(['search' => $q, 'internal' => true, 'perPage' => self::PER_GROUP, 'page' => 1])['data'];
            // The directory labels the wall clock as UTC; say it in the event's own zone, like dashboard/upcoming does.
            $dates = Events::query()->whereIn('id', collect($rows)->pluck('id'))->get(['id', 'start_date', 'timezone'])->keyBy('id');
            $out['events'] = collect($rows)
                ->map(fn (array $e) => [
                    'id' => $e['id'], 'name' => $e['name'], 'owner' => $e['owner']['name'] ?? null,
                    'startDate' => isset($dates[$e['id']]) ? DashboardScope::startLocal($dates[$e['id']])?->toIso8601String() : null, 'status' => $e['status'],
                    'internal' => isset($e['owner']['id']) && isset($internal[$e['owner']['id']]),
                ])->values()->all();
        }
        if ($actor->can('admin.purchases.manage')) {
            $out['purchases'] = collect($this->revenue->list(['search' => $q, 'perPage' => self::PER_GROUP, 'page' => 1])['data'])
                ->map(fn (array $p) => [
                    'id' => $p['id'], 'eventId' => $p['event']['id'] ?? null, 'event' => $p['event']['name'] ?? null,
                    'buyer' => $p['buyer']['name'] ?? null, 'amountCents' => $p['amountCents'], 'currency' => $p['currency'], 'status' => $p['status'],
                    'internal' => isset($p['buyer']['id']) && isset($internal[$p['buyer']['id']]),
                ])->values()->all();
        }

        return $out;
    }
}
