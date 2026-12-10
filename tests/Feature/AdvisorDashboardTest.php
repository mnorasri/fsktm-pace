<?php

use App\Models\Course;
use App\Models\CoursePlan;
use App\Models\Department;
use App\Models\Offering;
use App\Models\PreRegistration;
use App\Models\Program;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\StudyPlanEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('supervisee list shows active-term registration colour and text independently of study plan status', function (?string $status, bool $hasCourses, string $tone, string $label) {
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'status-advisor']);
    $student = User::factory()->create([
        'role' => 'student', 'advisor_id' => $advisor->staff_id, 'plan_status' => 'approved',
    ]);
    if ($status !== null) {
        RegistrationSubmission::create([
            'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => $status,
        ]);
    }
    // An approval in another term must not colour this term's row green.
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '1', 'status' => 'approved',
    ]);
    if ($hasCourses) {
        $course = Course::create(['code' => 'STATUS10103', 'name' => 'Status course', 'credits' => 3]);
        $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $offering->id,
            'session' => '20262027', 'semester' => '2', 'status' => 'pending', 'credits' => 3,
        ]);
    }

    $this->actingAs($advisor)->get(route('advisor.dashboard'))->assertOk()
        ->assertSee('data-registration-status="'.$tone.'"', false)
        ->assertSee('title="Pre-registration: '.$label.'"', false)
        ->assertSee('badge-'.$tone, false);
})->with([
    'not submitted' => [null, false, 'slate', 'Not submitted yet'],
    'selected but not submitted' => [null, true, 'amber', 'Pending'],
    'submitted' => ['submitted', false, 'sky', 'Submitted'],
    'approved' => ['approved', false, 'emerald', 'Registered'],
    'rejected' => ['rejected', false, 'rose', 'Revision'],
    'legacy returned' => ['returned', false, 'rose', 'Revision'],
]);

/**
 * An advisor with one advisee whose plan holds four courses: an odd and an
 * even course in Year 1, a Year 2 course, and a Year 1 course that wrongly
 * lists the Year 2 course as its prerequisite.
 *
 * @return array{0: User, 1: User}
 */
function makeAdvisorWithAdvisee(): array
{
    $program = Program::create(['code' => 'ADV', 'name' => 'Advisor Programme', 'duration_years' => 2]);
    $plan = CoursePlan::create([
        'program_id' => $program->id,
        'code' => 'ADV2025-LOCAL',
        'name' => 'Advisor Plan',
    ]);

    $odd = Course::create([
        'code' => 'ADV 10103', 'name' => 'Odd Course', 'credits' => 3,
        'semester' => 1, 'course_plan_id' => $plan->id,
    ]);
    $even = Course::create([
        'code' => 'ADV 10203', 'name' => 'Even Course', 'credits' => 3,
        'semester' => 2, 'course_plan_id' => $plan->id,
    ]);
    $later = Course::create([
        'code' => 'ADV 30103', 'name' => 'Planned Later', 'credits' => 3,
        'semester' => 3, 'course_plan_id' => $plan->id,
    ]);
    $needsLater = Course::create([
        'code' => 'ADV 20203', 'name' => 'Needs A Later Course', 'credits' => 3,
        'semester' => 2, 'course_plan_id' => $plan->id, 'prerequisites' => 'ADV 30103',
    ]);

    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'adv-odd']);

    $student = User::factory()->create([
        'role' => 'student',
        'program_id' => $program->id,
        'plan_id' => $plan->id,
        'advisor_id' => $advisor->staff_id,
        'plan_status' => 'submitted',
    ]);

    // Year 1 Semester 1 → the odd course. Year 1 Semester 2 → both even ones.
    // Year 2 Semester 1 → the course the Year 1 course depends on.
    $slots = [
        [$odd, 1, 1],
        [$even, 1, 2],
        [$needsLater, 1, 2],
        [$later, 2, 1],
    ];

    foreach ($slots as [$course, $year, $semester]) {
        StudyPlanEntry::create([
            'user_id' => $student->id,
            'course_plan_id' => $plan->id,
            'course_id' => $course->id,
            'year' => $year,
            'semester' => $semester,
            'status' => 'PLANNED',
        ]);
    }

    return [$advisor, $student];
}

test('the supervisee list keeps students beyond the 35 visible row limit available for scrolling', function () {
    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'scroll-advisor']);
    $students = User::factory()->count(36)->create(['role' => 'student', 'advisor_id' => $advisor->staff_id]);

    $response = $this->actingAs($advisor)->get(route('advisor.dashboard'))
        ->assertOk()
        ->assertSee('data-visible-limit="35"', false)
        ->assertViewHas('students', fn ($rows) => $rows->count() === 36);

    foreach ($students as $student) {
        $response->assertSee('data-student-id="'.$student->id.'"', false);
    }
});

test('selected student information appears above the tabs on the page and detail fragment', function (string $route) {
    [$advisor, $student] = makeAdvisorWithAdvisee();
    $department = Department::create(['code' => 'INFO', 'name' => 'Student Information Department']);
    $student->update(['department_id' => $department->id, 'phone' => '0123456789']);
    $other = User::factory()->create([
        'role' => 'student', 'advisor_id' => $advisor->staff_id,
        'name' => 'Different Selected Student', 'email' => 'different@example.test',
    ]);

    $this->actingAs($advisor)->get(route($route, ['student' => $student->id]))
        ->assertOk()
        ->assertSeeInOrder(['Student information', $student->name, $student->email, '0123456789', $department->name, 'ADV2025-LOCAL', 'class="supervisee-tabs"'], false);

    $this->get(route('advisor.dashboard.detail', ['student' => $other->id]))
        ->assertOk()
        ->assertSeeInOrder(['Student information', $other->name, $other->email, 'Not assigned', 'class="supervisee-tabs"'], false)
        ->assertDontSee($student->email)
        ->assertDontSee('0123456789');
})->with(['advisor.dashboard', 'advisor.dashboard.detail']);

test('the advisor dashboard shows a supervisee plan as a per-year odd / even grid', function () {
    [$advisor, $student] = makeAdvisorWithAdvisee();

    $response = $this->actingAs($advisor)
        ->get(route('advisor.dashboard', ['student' => $student->id, 'tab' => 'plan']))
        ->assertOk();

    $response->assertSee($student->name)
        ->assertSeeInOrder(['Supervisee summary', 'Total Advisees', 'Registrations to Approve', 'id="supervisee-list"'], false)
        ->assertSeeInOrder(['Supervisee summary', 'aria-label="Account menu"', 'id="main-content"'], false)
        ->assertDontSee('Pick a supervisee to review their pre-registration and study plan')
        ->assertDontSee('Pending Study Plans')
        ->assertSee('Year 1')
        ->assertSee('Year 2')
        ->assertSee('Semester 1')
        ->assertSee('Semester 2')
        ->assertSee('ADV 10103')
        ->assertSee('ADV 10203')
        ->assertSee('ADV 20203')
        ->assertSee('ADV 30103')
        // The advisor sees the same prerequisite flags the student does.
        ->assertSee('Prereq misplaced: ADV 30103')
        ->assertSee('1 prerequisite violation(s)')
        // And can still approve the plan from the same panel.
        ->assertSee(route('advisor.plans.approve', $student), false);

    $html = $response->getContent();

    // A term card per semester per year, odd before even, and one row per
    // course — Year 2 Semester 2 has none.
    expect(substr_count($html, 'Semester 1</p>'))->toBe(2)
        ->and(substr_count($html, 'Semester 2</p>'))->toBe(2)
        ->and(substr_count($html, 'data-plan-entry'))->toBe(4)
        ->and($html)->toContain('ADV 10103 · Odd Course')
        ->and($html)->toContain('ADV 20203 · Needs A Later Course')
        ->and($html)->toContain('No courses in this term');
});

test('a supervisee who has not built a plan still shows their curriculum', function () {
    [$advisor, $student] = makeAdvisorWithAdvisee();

    $other = User::factory()->create([
        'role' => 'student',
        'program_id' => $student->program_id,
        'plan_id' => $student->plan_id,
        'advisor_id' => $advisor->staff_id,
    ]);

    // The supervisee with a plan gets the grid …
    $this->actingAs($advisor)
        ->get(route('advisor.dashboard', ['student' => $student->id, 'tab' => 'plan']))
        ->assertOk()
        ->assertSee('2 course(s) · 6 cr')
        ->assertSee('1 course(s) · 3 cr');

    // … the other one the read-only curriculum of the plan they were assigned.
    $response = $this->actingAs($advisor)
        ->get(route('advisor.dashboard', ['student' => $other->id, 'tab' => 'plan']))
        ->assertOk()
        ->assertSee($other->name)
        ->assertSee('has not built their own study plan yet')
        ->assertSee('ADV2025-LOCAL')
        ->assertSee('ADV 10103')
        ->assertSee('ADV 10203')
        ->assertSee('ADV 20203')
        ->assertSee('ADV 30103')
        ->assertSee('4 course(s) · 12 credits')
        ->assertDontSee('This student has not built a study plan yet.');

    // Read-only: the curriculum view carries no editable plan rows.
    expect($response->getContent())->not->toContain('data-plan-entry');
});

test('a supervisee whose plan has no courses gets a clear notice', function () {
    [$advisor] = makeAdvisorWithAdvisee();

    $program = Program::create(['code' => 'EMP', 'name' => 'Empty Programme', 'duration_years' => 3]);
    $empty = CoursePlan::create([
        'program_id' => $program->id,
        'code' => 'EMP2025-LOCAL',
        'name' => 'Empty Plan',
    ]);

    $student = User::factory()->create([
        'role' => 'student',
        'program_id' => $program->id,
        'plan_id' => $empty->id,
        'advisor_id' => $advisor->staff_id,
    ]);

    $this->actingAs($advisor)
        ->get(route('advisor.dashboard', ['student' => $student->id, 'tab' => 'plan']))
        ->assertOk()
        ->assertSee($student->name)
        ->assertSee('EMP2025-LOCAL has no courses in its curriculum yet.');
});

test('a supervisee without a study plan falls back to the empty state', function () {
    [$advisor] = makeAdvisorWithAdvisee();

    $student = User::factory()->create([
        'role' => 'student',
        'plan_id' => null,
        'advisor_id' => $advisor->staff_id,
    ]);

    $this->actingAs($advisor)
        ->get(route('advisor.dashboard', ['student' => $student->id, 'tab' => 'plan']))
        ->assertOk()
        ->assertSee($student->name)
        ->assertSee('This student has not built a study plan yet.');
});

test('the supervisee list is grouped by the study plan assigned to each student', function () {
    [$advisor, $student] = makeAdvisorWithAdvisee();

    $otherProgram = Program::create(['code' => 'BEE', 'name' => 'Electrical Programme', 'duration_years' => 3]);
    $otherPlan = CoursePlan::create([
        'program_id' => $otherProgram->id,
        'code' => 'BEE2025-LOCAL',
        'name' => 'BEE Plan',
    ]);

    User::factory()->create([
        'role' => 'student',
        'program_id' => $otherProgram->id,
        'plan_id' => $otherPlan->id,
        'advisor_id' => $advisor->staff_id,
    ]);

    User::factory()->create([
        'role' => 'student',
        'plan_id' => null,
        'advisor_id' => $advisor->staff_id,
    ]);

    $html = $this->actingAs($advisor)
        ->get(route('advisor.dashboard'))
        ->assertOk()
        ->getContent();

    // One section per plan, plans in code order, no-plan students last.
    expect(substr_count($html, 'data-supervisee-group>'))->toBe(3);

    $adv = strpos($html, 'ADV2025-LOCAL</p>');
    $bee = strpos($html, 'BEE2025-LOCAL</p>');
    $none = strpos($html, 'No study plan</p>');

    expect($adv)->not->toBeFalse()
        ->and($bee)->not->toBeFalse()
        ->and($none)->not->toBeFalse()
        ->and($adv)->toBeLessThan($bee)
        ->and($bee)->toBeLessThan($none);

    // The student on the plan the fixture built sits under its own heading.
    expect($html)->toContain('ADV2025-LOCAL</p>')
        ->and($html)->toContain('Advisor Plan');
});

test('a head of department sees only their own advisees, not the department', function () {
    [$advisor] = makeAdvisorWithAdvisee();

    $department = Department::create(['code' => 'HOD', 'name' => 'HoD Department']);

    $hod = User::factory()->create([
        'role' => 'advisor',
        'is_hod' => true,
        'department_id' => $department->id,
        'staff_id' => 'hod-advisee',
    ]);

    $own = User::factory()->create([
        'role' => 'student',
        'department_id' => $department->id,
        'advisor_id' => 'hod-advisee',
    ]);

    $colleague = User::factory()->create([
        'role' => 'student',
        'department_id' => $department->id,
        'advisor_id' => $advisor->staff_id,
    ]);

    $this->actingAs($hod)
        ->get(route('advisor.dashboard'))
        ->assertOk()
        ->assertSee($own->name)
        ->assertDontSee($colleague->name);
});
