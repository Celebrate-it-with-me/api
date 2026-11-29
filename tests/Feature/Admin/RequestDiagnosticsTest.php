<?php

use App\Models\User;
use App\Support\AdminPermissions;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

const DIAG_URL = '/api/v1/admin/diagnostics/request';

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    User::role(AdminPermissions::STAFF_ROLES)->get()->each(fn (User $u) => $u->syncRoles([]));
});

afterEach(fn () => Request::setTrustedProxies([], 0)); // static state must not leak into other tests

function diagStaff(string $role): User
{
    $u = User::factory()->create();
    $u->assignRole($role);

    return $u;
}

it('is closed to guests, non-staff and support; only the superadmin reads it', function () {
    $this->getJson(DIAG_URL)->assertUnauthorized();
    $this->actingAs(User::factory()->create())->getJson(DIAG_URL)->assertForbidden();
    $this->actingAs(diagStaff(AdminPermissions::SUPPORT))->getJson(DIAG_URL)->assertForbidden();
    $this->actingAs(diagStaff(AdminPermissions::SUPERADMIN))->getJson(DIAG_URL)->assertOk();
});

it('returns the connection facts and the forwarded headers, and nothing else', function () {
    config(['app.trusted_proxies' => '']);

    $res = $this->actingAs(diagStaff(AdminPermissions::SUPERADMIN))
        ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'Cookie' => 'secret=1', 'X-Other' => 'nope'])
        ->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->getJson(DIAG_URL)->assertOk();

    expect(array_keys($res->json()))->toEqualCanonicalizing(['ip', 'ips', 'isSecure', 'scheme', 'host', 'forwarded']);
    // No proxy trusted: the connection's address wins and the headers are only reported.
    $res->assertJsonPath('ip', '10.0.0.5')
        ->assertJsonPath('isSecure', false)
        ->assertJsonPath('scheme', 'http')
        ->assertJsonPath('forwarded', ['x-forwarded-for' => '203.0.113.9', 'x-forwarded-proto' => 'https']);
    expect($res->getContent())->not->toContain('secret=1')->not->toContain('nope')->not->toContain('Bearer');
});

it('reports the client IP and scheme from X-Forwarded-* when TRUSTED_PROXIES covers the balancer', function () {
    config(['app.trusted_proxies' => '10.0.0.0/8']);

    $this->actingAs(diagStaff(AdminPermissions::SUPERADMIN))
        ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'api.staging.quinvite.com'])
        ->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->getJson(DIAG_URL)->assertOk()
        ->assertJsonPath('ip', '203.0.113.9')
        ->assertJsonPath('ips', ['203.0.113.9'])
        ->assertJsonPath('isSecure', true)
        ->assertJsonPath('scheme', 'https')
        ->assertJsonPath('host', 'api.staging.quinvite.com');
});

it('is out of reach of an impersonation token (the admin middleware refuses it)', function () {
    $owner = User::factory()->create();

    $this->withToken($owner->createToken('impersonation')->plainTextToken)->getJson(DIAG_URL)->assertForbidden();
});
