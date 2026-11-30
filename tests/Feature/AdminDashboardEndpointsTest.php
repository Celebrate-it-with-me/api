<?php

use App\Http\Services\Admin\Dashboard\DashboardScope;
use App\Http\Services\Admin\Health\Connections;
use App\Http\Services\Admin\Health\HealthSummary;
use App\Http\Services\Admin\Health\QueueStatus;
use App\Models\Coupon;
use App\Models\EventPlan;
use App\Models\EventPurchase;
use App\Models\Events;
use App\Models\EventType;
use App\Models\EventUserRole;
use App\Models\Guest;
use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// A fixed clock, midday in New York: the suite must not depend on the hour it runs (CI ran near midnight in New York).
beforeEach(fn () => $this->travelTo('2026-06-15 15:00:00'));

/** A customer with one event; attributes override the factory. */
function dxEvent(string $email = 'ana@example.com', array $attrs = [], string $name = 'Ana'): array
{
    $owner = User::factory()->create(['email' => $email, 'name' => $name]);
    $event = Events::factory()->draft()->create($attrs + [
        'event_type_id' => EventType::where('slug', 'quinceanera')->value('id'),
        'event_plan_id' => EventPlan::where('slug', 'basic')->value('id'),
        'start_date' => '2030-01-01 10:00:00',
        'timezone' => 'America/New_York',
    ]);
    EventUserRole::create(['event_id' => $event->id, 'user_id' => $owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);

    return [$event, $owner];
}

function dxStaff(string $role = 'superadmin'): User
{
    $u = User::factory()->create();
    $u->assignRole($role);

    return $u;
}

function dxPurchase(Events $event, User $owner, array $attrs = []): EventPurchase
{
    return EventPurchase::create($attrs + ['event_id' => $event->id, 'user_id' => $owner->id, 'event_plan_id' => EventPlan::where('slug', 'premium')->value('id'),
        'gateway' => 'stripe', 'list_price_cents' => 9900, 'amount_cents' => 7900, 'currency' => 'USD', 'status' => 'pending']);
}

describe('GET dashboard/upcoming', function () {
    beforeEach(fn () => $this->travelTo('2026-06-15 15:00:00')); // 11 am in New York

    it('is closed to guests and non-staff, and needs the events permission', function () {
        $this->getJson('/api/v1/admin/dashboard/upcoming')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/dashboard/upcoming')->assertForbidden();
    });

    it('answers an empty list on an empty database', function () {
        $this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming')->assertOk()
            ->assertJsonPath('data.total', 0)->assertJsonPath('data.items', [])
            ->assertJsonPath('data.from', '2026-06-15T11:00:00-04:00')->assertJsonPath('data.to', '2026-06-22T11:00:00-04:00');
    });

    it('lists the next seven days by their real instant, in each event zone', function () {
        [$ny] = dxEvent('a@example.com', ['start_date' => '2026-06-22 10:00:00', 'event_name' => 'Inside NY']);          // 14:00 UTC on the 22nd: inside
        [$late] = dxEvent('b@example.com', ['start_date' => '2026-06-22 12:00:00', 'event_name' => 'Outside NY']);       // 16:00 UTC: after the window
        [$tokyo] = dxEvent('c@example.com', ['start_date' => '2026-06-16 03:00:00', 'timezone' => 'Asia/Tokyo', 'event_name' => 'Inside Tokyo']); // 18:00 UTC on the 15th
        [$gone] = dxEvent('d@example.com', ['start_date' => '2026-06-15 20:00:00', 'timezone' => 'Asia/Tokyo', 'event_name' => 'Past Tokyo']);      // 11:00 UTC: already started
        [$archived] = dxEvent('e@example.com', ['start_date' => '2026-06-17 10:00:00', 'status' => 'archived']);

        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming')->assertOk();

        expect($res->json('data.items.*.name'))->toBe(['Inside Tokyo', 'Inside NY'])
            ->and($res->json('data.total'))->toBe(2)
            ->and($res->json('data.items.0.startDate'))->toBe('2026-06-16T03:00:00+09:00')
            ->and($res->json('data.items.0.timezone'))->toBe('Asia/Tokyo')
            ->and($res->json('data.items.1.plan'))->toMatchArray(['slug' => 'basic']);
    });

    it('caps the list at 8 with the real total, nearest first, ties by id', function () {
        foreach (range(1, 10) as $i) {
            dxEvent("u{$i}@example.com", ['start_date' => '2026-06-18 10:00:00', 'event_name' => "E$i"]);
        }
        dxEvent('x@example.com', ['start_date' => '2026-06-16 10:00:00', 'event_name' => 'First']);

        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming')->assertOk();

        expect($res->json('data.total'))->toBe(11)->and($res->json('data.items'))->toHaveCount(8)
            ->and($res->json('data.items.0.name'))->toBe('First')->and($res->json('data.items.1.name'))->toBe('E1')->and($res->json('data.items.7.name'))->toBe('E7');
    });

    it('counts guests and answers, and gives the status with payments pending winning', function () {
        [$ok, $o1] = dxEvent('a@example.com', ['start_date' => '2026-06-16 10:00:00', 'status' => 'published', 'event_name' => 'Pub']);
        [$draft] = dxEvent('b@example.com', ['start_date' => '2026-06-17 10:00:00', 'event_name' => 'Draft']);
        [$stuck, $o3] = dxEvent('c@example.com', ['start_date' => '2026-06-18 10:00:00', 'status' => 'published', 'event_name' => 'Stuck']);
        [$replaced, $o4] = dxEvent('d@example.com', ['start_date' => '2026-06-19 10:00:00', 'event_name' => 'Replaced']);
        [$rejected, $o5] = dxEvent('f@example.com', ['start_date' => '2026-06-20 10:00:00', 'event_name' => 'Rejected']);
        Guest::factory()->count(2)->create(['event_id' => $ok->id, 'rsvp_status' => 'attending']);
        Guest::factory()->create(['event_id' => $ok->id, 'rsvp_status' => 'not-attending']);
        Guest::factory()->create(['event_id' => $ok->id, 'rsvp_status' => 'pending']);
        dxPurchase($stuck, $o3, ['status' => 'pending']);
        dxPurchase($replaced, $o4, ['status' => 'failed', 'failure_code' => 'superseded']);
        dxPurchase($rejected, $o5, ['status' => 'failed', 'failure_code' => 'payment_failed']);

        $items = collect($this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming')->assertOk()->json('data.items'))->keyBy('name');

        expect($items['Pub'])->toMatchArray(['guests' => 4, 'answered' => 3, 'status' => 'published'])
            ->and($items['Draft']['status'])->toBe('draft')
            ->and($items['Stuck']['status'])->toBe('payment_pending')
            ->and($items['Replaced']['status'])->toBe('draft')
            ->and($items['Rejected']['status'])->toBe('payment_pending');
        expect(array_keys($items['Pub']))->toBe(['id', 'name', 'startDate', 'timezone', 'plan', 'guests', 'answered', 'status']);
    });

    it('does not let a given-up attempt hide a real failure or a paid purchase', function () {
        $mk = fn ($email, $name) => dxEvent($email, ['start_date' => '2026-06-17 10:00:00', 'event_name' => $name]);
        [$a, $oa] = $mk('a@example.com', 'GaveUp');
        dxPurchase($a, $oa, ['status' => 'failed', 'failure_code' => 'gateway_error']);
        dxPurchase($a, $oa, ['status' => 'failed', 'failure_code' => 'cancelled']);
        [$b, $ob] = $mk('b@example.com', 'Paid');
        dxPurchase($b, $ob, ['status' => 'paid', 'paid_at' => now()]);
        dxPurchase($b, $ob, ['status' => 'failed', 'failure_code' => 'payment_failed']);
        [$c, $oc] = $mk('c@example.com', 'OnlyExpired');
        dxPurchase($c, $oc, ['status' => 'failed', 'failure_code' => 'payment_failed']);
        dxPurchase($c, $oc, ['status' => 'failed', 'failure_code' => 'expired']);
        dxPurchase($c, $oc, ['status' => 'failed', 'failure_code' => 'superseded']);
        [$d, $od] = $mk('d@example.com', 'Cancelled');
        dxPurchase($d, $od, ['status' => 'failed', 'failure_code' => 'cancelled']);

        $items = collect($this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming')->json('data.items'))->pluck('status', 'name');

        expect($items->all())->toBe(['GaveUp' => 'payment_pending', 'Paid' => 'draft', 'OnlyExpired' => 'payment_pending', 'Cancelled' => 'draft']);
    });

    it('does not tell support about payments', function () {
        [$stuck, $o] = dxEvent('c@example.com', ['start_date' => '2026-06-18 10:00:00', 'status' => 'published']);
        dxPurchase($stuck, $o, ['status' => 'pending']);

        $res = $this->actingAs(dxStaff('support'))->getJson('/api/v1/admin/dashboard/upcoming')->assertOk();

        expect($res->json('data.items.0.status'))->toBe('published');
    });

    it('hides internal accounts unless asked for', function () {
        dxEvent('demo@cwm.test', ['start_date' => '2026-06-16 10:00:00']);
        dxEvent('real@example.com', ['start_date' => '2026-06-16 11:00:00']);
        $admin = dxStaff();

        expect($this->actingAs($admin)->getJson('/api/v1/admin/dashboard/upcoming')->json('data.total'))->toBe(1)
            ->and($this->actingAs($admin)->getJson('/api/v1/admin/dashboard/upcoming?internal=1')->json('data.total'))->toBe(2);
        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard/upcoming?internal=maybe')->assertStatus(422);
    });

    it('does not grow its queries with the events', function () {
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            test()->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming')->assertOk();

            return count(DB::getQueryLog());
        };
        dxEvent('a@example.com', ['start_date' => '2026-06-16 10:00:00']);
        $count(); // warm
        $few = $count();
        foreach (range(1, 6) as $i) {
            [$e, $o] = dxEvent("n{$i}@example.com", ['start_date' => '2026-06-17 10:00:00']);
            Guest::factory()->count(2)->create(['event_id' => $e->id]);
            dxPurchase($e, $o);
        }

        expect($count())->toBe($few);
    });

    it('falls back to the admin zone when an event has an unusable zone', function () {
        dxEvent('a@example.com', ['start_date' => '2026-06-16 10:00:00']);
        DB::table('events')->update(['timezone' => 'Mars/Olympus']);

        $this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.startDate', '2026-06-16T10:00:00-04:00');
    });
});

describe('GET pending', function () {
    beforeEach(fn () => $this->travelTo('2026-06-15 15:00:00'));

    it('is closed to guests and non-staff but open to any staff member', function () {
        $this->getJson('/api/v1/admin/pending')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/pending')->assertForbidden();
        $this->actingAs(dxStaff('support'))->getJson('/api/v1/admin/pending')->assertOk();
    });

    it('gives zeros for a superadmin on an empty database', function () {
        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/pending')->assertOk();

        expect($res->json())->toBe(['data' => [
            'supportNew' => ['count' => 0, 'oldestAt' => null],
            'draftsSoon' => ['count' => 0, 'from' => '2026-06-15', 'to' => '2026-06-17'],
            'paymentsFailed' => ['count' => 0, 'failed' => 0, 'needsReview' => 0],
            'couponsEnding' => ['count' => 0],
            'overFreeLimit' => ['count' => 0],
        ], 'errors' => []]);
        expect($this->actingAs(dxStaff())->get('/api/v1/admin/pending')->getContent())->toContain('"errors":{}');
    });

    it('only carries the keys the role may open', function () {
        $keys = $this->actingAs(dxStaff('support'))->getJson('/api/v1/admin/pending')->assertOk()->json('data');

        expect(array_keys($keys))->toBe(['supportNew', 'draftsSoon', 'overFreeLimit']);
    });

    it('counts the new support requests and the oldest one', function () {
        [, $owner] = dxEvent();
        SupportRequest::create(['user_id' => $owner->id, 'message' => 'a', 'status' => 'new', 'created_at' => '2026-06-10 12:00:00']);
        SupportRequest::create(['user_id' => $owner->id, 'message' => 'b', 'status' => 'new', 'created_at' => '2026-06-14 12:00:00']);
        SupportRequest::create(['user_id' => $owner->id, 'message' => 'c', 'status' => 'resolved']);

        $res = $this->actingAs(dxStaff('support'))->getJson('/api/v1/admin/pending')->assertOk();

        expect($res->json('data.supportNew'))->toBe(['count' => 2, 'oldestAt' => '2026-06-10T12:00:00+00:00']);
    });

    it('counts drafts that start in the next 48 hours in their own zone, never published or archived ones', function () {
        dxEvent('a@example.com', ['start_date' => '2026-06-16 10:00:00']);                                              // 14:00 UTC tomorrow: in
        dxEvent('b@example.com', ['start_date' => '2026-06-17 10:00:00']);                                              // 14:00 UTC on the 17th: in (<= 48 h)
        dxEvent('c@example.com', ['start_date' => '2026-06-17 12:00:00']);                                              // out
        dxEvent('d@example.com', ['start_date' => '2026-06-16 10:00:00', 'status' => 'published']);
        dxEvent('e@example.com', ['start_date' => '2026-06-16 10:00:00', 'status' => 'archived']);
        dxEvent('f@example.com', ['start_date' => '2026-06-16 23:00:00', 'timezone' => 'Asia/Tokyo']);                   // 14:00 UTC: in
        dxEvent('g@example.com', ['start_date' => '2026-06-15 20:00:00', 'timezone' => 'Asia/Tokyo']);                   // already started

        expect($this->actingAs(dxStaff())->getJson('/api/v1/admin/pending')->json('data.draftsSoon.count'))->toBe(3);
    });

    it('counts rejected payments of the last week and open reviews once each, and never replaced or expired ones', function () {
        [$e, $o] = dxEvent();
        $both = dxPurchase($e, $o, ['status' => 'failed', 'failure_code' => 'payment_failed', 'needs_review' => true]);
        dxPurchase($e, $o, ['status' => 'failed', 'failure_code' => 'payment_failed']);
        dxPurchase($e, $o, ['status' => 'failed', 'failure_code' => 'expired']);
        dxPurchase($e, $o, ['status' => 'failed', 'failure_code' => 'superseded']);
        dxPurchase($e, $o, ['status' => 'paid', 'needs_review' => true]);
        $old = dxPurchase($e, $o, ['status' => 'failed', 'failure_code' => 'payment_failed']);
        EventPurchase::whereKey($old->id)->toBase()->update(['updated_at' => now()->subDays(8)]);

        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/pending')->assertOk();

        expect($res->json('data.paymentsFailed'))->toBe(['count' => 3, 'failed' => 2, 'needsReview' => 2]);
    });

    it('counts coupons about to end and events over the free limit', function () {
        Coupon::create(['code' => 'SOON', 'kind' => 'fixed_price', 'value' => 7900, 'expires_at' => now()->addDays(2)]);
        Coupon::create(['code' => 'LATER', 'kind' => 'fixed_price', 'value' => 7900, 'expires_at' => now()->addDays(20)]);
        [$big] = dxEvent();
        Guest::factory()->count(31)->create(['event_id' => $big->id]);

        $data = $this->actingAs(dxStaff())->getJson('/api/v1/admin/pending')->assertOk()->json('data');

        expect($data['couponsEnding'])->toBe(['count' => 1])->and($data['overFreeLimit'])->toBe(['count' => 1]);
    });

    it('leaves internal accounts out unless asked for', function () {
        [$e, $o] = dxEvent('demo@cwm.test', ['start_date' => '2026-06-16 10:00:00']);
        dxPurchase($e, $o, ['status' => 'failed', 'failure_code' => 'payment_failed']);
        $admin = dxStaff();

        expect($this->actingAs($admin)->getJson('/api/v1/admin/pending')->json('data.paymentsFailed.count'))->toBe(0)
            ->and($this->actingAs($admin)->getJson('/api/v1/admin/pending?internal=1')->json('data.paymentsFailed.count'))->toBe(1)
            ->and($this->actingAs($admin)->getJson('/api/v1/admin/pending?internal=1')->json('data.draftsSoon.count'))->toBe(1);
    });

    it('survives a broken key and says which one', function () {
        DB::statement('alter table support_requests rename to support_requests_gone');

        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/pending')->assertOk();

        expect($res->json('errors'))->toBe(['supportNew' => 'block_failed'])
            ->and($res->json('data'))->not->toHaveKey('supportNew')->and($res->json('data.draftsSoon.count'))->toBe(0);
    });

    it('stays cheap: a handful of queries whatever the data', function () {
        dxEvent('a@example.com', ['start_date' => '2026-06-16 10:00:00']);
        $admin = dxStaff();
        $this->actingAs($admin)->getJson('/api/v1/admin/pending'); // warm the permission cache
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->getJson('/api/v1/admin/pending')->assertOk();

        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(14);
    });
});

describe('GET health/summary', function () {
    // Hermetic: the live probes (Redis, Mailpit, storage) depend on the machine; every test starts from healthy ones.
    beforeEach(function () {
        $this->mock(Connections::class)->shouldReceive('report')->andReturn([
            ['key' => 'database', 'status' => 'ok'], ['key' => 'redis', 'status' => 'ok'], ['key' => 'storage', 'status' => 'ok'], ['key' => 'mail', 'status' => 'unknown'],
        ]);
    });

    it('is for who may read the system health only', function () {
        $this->getJson('/api/v1/admin/health/summary')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/health/summary')->assertForbidden();
        $this->actingAs(dxStaff('support'))->getJson('/api/v1/admin/health/summary')->assertForbidden();
    });

    it('lists the seven systems with a status', function () {
        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/health/summary')->assertOk();

        expect($res->json('data.items.*.key'))->toBe(['payments', 'whatsapp', 'mail', 'database', 'redis', 'storage', 'queues'])
            ->and($res->json('data.items.0'))->toBe(['key' => 'payments', 'status' => 'ok', 'detail' => 'fake'])
            ->and($res->json('data.items.1'))->toBe(['key' => 'whatsapp', 'status' => 'warning', 'detail' => 'fake'])
            ->and($res->json('data.items.3'))->toBe(['key' => 'database', 'status' => 'ok'])
            ->and($res->json('data.status'))->toBe('warning')
            ->and($res->json('data.checkedAt'))->toBeString();
    });

    it('is cached for a minute', function () {
        $this->travelTo('2026-06-15 15:00:00');
        $admin = dxStaff();
        $first = $this->actingAs($admin)->getJson('/api/v1/admin/health/summary')->json('data.checkedAt');
        $this->travelTo('2026-06-15 15:00:30');
        expect($this->actingAs($admin)->getJson('/api/v1/admin/health/summary')->json('data.checkedAt'))->toBe($first);
        $this->travelTo('2026-06-15 15:01:05');
        expect($this->actingAs($admin)->getJson('/api/v1/admin/health/summary')->json('data.checkedAt'))->not->toBe($first);
    });

    it('judges the payments by configuration and environment, without calling Stripe', function (string $env, array $config, string $status, ?string $detail) {
        app()->detectEnvironment(fn () => $env);
        config($config);
        Cache::forget(HealthSummary::CACHE_KEY);

        $item = collect($this->actingAs(dxStaff())->getJson('/api/v1/admin/health/summary')->json('data.items'))->firstWhere('key', 'payments');

        expect($item['status'])->toBe($status)->and($item['detail'] ?? null)->toBe($detail);
    })->with([
        'fake in production' => ['production', ['services.payments.gateway' => 'fake'], 'error', 'fake'],
        'fake on staging' => ['staging', ['services.payments.gateway' => 'fake'], 'warning', 'fake'],
        'stripe test on staging' => ['staging', ['services.payments.gateway' => 'stripe', 'services.stripe.secret' => 'sk_test_x', 'services.stripe.webhook_secret' => 'whsec_x'], 'ok', 'test'],
        'stripe test in production' => ['production', ['services.payments.gateway' => 'stripe', 'services.stripe.secret' => 'sk_test_x', 'services.stripe.webhook_secret' => 'whsec_x'], 'error', 'test'],
        'stripe live in production' => ['production', ['services.payments.gateway' => 'stripe', 'services.stripe.secret' => 'rk_live_x', 'services.stripe.webhook_secret' => 'whsec_x'], 'ok', 'live'],
        'stripe without secrets' => ['local', ['services.payments.gateway' => 'stripe', 'services.stripe.secret' => '', 'services.stripe.webhook_secret' => ''], 'error', null],
        'manual with secret' => ['local', ['services.payments.gateway' => 'manual', 'services.payments.webhook_secret' => 's'], 'ok', 'manual'],
        'manual without secret' => ['local', ['services.payments.gateway' => 'manual', 'services.payments.webhook_secret' => ''], 'error', 'manual'],
        'unknown gateway' => ['local', ['services.payments.gateway' => 'paypal'], 'error', null],
    ]);

    it('judges WhatsApp: meta configured ok, meta incomplete error, fake in production error', function () {
        $status = function (array $config, string $env = 'local') {
            app()->detectEnvironment(fn () => $env);
            config($config);
            Cache::forget(HealthSummary::CACHE_KEY);

            return collect(test()->actingAs(dxStaff())->getJson('/api/v1/admin/health/summary')->json('data.items'))->firstWhere('key', 'whatsapp');
        };
        $meta = ['services.whatsapp.driver' => 'meta', 'services.whatsapp.phone_number_id' => '1', 'services.whatsapp.access_token' => 't', 'services.whatsapp.business_account_id' => '2',
            'services.whatsapp.app_secret' => 's', 'services.whatsapp.verify_token' => 'v'];

        expect($status($meta))->toBe(['key' => 'whatsapp', 'status' => 'ok', 'detail' => 'meta'])
            ->and($status(['services.whatsapp.access_token' => null] + $meta)['status'])->toBe('error')
            ->and($status(['services.whatsapp.driver' => 'fake'], 'production')['status'])->toBe('error');
    });

    it('never carries secrets or exception text, and survives a failing probe', function () {
        config(['services.stripe.secret' => 'sk_live_SUPERSECRET', 'services.stripe.webhook_secret' => 'whsec_SUPERSECRET', 'services.payments.gateway' => 'stripe']);
        $this->mock(Connections::class)->shouldReceive('report')->andThrow(new RuntimeException('connect to 10.0.0.5 password=hunter2'));

        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/health/summary')->assertOk();

        expect($res->getContent())->not->toContain('SUPERSECRET')->not->toContain('hunter2')->not->toContain('10.0.0.5')
            ->and(collect($res->json('data.items'))->firstWhere('key', 'database')['status'])->toBe('unknown');
    });

    it('maps the probes and gives unknown only when nothing is known', function () {
        $this->mock(Connections::class)->shouldReceive('report')->andReturn([
            ['key' => 'database', 'status' => 'error'], ['key' => 'redis', 'status' => 'ok'], ['key' => 'storage', 'status' => 'weird'], ['key' => 'mail', 'status' => 'unknown'],
        ]);
        $items = collect($this->actingAs(dxStaff())->getJson('/api/v1/admin/health/summary')->assertOk()->json('data'));

        expect($items['status'])->toBe('error')
            ->and(collect($items['items'])->pluck('status', 'key')->only(['database', 'redis', 'storage', 'mail'])->all())->toEqual(['database' => 'error', 'redis' => 'ok', 'storage' => 'unknown', 'mail' => 'unknown']);
    });

    it('warns when the queue looks stalled and says unknown when it cannot be measured', function () {
        $queue = fn () => collect(test()->actingAs(dxStaff())->getJson('/api/v1/admin/health/summary')->json('data.items'))->firstWhere('key', 'queues')['status'];
        expect($queue())->toBe('unknown'); // sync queue

        config(['queue.default' => 'database']);
        Cache::forget(HealthSummary::CACHE_KEY);
        expect($queue())->toBe('ok');

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->subHour()->timestamp, 'created_at' => now()->subHour()->timestamp]);
        Cache::forget(HealthSummary::CACHE_KEY);
        expect($queue())->toBe('warning');

        config(['queue.default' => 'database', 'queue.connections.database.table' => 'missing_jobs']);
        Cache::forget(HealthSummary::CACHE_KEY);
        expect($queue())->toBe('error');
    });

    it('answers without the cache when the cache is down', function () {
        Cache::partialMock()->shouldReceive('remember')->andThrow(new RuntimeException('redis down'));

        expect(app(HealthSummary::class)->get()['items'])->toHaveCount(7);
    });

    it('says unknown overall when every system is unknown', function () {
        $summary = app(HealthSummary::class);

        expect($summary->overall([['status' => 'unknown'], ['status' => 'unknown']]))->toBe('unknown');
    });
});

describe('admin zone and failing items', function () {
    it('falls back to New York when the configured zone is not a zone', function () {
        config(['admin.timezone' => 'Nowhere/Land']);

        $this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('data.timezone', 'America/New_York');
    });

    it('reports an item that throws as unknown', function () {
        $this->mock(QueueStatus::class)->shouldReceive('report')->andThrow(new RuntimeException('boom'));

        $items = collect($this->actingAs(dxStaff())->getJson('/api/v1/admin/health/summary')->assertOk()->json('data.items'));

        expect($items->firstWhere('key', 'queues'))->toBe(['key' => 'queues', 'status' => 'unknown']);
    });
});

describe('GET search', function () {
    it('is closed to guests and non-staff', function () {
        $this->getJson('/api/v1/admin/search?q=ana')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/search?q=ana')->assertForbidden();
    });

    it('validates q: required, 2 to 100 characters', function () {
        $admin = dxStaff();
        foreach (['', 'a', ' a ', str_repeat('x', 101)] as $q) {
            $this->actingAs($admin)->getJson('/api/v1/admin/search?q=' . urlencode($q))->assertStatus(422)->assertJsonValidationErrors('q');
        }
        $this->actingAs($admin)->getJson('/api/v1/admin/search')->assertStatus(422);
        $this->actingAs($admin)->getJson('/api/v1/admin/search?q=' . str_repeat('x', 100))->assertOk();
    });

    it('finds users, events and purchases for a superadmin, with the documented shape', function () {
        [$event, $owner] = dxEvent('lucia@example.com', ['event_name' => 'XV de Lucia'], 'Lucia Perez');
        dxPurchase($event, $owner, ['status' => 'paid', 'paid_at' => now()]);

        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/search?q=lucia')->assertOk();

        expect($res->json('data.users'))->toBe([['id' => $owner->id, 'name' => 'Lucia Perez', 'email' => 'lucia@example.com', 'internal' => false]])
            ->and($res->json('data.events.0'))->toBe(['id' => $event->id, 'name' => 'XV de Lucia', 'owner' => 'Lucia Perez', 'startDate' => $res->json('data.events.0.startDate'), 'status' => 'draft', 'internal' => false])
            ->and($res->json('data.purchases.0'))->toBe(['id' => $res->json('data.purchases.0.id'), 'eventId' => $event->id, 'event' => 'XV de Lucia', 'buyer' => 'Lucia Perez',
                'amountCents' => 7900, 'currency' => 'USD', 'status' => 'paid', 'internal' => false]);
    });

    it('leaves out the groups the role cannot open', function () {
        dxEvent('lucia@example.com', ['event_name' => 'XV de Lucia'], 'Lucia Perez');

        $data = $this->actingAs(dxStaff('support'))->getJson('/api/v1/admin/search?q=lucia')->assertOk()->json('data');

        expect(array_keys($data))->toBe(['users', 'events'])->and($data['users'])->toHaveCount(1);
    });

    it('answers empty groups, and an empty object never a list, when nothing matches', function () {
        $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/search?q=zzzz')->assertOk();

        expect($res->json('data'))->toBe(['users' => [], 'events' => [], 'purchases' => []]);
    });

    it('treats LIKE wildcards literally', function () {
        dxEvent('lucia@example.com', ['event_name' => '100% fiesta'], 'Lucia');
        dxEvent('pedro@example.com', ['event_name' => 'Otra fiesta'], 'Pedro');
        $admin = dxStaff();

        expect($this->actingAs($admin)->getJson('/api/v1/admin/search?q=' . urlencode('%%'))->json('data.events'))->toBe([])
            ->and($this->actingAs($admin)->getJson('/api/v1/admin/search?q=' . urlencode('_edro'))->json('data.users'))->toBe([])
            ->and($this->actingAs($admin)->getJson('/api/v1/admin/search?q=' . urlencode('100%'))->json('data.events'))->toHaveCount(1);
    });

    it('includes internal accounts and flags them', function () {
        dxEvent('demo@cwm.test', ['event_name' => 'Demo party'], 'Demo');
        dxEvent('real@example.com', ['event_name' => 'Real demo'], 'Real Demo');

        $users = $this->actingAs(dxStaff())->getJson('/api/v1/admin/search?q=demo')->assertOk();

        expect($users->json('data.users.*.internal'))->toEqualCanonicalizing([true, false])
            ->and(collect($users->json('data.events'))->pluck('internal', 'name')->all())->toEqual(['Demo party' => true, 'Real demo' => false]);
    });

    it('returns at most five per group', function () {
        foreach (range(1, 7) as $i) {
            dxEvent("max{$i}@example.com", ['event_name' => "Max $i"], "Max $i");
        }

        $data = $this->actingAs(dxStaff())->getJson('/api/v1/admin/search?q=max')->assertOk()->json('data');

        expect($data['users'])->toHaveCount(5)->and($data['events'])->toHaveCount(5);
    });

    it('limits each person to 30 searches a minute', function () {
        $admin = dxStaff();
        foreach (range(1, 30) as $i) {
            $this->actingAs($admin)->getJson('/api/v1/admin/search?q=ab')->assertOk();
        }
        $this->actingAs($admin)->getJson('/api/v1/admin/search?q=ab')->assertStatus(429);
        $this->actingAs(dxStaff())->getJson('/api/v1/admin/search?q=ab')->assertOk();
    });

    it('does not write the query in the logs', function () {
        $handler = new TestHandler;
        Log::getLogger()->pushHandler($handler);
        $this->actingAs(dxStaff())->getJson('/api/v1/admin/search?q=' . urlencode('secret@person.com'))->assertOk();

        expect(collect($handler->getRecords())->contains(fn ($r) => str_contains(json_encode($r), 'secret@person.com')))->toBeFalse();
    });
});

describe('userInfo', function () {
    it('tells the environment', function () {
        $this->actingAs(dxStaff())->getJson('/api/v1/admin/userInfo')->assertOk()->assertJsonPath('data.environment', 'testing');
        app()->detectEnvironment(fn () => 'staging');
        $this->actingAs(dxStaff())->getJson('/api/v1/admin/userInfo')->assertJsonPath('data.environment', 'staging');
    });
});

it('has no start instant for an event without a date', function () {
    expect(DashboardScope::startLocal(new Events))->toBeNull();
});

it('finds accented names whatever the case (Ñ, Á, É) in events, purchases and invoices', function () {
    [$event, $owner] = dxEvent('nino@example.com', ['event_name' => 'FIESTA DE LA NIÑA ÁNGELA'], 'Ángela Peña');
    dxPurchase($event, $owner, ['status' => 'paid', 'paid_at' => now()]);
    $admin = dxStaff();

    expect($this->actingAs($admin)->getJson('/api/v1/admin/events?search=' . urlencode('NIÑA'))->json('data'))->toHaveCount(1)
        ->and($this->actingAs($admin)->getJson('/api/v1/admin/events?search=' . urlencode('niña ángela'))->json('data'))->toHaveCount(1)
        ->and($this->actingAs($admin)->getJson('/api/v1/admin/search?q=' . urlencode('ÁNGELA'))->json('data.users'))->toHaveCount(1)
        ->and($this->actingAs($admin)->getJson('/api/v1/admin/payments?search=' . urlencode('NIÑA'))->json('data'))->toHaveCount(1);
});

it('gives the search event date in the event zone, not as UTC', function () {
    dxEvent('a@example.com', ['event_name' => 'Zona', 'start_date' => '2026-06-16 03:00:00', 'timezone' => 'Asia/Tokyo']);

    $this->actingAs(dxStaff())->getJson('/api/v1/admin/search?q=zona')->assertOk()->assertJsonPath('data.events.0.startDate', '2026-06-16T03:00:00+09:00');
});

it('keeps stuck purchases out of the attention list for support', function () {
    [$e, $o] = dxEvent('a@example.com', ['start_date' => '2030-01-01 10:00:00']);
    $p = dxPurchase($e, $o, ['status' => 'pending']);
    EventPurchase::whereKey($p->id)->toBase()->update(['created_at' => now()->subHours(3)]);

    $types = fn ($user) => collect($this->actingAs($user)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.attention'))->pluck('type')->all();

    expect($types(dxStaff('support')))->not->toContain('stuck_purchases')->and($types(dxStaff()))->toContain('stuck_purchases');
});

it('does not leak internals when upcoming fails with debug off', function () {
    config(['app.debug' => false]);
    dxEvent('a@example.com', ['start_date' => '2030-01-01 10:00:00']);
    DB::statement('alter table event_purchases rename to event_purchases_gone');
    $this->travelTo('2029-12-30 12:00:00');

    $res = $this->actingAs(dxStaff())->getJson('/api/v1/admin/dashboard/upcoming');

    expect($res->status())->toBe(500)->and($res->getContent())->not->toContain('event_purchases')->not->toContain('SQLSTATE')->not->toContain('vendor');
});
