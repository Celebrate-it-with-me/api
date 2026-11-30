<?php

namespace App\Http\Services\Admin;

use App\Http\Services\Admin\Dashboard\DashboardScope;
use App\Http\Services\AppServices\PlanFeatures;
use App\Models\Coupon;
use App\Models\EventPlan;
use App\Models\Guest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The numbers on the admin home (docs/plans/admin-brief.md, A11). One call, already calculated.
 * "Internal" accounts (staff and the @cwm.test demo ones) are left out unless asked for, so
 * our own tests do not look like customers.
 */
class DashboardMetrics
{
    private DashboardScope $scope;

    /** Blocks that failed in this build: block => 'block_failed'. */
    private array $errors = [];

    public function build(int $days = 30, bool $includeInternal = false, bool $withMoney = true): array
    {
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $this->scope = new DashboardScope($includeInternal);
        $this->errors = [];
        $now = DashboardScope::now();
        [$prevStart, $start, $end] = DashboardScope::windows($days, $now);

        $data = [
            'days' => $days,
            'includeInternal' => $includeInternal,
            'timezone' => DashboardScope::timezone(),
            'generatedAt' => $now->toIso8601String(),
            'kpis' => $this->guard('kpis', fn () => $this->kpis($prevStart, $start, $end)),
            'series' => $this->guard('series', fn () => $this->series($days, $now)),
            'funnel' => $this->guard('funnel', fn () => $this->funnel($start, $end)),
            'mix' => $this->guard('mix', fn () => $this->mix()),
            'upcomingWeeks' => $this->guard('upcomingWeeks', fn () => $this->upcomingWeeks($now)),
            'usage' => $this->guard('usage', fn () => $this->usage($now)),
            'attention' => $this->guard('attention', fn () => $this->attention($now, $withMoney)),
        ];
        $data['errors'] = (object) $this->errors;

        // Support does not see payments or amounts (owner's decision): the money numbers are left out, not zeroed.
        if (! $withMoney) {
            unset($data['kpis']['revenueCents'], $data['kpis']['refundedCents'], $data['series']['metrics']['revenueCents'], $data['series']['metrics']['refundedCents']);
        }

        return $data;
    }

    /**
     * One block must not take the others down: an exception is reported, the block travels as null and `errors` names it.
     * It runs in its own (nested) transaction so a SQL error cannot leave PostgreSQL's transaction aborted for the next block.
     */
    private function guard(string $block, callable $build): ?array
    {
        try {
            return DB::transaction($build);
        } catch (Throwable $e) {
            report($e);
            $this->errors[$block] = 'block_failed';

            return null;
        }
    }

    private function kpis(CarbonImmutable $prevStart, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $in = fn ($query, string $column, $a, $b) => $query->where($column, '>=', $a)->where($column, '<', $b);

        return [
            'signups' => $this->pair(fn ($a, $b) => $in($this->scope->users(), 'users.created_at', $a, $b)->count(), $prevStart, $start, $end),
            'eventsCreated' => $this->pair(fn ($a, $b) => $in($this->scope->events(), 'events.created_at', $a, $b)->count(), $prevStart, $start, $end),
            'published' => $this->pair(fn ($a, $b) => $in($this->scope->events(), 'events.published_at', $a, $b)->count(), $prevStart, $start, $end),
            // Gross, by the day the money came in, whatever happened to the purchase afterwards (refunds are their own line).
            'paid' => $this->pair(fn ($a, $b) => $in($this->scope->purchases(), 'event_purchases.paid_at', $a, $b)->count(), $prevStart, $start, $end),
            'revenueCents' => $this->pair(fn ($a, $b) => (int) $in($this->scope->purchases(), 'event_purchases.paid_at', $a, $b)->sum('amount_cents'), $prevStart, $start, $end),
            'refundedCents' => $this->pair(fn ($a, $b) => (int) $in($this->scope->purchases(), 'event_purchases.refunded_at', $a, $b)->sum('amount_cents'), $prevStart, $start, $end),
        ];
    }

    /** Value in the period and in the one before it, with the change. */
    private function pair(callable $count, CarbonImmutable $prevStart, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $current = $count($start, $end);
        $previous = $count($prevStart, $start);

        return ['value' => $current, 'previous' => $previous, 'change' => $current - $previous];
    }

    /**
     * One value per local day for each metric: the period (`current`) and the one before it (`previous`), same length,
     * so the chart can lay one over the other. Days with nothing are zeros, never gaps. The windows are the ones of the KPIs.
     */
    private function series(int $days, CarbonImmutable $now): array
    {
        [$prevStart, , $end] = DashboardScope::windows($days, $now);
        $zone = DashboardScope::timezone();
        $start = $now->startOfDay()->subDays($days - 1);
        $prevFirst = $start->subDays($days);

        $byDay = function ($query, string $column, ?string $sum = null) use ($prevStart, $end, $zone) {
            $day = DB::getDriverName() === 'pgsql' ? "DATE(($column AT TIME ZONE 'UTC') AT TIME ZONE ?)" : "DATE($column)";

            return $query->where($column, '>=', $prevStart)->where($column, '<', $end)
                ->selectRaw("$day as d, " . ($sum ? "COALESCE(SUM($sum), 0)" : 'COUNT(*)') . ' as v', DB::getDriverName() === 'pgsql' ? [$zone] : [])
                ->groupBy('d')->pluck('v', 'd');
        };

        $raw = [
            'signups' => $byDay($this->scope->users(), 'users.created_at'),
            'eventsCreated' => $byDay($this->scope->events(), 'events.created_at'),
            'published' => $byDay($this->scope->events(), 'events.published_at'),
            'paid' => $byDay($this->scope->purchases(), 'event_purchases.paid_at'),
            'revenueCents' => $byDay($this->scope->purchases(), 'event_purchases.paid_at', 'amount_cents'),
            'refundedCents' => $byDay($this->scope->purchases(), 'event_purchases.refunded_at', 'amount_cents'),
        ];

        $out = ['dates' => [], 'metrics' => []];
        for ($i = 0; $i < $days; $i++) {
            $out['dates'][] = $start->addDays($i)->toDateString();
        }
        foreach ($raw as $key => $values) {
            $pick = fn ($from) => collect(range(0, $days - 1))->map(fn ($i) => (int) ($values[$from->addDays($i)->toDateString()] ?? 0))->all();
            $out['metrics'][$key] = ['current' => $pick($start), 'previous' => $pick($prevFirst)];
        }

        return $out;
    }

    /** What the live events are made of: by type, plan and stage. "Published" is the state now: an unpublished event is a draft. */
    private function mix(): array
    {
        $count = fn ($query, string $column) => $query->selectRaw("$column as k, COUNT(*) as v")->groupBy('k')->orderByDesc('v')->pluck('v', 'k');

        $byType = DB::table('events')->join('event_types', 'event_types.id', '=', 'events.event_type_id')->whereNull('events.deleted_at')
            ->whereIn('events.id', $this->scope->events()->select('events.id'));
        $byPlan = DB::table('events')->join('event_plans', 'event_plans.id', '=', 'events.event_plan_id')->whereNull('events.deleted_at')
            ->whereIn('events.id', $this->scope->events()->select('events.id'));

        $stage = $this->scope->events()->selectRaw("CASE WHEN status = 'archived' THEN 'archived' WHEN status <> 'published' THEN 'draft' WHEN invitation_stage = 'save_the_date' THEN 'save_the_date' ELSE 'invitation' END as k, COUNT(*) as v")
            ->groupBy('k')->pluck('v', 'k');

        return [
            'type' => $count($byType, 'event_types.slug')->map(fn ($v, $k) => ['key' => $k, 'count' => (int) $v])->values()->all(),
            'plan' => $count($byPlan, 'event_plans.slug')->map(fn ($v, $k) => ['key' => $k, 'count' => (int) $v])->values()->all(),
            'stage' => collect(['draft', 'save_the_date', 'invitation', 'archived'])->map(fn ($k) => ['key' => $k, 'count' => (int) ($stage[$k] ?? 0)])->all(),
        ];
    }

    /**
     * Events per week for eight weeks, starting with the current one (Monday, admin zone) but not counting the days already
     * gone, split by published (now) and draft: the support workload ahead. `start_date` is a wall clock, so it is compared
     * with the weeks as wall clocks.
     */
    private function upcomingWeeks(CarbonImmutable $now): array
    {
        $first = $now->startOfWeek()->startOfDay();
        $today = $now->startOfDay();
        $fmt = fn (CarbonImmutable $d) => $d->format('Y-m-d H:i:s');
        $rows = $this->scope->events()->where('status', '!=', 'archived')
            ->where('start_date', '>=', $fmt($today))->where('start_date', '<', $fmt($first->addWeeks(8)))
            ->get(['start_date', 'status'])
            ->map(fn ($e) => ['at' => $e->start_date->format('Y-m-d H:i:s'), 'published' => $e->status === 'published']);

        return collect(range(0, 7))->map(function ($i) use ($first, $fmt, $rows) {
            $weekStart = $first->addWeeks($i);
            $inWeek = $rows->filter(fn ($e) => $e['at'] >= $fmt($weekStart) && $e['at'] < $fmt($weekStart->addWeek()));

            return [
                'weekStart' => $weekStart->toDateString(),
                'published' => $inWeek->where('published', true)->count(),
                'draft' => $inWeek->where('published', false)->count(),
            ];
        })->all();
    }

    /** Of the accounts that registered in the period, how many got to each step. */
    private function funnel(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $users = $this->scope->users()->where('users.created_at', '>=', $start)->where('users.created_at', '<', $end);
        $userIds = $users->pluck('users.id');
        $rows = DB::table('event_user_roles')
            ->join('roles', 'roles.id', '=', 'event_user_roles.role_id')
            ->join('events', 'events.id', '=', 'event_user_roles.event_id')
            ->where('roles.name', DashboardScope::OWNER_ROLE)
            ->whereNull('events.deleted_at')
            ->whereIn('event_user_roles.user_id', $userIds)
            ->select('event_user_roles.user_id', 'events.id as event_id', 'events.status')
            ->get();
        $eventIds = $rows->pluck('event_id');
        $withGuests = Guest::query()->whereIn('event_id', $eventIds)->distinct()->pluck('event_id')->flip();
        // Ever paid, even if refunded later.
        $paid = DB::table('event_purchases')->whereNotNull('paid_at')->whereIn('event_id', $eventIds)->distinct()->pluck('event_id')->flip();

        $count = fn ($filter) => $rows->filter($filter)->pluck('user_id')->unique()->count();

        return [
            ['key' => 'signups', 'count' => $userIds->count()],
            ['key' => 'event', 'count' => $count(fn () => true)],
            ['key' => 'guests', 'count' => $count(fn ($r) => $withGuests->has($r->event_id))],
            ['key' => 'published', 'count' => $count(fn ($r) => $r->status === 'published')],
            ['key' => 'paid', 'count' => $count(fn ($r) => $paid->has($r->event_id))],
        ];
    }

    private function usage(CarbonImmutable $now): array
    {
        $live = $this->scope->events()->where('status', '!=', 'archived');
        $guests = Guest::query()->whereIn('event_id', (clone $live)->select('events.id'))
            ->selectRaw("COUNT(*) as total, COALESCE(SUM(CASE WHEN rsvp_status = 'attending' THEN 1 ELSE 0 END), 0) as attending, "
                . "COALESCE(SUM(CASE WHEN rsvp_status IN ('attending', 'not-attending') THEN 1 ELSE 0 END), 0) as answered")
            ->first();
        $total = (int) $guests->total;
        $answered = (int) $guests->answered;
        $upcoming = (clone $live)->where('start_date', '>=', DashboardScope::wall($now))->where('start_date', '<=', DashboardScope::wall($now->addDays(30)));

        return [
            'guests' => $total,
            'attending' => (int) $guests->attending,
            'answered' => $answered,
            'answerRate' => $total > 0 ? round($answered / $total * 100) : 0,
            'upcoming' => (clone $upcoming)->count(),
            'upcomingDraft' => (clone $upcoming)->where('status', 'draft')->count(),
            'liveEvents' => (clone $live)->where('status', 'published')->count(),
        ];
    }

    /** Things somebody should look at today. Each has a total and up to five examples. Kept for the old screen; the new one uses GET pending. */
    private function attention(CarbonImmutable $now, bool $withMoney): array
    {
        $items = [];
        $push = function (string $type, $query, callable $example) use (&$items) {
            $count = (clone $query)->count();
            if ($count > 0) {
                $items[] = ['type' => $type, 'count' => $count, 'examples' => (clone $query)->limit(5)->get()->map($example)->values()->all()];
            }
        };
        $event = fn ($e) => ['eventId' => $e->id, 'label' => $e->event_name];

        // Stuck purchases are payments: support does not see them (D7).
        if ($withMoney) {
            $push('stuck_purchases', $this->scope->purchases()->whereIn('status', ['pending', 'failed'])->where('event_purchases.created_at', '<', $now->subHour()->utc())->with('event:id,event_name'),
                fn ($p) => ['eventId' => $p->event_id, 'label' => $p->event?->event_name, 'status' => $p->status]);
        }

        $freeId = app(PlanFeatures::class)->entryPlanId();
        $limit = (int) EventPlan::query()->whereKey($freeId)->value('max_guests');
        $over = $this->scope->events()->where('events.event_plan_id', $freeId)
            ->whereRaw('(select count(*) from guests where guests.event_id = events.id and guests.deleted_at is null) > ?', [$limit]);
        $push('over_free_limit', $over, $event);

        $push('upcoming_draft', $this->scope->events()->where('status', 'draft')
            ->where('start_date', '>=', DashboardScope::wall($now))->where('start_date', '<=', DashboardScope::wall($now->addDays(14)))
            ->orderBy('start_date')->orderBy('events.id'), $event);

        $push('coupons_ending', Coupon::query()->where('is_active', true)->where(function ($q) use ($now) {
            // Instants are bound as UTC (a Carbon in another zone would be written with its local clock).
            $q->whereBetween('expires_at', [$now->utc(), $now->addDays(7)->utc()])
                ->orWhereRaw('max_uses is not null and times_used >= max_uses * 0.8 and times_used < max_uses');
        }), fn ($c) => ['label' => $c->code, 'used' => $c->times_used, 'max' => $c->max_uses]);

        return $items;
    }
}
