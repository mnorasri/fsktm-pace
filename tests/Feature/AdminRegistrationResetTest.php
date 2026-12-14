<?php

use App\Models\Course;
use App\Models\CourseOfferingRequest;
use App\Models\Offering;
use App\Models\PreRegistration;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\StudyPlanEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('students by PAK advisor has admin registration edit and confirmed reset controls and preserves the selected group', function (bool $unassigned) {
    [$admin, $student, , , $registration, $submission] = registrationResetContext();
    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'PAK-RESET']);
    if (! $unassigned) {
        $student->update(['advisor_id' => $advisor->staff_id]);
    }
    $filters = ['advisor' => $unassigned ? 'none' : $advisor->id, 'search' => 'PAK'];
    $this->actingAs($admin)->get(route('admin.students.by-advisor', $filters))->assertOk()
        ->assertSee(route('admin.students.registration.edit', $student), false)
        ->assertSee('data-modal-open="reset-registration-'.$student->id.'"', false)
        ->assertSee('name="confirm_reset"', false)
        ->assertSee('name="return_to" value="by-advisor"', false);
    $this->assertModelExists($registration);

    $this->delete(route('admin.students.reset-registration', $student), [
        'confirm_reset' => '1', 'session' => '20262027', 'semester' => '2',
        'return_to' => 'by-advisor', 'return_filters' => $filters,
    ])->assertRedirect(route('admin.students.by-advisor', $filters))->assertSessionHasNoErrors();

    $this->assertModelMissing($registration);
    $this->assertModelMissing($submission);
})->with([false, true]);

test('HoD students by PAK advisor does not expose admin-only registration controls', function () {
    [, $student] = registrationResetContext();
    $hod = User::factory()->create(['role' => 'advisor', 'is_hod' => true, 'staff_id' => 'HOD-PAK']);
    $student->update(['advisor_id' => $hod->staff_id]);

    $this->actingAs($hod)->get(route('advisor.students.by-advisor', ['advisor' => $hod->id]))->assertOk()
        ->assertDontSee(route('admin.students.registration.edit', $student), false)
        ->assertDontSee('data-modal-open="reset-registration-', false)
        ->assertDontSee('name="confirm_reset"', false);
});

function registrationResetContext(): array
{
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'AI280028']);
    $course = Course::create(['code' => 'RST10103', 'name' => 'Reset Test Course', 'credits' => 3]);
    $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    $registration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id, 'session' => '20262027',
        'semester' => '2', 'status' => 'approved', 'credits' => 3,
    ]);
    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved',
    ]);

    return [$admin, $student, $course, $offering, $registration, $submission];
}

test('an administrator can find a student by matric without changing registrations', function () {
    [$admin, $student, , , $registration] = registrationResetContext();
    $this->actingAs($admin)->get(route('admin.dashboard', ['reset_matric' => $student->student_id]))
        ->assertOk()->assertSee($student->name)->assertSee('RST10103')
        ->assertSee('Reset current-term registration')
        ->assertSee(route('admin.students.reset-registration', $student), false);
    expect($registration->fresh())->not->toBeNull();

    $this->get(route('admin.dashboard', ['reset_matric' => 'UNKNOWN']))
        ->assertOk()->assertSee('No student found with that matric number.')
        ->assertDontSee('Reset current-term registration');
});

test('reset controls are moved from manage students to student registration and return to that student', function () {
    [$admin, $student, , $offering, $registration, $submission] = registrationResetContext();
    $other = User::factory()->create(['role' => 'student']);
    $otherRegistration = PreRegistration::create([
        'user_id' => $other->id, 'offering_id' => $offering->id,
        'session' => '20262027', 'semester' => '2', 'status' => 'approved', 'credits' => 3,
    ]);
    $filters = ['search' => $student->student_id, 'page' => 1];
    $this->actingAs($admin)->get(route('admin.students.index', $filters))->assertOk()
        ->assertDontSee('data-modal-open="reset-registration-', false)
        ->assertDontSee('Reset password')
        ->assertDontSee('name="confirm_reset"', false)
        ->assertSee(route('admin.students.registration.edit', $student), false);
    $this->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertSee('data-modal-open="reset-registration-'.$student->id.'"', false)
        ->assertSee(route('admin.students.reset-registration', $student), false)
        ->assertSee('name="return_to" value="registration"', false)
        ->assertSee('name="confirm_reset"', false)
        ->assertDontSee('data-modal-open="reset-registration-'.$other->id.'"', false);
    expect($registration->fresh())->not->toBeNull();

    $this->delete(route('admin.students.reset-registration', $student), [
        'confirm_reset' => '1', 'session' => '20262027', 'semester' => '2',
        'return_to' => 'registration',
    ])->assertRedirect(route('admin.students.registration.edit', $student))->assertSessionHasNoErrors();

    expect($registration->fresh())->toBeNull();
    expect($submission->fresh())->toBeNull();
    expect($otherRegistration->fresh())->not->toBeNull();
    $this->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertDontSee('data-modal-open="reset-registration-', false);
});

test('the shared HoD student directory does not expose admin-only registration reset controls', function () {
    registrationResetContext();
    $hod = User::factory()->create(['role' => 'advisor', 'is_hod' => true]);
    $this->actingAs($hod)->get(route('advisor.students.index'))->assertOk()
        ->assertDontSee('data-modal-open="reset-registration-', false)
        ->assertDontSee('name="confirm_reset"', false);
});

test('reset removes all current-term statuses and the submission but keeps study plans other students and other terms', function () {
    [$admin, $student, $course, $offering] = registrationResetContext();
    $other = User::factory()->create(['role' => 'student']);
    foreach (['pending', 'rejected'] as $status) {
        $additionalOffering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $additionalOffering->id,
            'session' => '20262027', 'semester' => '2', 'status' => $status, 'credits' => 3,
        ]);
    }
    $otherRegistration = PreRegistration::create([
        'user_id' => $other->id, 'offering_id' => $offering->id,
        'session' => '20262027', 'semester' => '2', 'status' => 'approved', 'credits' => 3,
    ]);
    foreach ([['20262027', '1'], ['20252026', '2']] as [$session, $semester]) {
        $pastOffering = Offering::create(['course_id' => $course->id, 'session' => $session, 'semester' => $semester]);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $pastOffering->id,
            'session' => $session, 'semester' => $semester, 'status' => 'approved', 'credits' => 3,
        ]);
        RegistrationSubmission::create(['user_id' => $student->id, 'session' => $session, 'semester' => $semester, 'status' => 'approved']);
    }
    $entry = StudyPlanEntry::create(['user_id' => $student->id, 'course_id' => $course->id, 'year' => 1, 'semester' => 2, 'status' => 'COMPLETED']);
    $courseRequest = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027',
        'semester' => '2', 'reason' => 'Original request', 'status' => 'approved',
    ]);

    $this->actingAs($admin)->delete(route('admin.students.reset-registration', $student), [
        'confirm_reset' => '1', 'session' => '20262027', 'semester' => '2',
    ])->assertRedirect(route('admin.dashboard', ['reset_matric' => $student->student_id]))
        ->assertSessionHasNoErrors()->assertSessionHas('status');

    $this->assertDatabaseMissing('pre_registrations', ['user_id' => $student->id, 'session' => '20262027', 'semester' => '2']);
    $this->assertDatabaseMissing('registration_submissions', ['user_id' => $student->id, 'session' => '20262027', 'semester' => '2']);
    expect($student->preRegistrations()->count())->toBe(2);
    expect($student->registrationSubmissions()->count())->toBe(2);
    expect($otherRegistration->fresh())->not->toBeNull();
    expect($entry->fresh()?->status)->toBe('COMPLETED');
    expect($offering->fresh())->not->toBeNull();
    expect($course->fresh())->not->toBeNull();
    expect($courseRequest->fresh()?->status)->toBe('approved');
});

test('a student without current-term records has no reset action', function () {
    [$admin] = registrationResetContext();
    $student = User::factory()->create(['role' => 'student', 'student_id' => 'AI000001']);
    $this->actingAs($admin)->get(route('admin.dashboard', ['reset_matric' => $student->student_id]))
        ->assertOk()->assertSee($student->name)
        ->assertSee('No registration to reset for this term.')
        ->assertDontSee('Reset current-term registration');
});

test('reset requires confirmation and cannot use a stale or different term', function (array $data, string $error) {
    [$admin, $student, , , $registration, $submission] = registrationResetContext();
    $this->actingAs($admin)->delete(route('admin.students.reset-registration', $student), $data)
        ->assertSessionHasErrors($error);
    expect($registration->fresh())->not->toBeNull();
    expect($submission->fresh())->not->toBeNull();
})->with([
    'no confirmation' => [['session' => '20262027', 'semester' => '2'], 'confirm_reset'],
    'declined' => [['confirm_reset' => '0', 'session' => '20262027', 'semester' => '2'], 'confirm_reset'],
    'different session' => [['confirm_reset' => '1', 'session' => '20252026', 'semester' => '2'], 'session'],
    'different semester' => [['confirm_reset' => '1', 'session' => '20262027', 'semester' => '1'], 'semester'],
    'invalid return target' => [['confirm_reset' => '1', 'session' => '20262027', 'semester' => '2', 'return_to' => 'https://example.test'], 'return_to'],
]);

test('students and advisors cannot reset registrations', function (string $role) {
    [, $student, , , $registration] = registrationResetContext();
    $user = User::factory()->create(['role' => $role]);
    $this->actingAs($user)->delete(route('admin.students.reset-registration', $student), [
        'confirm_reset' => '1', 'session' => '20262027', 'semester' => '2',
    ])->assertForbidden();
    expect($registration->fresh())->not->toBeNull();
})->with(['student', 'advisor']);

test('guests cannot reset registrations and non-student accounts cannot be reset', function () {
    [$admin, $student, , , $registration] = registrationResetContext();
    $this->delete(route('admin.students.reset-registration', $student))->assertRedirect(route('login'));
    $this->actingAs($admin)->delete(route('admin.students.reset-registration', $admin), [
        'confirm_reset' => '1', 'session' => '20262027', 'semester' => '2',
    ])->assertNotFound();
    expect($registration->fresh())->not->toBeNull();
});
