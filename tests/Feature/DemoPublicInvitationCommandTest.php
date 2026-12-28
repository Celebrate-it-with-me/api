<?php

use App\Models\Events;
use App\Models\EventUserRole;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function demoCounts(): array
{
    return [
        Events::withTrashed()->count(), Guest::withTrashed()->count(), User::count(),
        DB::table('event_locations')->count(), DB::table('timelines')->count(), DB::table('event_user_roles')->count(),
    ];
}

it('creates the sample event, owner and guest on an empty database', function () {
    $this->artisan('demo:public-invitation')->assertSuccessful();

    $event = Events::where('custom_url_slug', 'xv-de-valentina')->firstOrFail();
    $owner = User::where('email', 'demo@quinvite.com')->firstOrFail();
    $guest = Guest::where('event_id', $event->id)->firstOrFail();

    expect($event->status)->toBe('published')
        ->and($event->event_name)->toBe('Los XV de Valentina')
        ->and($event->start_date->toDateString())->toBe('2027-06-12')
        ->and($event->start_date->isSaturday())->toBeTrue()
        ->and($event->template->slug)->toBe('classic-quinceanera')
        ->and($event->eventType->slug)->toBe('quinceanera')
        ->and($guest->code)->toBe('VAL001')
        ->and($guest->parent_id)->toBeNull()
        ->and($guest->phone)->toBeNull()
        ->and($owner->hasRole('appUser'))->toBeTrue()
        ->and($owner->hasAnyRole(['superadmin', 'support']))->toBeFalse()
        ->and(EventUserRole::where(['event_id' => $event->id, 'user_id' => $owner->id, 'role_id' => Role::where('name', 'owner')->value('id')])->exists())->toBeTrue()
        ->and(DB::table('event_locations')->where('event_id', $event->id)->pluck('type')->sort()->values()->all())->toBe(['ceremony', 'reception'])
        ->and(DB::table('timelines')->where('event_id', $event->id)->count())->toBe(5);
});

it('gives the owner a random password nobody can use', function () {
    $this->artisan('demo:public-invitation')->assertSuccessful();

    $owner = User::where('email', 'demo@quinvite.com')->firstOrFail();

    expect(Hash::check('password', $owner->password))->toBeFalse()
        ->and(strlen($owner->password))->toBeGreaterThan(40);
});

it('is idempotent and restores what drifted on a second run', function () {
    $this->artisan('demo:public-invitation')->assertSuccessful();
    $before = demoCounts();
    $password = User::where('email', 'demo@quinvite.com')->value('password');

    $event = Events::where('custom_url_slug', 'xv-de-valentina')->firstOrFail();
    $event->update(['event_name' => 'Cambiado', 'status' => 'draft']);
    $event->delete();
    Guest::where('event_id', $event->id)->first()->delete();

    $this->artisan('demo:public-invitation')->assertSuccessful();

    expect(demoCounts())->toBe($before)
        ->and(Events::where('custom_url_slug', 'xv-de-valentina')->first())
        ->event_name->toBe('Los XV de Valentina')->status->toBe('published')
        ->and(Guest::where('code', 'VAL001')->count())->toBe(1)
        ->and(User::where('email', 'demo@quinvite.com')->value('password'))->toBe($password);
});

it('does not touch anything else in the database', function () {
    $other = Events::factory()->create(['custom_url_slug' => 'otra-fiesta', 'event_name' => 'Otra fiesta']);
    $guest = Guest::factory()->create(['event_id' => $other->id, 'code' => 'VAL001', 'parent_id' => null, 'name' => 'Ajena']);
    $user = User::factory()->create(['name' => 'Ajena']);

    $this->artisan('demo:public-invitation')->assertSuccessful();

    expect($other->fresh()->event_name)->toBe('Otra fiesta')
        ->and($guest->fresh()->name)->toBe('Ajena')
        ->and($user->fresh()->name)->toBe('Ajena')
        ->and(Guest::where('code', 'VAL001')->count())->toBe(2);
});

it('refuses a slug that belongs to another account and changes nothing', function () {
    $foreign = Events::factory()->create(['custom_url_slug' => 'xv-de-valentina', 'event_name' => 'De otra persona']);
    $someone = User::factory()->create();
    EventUserRole::create(['event_id' => $foreign->id, 'user_id' => $someone->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
    $before = demoCounts();

    $this->artisan('demo:public-invitation')
        ->expectsOutputToContain('pertenece a otra cuenta')
        ->assertFailed();

    expect(demoCounts())->toBe($before)
        ->and($foreign->fresh()->event_name)->toBe('De otra persona');
});

it('refuses a slug with no owner at all', function () {
    Events::factory()->create(['custom_url_slug' => 'xv-de-valentina']);

    $this->artisan('demo:public-invitation')->assertFailed();

    expect(User::where('email', 'demo@quinvite.com')->exists())->toBeFalse();
});

it('refuses an owner account that is staff', function () {
    $staff = User::factory()->create(['email' => 'demo@quinvite.com']);
    $staff->assignRole('support');

    $this->artisan('demo:public-invitation')->expectsOutputToContain('staff')->assertFailed();

    expect(Events::where('custom_url_slug', 'xv-de-valentina')->exists())->toBeFalse();
});

it('requires --force in production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('demo:public-invitation')->expectsOutputToContain('--force')->assertFailed();
    expect(Events::where('custom_url_slug', 'xv-de-valentina')->exists())->toBeFalse();

    $this->artisan('demo:public-invitation', ['--force' => true])->assertSuccessful();
    expect(Events::where('custom_url_slug', 'xv-de-valentina')->exists())->toBeTrue();
});

it('uses the slug, code and owner from config', function () {
    config(['quinvite.demo' => ['slug' => 'xv-de-prueba', 'code' => 'ab 12', 'owner_email' => 'Muestra@Quinvite.com']]);

    $this->artisan('demo:public-invitation')->assertSuccessful();

    expect(Events::where('custom_url_slug', 'xv-de-prueba')->exists())->toBeTrue()
        ->and(Guest::where('code', 'AB12')->exists())->toBeTrue()
        ->and(User::where('email', 'muestra@quinvite.com')->exists())->toBeTrue();
});

it('fails when the configuration is empty', function () {
    config(['quinvite.demo.slug' => '']);

    $this->artisan('demo:public-invitation')->assertFailed();
});

it('fails clearly when the reference data is missing', function () {
    DB::table('event_plans')->where('slug', 'premium')->update(['slug' => 'premium-x']);

    $this->artisan('demo:public-invitation')->expectsOutputToContain('datos de referencia')->assertFailed();
});

it('accepts a template key and rejects an unknown one', function () {
    $this->artisan('demo:public-invitation', ['--template' => 'no-existe'])
        ->expectsOutputToContain('Disponibles: classic-quinceanera')
        ->assertFailed();
    expect(Events::where('custom_url_slug', 'xv-de-valentina')->exists())->toBeFalse();

    // The wedding template does not fit a quince.
    $this->artisan('demo:public-invitation', ['--template' => 'classic-wedding'])->assertFailed();

    $this->artisan('demo:public-invitation', ['--template' => 'classic-quinceanera'])->assertSuccessful();
});

it('serves the public invitation by slug and code after running', function () {
    $this->artisan('demo:public-invitation')->assertSuccessful();

    $response = $this->getJson('/api/v1/app/invitation/xv-de-valentina/VAL001')->assertOk();

    expect($response->json('data.guest.name'))->toBe('Rosa Fernández')
        ->and($response->json('data.theme.name'))->toBe('classic')
        ->and(collect($response->json('data.sections'))->pluck('type')->all())->toContain('cover', 'locations', 'itinerary', 'dress_code', 'rsvp');

    $this->getJson('/api/v1/app/invitation/xv-de-valentina/access')->assertOk()->assertJsonPath('data.organizer_name', 'Quinvite');
    $this->getJson('/api/v1/app/invitation/xv-de-valentina/NOPE00')->assertNotFound();
});
