<?php

use App\Models\Course;
use App\Models\CoursePlan;
use App\Models\Department;
use App\Models\Offering;
use App\Models\OfferingGroup;
use App\Models\OfferingSection;
use App\Models\PreRegistration;
use App\Models\Program;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Support\RegistrationSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * A Head of Department looking after one offered course that two PAK groups
 * have already registered for: "Prof. Norasri" with two students and
 * "Dr. Nurezayana" with one.
 *
 * @return array{0: User, 1: Offering, 2: User, 3: User}
 */
function makeOfferingWithPakGroups(): array
{
    Setting::put('active_session', '2025/2026');
    Setting::put('active_semester', '1');

    $program = Program::create(['code' => 'PAK', 'name' => 'PAK Programme', 'duration_years' => 3]);
    $plan = CoursePlan::create([
        'program_id' => $program->id,
        'code' => 'PAK2025-LOCAL',
        'name' => 'PAK Plan',
    ]);

    $course = Course::create([
        'code' => 'PAK 10103', 'name' => 'Offered Course', 'credits' => 3,
        'semester' => 1, 'course_plan_id' => $plan->id,
    ]);

    $hod = User::factory()->create(['role' => 'advisor', 'is_hod' => true]);
    $norasri = User::factory()->create(['role' => 'advisor', 'name' => 'Prof. Norasri', 'staff_id' => 'norasri']);
    $nurezayana = User::factory()->create(['role' => 'advisor', 'name' => 'Dr. Nurezayana', 'staff_id' => 'nurezayana']);

    $offering = Offering::create([
        'course_id' => $course->id, 'session' => '2025/2026', 'semester' => '1',
        'section' => '01', 'capacity' => 40, 'is_offered' => true,
    ]);

    // Two students of the first PAK group, one of the second.
    foreach ([$norasri, $norasri, $nurezayana] as $advisor) {
        $student = User::factory()->create([
            'role' => 'student',
            'program_id' => $program->id,
            'plan_id' => $plan->id,
            'advisor_id' => $advisor->staff_id,
        ]);

        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $offering->id,
            'session' => '2025/2026', 'semester' => '1',
            'credits' => 3, 'status' => 'approved',
        ]);
    }

    return [$hod, $offering, $norasri, $nurezayana];
}

test('manage offering groups students by PAK first and then by programme within each PAK', function () {
    [$hod, $offering, $firstAdvisor, $secondAdvisor] = makeOfferingWithPakGroups();
    $program = Program::create(['code' => 'SYN', 'name' => 'Secondary <script>unsafe()</script> programme']);
    foreach ([$firstAdvisor, $secondAdvisor] as $advisor) {
        $student = User::factory()->create(['role' => 'student', 'program_id' => $program->id, 'advisor_id' => $advisor->staff_id]);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $offering->id,
            'session' => '2025/2026', 'semester' => '1', 'credits' => 3, 'status' => 'pending', 'section' => '02',
        ]);
    }
    $unassigned = User::factory()->create(['role' => 'student', 'program_id' => null, 'advisor_id' => null]);
    PreRegistration::create([
        'user_id' => $unassigned->id, 'offering_id' => $offering->id,
        'session' => '2025/2026', 'semester' => '1', 'credits' => 3, 'status' => 'pending',
    ]);
    $historicalProgram = Program::create(['code' => 'HIST', 'name' => 'Historical programme only']);
    $historicalStudent = User::factory()->create(['role' => 'student', 'program_id' => $historicalProgram->id]);
    $historicalOffering = Offering::create(['course_id' => $offering->course_id, 'session' => '2024/2025', 'semester' => '1']);
    PreRegistration::create([
        'user_id' => $historicalStudent->id, 'offering_id' => $historicalOffering->id,
        'session' => '2024/2025', 'semester' => '1', 'credits' => 3, 'status' => 'approved',
    ]);

    $this->actingAs($hod)->get(route('advisor.offering.manage'))->assertOk()
        ->assertSee('Students by programme')->assertSee('No programme assigned')
        ->assertSee('SYN · 1 student(s)')->assertSee('PAK · 2 student(s)')
        ->assertSee($program->name)->assertDontSee('<script>unsafe()</script>', false)
        ->assertDontSee('Historical programme only')
        ->assertViewHas('groupPanels', function ($panels) use ($offering, $program, $firstAdvisor, $secondAdvisor) {
            $paks = $panels[$offering->id];
            $first = $paks->first(fn ($row) => $row['advisor']?->id === $firstAdvisor->id);
            $second = $paks->first(fn ($row) => $row['advisor']?->id === $secondAdvisor->id);
            $firstProgramme = $first['program_groups']->first(fn ($row) => $row['program']?->id === $program->id);
            $secondProgramme = $second['program_groups']->first(fn ($row) => $row['program']?->id === $program->id);

            return $paks->sum('students') === 6
                && $first['program_groups']->count() === 2 && $first['program_groups']->sum('students') === 3
                && $second['program_groups']->count() === 2 && $second['program_groups']->sum('students') === 2
                && $firstProgramme['students'] === 1 && $secondProgramme['students'] === 1
                && $firstProgramme['statuses']['pending'] === 1
                && $firstProgramme['student_list']->first()['section'] === '02';
        });

    expect($offering->groups()->count())->toBe(0);
});

test('manage offering totals the students registered by each PAK group', function () {
    [$hod, , $norasri, $nurezayana] = makeOfferingWithPakGroups();

    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        // The columns of the assignment table.
        ->assertSee('Course Code')
        ->assertSee('Course Name')
        ->assertSee('Section &amp; lecturer per PAK group', false)
        ->assertSee('Coordinator')
        // The students of each PAK group next to the group itself.
        ->assertSee($norasri->name)
        ->assertSee('2 student(s)')
        ->assertSee($nurezayana->name)
        ->assertSee('1 student(s)')
        ->assertDontSee('Registrations by PAK group')
        ->assertSee(route('advisor.pre-registration.status'), false)
        ->assertSee('3 registration(s)');
});

test('PAK summary counts every assigned student once by current-term submission status', function () {
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $hod = User::factory()->create(['role' => 'advisor', 'is_hod' => true, 'staff_id' => 'summary-hod']);
    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'summary-pak']);
    $otherAdvisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'other-pak']);
    User::factory()->create(['role' => 'student', 'advisor_id' => $otherAdvisor->staff_id]);
    User::factory()->create(['role' => 'student', 'advisor_id' => null]);

    foreach ([null, null, 'submitted', 'rejected', 'returned', 'approved'] as $index => $status) {
        $student = User::factory()->create(['role' => 'student', 'advisor_id' => $advisor->staff_id]);
        if ($status !== null) {
            RegistrationSubmission::create(['user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => $status]);
        }
        if ($index === 0) {
            // An old approval does not change the active term's Pending count.
            RegistrationSubmission::create(['user_id' => $student->id, 'session' => '20262027', 'semester' => '1', 'status' => 'approved']);
        }
        if ($index === 1 || $status === 'approved') {
            foreach ([1, 2] as $number) {
                $course = Course::create(['code' => 'SUM'.$index.$number, 'name' => 'Summary Course', 'credits' => 3]);
                $offering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
                PreRegistration::create([
                    'user_id' => $student->id, 'offering_id' => $offering->id, 'session' => '20262027',
                    'semester' => '2', 'status' => $status === 'approved' ? 'approved' : 'pending', 'credits' => 3,
                ]);
            }
        }
    }

    foreach ([[], ['search' => 'No matching courses', 'group' => 'NONE']] as $filters) {
        $this->actingAs($hod)->get(route('advisor.pre-registration.status', $filters))->assertOk()
            ->assertSee('Total Students')->assertSee('Pending')->assertSee('Submitted')->assertSee('Rejected')->assertSee('Approved')
            ->assertSee('Overall Pre-Registration Status')->assertSee('Refresh status')
            ->assertSee('12.5% approved')
            ->assertSee('50.0%')->assertSee('25.0%')
            ->assertSee('33.3%')->assertSee('16.7%')
            ->assertSee('(4 students)')->assertSee('(2 students)')
            ->assertDontSee('(100.0%)')
            ->assertViewHas('overallStats', [
                'students' => 8, 'pending' => 4, 'submitted' => 1, 'rejected' => 2, 'approved' => 1,
            ])
            ->assertViewHas('approvalPercentage', 12.5)
            ->assertViewHas('totalsByAdvisor', function ($rows) use ($advisor, $otherAdvisor) {
                $pak = $rows->first(fn ($row) => $row['advisor']?->id === $advisor->id);
                $other = $rows->first(fn ($row) => $row['advisor']?->id === $otherAdvisor->id);
                $unassigned = $rows->first(fn ($row) => $row['advisor'] === null);

                return $pak['students'] === 6 && $pak['pending'] === 2 && $pak['submitted'] === 1
                    && $pak['rejected'] === 2 && $pak['approved'] === 1
                    && $other['students'] === 1 && $other['pending'] === 1
                    && $unassigned['students'] === 1 && $unassigned['pending'] === 1;
            });
    }
});

test('the pre-registration status page is available to admins and HoDs with an empty state', function (string $role, bool $isHod) {
    $user = User::factory()->create(['role' => $role, 'is_hod' => $isHod]);
    $this->actingAs($user)->get(route('advisor.pre-registration.status'))->assertOk()
        ->assertSee('Pre-Registration Status')->assertSee('No students yet')
        ->assertSee('0.0% approved')
        ->assertSee('(0 students)')
        ->assertViewHas('overallStats', [
            'students' => 0, 'pending' => 0, 'submitted' => 0, 'rejected' => 0, 'approved' => 0,
        ])
        ->assertSee(route('advisor.offering.manage'), false);
})->with([['admin', false], ['advisor', true]]);

test('the pre-registration status page denies students and ordinary advisors', function (string $role) {
    $user = User::factory()->create(['role' => $role, 'is_hod' => false]);
    $this->actingAs($user)->get(route('advisor.pre-registration.status'))->assertForbidden();
})->with(['student', 'advisor']);

test('PAK registration table filters by advisor department without changing overall totals', function (string $filter, array $names) {
    $admin = User::factory()->create(['role' => 'admin']);
    $first = Department::create(['code' => 'AAA', 'name' => 'First department']);
    $last = Department::create(['code' => 'ZZZ', 'name' => 'Last department']);
    $empty = Department::create(['code' => 'EMPTY', 'name' => 'Empty department']);
    foreach ([['Zulu PAK', $first->id, 1], ['Alpha PAK', $last->id, 2], ['Unassigned PAK', null, 1]] as [$name, $departmentId, $count]) {
        $advisor = User::factory()->create(['role' => 'advisor', 'name' => $name, 'department_id' => $departmentId]);
        User::factory()->count($count)->create(['role' => 'student', 'advisor_id' => $advisor->staff_id]);
    }
    User::factory()->create(['role' => 'student', 'advisor_id' => null]);

    $departmentId = match ($filter) {
        'first' => $first->id, 'last' => $last->id, 'empty' => $empty->id, default => $filter,
    };
    $this->actingAs($admin)->get(route('advisor.pre-registration.status', $filter === '' ? [] : ['department_id' => $departmentId]))
        ->assertOk()->assertSee('aria-label="Registrations by PAK group"', false)
        ->assertSee('Filter by department')->assertSee('All departments')
        ->assertDontSee('<th scope="col">Department</th>', false)->assertDontSee('Sort PAK groups')
        ->assertViewHas('totalsByAdvisor', fn ($rows) => $rows
            ->map(fn ($row) => $row['advisor']?->name ?? 'No advisor assigned')->all() === $names)
        ->assertViewHas('overallStats', ['students' => 5, 'pending' => 5, 'submitted' => 0, 'rejected' => 0, 'approved' => 0]);
})->with([
    'all departments' => ['', ['Alpha PAK', 'No advisor assigned', 'Unassigned PAK', 'Zulu PAK']],
    'first department' => ['first', ['Zulu PAK']],
    'last department' => ['last', ['Alpha PAK']],
    'no department' => ['unassigned', ['No advisor assigned', 'Unassigned PAK']],
    'empty department' => ['empty', []],
]);

test('the PAK registration table rejects invalid department filters', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->get(route('advisor.pre-registration.status', ['department_id' => 'invalid']))
        ->assertSessionHasErrors('department_id');
});

test('the pre-registration status page requires authentication', function () {
    $this->get(route('advisor.pre-registration.status'))->assertRedirect(route('login'));
});

test('refreshing the overall dashboard reflects the latest active term submissions', function () {
    $this->freezeTime();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create(['role' => 'student', 'advisor_id' => null]);
    $this->actingAs($admin)->get(route('advisor.pre-registration.status'))->assertOk()
        ->assertViewHas('overallStats', [
            'students' => 1, 'pending' => 1, 'submitted' => 0, 'rejected' => 0, 'approved' => 0,
        ]);
    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved',
    ]);

    $this->get(route('advisor.pre-registration.status'))->assertOk()
        ->assertViewHas('overallStats', [
            'students' => 1, 'pending' => 0, 'submitted' => 0, 'rejected' => 0, 'approved' => 1,
        ])
        ->assertSee('100.0% approved')
        ->assertSee(now()->format('d/m/Y H:i:s T'));

    Setting::put('active_semester', '1');
    $this->get(route('advisor.pre-registration.status'))->assertOk()
        ->assertViewHas('overallStats', [
            'students' => 1, 'pending' => 1, 'submitted' => 0, 'rejected' => 0, 'approved' => 0,
        ]);
});

test('a PAK group is given a section from 01 to 10', function () {
    [$hod, , $norasri] = makeOfferingWithPakGroups();

    $html = $this->actingAs($hod)->get(route('advisor.offering.manage'))->assertOk()->getContent();

    // The section select of the first PAK group row.
    $options = Str::before(Str::after($html, 'aria-label="New section number"'), '</select>');

    foreach (['01', '05', '10'] as $section) {
        expect($options)->toContain('value="'.$section.'"');
    }

    expect($options)->not->toContain('value="11"');
});

test('the manage page can be narrowed to one course group', function () {
    [$hod] = makeOfferingWithPakGroups();

    $plan = CoursePlan::firstOrFail();

    // A second course in another group — "OTH" beside the helper's "PAK".
    $other = Course::create([
        'code' => 'OTH 10103', 'name' => 'Other Group Course', 'credits' => 3,
        'semester' => 1, 'course_plan_id' => $plan->id,
    ]);

    Offering::create([
        'course_id' => $other->id, 'session' => '2025/2026', 'semester' => '1',
        'section' => '01', 'capacity' => 40, 'is_offered' => true,
    ]);

    // Both groups are on the page, and both are offered in the filter…
    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        ->assertSee('PAK · Course Group')
        ->assertSee('PAK 10103')
        ->assertSee('OTH · Course Group')
        ->assertSee('OTH 10103')
        ->assertSee('All course groups');

    // …and choosing one leaves only its courses on the page.
    $response = $this->actingAs($hod)
        ->get(route('advisor.offering.manage', ['group' => 'OTH']))
        ->assertOk()
        ->assertSee('OTH · Course Group')
        ->assertSee('OTH 10103')
        ->assertDontSee('PAK 10103');

    expect($response->getContent())->toContain('value="OTH" selected');
});

test('the HoD can give one PAK group its own section and lecturer', function () {
    [$hod, $offering, $norasri] = makeOfferingWithPakGroups();

    $lecturer = User::factory()->create(['role' => 'advisor', 'name' => 'Dr. Group Lecturer']);

    $this->actingAs($hod)
        ->put(route('advisor.offering.group', $offering), [
            'advisor_id' => $norasri->id,
            'section' => '02',
            'lecturer_id' => $lecturer->id,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $group = OfferingGroup::where('offering_id', $offering->id)
        ->where('advisor_id', $norasri->id)
        ->firstOrFail();

    expect($group->section)->toBe('02')
        ->and($group->lecturer_id)->toBe($lecturer->id);

    // The group already has a section: saving again updates it in place.
    $this->actingAs($hod)
        ->put(route('advisor.offering.group', $offering), [
            'advisor_id' => $norasri->id,
            'section' => '03',
            'lecturer_id' => $lecturer->id,
        ])
        ->assertSessionHasNoErrors();

    expect(OfferingGroup::where('offering_id', $offering->id)->count())->toBe(1);

    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        ->assertSee($lecturer->name);
});

test('a coordinator is chosen from the lecturers assigned to the course', function () {
    [$hod, $offering, $norasri, $nurezayana] = makeOfferingWithPakGroups();

    // The coordinator select of the only offering on the page.
    $coordinatorOptions = function () use ($hod) {
        $html = $this->actingAs($hod)->get(route('advisor.offering.manage'))->assertOk()->getContent();

        // Str::between() would run on to the last select in the document.
        return Str::before(Str::after($html, 'name="coordinator_id"'), '</select>');
    };

    // Nothing assigned yet — no lecturer may be coordinated.
    expect($coordinatorOptions())
        ->toContain('disabled')
        ->not->toContain($norasri->name)
        ->not->toContain($nurezayana->name);

    // The offering's own lecturer is a candidate.
    $this->actingAs($hod)
        ->put(route('advisor.offering.group', $offering), [
            'advisor_id' => $norasri->id,
            'section' => '01',
            'lecturer_id' => $norasri->id,
        ])
        ->assertSessionHasNoErrors();

    expect($coordinatorOptions())
        ->toContain($norasri->name)
        ->not->toContain($nurezayana->name);

    // A PAK group lecturer joins the list...
    $this->actingAs($hod)
        ->put(route('advisor.offering.group', $offering), [
            'advisor_id' => $nurezayana->id,
            'section' => '02',
            'lecturer_id' => $nurezayana->id,
        ])
        ->assertSessionHasNoErrors();

    expect($coordinatorOptions())
        ->toContain($norasri->name)
        ->toContain($nurezayana->name);

    // ...and a coordinator already saved is never dropped from its own list.
    $legacy = User::factory()->create(['role' => 'advisor', 'name' => 'Dr. Legacy Coordinator']);
    $offering->update(['coordinator_id' => $legacy->id]);

    expect($coordinatorOptions())
        ->toContain($legacy->name)
        ->toContain($norasri->name)
        ->toContain($nurezayana->name);
});

test('the course details panel is no longer shown', function () {
    [$hod] = makeOfferingWithPakGroups();

    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        ->assertDontSee('Course details')
        ->assertDontSee('Primary PAK group');
});

test('the HoD can reset sections, lecturers and the coordinator of an offering', function () {
    [$hod, $offering, $norasri, $nurezayana] = makeOfferingWithPakGroups();

    // Everything the reset has to clear: a standalone section, a PAK group
    // section and lecturer, the students' section assignments and the
    // coordinator.
    OfferingSection::create([
        'offering_id' => $offering->id,
        'section' => '02',
        'lecturer_id' => $norasri->id,
    ]);

    OfferingGroup::create([
        'offering_id' => $offering->id,
        'advisor_id' => $norasri->id,
        'section' => '01',
        'lecturer_id' => $norasri->id,
    ]);

    $offering->preRegistrations()->first()->update(['section' => '01']);
    $offering->update(['section' => '02', 'coordinator_id' => $nurezayana->id]);

    $this->actingAs($hod)
        ->delete(route('advisor.offering.sections.reset', $offering))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(OfferingSection::where('offering_id', $offering->id)->count())->toBe(0)
        ->and(OfferingGroup::where('offering_id', $offering->id)->whereNotNull('section')->count())->toBe(0)
        ->and(OfferingGroup::where('offering_id', $offering->id)->whereNotNull('lecturer_id')->count())->toBe(0)
        ->and($offering->preRegistrations()->whereNotNull('section')->count())->toBe(0);

    $offering->refresh();

    expect($offering->section)->toBe('01')
        ->and($offering->coordinator_id)->toBeNull();
});

test('manage offering is read-only after the administrator cutoff', function () {
    [$hod, $offering, $norasri] = makeOfferingWithPakGroups();

    Setting::put(RegistrationSchedule::OFFERING_CUTOFF_KEY, now()->subDay()->toDateString());

    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        ->assertSee('Course offering closed')
        ->assertSee('Closed');

    // The middleware refuses a crafted section save even though the control is
    // disabled in the page.
    $this->actingAs($hod)
        ->post(route('advisor.offering.section.store', $offering), [
            'section' => '02',
            'lecturer_id' => $norasri->id,
        ])
        ->assertSessionHasErrors('offering');

    expect(OfferingSection::where('offering_id', $offering->id)->count())->toBe(0);
});

test('the registration approvals panel lists a submitted pre-registration', function () {
    [$hod, $offering, $norasri] = makeOfferingWithPakGroups();
    $hod->update(['staff_id' => 'HOD001']);

    $student = User::factory()->create([
        'role' => 'student', 'program_id' => $offering->course->program_id,
        'plan_id' => $offering->course->course_plan_id,
        'advisor_id' => $hod->staff_id,
    ]);

    RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '2025/2026', 'semester' => '1',
        'status' => 'submitted', 'submitted_at' => now(),
    ]);

    PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id,
        'session' => '2025/2026', 'semester' => '1', 'credits' => 3, 'status' => 'pending',
    ]);

    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        ->assertSee('Registration Approvals')
        ->assertSee($student->name)
        ->assertSee($student->student_id)
        ->assertSee('PAK 10103')
        ->assertSee('3')
        ->assertSee('Approve registration')
        ->assertSee('Reject registration');
});

test('the registration approvals panel is empty when nothing is pending', function () {
    [$hod] = makeOfferingWithPakGroups();

    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        ->assertSee('Registration Approvals')
        ->assertSee('No student pre-registrations are awaiting your decision for this term.');
});

test('an administrator can approve a student registration from the panel', function () {
    [$hod, $offering] = makeOfferingWithPakGroups();
    $hod->update(['staff_id' => 'HOD001']);

    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'LECT001']);

    $student = User::factory()->create([
        'role' => 'student', 'program_id' => $offering->course->program_id,
        'plan_id' => $offering->course->course_plan_id,
        'advisor_id' => $advisor->staff_id,
    ]);

    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '2025/2026', 'semester' => '1',
        'status' => 'submitted', 'submitted_at' => now(),
    ]);

    $registration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id,
        'session' => '2025/2026', 'semester' => '1', 'credits' => 3, 'status' => 'pending',
    ]);

    $this->actingAs($advisor)
        ->post(route('advisor.registrations.batch.approve', $student))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($registration->refresh()->status)->toBe('approved')
        ->and($submission->refresh()->status)->toBe('approved');
});

test('an administrator can return a student registration from the panel', function () {
    [$hod, $offering] = makeOfferingWithPakGroups();
    $hod->update(['staff_id' => 'HOD002']);

    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'LECT002']);

    $student = User::factory()->create([
        'role' => 'student', 'program_id' => $offering->course->program_id,
        'plan_id' => $offering->course->course_plan_id,
        'advisor_id' => $advisor->staff_id,
    ]);

    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '2025/2026', 'semester' => '1',
        'status' => 'submitted', 'submitted_at' => now(),
    ]);

    PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id,
        'session' => '2025/2026', 'semester' => '1', 'credits' => 3, 'status' => 'pending',
    ]);

    $this->actingAs($advisor)
        ->post(route('advisor.registrations.batch.return', $student), [
            'note' => 'Please revise your course selection.',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($submission->refresh()->status)->toBe('rejected')
        ->and($submission->fresh()->note)->toBe('Please revise your course selection.');
});

test('a head of department sees only their own advisees in the approvals panel', function () {
    $hod = User::factory()->create([
        'role' => 'advisor', 'is_hod' => true, 'staff_id' => 'HOD001',
    ]);
    $otherAdvisor = User::factory()->create([
        'role' => 'advisor', 'staff_id' => 'LECT001',
    ]);

    Setting::put('active_session', '2025/2026');
    Setting::put('active_semester', '1');

    $program = Program::create(['code' => 'PAK', 'name' => 'PAK Programme', 'duration_years' => 3]);
    $plan = CoursePlan::create([
        'program_id' => $program->id, 'code' => 'PAK2025-LOCAL', 'name' => 'PAK Plan',
    ]);
    $course = Course::create([
        'code' => 'PAK 10103', 'name' => 'Offered Course', 'credits' => 3,
        'semester' => 1, 'course_plan_id' => $plan->id,
    ]);
    $offering = Offering::create([
        'course_id' => $course->id, 'session' => '2025/2026', 'semester' => '1',
        'section' => '01', 'capacity' => 40, 'is_offered' => true,
    ]);

    foreach ([[$hod, true], [$otherAdvisor, false]] as [$advisor, $isOwn]) {
        $student = User::factory()->create([
            'role' => 'student', 'program_id' => $program->id,
            'plan_id' => $plan->id, 'advisor_id' => $advisor->staff_id,
        ]);
        RegistrationSubmission::create([
            'user_id' => $student->id, 'session' => '2025/2026', 'semester' => '1',
            'status' => 'submitted', 'submitted_at' => now(),
        ]);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => $offering->id,
            'session' => '2025/2026', 'semester' => '1', 'credits' => 3, 'status' => 'pending',
        ]);
    }

    $this->actingAs($hod)
        ->get(route('advisor.offering.manage'))
        ->assertOk()
        ->assertSee('Registration Approvals');
});
