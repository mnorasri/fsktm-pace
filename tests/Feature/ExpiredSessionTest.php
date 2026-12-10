<?php

use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Exercise real CSRF rejection rather than Laravel's test-environment bypass.
    $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make(Encrypter::class)) extends PreventRequestForgery
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });
});

test('expired login forms redirect to a fresh login without retaining passwords', function () {
    $this->withSession(['_token' => 'current-token'])->post(route('login.store'), [
        '_token' => 'expired-token', 'email' => 'student@example.test', 'password' => 'do-not-retain',
    ])->assertStatus(303)->assertRedirect(route('login'))
        ->assertSessionHasErrors('session')->assertSessionMissing('_old_input.password');

    $this->withCookie(config('session.cookie'), session()->getId())->get(route('login'))
        ->assertOk()->assertSee('Your session has expired. Please sign in again.');
    $this->assertGuest();
});

test('expired authenticated forms sign out without applying the requested change', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'name' => 'Original Name']);

    $this->actingAs($admin)->withSession(['_token' => 'current-token'])
        ->put(route('admin.students.update', $student), ['_token' => 'expired-token', 'name' => 'Not saved'])
        ->assertStatus(303)->assertRedirect(route('login'));

    $this->assertGuest();
    expect($student->refresh()->name)->toBe('Original Name');
    $this->get(route('login'))->assertOk();
});

test('JSON requests keep the original 419 instead of receiving a login redirect', function () {
    $this->withSession(['_token' => 'current-token'])->postJson(route('login.store'), [
        '_token' => 'expired-token', 'email' => 'student@example.test', 'password' => 'not-saved',
    ])->assertStatus(419)->assertHeaderMissing('Location');
});

test('valid CSRF tokens still reach normal login validation', function () {
    $this->withSession(['_token' => 'current-token'])->post(route('login.store'), [
        '_token' => 'current-token', 'email' => 'missing@example.test', 'password' => 'invalid-password',
    ])->assertSessionHasErrors('email');
});
