<?php

use App\Models\Setting;
use App\Models\User;
use App\Support\RegistrationSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeScheduleAdmin(): User
{
    return User::factory()->create(['role' => 'admin']);
}

test('an administrator can save both registration cutoffs', function () {
    $admin = makeScheduleAdmin();

    $this->actingAs($admin)
        ->put(route('admin.configs.schedule'), [
            'offering_cutoff_date' => '2026-12-01',
            'registration_cutoff_date' => '2026-12-15',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(RegistrationSchedule::offeringCutoff()?->toDateString())->toBe('2026-12-01')
        ->and(RegistrationSchedule::registrationCutoff()?->toDateString())->toBe('2026-12-15');
});

test('an administrator can save display and clear the advisor approval cutoff independently', function () {
    $admin = makeScheduleAdmin();
    $this->actingAs($admin)->put(route('admin.configs.schedule'), [
        'offering_cutoff_date' => '2026-12-01', 'registration_cutoff_date' => '2026-12-15',
        'advisor_approval_cutoff_date' => '2026-12-20',
    ])->assertSessionHasNoErrors();

    expect(RegistrationSchedule::advisorApprovalCutoff()?->toDateString())->toBe('2026-12-20');
    $this->get(route('admin.configs.index'))->assertOk()
        ->assertSee('Advisors approval cutoff date')->assertSee('20/12/2026');
    $this->get(route('profile'))->assertOk()->assertSee('Advisors approval:')->assertSee('20 Dec 2026');

    $this->put(route('admin.configs.schedule'), [
        'offering_cutoff_date' => '2026-12-01', 'registration_cutoff_date' => '2026-12-15',
        'advisor_approval_cutoff_date' => '',
    ])->assertSessionHasNoErrors();
    expect(RegistrationSchedule::advisorApprovalCutoff())->toBeNull();
    expect(RegistrationSchedule::registrationCutoff()?->toDateString())->toBe('2026-12-15');
});

test('advisor approval cutoff rejects invalid dates and dates before student registration closes', function (string $date) {
    $this->actingAs(makeScheduleAdmin())->put(route('admin.configs.schedule'), [
        'offering_cutoff_date' => '2026-12-01', 'registration_cutoff_date' => '2026-12-15',
        'advisor_approval_cutoff_date' => $date,
    ])->assertSessionHasErrors('advisor_approval_cutoff_date');

    expect(RegistrationSchedule::advisorApprovalCutoff())->toBeNull();
})->with(['2026-12-14', 'not-a-date', '2026-02-30']);

test('the registration cutoff can be cleared to keep that side open', function () {
    $admin = makeScheduleAdmin();

    Setting::put(RegistrationSchedule::OFFERING_CUTOFF_KEY, '2026-12-01');
    Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, '2026-12-15');

    $this->actingAs($admin)
        ->put(route('admin.configs.schedule'), [
            'offering_cutoff_date' => '2026-12-01',
            'registration_cutoff_date' => '',
        ])
        ->assertSessionHasNoErrors();

    expect(RegistrationSchedule::registrationCutoff())->toBeNull()
        ->and(RegistrationSchedule::offeringCutoff()?->toDateString())->toBe('2026-12-01');
});

test('the registration cutoff cannot fall before the offering cutoff', function () {
    $admin = makeScheduleAdmin();

    $this->actingAs($admin)
        ->put(route('admin.configs.schedule'), [
            'offering_cutoff_date' => '2026-12-15',
            'registration_cutoff_date' => '2026-12-01',
        ])
        ->assertSessionHasErrors('registration_cutoff_date');

    expect(RegistrationSchedule::offeringCutoff())->toBeNull()
        ->and(RegistrationSchedule::registrationCutoff())->toBeNull();
});

test('the configs page shows the saved cutoffs', function () {
    $admin = makeScheduleAdmin();

    Setting::put(RegistrationSchedule::OFFERING_CUTOFF_KEY, '2026-12-01');
    Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, '2026-12-15');

    $this->actingAs($admin)
        ->get(route('admin.configs.index'))
        ->assertOk()
        ->assertSee('Registration Schedule')
        ->assertSee('01/12/2026')
        ->assertSee('15/12/2026');
});

test('schedule accepts day month year dates and stores unambiguous ISO dates across year boundaries', function () {
    $this->actingAs(makeScheduleAdmin())->put(route('admin.configs.schedule'), [
        'offering_cutoff_date' => '25/12/2026',
        'registration_cutoff_date' => '05/01/2027',
        'advisor_approval_cutoff_date' => '10/01/2027',
    ])->assertSessionHasNoErrors();

    expect(Setting::get(RegistrationSchedule::OFFERING_CUTOFF_KEY))->toBe('2026-12-25');
    expect(Setting::get(RegistrationSchedule::REGISTRATION_CUTOFF_KEY))->toBe('2027-01-05');
    expect(Setting::get(RegistrationSchedule::ADVISOR_APPROVAL_CUTOFF_KEY))->toBe('2027-01-10');
    $this->get(route('admin.configs.index'))->assertOk()
        ->assertSee('value="25/12/2026"', false)
        ->assertSee('value="05/01/2027"', false)
        ->assertSee('value="10/01/2027"', false)
        ->assertSee('type="date" id="offering_cutoff_date" name="offering_cutoff_date" value="2026-12-25"', false)
        ->assertSee('type="date" id="registration_cutoff_date" name="registration_cutoff_date" value="2027-01-05"', false)
        ->assertSee('type="date" id="advisor_approval_cutoff_date" name="advisor_approval_cutoff_date" value="2027-01-10"', false)
        ->assertSee('data-calendar-clear', false)
        ->assertSee('placeholder="dd/mm/yyyy"', false);
});

test('day month year schedule inputs reject impossible dates and incorrect chronological order', function (string $offering, string $registration, string $approval, string $error) {
    $this->actingAs(makeScheduleAdmin())->put(route('admin.configs.schedule'), [
        'offering_cutoff_date' => $offering,
        'registration_cutoff_date' => $registration,
        'advisor_approval_cutoff_date' => $approval,
    ])->assertSessionHasErrors($error);

    expect(RegistrationSchedule::offeringCutoff())->toBeNull();
})->with([
    'invalid calendar date' => ['31/02/2026', '15/12/2026', '20/12/2026', 'offering_cutoff_date'],
    'registration too early' => ['15/12/2026', '01/12/2026', '20/12/2026', 'registration_cutoff_date'],
    'approval too early' => ['01/12/2026', '15/12/2026', '14/12/2026', 'advisor_approval_cutoff_date'],
    'invalid month' => ['01/12/2026', '15/12/2026', '20/13/2026', 'advisor_approval_cutoff_date'],
]);

test('every portal shows the schedule in the top bar', function () {
    Setting::put(RegistrationSchedule::OFFERING_CUTOFF_KEY, now()->addDay()->toDateString());
    Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, now()->addDays(10)->toDateString());

    $student = User::factory()->create(['role' => 'student']);
    $lecturer = User::factory()->create(['role' => 'advisor']);

    foreach ([$student, $lecturer] as $user) {
        $this->actingAs($user)
            ->get(route('profile'))
            ->assertOk()
            ->assertSee('Course offering by Head of Program:')
            ->assertSee(now()->addDay()->format('d M Y'))
            ->assertSee('Student registration:')
            ->assertSee(now()->addDays(10)->format('d M Y'));
    }
});
