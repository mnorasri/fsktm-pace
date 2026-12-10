<?php

use App\Models\Course;
use App\Models\CoursePlan;
use App\Models\Department;
use App\Models\Offering;
use App\Models\PreRegistration;
use App\Models\Program;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Support\RegistrationSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('advisor approval uses its own inclusive deadline even after student registration closes', function (string $time, bool $allowed, bool $individual) {
    [$student, $advisor, $course] = makeBatchStudent();
    $this->travelTo(CarbonImmutable::parse($time, config('app.timezone')));
    Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, '2026-12-10');
    Setting::put(RegistrationSchedule::ADVISOR_APPROVAL_CUTOFF_KEY, '2026-12-20');
    $registration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => offerBatchCourse($course)->id,
        'session' => '20262027', 'semester' => '2', 'status' => 'pending', 'credits' => 3,
    ]);
    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted',
    ]);

    $response = $this->actingAs($advisor)->post($individual
        ? route('advisor.registrations.approve', $registration)
        : route('advisor.registrations.batch.approve', $student));

    if ($allowed) {
        $response->assertSessionHasNoErrors();
        expect($registration->refresh()->status)->toBe('approved');
    } else {
        $response->assertSessionHasErrors('registration');
        expect($registration->refresh()->status)->toBe('pending');
        expect($submission->refresh()->status)->toBe('submitted');
        $this->get(route('advisor.dashboard', ['student' => $student->id]))->assertOk()
            ->assertSee('Advisor pre-registration approvals closed on 20 Dec 2026.');
    }
})->with([
    'batch before deadline' => ['2026-12-19 12:00:00', true, false],
    'batch last second' => ['2026-12-20 23:59:59', true, false],
    'batch after deadline' => ['2026-12-21 00:00:00', false, false],
    'individual last second' => ['2026-12-20 23:59:59', true, true],
    'individual after deadline' => ['2026-12-21 00:00:00', false, true],
]);

test('an unset advisor cutoff keeps approvals open after the student deadline', function () {
    [$student, $advisor, $course] = makeBatchStudent();
    $this->travelTo(now()->setDate(2026, 12, 21));
    Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, '2026-12-10');
    $registration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => offerBatchCourse($course)->id,
        'session' => '20262027', 'semester' => '2', 'status' => 'pending', 'credits' => 3,
    ]);
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted',
    ]);

    $this->actingAs($advisor)->post(route('advisor.registrations.batch.approve', $student))->assertSessionHasNoErrors();

    expect($registration->refresh()->status)->toBe('approved');
});

/**
 * A student with an approved plan, their advisor, and two offered courses in
 * the active term (20262027 · Semester 2).
 *
 * @return array{0: User, 1: User, 2: Course, 3: Course}
 */
function makeBatchStudent(): array
{
    $program = Program::create(['code' => 'BAT', 'name' => 'Batch Programme']);
    $plan = CoursePlan::create([
        'program_id' => $program->id,
        'code' => 'BAT2025-LOCAL',
        'name' => 'Batch Plan',
    ]);

    $first = Course::create([
        'code' => 'BAT 10203', 'name' => 'First Even Course', 'credits' => 3,
        'semester' => 2, 'course_plan_id' => $plan->id,
    ]);
    $second = Course::create([
        'code' => 'BAT 10403', 'name' => 'Second Even Course', 'credits' => 3,
        'semester' => 2, 'course_plan_id' => $plan->id,
    ]);

    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'adv-batch']);

    $student = User::factory()->create([
        'role' => 'student',
        'program_id' => $program->id,
        'plan_id' => $plan->id,
        'advisor_id' => $advisor->staff_id,
        'plan_status' => 'approved',
    ]);

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');

    return [$student, $advisor, $first, $second];
}

function offerBatchCourse(Course $course): Offering
{
    return Offering::create([
        'course_id' => $course->id,
        'session' => '20262027',
        'semester' => '2',
        'section' => '01',
        'capacity' => 40,
        'is_offered' => true,
    ]);
}

test('a submitted pre-registration is locked until the advisor responds', function () {
    [$student, $advisor, $first, $second] = makeBatchStudent();

    $offeringA = offerBatchCourse($first);
    $offeringB = offerBatchCourse($second);

    $this->actingAs($student)->post(route('student.pre-registration.store', $offeringA))->assertSessionHasNoErrors();

    // Before submitting, the batch sits with the student and can be sent.
    $html = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()->getContent();

    expect($html)->toContain('Send your pre-registration to your advisor for approval')
        ->and($html)->toContain('Not submitted yet')
        ->and($html)->toContain(route('student.pre-registration.submit'));

    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    expect(RegistrationSubmission::where('user_id', $student->id)->value('status'))->toBe('submitted');

    // The page now says it is with the advisor and offers no way to change it.
    $html = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()->getContent();
    $registration = PreRegistration::where('user_id', $student->id)->first();

    expect($html)->toContain('awaiting your advisor&rsquo;s approval')
        ->and($html)->toContain('Awaiting advisor approval')
        ->and($html)->not->toContain(route('student.pre-registration.destroy', $registration));

    // Server-side the term is locked: no new courses, no withdrawals.
    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $offeringB))
        ->assertSessionHasErrors('offering');

    $this->actingAs($student)
        ->delete(route('student.pre-registration.destroy', $registration))
        ->assertForbidden();

    expect(PreRegistration::where('user_id', $student->id)->count())->toBe(1)
        ->and(PreRegistration::where('user_id', $student->id)->where('status', 'pending')->count())->toBe(1);
});

test('the advisor approves the whole pre-registration and every course is confirmed', function () {
    [$student, $advisor, $first, $second] = makeBatchStudent();

    $offeringA = offerBatchCourse($first);
    $offeringB = offerBatchCourse($second);

    $this->actingAs($student)->post(route('student.pre-registration.store', $offeringA))->assertSessionHasNoErrors();
    $this->actingAs($student)->post(route('student.pre-registration.store', $offeringB))->assertSessionHasNoErrors();
    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    $this->actingAs($advisor)
        ->post(route('advisor.registrations.batch.approve', $student))
        ->assertSessionHasNoErrors();

    $submission = RegistrationSubmission::where('user_id', $student->id)->first();

    expect($submission->status)->toBe('approved')
        ->and($submission->reviewed_by)->toBe($advisor->id)
        ->and(PreRegistration::where('user_id', $student->id)->where('status', 'approved')->count())->toBe(2);

    $this->actingAs($student)
        ->get(route('student.pre-registration'))
        ->assertOk()
        ->assertSee('Pre-registration approved by '.$advisor->name)
        ->assertSee('Approved by advisor');

    // The printable slip carries the advisor's decision too.
    $this->actingAs($student)
        ->get(route('student.slip'))
        ->assertOk()
        ->assertSee('Approved by '.$advisor->name);

    // An approved registration stays locked.
    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $offeringA))
        ->assertSessionHasErrors('offering');
});

test('rejecting the batch unlocks it, keeps the reason, and allows a resubmission', function () {
    [$student, $advisor, $first, $second] = makeBatchStudent();

    $offeringA = offerBatchCourse($first);
    $offeringB = offerBatchCourse($second);

    $this->actingAs($student)->post(route('student.pre-registration.store', $offeringA))->assertSessionHasNoErrors();
    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    $this->actingAs($advisor)
        ->post(route('advisor.registrations.batch.reject', $student), ['note' => 'Please add the lab course.'])
        ->assertSessionHasNoErrors();

    expect(RegistrationSubmission::where('user_id', $student->id)->value('status'))->toBe('rejected');

    $this->actingAs($student)
        ->get(route('student.pre-registration'))
        ->assertOk()
        ->assertSee('Rejected by your advisor')
        ->assertSee('Please add the lab course.');

    // The student may edit again …
    $this->actingAs($student)->post(route('student.pre-registration.store', $offeringB))->assertSessionHasNoErrors();
    $this->actingAs($student)
        ->delete(route('student.pre-registration.destroy', PreRegistration::where('offering_id', $offeringB->id)->first()))
        ->assertSessionHasNoErrors();

    // … and resubmit, which clears the previous note.
    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    $submission = RegistrationSubmission::where('user_id', $student->id)->first();

    expect($submission->status)->toBe('submitted')
        ->and($submission->note)->toBeNull();
});

test('the batch can only be sent with at least one course', function () {
    [$student, $advisor, $first, $second] = makeBatchStudent();

    $offeringA = offerBatchCourse($first);

    // Nothing selected yet.
    $this->actingAs($student)
        ->post(route('student.pre-registration.submit'))
        ->assertSessionHasErrors('registration');

    expect(RegistrationSubmission::where('user_id', $student->id)->exists())->toBeFalse();

    $this->actingAs($student)->post(route('student.pre-registration.store', $offeringA))->assertSessionHasNoErrors();

    // A course is selected, so the batch goes through.
    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    expect(RegistrationSubmission::where('user_id', $student->id)->exists())->toBeTrue();
});

test('an unrelated advisor cannot decide the batch', function () {
    [$student, $advisor, $first, $second] = makeBatchStudent();

    $this->actingAs($student)->post(route('student.pre-registration.store', offerBatchCourse($first)))->assertSessionHasNoErrors();
    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    $stranger = User::factory()->create(['role' => 'advisor']);

    $this->actingAs($stranger)
        ->post(route('advisor.registrations.batch.approve', $student))
        ->assertForbidden();

    $this->actingAs($stranger)
        ->post(route('advisor.registrations.batch.return', $student))
        ->assertForbidden();
    $this->post(route('advisor.registrations.batch.reject', $student), ['note' => 'Not my supervisee.'])
        ->assertForbidden();

    // A student with nothing submitted cannot be decided either.
    $other = User::factory()->create([
        'role' => 'student',
        'advisor_id' => $advisor->staff_id,
        'program_id' => $student->program_id,
        'plan_id' => $student->plan_id,
    ]);

    $this->actingAs($advisor)
        ->post(route('advisor.registrations.batch.approve', $other))
        ->assertSessionHasErrors('registration');

    expect(RegistrationSubmission::where('user_id', $student->id)->value('status'))->toBe('submitted');
});

test('the advisor dashboard shows the batch awaiting their decision', function () {
    [$student, $advisor, $first, $second] = makeBatchStudent();

    $this->actingAs($student)->post(route('student.pre-registration.store', offerBatchCourse($first)))->assertSessionHasNoErrors();

    $registration = PreRegistration::where('user_id', $student->id)->first();

    // Not submitted yet → the panel says so, shows the slip-style table, and
    // has no individual course approval or rejection controls.
    $this->actingAs($advisor)
        ->get(route('advisor.dashboard'))
        ->assertOk()
        ->assertSee('Pending')
        ->assertSee('Registrations to Approve')
        ->assertSee('Course Title')
        ->assertSee('Total Credits')
        ->assertSee('Maximum load per term:')
        ->assertSee($first->code)
        ->assertDontSee(route('advisor.registrations.approve', $registration), false)
        ->assertDontSee('>Approval</th>', false)
        ->assertDontSee('Reject course')
        ->assertDontSee('/advisor/registrations/'.$registration->id.'/reject', false)
        ->assertDontSee('Approve registration');

    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    $this->actingAs($advisor)
        ->get(route('advisor.dashboard'))
        ->assertOk()
        ->assertSee('Submitted')
        ->assertSee('Approve registration')
        ->assertSee('Approve the whole registration')
        ->assertSee(route('advisor.registrations.batch.approve', $student), false)
        ->assertSee(route('advisor.registrations.batch.reject', $student), false)
        ->assertSee('Reject registration')
        ->assertSee('Reason for rejecting')
        ->assertDontSee('Reason (optional)')
        // The per-course buttons step aside for the batch decision.
        ->assertDontSee(route('advisor.registrations.approve', $registration), false)
        ->assertDontSee('Reject course');
});

test('supervisee registration status follows pending submitted revision and registered stages', function () {
    [$student, $advisor, $course] = makeBatchStudent();
    $this->actingAs($student)->post(route('student.pre-registration.store', offerBatchCourse($course)))
        ->assertSessionHasNoErrors();

    $checkStatus = function (string $label) use ($student, $advisor) {
        foreach (['advisor.dashboard', 'advisor.dashboard.detail'] as $route) {
            $this->actingAs($advisor)->get(route($route, ['student' => $student->id]))
                ->assertOk()->assertSee($label)
                ->assertViewHas('selected', fn ($row) => $row['registration_status']['label'] === $label)
                ->assertDontSee('Awaiting your approval')
                ->assertDontSee('Rejected — revision required');
        }
    };
    $checkStatus('Pending');
    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();
    $checkStatus('Submitted');
    $this->actingAs($advisor)->post(route('advisor.registrations.batch.reject', $student), ['note' => 'Please revise.'])
        ->assertSessionHasNoErrors();
    $checkStatus('Revision');
    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();
    $checkStatus('Submitted');
    $this->actingAs($advisor)->post(route('advisor.registrations.batch.approve', $student))->assertSessionHasNoErrors();
    $checkStatus('Registered');
});

test('rejecting a registration requires a nonblank reason on both current and legacy endpoints', function (string $endpoint, ?string $reason) {
    [$student, $advisor, $course] = makeBatchStudent();
    $offering = offerBatchCourse($course);
    $this->actingAs($student)->post(route('student.pre-registration.store', $offering))->assertSessionHasNoErrors();
    $this->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    $this->actingAs($advisor)->post(route($endpoint, $student), ['note' => $reason])
        ->assertSessionHasErrors(['note' => 'Please provide a reason for rejecting the registration.']);

    $this->assertDatabaseHas('registration_submissions', [
        'user_id' => $student->id, 'status' => 'submitted', 'reviewed_by' => null, 'note' => null,
    ]);
    $this->assertDatabaseHas('pre_registrations', ['user_id' => $student->id, 'status' => 'pending']);
})->with([
    ['advisor.registrations.batch.reject', null],
    ['advisor.registrations.batch.reject', '   '],
    ['advisor.registrations.batch.return', null],
    ['advisor.registrations.batch.return', '   '],
]);

test('an advisor cannot reject an individual course even with a reason', function (?string $reason) {
    [$student, $advisor, $course] = makeBatchStudent();
    $offering = offerBatchCourse($course);
    $registration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id,
        'session' => '20262027', 'semester' => '2', 'status' => 'pending', 'credits' => 3,
    ]);

    $this->actingAs($advisor)->post('/advisor/registrations/'.$registration->id.'/reject', ['note' => $reason])
        ->assertNotFound();

    expect($registration->refresh()->status)->toBe('pending');
    expect($registration->note)->toBeNull();
    expect($registration->reviewed_by)->toBeNull();
})->with([null, 'Choose the correct course.']);

test('rejecting a submission preserves confirmed courses and lets the student revise pending courses', function () {
    [$student, $advisor, $first, $second] = makeBatchStudent();
    $firstOffering = offerBatchCourse($first);
    $secondOffering = offerBatchCourse($second);
    $this->actingAs($student)->post(route('student.pre-registration.store', $firstOffering))->assertSessionHasNoErrors();
    $this->post(route('student.pre-registration.store', $secondOffering))->assertSessionHasNoErrors();
    PreRegistration::where('offering_id', $firstOffering->id)->update(['status' => 'approved']);
    $this->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();

    $this->actingAs($advisor)->post(route('advisor.registrations.batch.reject', $student), [
        'note' => 'Please revise the second course.',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('pre_registrations', [
        'user_id' => $student->id, 'offering_id' => $firstOffering->id, 'status' => 'approved',
    ]);
    $this->assertDatabaseHas('pre_registrations', [
        'user_id' => $student->id, 'offering_id' => $secondOffering->id, 'status' => 'pending',
    ]);
    $this->assertDatabaseHas('registration_submissions', [
        'user_id' => $student->id, 'status' => 'rejected', 'note' => 'Please revise the second course.',
        'reviewed_by' => $advisor->id,
    ]);
    $this->actingAs($advisor)->get(route('advisor.dashboard.detail', ['student' => $student->id]))
        ->assertOk()->assertSee('Revision')->assertSee('Please revise the second course.');
});

test('rejected submissions cannot be approved course by course before resubmission', function (string $status) {
    [$student, $advisor, $first, $second] = makeBatchStudent();
    $this->actingAs($student)->post(route('student.pre-registration.store', offerBatchCourse($first)))->assertSessionHasNoErrors();
    $this->post(route('student.pre-registration.store', offerBatchCourse($second)))->assertSessionHasNoErrors();
    $this->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();
    $this->actingAs($advisor)->post(route('advisor.registrations.batch.reject', $student), [
        'note' => 'Please revise your course selection.',
    ])->assertSessionHasNoErrors();
    RegistrationSubmission::where('user_id', $student->id)->update(['status' => $status]);
    $registrations = PreRegistration::where('user_id', $student->id)->get();

    foreach (['advisor.dashboard', 'advisor.dashboard.detail'] as $route) {
        $response = $this->get(route($route, ['student' => $student->id]))
            ->assertOk()->assertSee('Awaiting student resubmission');
        foreach ($registrations as $registration) {
            $response->assertDontSee(route('advisor.registrations.approve', $registration), false);
        }
    }
    foreach ($registrations as $registration) {
        $this->post(route('advisor.registrations.approve', $registration))
            ->assertSessionHasErrors(['registration' => 'The student must revise and resubmit their pre-registration before approval.']);
        expect($registration->refresh()->status)->toBe('pending')
            ->and($registration->reviewed_by)->toBeNull()
            ->and($registration->reviewed_at)->toBeNull();
    }
    expect(RegistrationSubmission::where('user_id', $student->id)->value('status'))->toBe($status);

    $this->actingAs($student)->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();
    $this->actingAs($advisor)->post(route('advisor.registrations.batch.approve', $student))->assertSessionHasNoErrors();
    expect(PreRegistration::where('user_id', $student->id)->where('status', 'approved')->count())->toBe(2);
})->with(['rejected', 'returned']);

test('a head of department cannot decide a student they do not advise', function () {
    [$student] = makeBatchStudent();

    $department = Department::create(['code' => 'HOD', 'name' => 'HoD Department']);
    $student->update(['department_id' => $department->id]);

    $hod = User::factory()->create([
        'role' => 'advisor',
        'is_hod' => true,
        'department_id' => $department->id,
        'staff_id' => 'hod-batch',
    ]);

    // Same department, but the student belongs to another PAK advisor.
    $this->actingAs($hod)
        ->post(route('advisor.registrations.batch.approve', $student))
        ->assertForbidden();

    // Once the student is their advisee, the decision is allowed through.
    $student->update(['advisor_id' => 'hod-batch']);

    $this->actingAs($hod)
        ->post(route('advisor.registrations.batch.approve', $student))
        ->assertSessionHasErrors('registration');
});
