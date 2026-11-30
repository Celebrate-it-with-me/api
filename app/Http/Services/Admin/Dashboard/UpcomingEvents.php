<?php

namespace App\Http\Services\Admin\Dashboard;

use App\Models\EventPurchase;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/** The events about to happen (GET admin/dashboard/upcoming): the next seven days, nearest first, with how ready each one is. */
class UpcomingEvents
{
    public const DAYS = 7;

    public const LIMIT = 8;

    /** A purchase that ended for these reasons is not a payment somebody is stuck on. */
    private const NOT_A_REAL_ATTEMPT = ['expired', 'superseded', 'cancelled'];

    public function build(bool $includeInternal, bool $withMoney): array
    {
        $scope = new DashboardScope($includeInternal);
        $now = DashboardScope::now();
        $to = $now->addDays(self::DAYS);

        $all = $scope->startingBetween($now->utc(), $to->utc());
        $page = (new EloquentCollection($all->take(self::LIMIT)->all()))->load('eventPlan:id,slug,name');
        $ids = $page->pluck('id')->all();

        $guests = DB::table('guests')->whereIn('event_id', $ids)->whereNull('deleted_at')
            ->selectRaw("event_id, COUNT(*) as total, COALESCE(SUM(CASE WHEN rsvp_status IN ('attending', 'not-attending') THEN 1 ELSE 0 END), 0) as answered")
            ->groupBy('event_id')->get()->keyBy('event_id');
        $stuck = $withMoney ? $this->paymentPending($ids) : [];

        return [
            'from' => $now->toIso8601String(),
            'to' => $to->toIso8601String(),
            'total' => $all->count(),
            'items' => $page->map(fn ($e) => [
                'id' => $e->id,
                'name' => $e->event_name,
                'startDate' => DashboardScope::startLocal($e)?->toIso8601String(),
                'timezone' => $e->timezone,
                'plan' => $e->eventPlan ? ['slug' => $e->eventPlan->slug, 'name' => $e->eventPlan->name] : null,
                'guests' => (int) ($guests[$e->id]->total ?? 0),
                'answered' => (int) ($guests[$e->id]->answered ?? 0),
                // Waiting on a payment wins over the other two; support never sees it.
                'status' => isset($stuck[$e->id]) ? 'payment_pending' : ($e->status === 'published' ? 'published' : 'draft'),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<int, true> events with no paid purchase whose latest real attempt is open or was refused. Attempts that
     *                          ended by being replaced, timing out or being given up are skipped, so they hide neither an earlier
     *                          real failure nor a paid purchase.
     */
    private function paymentPending(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $byEvent = EventPurchase::query()->whereIn('event_id', $eventIds)->orderBy('id')->get(['event_id', 'status', 'failure_code'])->groupBy('event_id');

        return $byEvent->filter(function ($purchases) {
            if ($purchases->contains('status', 'paid')) {
                return false;
            }
            $real = $purchases->reject(fn ($p) => $p->status === 'failed' && in_array($p->failure_code, self::NOT_A_REAL_ATTEMPT, true))->last();

            return $real && in_array($real->status, ['pending', 'failed'], true);
        })->map(fn () => true)->all();
    }
}
