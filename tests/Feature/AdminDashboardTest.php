<?php

use App\Models\Coupon;
use App\Models\EventPlan;
use App\Models\EventPurchase;
use App\Models\Events;
use App\Models\EventType;
use App\Models\EventUserRole;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// A fixed clock, midday in New York: the suite must not depend on the hour it runs (CI ran near midnight in New York).
beforeEach(fn () => $this->travelTo('2026-06-15 15:00:00'));

function customerEvent(string $email = 'ana@example.com', array $attrs = []): array
{
    $owner = User::factory()->create(['email' => $email]);
    $event = Events::factory()->draft()->create($attrs + [
        'event_type_id' => EventType::where('slug', 'quinceanera')->value('id'),
        'event_plan_id' => EventPlan::where('slug', 'basic')->value('id'),
    ]);
    EventUserRole::create(['event_id' => $event->id, 'user_id' => $owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);

    return [$event, $owner];
}

function staff(): User
{
    $admin = User::factory()->create();
    $admin->assignRole('superadmin');

    return $admin;
}

it('is closed to organizers and to anonymous visitors', function () {
    $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
    $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/dashboard')->assertForbidden();
});

it('counts customers and leaves out staff and demo accounts unless asked', function () {
    customerEvent('ana@example.com');
    customerEvent('demo@cwm.test');

    $admin = staff();
    $mine = $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk();
    $all = $this->actingAs($admin)->getJson('/api/v1/admin/dashboard?internal=1')->assertOk();

    expect($mine->json('data.kpis.eventsCreated.value'))->toBe(1)
        ->and($mine->json('data.kpis.signups.value'))->toBe(1)
        ->and($all->json('data.kpis.eventsCreated.value'))->toBe(2)
        ->and($all->json('data.includeInternal'))->toBeTrue();
});

it('adds up revenue and refunds in the period', function () {
    [$event, $owner] = customerEvent();
    $plan = EventPlan::where('slug', 'premium')->first();
    $base = ['event_id' => $event->id, 'user_id' => $owner->id, 'event_plan_id' => $plan->id, 'gateway' => 'manual', 'list_price_cents' => 9900, 'currency' => 'USD'];
    EventPurchase::create($base + ['amount_cents' => 7900, 'status' => 'paid', 'paid_at' => now()->subDays(3)]);
    EventPurchase::create($base + ['amount_cents' => 9900, 'status' => 'paid', 'paid_at' => now()->subDays(45)]);
    EventPurchase::create($base + ['amount_cents' => 5000, 'status' => 'refunded', 'paid_at' => now()->subDays(5), 'refunded_at' => now()->subDay()]);

    $kpis = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard?days=30')->json('data.kpis');

    // Gross by the day the money came in (D6): the later-refunded purchase still counts as paid and as revenue.
    expect($kpis['paid'])->toMatchArray(['value' => 2, 'previous' => 1])
        ->and($kpis['revenueCents']['value'])->toBe(12900)
        ->and($kpis['refundedCents']['value'])->toBe(5000);
});

it('follows the accounts of the period down the funnel', function () {
    [$withGuests, $a] = customerEvent('a@example.com');
    Guest::factory()->count(2)->create(['event_id' => $withGuests->id]);
    [$published] = customerEvent('b@example.com', ['published_at' => now(), 'status' => 'published']);
    User::factory()->create(['email' => 'c@example.com']); // signed up, did nothing

    $funnel = collect($this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->json('data.funnel'))->pluck('count', 'key');

    expect($funnel['signups'])->toBe(3)->and($funnel['event'])->toBe(2)->and($funnel['guests'])->toBe(1)->and($funnel['published'])->toBe(1)->and($funnel['paid'])->toBe(0);
});

it('lists what needs attention', function () {
    [$soon] = customerEvent('a@example.com', ['start_date' => now()->addDays(5)]);
    [$big] = customerEvent('b@example.com', ['start_date' => now()->addMonths(3)]); // the factory picks a random date, which may fall in the 14-day window
    Guest::factory()->count(31)->create(['event_id' => $big->id]);
    $stuck = EventPurchase::create(['event_id' => $big->id, 'user_id' => User::where('email', 'b@example.com')->value('id'), 'event_plan_id' => EventPlan::where('slug', 'premium')->value('id'),
        'gateway' => 'fake', 'list_price_cents' => 9900, 'amount_cents' => 9900, 'status' => 'pending']);
    EventPurchase::whereKey($stuck->id)->toBase()->update(['created_at' => now()->subHours(3)]);
    Coupon::create(['code' => 'SOON', 'kind' => 'fixed_price', 'value' => 7900, 'expires_at' => now()->addDays(2)]);

    $types = collect($this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->json('data.attention'))->keyBy('type');

    expect($types->keys()->all())->toEqualCanonicalizing(['stuck_purchases', 'over_free_limit', 'upcoming_draft', 'coupons_ending'])
        ->and($types['upcoming_draft']['examples'][0]['eventId'])->toBe($soon->id);
});

it('lists the upcoming drafts nearest first', function () {
    [$later] = customerEvent('a@example.com', ['start_date' => now()->addDays(10)]);
    [$nearest] = customerEvent('b@example.com', ['start_date' => now()->addDays(2)]);
    [$middle] = customerEvent('c@example.com', ['start_date' => now()->addDays(6)]);

    $examples = collect($this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->json('data.attention'))->firstWhere('type', 'upcoming_draft')['examples'];

    expect(collect($examples)->pluck('eventId')->all())->toBe([$nearest->id, $middle->id, $later->id]);
});

it('rejects a period it does not know', function () {
    $this->actingAs(staff())->getJson('/api/v1/admin/dashboard?days=5')->assertStatus(422);
});

it('gives a value per day for the period and the one before, zeros included', function () {
    $this->travelTo('2026-06-15 15:00:00'); // 11 am in New York, nowhere near a day boundary
    [$event, $owner] = customerEvent();
    $plan = EventPlan::where('slug', 'premium')->first();
    $base = ['event_id' => $event->id, 'user_id' => $owner->id, 'event_plan_id' => $plan->id, 'gateway' => 'manual', 'list_price_cents' => 9900, 'currency' => 'USD', 'status' => 'paid'];
    EventPurchase::create($base + ['amount_cents' => 7900, 'paid_at' => now()->subDays(2)]);
    EventPurchase::create($base + ['amount_cents' => 9900, 'paid_at' => now()->subDays(9)]);

    $series = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard?days=7')->json('data.series');

    expect($series['dates'])->toHaveCount(7)->and($series['dates'][6])->toBe('2026-06-15')
        ->and($series['metrics']['revenueCents']['current'])->toHaveCount(7)
        ->and($series['metrics']['revenueCents']['current'][4])->toBe(7900)      // two days ago
        ->and(array_sum($series['metrics']['revenueCents']['current']))->toBe(7900)
        ->and(array_sum($series['metrics']['revenueCents']['previous']))->toBe(9900)
        ->and($series['metrics']['paid']['current'][4])->toBe(1);
});

it('splits events by type, plan and stage, and lists the next eight weeks', function () {
    customerEvent('a@example.com', ['start_date' => now()->addDays(10)]);
    customerEvent('b@example.com', ['start_date' => now()->addDays(10), 'published_at' => now(), 'status' => 'published', 'invitation_stage' => 'save_the_date']);

    $data = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->json('data');
    $stage = collect($data['mix']['stage'])->pluck('count', 'key');

    expect($data['mix']['type'][0])->toMatchArray(['key' => 'quinceanera', 'count' => 2])
        ->and($stage['draft'])->toBe(1)->and($stage['save_the_date'])->toBe(1)
        ->and($data['upcomingWeeks'])->toHaveCount(8)
        ->and(collect($data['upcomingWeeks'])->sum('draft'))->toBe(1)
        ->and(collect($data['upcomingWeeks'])->sum('published'))->toBe(1);
});

it('leaves the money numbers out for support and keeps them for who manages purchases', function () {
    [$event, $owner] = customerEvent();
    EventPurchase::create(['event_id' => $event->id, 'user_id' => $owner->id, 'event_plan_id' => EventPlan::where('slug', 'premium')->value('id'),
        'gateway' => 'manual', 'list_price_cents' => 9900, 'amount_cents' => 7900, 'status' => 'paid', 'paid_at' => now()]);
    $support = User::factory()->create();
    $support->assignRole('support');

    $asSupport = $this->actingAs($support)->getJson('/api/v1/admin/dashboard')->assertOk();
    $asSuper = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk();

    expect($asSupport->json('data.kpis'))->not->toHaveKeys(['revenueCents', 'refundedCents'])
        ->and($asSupport->json('data.series.metrics'))->not->toHaveKey('revenueCents')
        ->and($asSupport->json('data.kpis.paid.value'))->toBe(1)
        ->and($asSuper->json('data.kpis.revenueCents.value'))->toBe(7900)
        ->and($asSuper->json('data.series.metrics'))->toHaveKey('revenueCents');
});

/** A purchase of the given status, paid/refunded at the given UTC instants. */
function dashPurchase(Events $event, User $owner, array $attrs): EventPurchase
{
    return EventPurchase::create($attrs + ['event_id' => $event->id, 'user_id' => $owner->id, 'event_plan_id' => EventPlan::where('slug', 'premium')->value('id'),
        'gateway' => 'manual', 'list_price_cents' => 9900, 'amount_cents' => 7900, 'currency' => 'USD', 'status' => 'paid']);
}

it('counts the days in the admin zone: a payment at 9 pm in New York belongs to that day, not to the UTC one', function () {
    $this->travelTo('2026-06-16 12:00:00'); // 8 am on the 16th in New York
    [$event, $owner] = customerEvent();
    dashPurchase($event, $owner, ['paid_at' => '2026-06-16 01:00:00']); // 9 pm on the 15th in New York
    dashPurchase($event, $owner, ['paid_at' => '2026-06-16 04:30:00']); // 12:30 am on the 16th in New York

    $data = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard?days=7')->assertOk()->json('data');

    expect($data['timezone'])->toBe('America/New_York')
        ->and($data['series']['dates'][5])->toBe('2026-06-15')->and($data['series']['dates'][6])->toBe('2026-06-16')
        ->and($data['series']['metrics']['paid']['current'][5])->toBe(1)
        ->and($data['series']['metrics']['paid']['current'][6])->toBe(1)
        ->and($data['kpis']['paid']['value'])->toBe(2);
});

it('makes every KPI equal the sum of its series, on the edges of both windows', function () {
    $this->travelTo('2026-06-16 12:00:00');
    // The 7-day window starts on the 10th at 00:00 in New York = 04:00 UTC; one second before is the previous window.
    foreach (['2026-06-10 03:59:59', '2026-06-10 04:00:00', '2026-06-16 12:00:00', '2026-06-17 03:59:59', '2026-06-03 04:00:00'] as $i => $at) {
        [$event, $owner] = customerEvent("edge{$i}@example.com", ['created_at' => $at, 'published_at' => $at, 'status' => 'published']);
        User::whereKey($owner->id)->update(['created_at' => $at]);
        dashPurchase($event, $owner, ['paid_at' => $at, 'amount_cents' => 1000 + $i]);
        dashPurchase($event, $owner, ['status' => 'refunded', 'paid_at' => $at, 'refunded_at' => $at, 'amount_cents' => 500 + $i]);
    }

    $data = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard?days=7')->assertOk()->json('data');

    foreach ($data['kpis'] as $key => $kpi) {
        expect($kpi['value'])->toBe(array_sum($data['series']['metrics'][$key]['current']), "$key current")
            ->and($kpi['previous'])->toBe(array_sum($data['series']['metrics'][$key]['previous']), "$key previous");
    }
    expect($data['kpis']['signups']['value'])->toBe(3)->and($data['kpis']['signups']['previous'])->toBe(2)
        ->and($data['kpis']['refundedCents']['value'])->toBe(501 + 502 + 503);
});

it('treats an unpublished event as a draft in the mix, the weeks and the funnel, but keeps its first publication in the KPI', function () {
    $this->travelTo('2026-06-15 15:00:00');
    [$event] = customerEvent('a@example.com', ['published_at' => '2026-06-14 10:00:00', 'status' => 'draft', 'start_date' => '2026-06-17 18:00:00']);

    $data = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');
    $stage = collect($data['mix']['stage'])->pluck('count', 'key');
    $funnel = collect($data['funnel'])->pluck('count', 'key');
    $week = collect($data['upcomingWeeks'])->firstWhere('weekStart', '2026-06-15');

    expect($stage['draft'])->toBe(1)->and($stage['invitation'])->toBe(0)
        ->and($week)->toMatchArray(['published' => 0, 'draft' => 1])
        ->and($funnel['published'])->toBe(0)
        ->and($data['kpis']['published']['value'])->toBe(1);
});

it('counts a refunded purchase as paid in the funnel and as gross revenue, and the refund on its own line', function () {
    [$event, $owner] = customerEvent();
    dashPurchase($event, $owner, ['status' => 'refunded', 'paid_at' => now()->subDays(2), 'refunded_at' => now()->subDay(), 'amount_cents' => 4000]);

    $data = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

    expect(collect($data['funnel'])->pluck('count', 'key')['paid'])->toBe(1)
        ->and($data['kpis']['revenueCents']['value'])->toBe(4000)->and($data['kpis']['refundedCents']['value'])->toBe(4000)
        ->and(array_sum($data['series']['metrics']['refundedCents']['current']))->toBe(4000);
});

it('leaves archived events out of the usage numbers', function () {
    $this->travelTo('2026-06-15 15:00:00');
    [$live] = customerEvent('a@example.com', ['status' => 'published', 'published_at' => now(), 'start_date' => '2026-06-20 18:00:00']);
    [$archived] = customerEvent('b@example.com', ['status' => 'archived', 'start_date' => '2026-06-20 18:00:00']);
    Guest::factory()->count(2)->create(['event_id' => $live->id, 'rsvp_status' => 'attending']);
    Guest::factory()->count(3)->create(['event_id' => $archived->id, 'rsvp_status' => 'attending']);

    $usage = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.usage');

    expect($usage)->toMatchArray(['guests' => 2, 'attending' => 2, 'answered' => 2, 'liveEvents' => 1, 'upcoming' => 1]);
});

it('starts the eight weeks at the current one without counting the days already gone', function () {
    $this->travelTo('2026-06-18 15:00:00'); // Thursday
    customerEvent('a@example.com', ['start_date' => '2026-06-15 18:00:00']); // Monday, already past
    customerEvent('b@example.com', ['start_date' => '2026-06-19 18:00:00']); // Friday
    customerEvent('c@example.com', ['start_date' => '2026-06-18 20:00:00']); // today

    $weeks = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.upcomingWeeks');

    expect($weeks[0]['weekStart'])->toBe('2026-06-15')->and($weeks[0]['draft'])->toBe(2)->and(collect($weeks)->sum('draft'))->toBe(2);
});

it('isolates a failing block: the others still answer and errors names it', function () {
    [$event] = customerEvent();
    Guest::factory()->create(['event_id' => $event->id]);
    DB::statement('alter table guests rename to guests_gone'); // funnel, usage and attention read guests; the rest must not notice

    $res = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk();

    expect($res->json('data.errors'))->toBe(['funnel' => 'block_failed', 'usage' => 'block_failed', 'attention' => 'block_failed'])
        ->and($res->json('data.funnel'))->toBeNull()->and($res->json('data.usage'))->toBeNull()
        ->and($res->json('data.kpis.eventsCreated.value'))->toBe(1)
        ->and($res->json('data.mix.stage'))->toHaveCount(4)
        ->and($res->json('data.series.dates'))->toHaveCount(30);
});

it('answers errors as an empty object when everything works', function () {
    $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('data.errors', []);
    expect($this->actingAs(staff())->get('/api/v1/admin/dashboard')->getContent())->toContain('"errors":{}');
});

it('does not grow its queries with the number of events and guests', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk();

        return count(DB::getQueryLog());
    };
    $this->travelTo('2026-06-15 15:00:00');
    customerEvent('a@example.com', ['start_date' => '2026-06-20 18:00:00']);
    $admin = staff();
    $this->actingAs($admin)->getJson('/api/v1/admin/dashboard'); // warm: roles and permissions cache
    $few = $count();
    foreach (range(1, 6) as $i) {
        [$e] = customerEvent("n{$i}@example.com", ['start_date' => '2026-06-2' . $i . ' 18:00:00']);
        Guest::factory()->count(3)->create(['event_id' => $e->id]);
    }

    expect($count())->toBe($few);
});

it('keeps the keys the current admin reads', function () {
    $data = $this->actingAs(staff())->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

    expect($data)->toHaveKeys(['days', 'includeInternal', 'generatedAt', 'kpis', 'series', 'funnel', 'mix', 'upcomingWeeks', 'usage', 'attention'])
        ->and($data['kpis'])->toHaveKeys(['signups', 'eventsCreated', 'published', 'paid', 'revenueCents', 'refundedCents'])
        ->and($data['series']['metrics'])->toHaveKeys(['signups', 'eventsCreated', 'published', 'paid', 'revenueCents', 'refundedCents']);
});
