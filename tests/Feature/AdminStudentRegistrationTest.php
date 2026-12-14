<?php

use App\Models\Course;
use App\Models\CourseOfferingRequest;
use App\Models\CoursePlan;
use App\Models\CourseType;
use App\Models\Offering;
use App\Models\PlanCourse;
use App\Models\PreRegistration;
use App\Models\Program;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Services\CurriculumService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

test('admins can reject pending requests and release reserved credits without removing registrations or advisor feedback', function (string $status) {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $course = Course::create(['code' => 'REJECTREQ03', 'name' => 'Requested course', 'credits' => 3]);
    $record = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => '2',
        'status' => $status, 'reason' => 'Need the course', 'advisor_note' => 'Original advisor feedback',
        'extra_credit_status' => 'pending', 'extra_credits' => 3,
    ]);
    $curriculum = app(CurriculumService::class);
    expect($curriculum->totalCommittedCredits($student, '20262027', '2'))->toBe(6);
    $url = route('admin.students.registration.requests.reject', [$student, $record]);
    $this->actingAs($admin)->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertSee($url, false)->assertSee('Reject Request');
    Log::spy();

    $this->post($url, [
        'session' => '20262027', 'semester' => '2', 'note' => 'Not required <script>unsafe()</script>',
    ])->assertRedirect(route('admin.students.registration.edit', $student))->assertSessionHasNoErrors();

    expect($record->refresh()->status)->toBe('rejected');
    expect($record->admin_rejected_by)->toBe($admin->id);
    expect($record->admin_rejected_at)->not->toBeNull();
    expect($record->advisor_note)->toBe('Original advisor feedback');
    expect($record->extra_credit_status)->toBe('rejected');
    expect($record->statusLabel())->toBe('Rejected by administrator');
    expect($curriculum->totalCommittedCredits($student, '20262027', '2'))->toBe(3);
    $this->assertModelExists($registration);
    Log::shouldHaveReceived('notice')->with('Course request rejected by administrator.', Mockery::on(fn ($data) => $data['request_id'] === $record->id && $data['admin_id'] === $admin->id))->once();
    $this->actingAs($student)->get(route('student.course-requests.index'))->assertOk()
        ->assertSee('Rejected by administrator')->assertSee('Not required <script>unsafe()</script>')
        ->assertDontSee('<script>unsafe()</script>', false);
})->with(['pending_advisor', 'pending_hod']);

test('rejecting a request returns the administrator to a working registration editor with the saved rejection reason', function () {
    [$admin, $student, , $course] = adminRegistrationFixture();
    $record = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'pending_advisor', 'reason' => 'Original request',
    ]);

    $this->actingAs($admin)->followingRedirects()
        ->post(route('admin.students.registration.requests.reject', [$student, $record]), [
            'session' => '20262027', 'semester' => '2', 'note' => 'Administrative rejection feedback.',
        ])->assertOk()->assertSee('Rejected by administrator')->assertSee('Administrative rejection feedback.');

    $this->assertDatabaseHas('course_offering_requests', [
        'id' => $record->id, 'status' => 'rejected', 'admin_rejected_by' => $admin->id,
    ]);
});

test('admin request rejection rejects final decisions and historical requests without overwriting their history', function (string $status, string $semester) {
    [$admin, $student, , $course] = adminRegistrationFixture();
    $record = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => $semester,
        'status' => $status, 'reason' => 'Original request',
    ]);

    $this->actingAs($admin)->post(route('admin.students.registration.requests.reject', [$student, $record]), [
        'session' => '20262027', 'semester' => '2', 'note' => 'Attempt to reject',
    ])->assertSessionHasErrors('course_request');

    expect($record->refresh()->status)->toBe($status);
    expect($record->admin_rejected_at)->toBeNull();
})->with([['approved', '2'], ['rejected', '2'], ['pending_advisor', '1']]);

test('admin rejection requires a reason and cannot target another students request', function () {
    [$admin, $student, , $course] = adminRegistrationFixture();
    $record = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'pending_advisor', 'reason' => 'Original request',
    ]);
    $other = User::factory()->create(['role' => 'student']);
    $this->actingAs($admin)->post(route('admin.students.registration.requests.reject', [$student, $record]), [
        'session' => '20262027', 'semester' => '2',
    ])->assertSessionHasErrors('note');
    $this->post(route('admin.students.registration.requests.reject', [$other, $record]), [
        'session' => '20262027', 'semester' => '2', 'note' => 'Wrong student',
    ])->assertNotFound();

    expect($record->refresh()->status)->toBe('pending_advisor');
});

test('nonadmins cannot use the admin course request rejection endpoint', function (string $role, bool $hod) {
    [, $student, , $course] = adminRegistrationFixture();
    $record = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'pending_advisor', 'reason' => 'Original request',
    ]);
    $user = User::factory()->create(['role' => $role, 'is_hod' => $hod]);

    $this->actingAs($user)->post(route('admin.students.registration.requests.reject', [$student, $record]), [
        'session' => '20262027', 'semester' => '2', 'note' => 'Not authorized',
    ])->assertForbidden();

    expect($record->refresh()->status)->toBe('pending_advisor');
})->with([['student', false], ['advisor', false], ['advisor', true]]);

test('admin registration editor lists only the selected students current-term requests with review feedback and extra credit status', function () {
    [$admin, $student, , $course] = adminRegistrationFixture();
    $request = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'rejected', 'reason' => 'Need this course for graduation.',
        'advisor_reviewed_by' => $admin->id, 'advisor_note' => 'Please revise <script>unsafe()</script>',
        'advisor_reviewed_at' => now(), 'extra_credit_status' => 'rejected', 'extra_credits' => 3,
    ]);
    $other = User::factory()->create(['role' => 'student']);
    foreach ([[$other->id, '2', 'Other student private reason'], [$student->id, '1', 'Other term private reason']] as [$id, $semester, $reason]) {
        CourseOfferingRequest::create([
            'user_id' => $id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => $semester,
            'status' => 'pending_advisor', 'reason' => $reason,
        ]);
    }

    $this->actingAs($admin)->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertViewHas('courseRequests', fn ($rows) => $rows->modelKeys() === [$request->id])
        ->assertSee('Request Course')->assertSee('Rejected by advisor')
        ->assertSee('Need this course for graduation.')
        ->assertSee('Please revise <script>unsafe()</script>')
        ->assertDontSee('<script>unsafe()</script>', false)
        ->assertSee('3 extra credit(s)')
        ->assertDontSee('Other student private reason')->assertDontSee('Other term private reason');
});

test('admin request list distinguishes HoD approvals with and without an approved registration', function (bool $registered) {
    [$admin, $student, $registration, $course] = adminRegistrationFixture();
    if ($registered) {
        $registration->update(['status' => 'approved']);
    }
    CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'approved', 'reason' => 'Required course', 'hod_reviewed_by' => $admin->id,
        'hod_note' => 'Approved after review', 'hod_reviewed_at' => now(),
    ]);

    $this->actingAs($admin)->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertSee($registered ? 'Approved — student registered' : 'Approved — registration pending')
        ->assertSee('Approved after review');
})->with([false, true]);

test('admin registration status panel synchronizes course approvals when the overall status changes', function (string $status) {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $registration->update(['status' => 'approved', 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved',
    ]);
    $response = $this->actingAs($admin)->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertSeeInOrder(['Registration Status', 'Change registration status', 'Current-term courses'])
        ->assertSee('id="registration-status" name="submission_status"', false);
    $payload = [
        'session' => '20262027', 'semester' => '2', 'snapshot' => $response->viewData('snapshot'),
        'reason' => 'Administrative status correction.', 'submission_status' => $status,
        'registrations' => [['id' => $registration->id, 'status' => 'approved']],
    ];

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasNoErrors();

    expect($registration->refresh()->status)->toBe(match ($status) {
        'approved' => 'approved',
        'rejected' => 'rejected',
        default => 'pending',
    });
    if (in_array($status, ['draft', 'submitted'], true)) {
        expect($registration->reviewed_by)->toBeNull();
        expect($registration->reviewed_at)->toBeNull();
    }
    if ($status === 'draft') {
        $this->assertDatabaseMissing('registration_submissions', ['user_id' => $student->id]);
    } else {
        $this->assertDatabaseHas('registration_submissions', [
            'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => $status,
            'note' => 'Administrative status correction.',
        ]);
    }
})->with(['draft', 'submitted', 'approved', 'rejected']);

test('overall registration changes synchronize all retained and newly added courses but preserve removals other terms and other students', function (string $previous, string $next, string $expected) {
    [$admin, $student, $registration, $course] = adminRegistrationFixture();
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => $previous,
    ]);
    $retainedCourse = Course::create(['code' => 'RETAIN03', 'name' => 'Retained course', 'credits' => 3]);
    $retainedOffering = Offering::create(['course_id' => $retainedCourse->id, 'session' => '20262027', 'semester' => '2']);
    $retained = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $retainedOffering->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'approved', 'credits' => 3, 'reviewed_by' => $admin->id, 'reviewed_at' => now()->subDay(),
    ]);
    $addedCourse = Course::create(['code' => 'SYNCADD03', 'name' => 'Added course', 'credits' => 3, 'course_plan_id' => $student->plan_id]);
    $addedOffering = Offering::create(['course_id' => $addedCourse->id, 'session' => '20262027', 'semester' => '2']);
    $other = User::factory()->create(['role' => 'student']);
    $otherRegistration = PreRegistration::create([
        'user_id' => $other->id, 'offering_id' => $retainedOffering->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'approved', 'credits' => 3,
    ]);
    $oldOffering = Offering::create(['course_id' => $course->id, 'session' => '20252026', 'semester' => '2']);
    $oldRegistration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $oldOffering->id, 'session' => '20252026', 'semester' => '2',
        'status' => 'approved', 'credits' => 3,
    ]);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['submission_status'] = $next;
    $payload['registrations'] = [
        ['id' => $registration->id, 'status' => 'remove'],
        ['id' => $retained->id, 'status' => $expected === 'approved' ? 'rejected' : 'approved'],
    ];
    $payload['offering_id'] = $addedOffering->id;

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasNoErrors();

    $this->assertModelMissing($registration);
    foreach ([$retainedOffering, $addedOffering] as $offering) {
        $row = PreRegistration::where('user_id', $student->id)->where('offering_id', $offering->id)->firstOrFail();
        expect($row->status)->toBe($expected);
        expect($row->reviewed_by)->toBe($expected === 'pending' ? null : $admin->id);
        expect($row->note)->toBe($payload['reason']);
    }
    expect($otherRegistration->refresh()->status)->toBe('approved');
    expect($oldRegistration->refresh()->status)->toBe('approved');
    if ($next === 'draft') {
        $this->assertDatabaseMissing('registration_submissions', ['user_id' => $student->id, 'session' => '20262027', 'semester' => '2']);
    } else {
        $this->assertDatabaseHas('registration_submissions', ['user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => $next]);
    }
})->with([
    'approve' => ['submitted', 'approved', 'approved'],
    'reject' => ['approved', 'rejected', 'rejected'],
    'resubmit' => ['rejected', 'submitted', 'pending'],
    'reopen' => ['approved', 'draft', 'pending'],
]);

test('unchanged overall status still allows independent course status corrections', function () {
    [$admin, $student, $registration] = adminRegistrationFixture();
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted',
    ]);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['registrations'][0]['status'] = 'approved';

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasNoErrors();

    expect($registration->refresh()->status)->toBe('approved');
    $this->assertDatabaseHas('registration_submissions', ['user_id' => $student->id, 'status' => 'submitted']);
});

test('students can revise courses after an administrator rejects the whole registration', function () {
    [$admin, $student, $registration] = adminRegistrationFixture();
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted',
    ]);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['submission_status'] = 'rejected';
    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasNoErrors();
    expect($registration->refresh()->status)->toBe('rejected');

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('registrationCount', 0)->assertViewHas('committedCredits', 0);
    $this->post(route('student.pre-registration.store', $registration->offering_id))->assertSessionHasNoErrors();
    expect($registration->refresh()->status)->toBe('pending');
    $this->post(route('student.pre-registration.submit'))->assertSessionHasNoErrors();
    $this->assertDatabaseHas('registration_submissions', ['user_id' => $student->id, 'status' => 'submitted']);
});

test('students can remove rejected courses while registration is open', function () {
    [, $student, $registration] = adminRegistrationFixture();
    $registration->update(['status' => 'rejected']);
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'rejected',
    ]);

    $this->actingAs($student)->delete(route('student.pre-registration.destroy', $registration))->assertSessionHasNoErrors();

    $this->assertModelMissing($registration);
});

test('admin registration summary separates approved pending and requested credits and excludes rejected courses', function () {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $registration->update(['status' => 'approved']);
    foreach (['pending' => 2, 'rejected' => 4] as $status => $credits) {
        $course = Course::create(['code' => 'SUMMARY'.$credits, 'name' => $status.' course', 'credits' => $credits]);
        $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $offering->id, 'session' => '20262027', 'semester' => '2',
            'credits' => $credits, 'status' => $status,
        ]);
    }
    $requested = Course::create(['code' => 'SUMMARYREQ', 'name' => 'Requested course', 'credits' => 3]);
    CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $requested->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'pending_advisor', 'reason' => 'Course request',
    ]);

    $this->actingAs($admin)->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertSee('data-credit-total="registered">5</dd>', false)
        ->assertSee('data-credit-total="approved">3</dd>', false)
        ->assertSee('data-credit-total="pending">2</dd>', false)
        ->assertSee('data-credit-total="committed">8</dd>', false)
        ->assertSee('12 credits remaining')
        ->assertSee('Includes 3 credits from outstanding course requests');
});

function adminRegistrationFixture(): array
{
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $admin = User::factory()->create(['role' => 'admin']);
    $program = Program::create(['code' => 'EDIT', 'name' => 'Registration programme']);
    $plan = CoursePlan::create(['program_id' => $program->id, 'code' => 'EDIT2026', 'name' => 'Registration plan']);
    $student = User::factory()->create(['role' => 'student', 'plan_id' => $plan->id, 'program_id' => $program->id]);
    $course = Course::create(['code' => 'EDIT10103', 'name' => 'Registration Course', 'credits' => 3, 'course_plan_id' => $plan->id]);
    $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    $registration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id, 'session' => '20262027',
        'semester' => '2', 'credits' => 3, 'status' => 'pending',
    ]);

    return [$admin, $student, $registration, $course];
}

function adminRegistrationPayload(User $admin, User $student, PreRegistration $registration): array
{
    $response = test()->actingAs($admin)->get(route('admin.students.registration.edit', $student))->assertOk();

    return [
        'session' => '20262027', 'semester' => '2', 'snapshot' => $response->viewData('snapshot'),
        'reason' => 'Correct registration after review.', 'submission_status' => 'submitted',
        'registrations' => [['id' => $registration->id, 'status' => $registration->status]],
    ];
}

test('admin student directory shows current term registration status and pending plus approved credits only', function () {
    [$admin, $student, $registration, $course] = adminRegistrationFixture();
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved',
    ]);
    foreach ([['20262027', '2', 'approved', 2], ['20262027', '2', 'rejected', 4], ['20262027', '1', 'approved', 7], ['20252026', '2', 'approved', 8]] as [$session, $semester, $status, $credits]) {
        $offering = Offering::create(['course_id' => $course->id, 'session' => $session, 'semester' => $semester]);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $offering->id,
            'session' => $session, 'semester' => $semester, 'status' => $status, 'credits' => $credits,
        ]);
    }
    $notSubmitted = User::factory()->create(['role' => 'student']);
    RegistrationSubmission::create([
        'user_id' => $notSubmitted->id, 'session' => '20262027', 'semester' => '1', 'status' => 'approved',
    ]);

    $this->actingAs($admin)->get(route('admin.students.index'))->assertOk()
        ->assertSee('Registration Status')->assertSee('Registered Credits')->assertSee('Not submitted')
        ->assertDontSee('Reset password')->assertDontSee('Reset Registration')
        ->assertViewHas('students', function ($students) use ($student, $notSubmitted) {
            $registered = $students->firstWhere('id', $student->id);
            $empty = $students->firstWhere('id', $notSubmitted->id);

            return (int) $registered->registered_credits === 5
                && $registered->registrationSubmissions->sole()->status === 'approved'
                && (int) $empty->registered_credits === 0
                && $empty->registrationSubmissions->isEmpty();
        });
});

test('registration opens in an embedded modal and saves reviews and resets without leaving it', function () {
    [$admin, $student, $registration, $course] = adminRegistrationFixture();
    $record = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027',
        'semester' => '2', 'status' => 'pending_advisor', 'reason' => 'Review this request',
    ]);
    $embeddedUrl = route('admin.students.registration.edit', ['student' => $student, 'embedded' => 1]);
    $this->actingAs($admin)->get(route('admin.students.index'))->assertOk()
        ->assertSee('data-modal-open="student-registration-modal"', false)
        ->assertSee('data-modal-url="'.$embeddedUrl.'"', false)
        ->assertSee('data-registration-frame', false);
    $this->get($embeddedUrl)->assertOk()
        ->assertSee('Credit summary')->assertSee('Reset Registration')->assertSee('Request Course')
        ->assertDontSee('id="app-sidebar"', false)->assertDontSee('Back to students')
        ->assertSee(route('admin.students.registration.update', ['student' => $student, 'embedded' => 1]), false);
    $payload = adminRegistrationPayload($admin, $student, $registration);

    $this->put(route('admin.students.registration.update', ['student' => $student, 'embedded' => 1]), $payload)
        ->assertRedirect($embeddedUrl)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('registration_submissions', [
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted',
    ]);
    $this->post(route('admin.students.registration.requests.reject', [
        'student' => $student, 'courseRequest' => $record, 'embedded' => 1,
    ]), ['session' => '20262027', 'semester' => '2', 'note' => 'Already registered'])
        ->assertRedirect($embeddedUrl)->assertSessionHasNoErrors();
    expect($record->fresh()->status)->toBe('rejected');
    $this->delete(route('admin.students.reset-registration', ['student' => $student, 'embedded' => 1]), [
        'session' => '20262027', 'semester' => '2', 'confirm_reset' => '1', 'return_to' => 'registration',
    ])->assertRedirect($embeddedUrl)->assertSessionHasNoErrors();
    $this->assertModelMissing($registration);
});

test('student deletion is available in the edit modal instead of the directory table', function () {
    [$admin, $student] = adminRegistrationFixture();
    $other = User::factory()->create(['role' => 'student']);

    $response = $this->actingAs($admin)->get(route('admin.students.index'))->assertOk()
        ->assertSee('data-delete-action="'.route('admin.students.destroy', $student).'"', false)
        ->assertSee('data-delete-action="'.route('admin.students.destroy', $other).'"', false)
        ->assertSee('form="delete-student-form"', false)
        ->assertSee('id="delete-student-form" data-edit-delete', false)
        ->assertSee('Delete student');

    $table = explode('</table>', explode('<table', $response->getContent(), 2)[1], 2)[0];
    expect($table)->not->toContain('Delete student', 'name="_method" value="DELETE"');
    $this->assertModelExists($student);
    $this->assertModelExists($other);
});

test('admins can view student registrations through the directory and approve selected courses with an audit trail', function () {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['registrations'][0]['status'] = 'approved';
    $payload['submission_status'] = 'approved';
    Log::spy();

    $this->put(route('admin.students.registration.update', $student), $payload)
        ->assertRedirect(route('admin.students.registration.edit', $student))->assertSessionHasNoErrors();

    $this->assertDatabaseHas('pre_registrations', ['id' => $registration->id, 'status' => 'approved', 'reviewed_by' => $admin->id]);
    $this->assertDatabaseHas('registration_submissions', ['user_id' => $student->id, 'status' => 'approved', 'reviewed_by' => $admin->id]);
    Log::shouldHaveReceived('notice')->once()->with('Student registration edited by administrator.', Mockery::on(fn ($data) => $data['before']['registrations'][0]['status'] === 'pending' && $data['reason'] === $payload['reason']));
    $this->get(route('admin.students.index'))->assertOk()->assertSee(route('admin.students.registration.edit', $student), false);
});

test('admins can replace a course in a locked submission while preserving requests other students and other terms', function () {
    [$admin, $student, $registration, $course] = adminRegistrationFixture();
    RegistrationSubmission::create(['user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved']);
    $otherStudent = User::factory()->create(['role' => 'student']);
    $other = PreRegistration::create([
        'user_id' => $otherStudent->id, 'offering_id' => $registration->offering_id, 'session' => '20262027',
        'semester' => '2', 'credits' => 3, 'status' => 'pending',
    ]);
    $oldOffering = Offering::create(['course_id' => $course->id, 'session' => '20252026', 'semester' => '2']);
    $old = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $oldOffering->id, 'session' => '20252026',
        'semester' => '2', 'credits' => 3, 'status' => 'approved',
    ]);
    $newCourse = Course::create(['code' => 'EDIT10203', 'name' => 'Replacement', 'credits' => 3, 'course_plan_id' => $student->plan_id]);
    $offering = Offering::create(['course_id' => $newCourse->id, 'session' => '20262027', 'semester' => '2']);
    $request = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $newCourse->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'pending_advisor', 'reason' => 'Outstanding request',
    ]);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['registrations'][0]['status'] = 'remove';
    $payload['offering_id'] = $offering->id;

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasNoErrors();

    $this->assertModelMissing($registration);
    $this->assertDatabaseHas('pre_registrations', ['user_id' => $student->id, 'offering_id' => $offering->id, 'status' => 'pending']);
    $this->assertDatabaseHas('registration_submissions', ['user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted']);
    $this->assertModelExists($other);
    $this->assertModelExists($old);
    expect($request->refresh()->status)->toBe('pending_advisor');
});

test('admin registration edits reject stale pages wrong students changed terms and missing reasons', function (string $invalid) {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['registrations'][0]['status'] = 'approved';
    $error = match ($invalid) {
        'stale' => 'snapshot',
        'other student' => 'registrations',
        'old term' => 'semester',
        default => 'reason',
    };
    if ($invalid === 'stale') {
        $registration->update(['note' => 'Changed concurrently']);
    } elseif ($invalid === 'other student') {
        $payload['registrations'][0]['id'] = $registration->id + 999;
    } elseif ($invalid === 'old term') {
        $payload['semester'] = '1';
    } else {
        unset($payload['reason']);
    }

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasErrors($error);

    expect($registration->refresh()->status)->toBe('pending');
})->with(['stale', 'other student', 'old term', 'missing reason']);

test('new pending courses cannot be silently included in an approved submission', function () {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $registration->update(['status' => 'approved']);
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved',
    ]);
    $course = Course::create(['code' => 'PENDINGADD03', 'name' => 'New pending course', 'credits' => 3, 'course_plan_id' => $student->plan_id]);
    $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['submission_status'] = 'approved';
    $payload['offering_id'] = $offering->id;

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasErrors('submission_status');

    expect($registration->refresh()->status)->toBe('approved');
    $this->assertDatabaseMissing('pre_registrations', ['user_id' => $student->id, 'offering_id' => $offering->id]);
});

test('admin additions refuse unpublished wrong-term and CT07A courses', function (string $invalid) {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $type = CourseType::firstOrCreate(['code' => 'CT07A'], ['name' => 'Elective Option']);
    $course = Course::create([
        'code' => 'EDIT10303', 'name' => 'Invalid addition', 'credits' => 3,
        'course_type_code' => $invalid === 'CT07A' ? $type->code : null, 'course_plan_id' => $student->plan_id,
    ]);
    $offering = Offering::create([
        'course_id' => $course->id, 'session' => '20262027', 'semester' => $invalid === 'wrong term' ? '1' : '2',
        'is_offered' => $invalid !== 'unpublished',
    ]);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['offering_id'] = $offering->id;
    $payload['registrations'][0]['status'] = 'approved';

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasErrors('offering_id');

    expect($registration->refresh()->status)->toBe('pending');
    $this->assertDatabaseMissing('pre_registrations', ['user_id' => $student->id, 'offering_id' => $offering->id]);
})->with(['unpublished', 'wrong term', 'CT07A']);

test('admin course dropdown and additions include direct mapped and elective courses from the assigned plan only', function (string $membership) {
    [$admin, $student, $registration] = adminRegistrationFixture();
    CourseType::firstOrCreate(['code' => 'CT07'], ['name' => 'Elective Course']);
    $course = Course::create([
        'code' => 'MEMBER03', 'name' => 'Plan member', 'credits' => 3,
        'course_plan_id' => $membership === 'direct' ? $student->plan_id : null,
        'course_type_code' => $membership === 'elective' ? 'CT07' : null,
    ]);
    if ($membership !== 'direct') {
        PlanCourse::create([
            'course_plan_id' => $student->plan_id, 'course_id' => $course->id,
            'year' => $membership === 'elective' ? null : 1,
            'semester' => $membership === 'elective' ? null : 2,
        ]);
    }
    $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    $outside = Course::create(['code' => 'OUTSIDE03', 'name' => 'Outside plan', 'credits' => 3]);
    Offering::create(['course_id' => $outside->id, 'session' => '20262027', 'semester' => '2']);
    $this->actingAs($admin)->get(route('admin.students.registration.edit', ['student' => $student, 'embedded' => 1]))
        ->assertOk()->assertViewHas('offerings', fn ($rows) => $rows->pluck('id')->all() === [$offering->id]);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['offering_id'] = $offering->id;

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasNoErrors();

    $this->assertDatabaseHas('pre_registrations', [
        'user_id' => $student->id, 'offering_id' => $offering->id, 'status' => 'pending',
    ]);
})->with(['direct', 'mapped', 'elective']);

test('admin additions reject out of plan courses and students without a plan atomically', function (bool $withoutPlan) {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $course = Course::create([
        'code' => 'NOTALLOWED03', 'name' => 'Disallowed addition', 'credits' => 3,
        'course_plan_id' => $withoutPlan ? $student->plan_id : null,
    ]);
    $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    if ($withoutPlan) {
        $student->update(['plan_id' => null]);
    }
    $this->actingAs($admin)->get(route('admin.students.registration.edit', $student))->assertOk()
        ->assertViewHas('offerings', fn ($rows) => $rows->isEmpty());
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['offering_id'] = $offering->id;
    $payload['registrations'][0]['status'] = 'remove';

    $this->put(route('admin.students.registration.update', $student), $payload)
        ->assertSessionHasErrors('offering_id');

    $this->assertModelExists($registration);
    $this->assertDatabaseMissing('pre_registrations', ['user_id' => $student->id, 'offering_id' => $offering->id]);
})->with([false, true]);

test('admins can add courses beyond the credit limit without an extra credit request', function (int $existingCredits) {
    [$admin, $student, $registration, $existingCourse] = adminRegistrationFixture();
    $existingCourse->update(['credits' => $existingCredits]);
    $registration->update(['credits' => $existingCredits]);
    $course = Course::create(['code' => 'ADMINOVER03', 'name' => 'Administrative addition', 'credits' => 3, 'course_plan_id' => $student->plan_id]);
    $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['offering_id'] = $offering->id;
    Log::spy();

    $this->put(route('admin.students.registration.update', $student), $payload)
        ->assertRedirect(route('admin.students.registration.edit', $student))->assertSessionHasNoErrors();

    $this->assertDatabaseHas('pre_registrations', [
        'user_id' => $student->id, 'offering_id' => $offering->id, 'credits' => 3, 'status' => 'pending',
    ]);
    expect($student->preRegistrations()->sum('credits'))->toBe($existingCredits + 3);
    $this->assertDatabaseCount('course_offering_requests', 0);
    Log::shouldHaveReceived('notice')->once()->with('Student registration edited by administrator.', Mockery::on(
        fn ($data) => $data['admin_id'] === $admin->id && $data['reason'] === $payload['reason']
            && collect($data['after']['registrations'])->sum('credits') === $existingCredits + 3
    ));
})->with([18, 21]);

test('registration editor is unavailable to students advisors and HoDs', function (string $role, bool $hod) {
    [, $student, $registration] = adminRegistrationFixture();
    $user = User::factory()->create(['role' => $role, 'is_hod' => $hod]);

    $this->actingAs($user)->get(route('admin.students.registration.edit', $student))->assertForbidden();
    $this->put(route('admin.students.registration.update', $student), [])->assertForbidden();

    expect($registration->refresh()->status)->toBe('pending');
})->with([['student', false], ['advisor', false], ['advisor', true]]);

test('registration editor redirects guests to login and does not accept nonstudent targets', function () {
    [$admin, $student] = adminRegistrationFixture();
    $this->get(route('admin.students.registration.edit', $student))->assertRedirect(route('login'));
    $this->put(route('admin.students.registration.update', $student), [])->assertRedirect(route('login'));
    $this->actingAs($admin)->get(route('admin.students.registration.edit', $admin))->assertNotFound();
});

test('admins can reduce an existing overloaded registration without granting extra credits', function () {
    [$admin, $student, $registration] = adminRegistrationFixture();
    $course = Course::create(['code' => 'LOAD1800', 'name' => 'Existing load', 'credits' => 18]);
    $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    $load = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id, 'session' => '20262027',
        'semester' => '2', 'credits' => 18, 'status' => 'pending',
    ]);
    $payload = adminRegistrationPayload($admin, $student, $registration);
    $payload['registrations'] = [
        ['id' => $registration->id, 'status' => 'remove'],
        ['id' => $load->id, 'status' => 'pending'],
    ];

    $this->put(route('admin.students.registration.update', $student), $payload)->assertSessionHasNoErrors();

    $this->assertModelMissing($registration);
    $this->assertModelExists($load);
    expect($student->preRegistrations()->sum('credits'))->toBe(18);
    $this->assertDatabaseCount('course_offering_requests', 0);
});
