<?php

namespace App\Http\Services\Admin\Dashboard;

use App\Models\EventPurchase;
use App\Models\Events;
use App\Models\User;
use App\Support\AdminPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the admin home counts: customers, their events and purchases (staff and the @cwm.test demo accounts are left out
 * unless asked for), and the clock of the dashboard. Days are the admin's days (`config('admin.timezone')`), not UTC.
 *
 * `events.start_date` is NOT an instant: the organizer types a wall clock and it is stored as is (naive), and the zone of
 * the event lives in `events.timezone` (see EventsServices::parseDate and EventResource::isoInEventZone). The other
 * timestamps (`created_at`, `paid_at`, `published_at`...) are real UTC instants.
 */
class DashboardScope
{
    public const OWNER_ROLE = 'owner';

    /** @var list<int>|null */
    private ?array $internal = null;

    public function __construct(public readonly bool $includeInternal = false) {}

    public static function timezone(): string
    {
        $zone = (string) config('admin.timezone');

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'America/New_York';
    }

    /** Now, in the admin's zone. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    /**
     * The `$days` local days that end today (included) and the `$days` before them, as UTC instants: [previousStart, start, end).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable}
     */
    public static function windows(int $days, ?CarbonImmutable $now = null): array
    {
        $today = ($now ?? self::now())->setTimezone(self::timezone())->startOfDay();
        $end = $today->addDay();
        $start = $today->subDays($days - 1);
        $previousStart = $start->subDays($days);

        return [$previousStart->utc(), $start->utc(), $end->utc()];
    }

    /** A moment of the admin's zone as the naive wall clock events keep their `start_date` in. */
    public static function wall(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::timezone())->format('Y-m-d H:i:s');
    }

    /** The real instant an event starts, in its own zone (the admin's when the zone is unusable). */
    public static function startLocal(Events $event): ?CarbonImmutable
    {
        if (! $event->start_date) {
            return null;
        }
        $wall = $event->start_date->format('Y-m-d H:i:s');
        try {
            return CarbonImmutable::parse($wall, $event->timezone ?: self::timezone());
        } catch (Throwable) {
            return CarbonImmutable::parse($wall, self::timezone());
        }
    }

    public static function startInstant(Events $event): ?CarbonImmutable
    {
        return self::startLocal($event)?->utc();
    }

    /**
     * Events (not archived) that really start between two instants, by start, nearest first (ties by id). The database
     * only narrows by wall clock with a margin wider than any zone offset difference; the exact cut is made here, on the
     * few rows left.
     *
     * @return Collection<int, Events>
     */
    public function startingBetween(CarbonImmutable $from, CarbonImmutable $to, ?callable $constrain = null): Collection
    {
        $query = $this->events()->where('events.status', '!=', 'archived')
            ->where('events.start_date', '>=', self::wall($from->subHours(27)))
            ->where('events.start_date', '<=', self::wall($to->addHours(27)));
        if ($constrain) {
            $constrain($query);
        }

        return $query->get(['events.*'])
            ->map(fn (Events $e) => [$e, self::startInstant($e)])
            ->filter(fn ($pair) => $pair[1] && $pair[1] >= $from && $pair[1] <= $to)
            ->sortBy(fn ($pair) => [$pair[1]->timestamp, $pair[0]->id])
            ->map(fn ($pair) => $pair[0])->values();
    }

    public function users(): Builder
    {
        return User::query()->when($this->internalUserIds(), fn ($q, $ids) => $q->whereNotIn('users.id', $ids));
    }

    /** Events whose owner is not internal. */
    public function events(): Builder
    {
        return Events::query()->when($this->internalUserIds(), fn ($q, $ids) => $q->whereNotIn('events.id', function ($sub) use ($ids) {
            $sub->select('event_user_roles.event_id')->from('event_user_roles')
                ->join('roles', 'roles.id', '=', 'event_user_roles.role_id')
                ->where('roles.name', self::OWNER_ROLE)
                ->whereIn('event_user_roles.user_id', $ids);
        }));
    }

    public function purchases(): Builder
    {
        return EventPurchase::query()->when($this->internalUserIds(), fn ($q, $ids) => $q->whereNotIn('event_purchases.user_id', $ids));
    }

    /** Staff (role admin) and demo accounts; empty when internal accounts are included. @return list<int> */
    public function internalUserIds(): array
    {
        if ($this->includeInternal) {
            return [];
        }

        return $this->internal ??= self::allInternalUserIds();
    }

    /** @return list<int> */
    public static function allInternalUserIds(): array
    {
        $staff = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereIn('roles.name', AdminPermissions::STAFF_ROLES)->pluck('model_has_roles.model_id');

        return User::query()->where('email', 'like', '%@cwm.test')->pluck('id')->merge($staff)->unique()->values()->all();
    }
}
