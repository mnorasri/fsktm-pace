<?php

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('admins can configure a persistent version which overrides the default across login and portal footers', function () {
    config(['app.version' => '1.0.0']);
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->put(route('admin.configs.version'), ['app_version' => '2.1.0-beta.1'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(Setting::get('app_version'))->toBe('2.1.0-beta.1');
    $this->get(route('admin.configs.index'))->assertOk()
        ->assertSee('Application Version')->assertSee('value="2.1.0-beta.1"', false)
        ->assertSee('aria-label="Application version">v2.1.0-beta.1</span>', false);
    $this->post(route('logout'));
    $this->get(route('login'))->assertOk()
        ->assertSee('aria-label="Application version">v2.1.0-beta.1</span>', false);
});

test('invalid application versions are rejected without replacing the saved version', function (mixed $version) {
    Setting::put('app_version', '1.0.0');
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->put(route('admin.configs.version'), ['app_version' => $version])
        ->assertSessionHasErrors('app_version');

    expect(Setting::get('app_version'))->toBe('1.0.0');
})->with([null, '', 'v1.2.3', '1.2', '<script>alert(1)</script>', str_repeat('1', 51), [['1.2.3']]]);

test('application version configuration is restricted to system admins', function (string $role, bool $hod) {
    $user = User::factory()->create(['role' => $role, 'is_hod' => $hod]);

    $this->actingAs($user)->put(route('admin.configs.version'), ['app_version' => '9.9.9'])->assertForbidden();

    expect(Setting::get('app_version'))->toBeNull();
})->with([['student', false], ['advisor', false], ['advisor', true]]);

test('the login footer displays the configured application version', function () {
    config(['app.version' => '2.4.1']);

    $this->get(route('login'))->assertOk()
        ->assertSee('aria-label="Application version">v2.4.1</span>', false);
});

test('every authenticated portal footer displays the same configured application version', function (string $role) {
    config(['app.version' => '2.4.1']);
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->get(route('profile'))->assertOk()
        ->assertSee('aria-label="Application version">v2.4.1</span>', false);
})->with(['admin', 'advisor', 'student']);
