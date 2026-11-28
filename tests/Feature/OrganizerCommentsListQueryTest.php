<?php

use App\Http\Services\EventComment\EventCommentService;
use App\Models\EventComment;
use App\Models\EventPlan;
use App\Models\Events;
use App\Models\EventType;
use App\Models\EventUserRole;
use App\Models\Guest;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

function listFixture(): array
{
    $event = Events::factory()->create([
        'event_type_id' => EventType::where('slug', 'quinceanera')->value('id'),
        'event_plan_id' => EventPlan::where('slug', 'premium')->value('id'),
        'status' => 'draft',
    ]);
    $members = [];
    foreach (['owner', 'editor', 'viewer'] as $role) {
        $members[$role] = User::factory()->create(['name' => $role === 'owner' ? 'Marisol Ñandú' : ucfirst($role) . ' Person']);
        EventUserRole::create([
            'event_id' => $event->id, 'user_id' => $members[$role]->id,
            'role_id' => Role::where('name', $role)->value('id'),
        ]);
    }
    $members['stranger'] = User::factory()->create();

    $guest = Guest::factory()->create(['event_id' => $event->id, 'name' => 'Abuela Rosa']);
    $make = function (string $text, array $attrs, $author, int $daysAgo) use ($event) {
        $c = EventComment::create(array_merge([
            'event_id' => $event->id,
            'authorable_type' => $author->getMorphClass(), 'authorable_id' => $author->id,
            'comment' => $text, 'status' => 'visible', 'is_pinned' => false, 'is_favorite' => false,
        ], $attrs));
        $c->forceFill(['created_at' => Carbon::now()->subDays($daysAgo)])->save();

        return $c;
    };

    $c = [
        'old_pinned' => $make('Felicidades 100% hermosa', ['is_pinned' => true], $guest, 5),
        'fav' => $make('Un abrazo grande', ['is_favorite' => true], $guest, 3),
        'hidden' => $make('Oculto', ['status' => 'hidden'], $members['owner'], 2),
        'pending' => $make('Pendiente de revisar', ['status' => 'pending_review'], $guest, 1),
        'staff' => $make('Moderado', ['hidden_at' => now()], $guest, 1),
    ];

    return [$event, $members, $c, "/api/v1/app/event/{$event->id}/comments/paginated"];
}

function listIds($response): array
{
    return collect($response->json('data'))->pluck('id')->all();
}

it('lists pinned first, then newest by default and oldest on request', function () {
    [$event, $m, $c, $url] = listFixture();
    $guest = Guest::factory()->create(['event_id' => $event->id]);
    $newPinned = EventComment::create([
        'event_id' => $event->id, 'authorable_type' => $guest->getMorphClass(), 'authorable_id' => $guest->id,
        'comment' => 'Fijado reciente', 'status' => 'visible', 'is_pinned' => true, 'is_favorite' => false,
    ]);
    $newPinned->forceFill(['created_at' => Carbon::now()->subDay()])->save();

    $ids = listIds($this->actingAs($m['owner'])->getJson($url)->assertOk());
    expect($ids)->toBe([
        $newPinned->id, $c['old_pinned']->id, $c['pending']->id, $c['hidden']->id, $c['fav']->id,
    ]);

    $ids = listIds($this->actingAs($m['owner'])->getJson("$url?sort=oldest")->assertOk());
    expect($ids)->toBe([
        $c['old_pinned']->id, $newPinned->id, $c['fav']->id, $c['hidden']->id, $c['pending']->id,
    ]);
});

it('keeps pinned-first order stable across pages without gaps or duplicates', function () {
    [, $m, , $url] = listFixture();

    foreach (['newest', 'oldest'] as $sort) {
        $full = listIds($this->actingAs($m['owner'])->getJson("$url?sort=$sort&perPage=50")->assertOk());
        $paged = [];
        foreach ([1, 2, 3] as $page) {
            $paged = array_merge($paged, listIds(
                $this->actingAs($m['owner'])->getJson("$url?sort=$sort&perPage=2&page=$page")->assertOk()
            ));
        }
        expect($paged)->toBe($full)->and(array_unique($paged))->toHaveCount(count($paged));
    }
});

it('filters by status, pinned and favorite', function () {
    [, $m, $c, $url] = listFixture();
    $get = fn ($q) => listIds($this->actingAs($m['owner'])->getJson("$url?$q")->assertOk());

    expect($get('status=hidden'))->toBe([$c['hidden']->id])
        ->and($get('status=pending_review'))->toBe([$c['pending']->id])
        ->and($get('status=visible'))->toBe([$c['old_pinned']->id, $c['fav']->id])
        ->and($get('pinned=1'))->toBe([$c['old_pinned']->id])
        ->and($get('pinned=0'))->toHaveCount(3)
        ->and($get('favorite=1'))->toBe([$c['fav']->id])
        ->and($get('favorite=0'))->toHaveCount(3)
        ->and($get('status=visible&favorite=1'))->toBe([$c['fav']->id]);
});

it('searches message and guest or user author names, ignoring case', function () {
    [, $m, $c, $url] = listFixture();
    $get = fn ($q) => listIds($this->actingAs($m['owner'])->getJson($url . '?' . http_build_query(['search' => $q]))->assertOk());

    expect($get('ABRAZO'))->toBe([$c['fav']->id])
        ->and($get('abuela'))->toBe([$c['old_pinned']->id, $c['pending']->id, $c['fav']->id])
        ->and($get('marisol'))->toBe([$c['hidden']->id])
        ->and($get('  100%  '))->toBe([$c['old_pinned']->id])
        ->and($get('%'))->toBe([$c['old_pinned']->id])
        ->and($get('nadie'))->toBe([])
        ->and($get('Moderado'))->toBe([]);
});

it('ignores a blank search', function () {
    [, $m, , $url] = listFixture();
    expect(listIds($this->actingAs($m['owner'])->getJson("$url?search=%20%20")->assertOk()))->toHaveCount(4);
});

it('returns event-wide counts that ignore every filter and exclude staff-hidden', function () {
    [, $m, , $url] = listFixture();
    $expected = ['total' => 4, 'visible' => 2, 'hidden' => 1, 'pendingReview' => 1, 'pinned' => 1, 'favorites' => 1];

    $this->actingAs($m['owner'])->getJson($url)->assertOk()->assertJsonPath('meta.counts', $expected);
    $r = $this->actingAs($m['owner'])->getJson("$url?status=hidden&pinned=0&search=oculto&perPage=1")->assertOk();
    expect($r->json('meta.counts'))->toBe($expected)
        ->and($r->json('meta.total'))->toBe(1)
        ->and($r->json())->toHaveKeys(['data', 'links']);
});

it('counts in a single aggregate query', function () {
    [$event] = listFixture();
    DB::enableQueryLog();
    app(EventCommentService::class)->countsForEvent($event);
    expect(DB::getQueryLog())->toHaveCount(1);
});

it('rejects invalid values with 422 and enforces the perPage range', function () {
    [, $m, , $url] = listFixture();
    foreach (['status=nope', 'pinned=maybe', 'favorite=x', 'sort=pinned', 'perPage=0', 'perPage=51', 'perPage=abc', 'page=0', 'search=' . str_repeat('a', 101)] as $q) {
        $this->actingAs($m['owner'])->getJson("$url?$q")->assertUnprocessable();
    }
    expect($this->actingAs($m['owner'])->getJson("$url?perPage=50")->assertOk()->json('meta.per_page'))->toBe(50)
        ->and($this->actingAs($m['owner'])->getJson("$url?perPage=2")->json('data'))->toHaveCount(2);
});

it('keeps the public invitation list pinned first', function () {
    [$event, , $c] = listFixture();
    $c['fav']->update(['is_pinned' => false]);
    $c['old_pinned']->update(['is_pinned' => true]);
    $ids = app(EventCommentService::class)->listPublicForEvent($event)->pluck('id')->all();

    expect($ids)->toBe([$c['old_pinned']->id, $c['fav']->id]);
});

it('lets owner, editor and viewer read the list and hides it from a stranger', function () {
    [, $m, , $url] = listFixture();
    foreach (['owner', 'editor', 'viewer'] as $role) {
        $this->actingAs($m[$role])->getJson($url)->assertOk()->assertJsonStructure(['meta' => ['counts']]);
    }
    $this->actingAs($m['stranger'])->getJson($url)->assertNotFound();
});

it('searches ignoring accents and case in both directions', function () {
    [$event, $m, , $url] = listFixture();
    $guest = Guest::factory()->create(['event_id' => $event->id, 'name' => 'Familia Pérez']);
    $mk = fn ($text, $author) => EventComment::create([
        'event_id' => $event->id, 'authorable_type' => $author->getMorphClass(), 'authorable_id' => $author->id,
        'comment' => $text, 'status' => 'visible',
    ]);
    $perez = $mk('Saludos', $guest);
    $nino = $mk('Qué lindo niño', $m['owner']);
    $upper = $mk('perez llegará tarde', $m['owner']);
    $get = fn ($q) => listIds($this->actingAs($m['owner'])->getJson($url . '?' . http_build_query(['search' => $q]))->assertOk());

    expect($get('perez'))->toContain($perez->id, $upper->id)
        ->and($get('PÉREZ'))->toContain($perez->id, $upper->id)
        ->and($get('nino'))->toBe([$nino->id])
        ->and($get('NIÑO'))->toBe([$nino->id])
        ->and($get('ñandu'))->toHaveCount(count($get('Ñandú')));
});

it('exposes the creation time as ISO in the list and in the toggle response', function () {
    [, $m, $c, $url] = listFixture();
    $iso = fn ($comment) => $comment->fresh()->created_at->toISOString();

    $row = collect($this->actingAs($m['owner'])->getJson($url)->assertOk()->json('data'))->firstWhere('id', $c['fav']->id);
    expect($row['createdAtIso'])->toBe($iso($c['fav']))
        ->and(Carbon::parse($row['createdAtIso'])->equalTo($c['fav']->fresh()->created_at))->toBeTrue()
        ->and($row['createdAt'])->toBe($c['fav']->fresh()->created_at->diffForHumans());

    $toggled = $this->actingAs($m['owner'])->patchJson(str_replace('/paginated', "/{$c['fav']->id}/pin", $url))->assertOk();
    expect($toggled->json('data.createdAtIso'))->toBe($iso($c['fav']));
});
