<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the login page displays the PACE name expansion and tagline', function () {
    config(['app.name' => 'FSKTM PACE']);

    $this->get(route('login'))
        ->assertOk()
        ->assertSee('<title>Sign in · FSKTM PACE</title>', false)
        ->assertSee('Planning, Advising & Course Enrolment')
        ->assertSee('Guided Planning. Integrated Advising. Streamlined Enrolment.')
        ->assertDontSee('Academic Curriculum Load')
        ->assertDontSee('Curriculum Load System');
});

test('the authenticated layout displays the new branding in its title sidebar and footer', function () {
    config(['app.name' => 'FSKTM PACE']);
    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'branding-advisor']);

    $this->actingAs($advisor)->get(route('advisor.dashboard'))
        ->assertOk()
        ->assertSee('<title>My Supervisees · FSKTM PACE</title>', false)
        ->assertSee('FSKTM PACE · Planning, Advising & Course Enrolment')
        ->assertDontSee('Academic Curriculum Load')
        ->assertDontSee('Curriculum Load System');
});
