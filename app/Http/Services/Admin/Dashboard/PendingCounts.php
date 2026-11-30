<?php

namespace App\Http\Services\Admin\Dashboard;

use App\Http\Services\AppServices\PlanFeatures;
use App\Models\Coupon;
use App\Models\EventPlan;
use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What waits for a person, as numbers (GET admin/pending). The menu asks for it on every page, so each count is one cheap
 * query, and a key only exists when the person has the permission that opens the screen it points to.
 */
class PendingCounts
{
    /** Failure codes that mean "the payment was refused or broke", not "the attempt was replaced or timed out". */
    public const REJECTION_CODES = ['payment_failed'];

    public const FAILED_DAYS = 7;

    public const DRAFTS_HOURS = 48;

    /** @return array{data: array<string, array>, errors: array<string, string>} */
    public function build(User $user, bool $includeInternal = false): array
    {
        $scope = new DashboardScope($includeInternal);
        $now = DashboardScope::now();
        $data = [];
        $errors = [];
        $block = function (string $key, string $permission, callable $count) use ($user, &$data, &$errors) {
            if (! $user->can($permission)) {
                return;
            }
            try {
                $data[$key] = DB::transaction($count);
            } catch (Throwable $e) {
                report($e);
                $errors[$key] = 'block_failed';
            }
        };

        $block('supportNew', 'admin.support.manage', function () {
            $new = SupportRequest::query()->where('status', 'new');

            return ['count' => (clone $new)->count(), 'oldestAt' => ($oldest = (clone $new)->min('created_at')) ? Carbon::parse($oldest, 'UTC')->utc()->toIso8601String() : null];
        });

        $block('draftsSoon', 'admin.events.view', function () use ($scope, $now) {
            $to = $now->addHours(self::DRAFTS_HOURS);
            $count = $scope->startingBetween($now->utc(), $to->utc(), fn ($q) => $q->where('events.status', 'draft'))->count();

            return ['count' => $count, 'from' => $now->toDateString(), 'to' => $to->toDateString()];
        });

        $block('paymentsFailed', 'admin.purchases.manage', function () use ($scope, $now) {
            $since = $now->subDays(self::FAILED_DAYS)->utc();
            $failed = fn ($q) => $q->where('event_purchases.status', 'failed')->whereIn('event_purchases.failure_code', self::REJECTION_CODES)
                ->where('event_purchases.updated_at', '>=', $since);
            // One row per purchase: one that is both failed and flagged is counted once in `count`.
            $row = $scope->purchases()->where(fn ($q) => $q->where(fn ($w) => $failed($w))->orWhere('event_purchases.needs_review', true))
                ->toBase()
                ->selectRaw('COUNT(*) as total, '
                    . "COALESCE(SUM(CASE WHEN event_purchases.status = 'failed' AND event_purchases.failure_code IN ('" . implode("','", self::REJECTION_CODES) . "') AND event_purchases.updated_at >= ? THEN 1 ELSE 0 END), 0) as failed, "
                    . 'COALESCE(SUM(CASE WHEN event_purchases.needs_review THEN 1 ELSE 0 END), 0) as review', [$since])
                ->first();

            return ['count' => (int) $row->total, 'failed' => (int) $row->failed, 'needsReview' => (int) $row->review];
        });

        $block('couponsEnding', 'admin.pricing.manage', fn () => ['count' => Coupon::query()->where('is_active', true)->where(function ($q) use ($now) {
            $q->whereBetween('expires_at', [$now->utc(), $now->addDays(7)->utc()])
                ->orWhereRaw('max_uses is not null and times_used >= max_uses * 0.8 and times_used < max_uses');
        })->count()]);

        $block('overFreeLimit', 'admin.events.view', function () use ($scope) {
            $freeId = app(PlanFeatures::class)->entryPlanId();
            $limit = (int) EventPlan::query()->whereKey($freeId)->value('max_guests');

            return ['count' => $scope->events()->where('events.event_plan_id', $freeId)
                ->whereRaw('(select count(*) from guests where guests.event_id = events.id and guests.deleted_at is null) > ?', [$limit])->count()];
        });

        return ['data' => $data, 'errors' => $errors];
    }
}
