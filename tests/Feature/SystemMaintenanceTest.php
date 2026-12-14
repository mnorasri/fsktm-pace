<?php

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('maintenance is off by default and admins can enable and disable it without losing access', function () {
    $this->get(route('login'))->assertOk();
    $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
    $this->actingAs($admin)->get(route('admin.configs.index'))->assertOk()->assertSee('Maintenance OFF');

    $this->put(route('admin.configs.maintenance'), ['maintenance_enabled' => '1'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(Setting::get('maintenance_enabled'))->toBe('1');
    $this->get(route('admin.configs.index'))->assertOk()->assertSee('Maintenance ON');
    $this->put(route('admin.configs.maintenance'), ['maintenance_enabled' => '0'])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(Setting::get('maintenance_enabled'))->toBe('0');
    $this->post(route('logout'))->assertRedirect();
    $this->get(route('login'))->assertOk();
});

test('guests see the maintenance page with admin recovery access', function (string $path) {
    Setting::put('maintenance_enabled', '1');

    $this->get($path)->assertServiceUnavailable()
        ->assertSee('Sorry! FSKTM PACE Under Maintenance.')->assertSee('We will be back online shortly.')
        ->assertSee(route('admin.login'))->assertHeader('Retry-After', '60');
})->with(['/', '/login', '/student', '/advisor']);

test('maintenance blocks every non admin role including existing sessions and write requests', function (string $role, bool $hod) {
    Setting::put('maintenance_enabled', '1');
    $user = User::factory()->create(['role' => $role, 'is_hod' => $hod, 'phone' => '0123456789']);

    $this->actingAs($user)->get(route('profile'))->assertServiceUnavailable();
    $this->put(route('profile.update'), ['name' => 'Changed', 'phone' => '999'])
        ->assertServiceUnavailable();

    expect($user->fresh()->phone)->toBe('0123456789');
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
})->with([['student', false], ['advisor', false], ['advisor', true]]);

test('maintenance returns a 503 JSON response for API and JSON requests', function (string $path) {
    Setting::put('maintenance_enabled', '1');

    $this->getJson($path)->assertServiceUnavailable()
        ->assertJsonPath('message', 'Sorry! FSKTM PACE Under Maintenance. We will be back online shortly.')
        ->assertHeader('Retry-After', '60');
})->with(['/profile', '/api/artifacts/test/public/data/students']);

test('a signed out admin can log in through recovery access and turn maintenance off', function () {
    Setting::put('maintenance_enabled', '1');
    $admin = User::factory()->create(['role' => 'admin', 'password' => 'SecureAdminPass!123']);
    $this->get(route('admin.login'))->assertOk()
        ->assertSee('System Admin sign in')->assertSee(route('admin.login.store'));

    $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'SecureAdminPass!123'])
        ->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($admin);
    $this->put(route('admin.configs.maintenance'), ['maintenance_enabled' => '0'])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(Setting::get('maintenance_enabled'))->toBe('0');
});

test('admin recovery login cannot authenticate a non admin even with correct credentials', function () {
    Setting::put('maintenance_enabled', '1');
    $student = User::factory()->create(['role' => 'student', 'password' => 'SecureStudentPass!123']);

    $this->post(route('admin.login.store'), ['email' => $student->email, 'password' => 'SecureStudentPass!123'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    $this->post(route('login.store'), ['email' => $student->email, 'password' => 'SecureStudentPass!123'])
        ->assertServiceUnavailable();
    $this->assertGuest();
});

test('invalid or deactivated admin credentials cannot bypass maintenance', function (bool $active) {
    Setting::put('maintenance_enabled', '1');
    $admin = User::factory()->create([
        'role' => 'admin', 'status' => $active ? 'active' : 'inactive',
        'password' => 'SecureAdminPass!123',
    ]);

    $this->post(route('admin.login.store'), [
        'email' => $admin->email,
        'password' => $active ? 'WrongPassword!123' : 'SecureAdminPass!123',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(Setting::get('maintenance_enabled'))->toBe('1');
})->with([true, false]);

test('guests cannot change maintenance settings', function () {
    $this->put(route('admin.configs.maintenance'), ['maintenance_enabled' => '1'])
        ->assertRedirect(route('login'));

    expect(Setting::get('maintenance_enabled'))->toBeNull();
});

test('only system admins can change maintenance settings', function (string $role, bool $hod) {
    $user = User::factory()->create(['role' => $role, 'is_hod' => $hod]);

    $this->actingAs($user)->put(route('admin.configs.maintenance'), ['maintenance_enabled' => '1'])
        ->assertForbidden();

    expect(Setting::get('maintenance_enabled'))->toBeNull();
})->with([['student', false], ['advisor', false], ['advisor', true]]);

test('invalid maintenance settings do not enable maintenance', function (mixed $value) {
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->put(route('admin.configs.maintenance'), ['maintenance_enabled' => $value])
        ->assertSessionHasErrors('maintenance_enabled');

    expect(Setting::get('maintenance_enabled'))->toBeNull();
})->with([null, 'enabled', [['1']]]);
