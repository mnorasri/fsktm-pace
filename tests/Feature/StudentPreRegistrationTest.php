<?php

use App\Models\Course;
use App\Models\CoursePlan;
use App\Models\CourseType;
use App\Models\Offering;
use App\Models\PlanCourse;
use App\Models\PreRegistration;
use App\Models\Program;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\StudyPlanEntry;
use App\Models\User;
use App\Support\RegistrationSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Build a student with three plan courses: one odd, one even without
 * prerequisites and one even with an unmet prerequisite.
 *
 * @return array{0: User, 1: CoursePlan, 2: Course, 3: Course, 4: Course}
 */
function makePreRegStudent(): array
{
    $program = Program::create(['code' => 'PRE', 'name' => 'Pre-registration Programme']);
    $plan = CoursePlan::create([
        'program_id' => $program->id,
        'code' => 'PRE2025-LOCAL',
        'name' => 'Pre-registration Plan',
    ]);

    $odd = Course::create([
        'code' => 'PRE 10103', 'name' => 'Odd Course', 'credits' => 3,
        'semester' => 1, 'course_plan_id' => $plan->id,
    ]);
    $even = Course::create([
        'code' => 'PRE 10203', 'name' => 'Even Course', 'credits' => 3,
        'semester' => 2, 'course_plan_id' => $plan->id,
    ]);
    $locked = Course::create([
        'code' => 'PRE 20303', 'name' => 'Locked Course', 'credits' => 3,
        'semester' => 2, 'course_plan_id' => $plan->id, 'prerequisites' => 'PRE 10103',
    ]);

    $student = User::factory()->create([
        'role' => 'student',
        'program_id' => $program->id,
        'plan_id' => $plan->id,
        // Registration only opens for an approved plan; individual tests that
        // care about the gate set their own status.
        'plan_status' => 'approved',
    ]);

    return [$student, $plan, $odd, $even, $locked];
}

function offerInActiveTerm(Course $course, bool $offered = true): Offering
{
    return Offering::create([
        'course_id' => $course->id,
        'session' => '20262027',
        'semester' => '2',
        'section' => '01',
        'capacity' => 40,
        'is_offered' => $offered,
    ]);
}

function addPreRegElectiveSlot(CoursePlan $plan): void
{
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_OPTION], ['name' => 'Elective Option']);
    $slot = Course::create([
        'code' => 'PRE-Elective1', 'name' => 'Elective slot', 'credits' => 3,
        'course_type_code' => CourseType::ELECTIVE_OPTION,
    ]);
    PlanCourse::create([
        'course_plan_id' => $plan->id, 'course_id' => $slot->id, 'category' => 'elective', 'year' => 3, 'semester' => 1,
    ]);
}

test('the bottom of My Registration repeats the approval panel and honours submission locks', function (?string $status) {
    [$student, , $course] = makePreRegStudent();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $offering = offerInActiveTerm($course);
    PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id,
        'session' => '20262027', 'semester' => '2', 'credits' => 3, 'status' => 'pending',
    ]);
    if ($status !== null) {
        RegistrationSubmission::create([
            'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => $status,
            'note' => 'Please review your selection.',
        ]);
    }

    $response = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertSeeInOrder(['My Registration', 'data-registration-approval-bottom'], false);
    $html = $response->getContent();
    $bottom = substr($html, strpos($html, 'data-registration-approval-bottom'));
    $locked = in_array($status, ['submitted', 'approved'], true);
    expect(substr_count($html, 'action="'.route('student.pre-registration.submit').'"'))->toBe($locked ? 0 : 2);
    if (! $locked) {
        expect($bottom)->toContain('Submit for approval')->not->toContain('disabled');
    } else {
        expect($bottom)->toContain($status === 'approved' ? 'Pre-registration approved by' : 'Pre-registration submitted');
    }
})->with([null, 'submitted', 'approved', 'rejected', 'returned']);

test('both approval buttons are disabled without courses or outside the registration window', function (bool $closed) {
    [$student, , $course] = makePreRegStudent();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    if ($closed) {
        $this->travelTo(now()->setDate(2026, 12, 7)->startOfDay());
        Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, '2026-12-06');
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => offerInActiveTerm($course)->id,
            'session' => '20262027', 'semester' => '2', 'credits' => 3, 'status' => 'pending',
        ]);
    }

    $html = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()->getContent();

    preg_match_all('/<form[^>]+action="'.preg_quote(route('student.pre-registration.submit'), '/').'"[^>]*>(.*?)<\\/form>/s', $html, $forms);
    expect($forms[1])->toHaveCount(2);
    foreach ($forms[1] as $form) {
        expect($form)->toContain('disabled');
    }
})->with([false, true]);

test('pre-registration mirrors the study plan and only enables offered courses', function () {
    [$student, $plan, $odd, $even, $locked] = makePreRegStudent();

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');

    // Only the odd course and the locked one are published for the term.
    offerInActiveTerm($odd);
    offerInActiveTerm($locked);

    $response = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk();
    $html = $response->getContent();

    // The saved plan supplies the list, laid out in the odd / even grid.
    $response->assertSee($odd->code)
        ->assertSee($even->code)
        ->assertSee($locked->code)
        ->assertSee('Semester 1')
        ->assertSee('Semester 2');

    expect(substr_count($html, 'btn-primary btn-sm'))->toBe(2)
        ->and($html)->toContain('Prerequisite warning — not yet fulfilled')
        ->and(substr_count($html, '>Not offered<'))->toBe(1)
        // Both offered courses can be added; prerequisite standing is a warning.
        ->and(substr_count($html, route('student.pre-registration.store', Offering::where('course_id', $odd->id)->first())))->toBe(1)
        ->and(substr_count($html, route('student.pre-registration.store', Offering::where('course_id', $locked->id)->first())))->toBe(1);
});

test('special semester appears in the third column without changing the saved plan', function () {
    [$student] = makePreRegStudent();
    $special = Course::create(['code' => 'SPECIAL10103', 'name' => 'Special Course', 'credits' => 3]);
    // Load once so all ordinary plan entries exist before adding a special term.
    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk();
    $entry = StudyPlanEntry::create([
        'user_id' => $student->id, 'course_id' => $special->id,
        'year' => 1, 'semester' => 3, 'status' => 'PLANNED',
    ]);

    $this->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('semesters', [1, 2, 3])
        ->assertSeeInOrder(['Year 1', 'Semester 1', 'Semester 2', 'Special Semester'])
        ->assertSee('lg:grid-cols-3');
    expect($entry->refresh()->semester)->toBe(3);
});

test('offered electives from the student plan appear at the bottom and can be registered', function () {
    [$student, $plan] = makePreRegStudent();
    addPreRegElectiveSlot($plan);
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_COURSE], ['name' => 'Elective Course']);
    $attributes = ['credits' => 3, 'semester' => 0, 'course_plan_id' => $plan->id, 'course_type_code' => CourseType::ELECTIVE_COURSE];
    $elective = Course::create([...$attributes, 'code' => 'ELE10103', 'name' => 'Offered Elective']);
    $unoffered = Course::create([...$attributes, 'code' => 'ELE10203', 'name' => 'Unoffered Elective']);
    $unpublished = Course::create([...$attributes, 'code' => 'ELE10303', 'name' => 'Unpublished Elective']);
    $outside = Course::create([...$attributes, 'course_plan_id' => null, 'code' => 'ELE10403', 'name' => 'Other Plan Elective']);
    $offering = offerInActiveTerm($elective);
    offerInActiveTerm($unpublished, false);
    offerInActiveTerm($outside);
    Offering::create(['course_id' => $unoffered->id, 'session' => '20252026', 'semester' => '2', 'is_offered' => true]);

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('semesters', [1, 2])
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->count() === 1 && $rows->first()['addable'])
        ->assertSeeInOrder(['Offered elective courses', $elective->code, 'My Registration'])
        ->assertSee(route('student.pre-registration.store', $offering), false)
        ->assertDontSee($unoffered->name)->assertDontSee($unpublished->name)->assertDontSee($outside->name);

    $this->post(route('student.pre-registration.store', $offering))->assertSessionHasNoErrors();
    $this->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->first()['selected'] && ! $rows->first()['addable']);
    $this->assertDatabaseHas('pre_registrations', ['user_id' => $student->id, 'offering_id' => $offering->id, 'status' => 'pending']);
    $this->assertDatabaseMissing('study_plan_entries', ['user_id' => $student->id, 'course_id' => $elective->id]);
});

test('electives mapped through study plan details are shown even without direct ownership by that plan', function () {
    [$student, $plan] = makePreRegStudent();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_COURSE], ['name' => 'Elective Course']);
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_OPTION], ['name' => 'Elective Option']);
    $otherPlan = CoursePlan::create(['program_id' => $plan->program_id, 'code' => 'OTHER2023', 'name' => 'Other Plan']);
    foreach (['BIT30603' => null, 'BIT34303' => $otherPlan->id] as $code => $owner) {
        $course = Course::create([
            'code' => $code, 'name' => $code.' elective', 'credits' => 3,
            'course_plan_id' => $owner, 'course_type_code' => CourseType::ELECTIVE_COURSE,
        ]);
        PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $course->id, 'category' => 'elective']);
        offerInActiveTerm($course);
    }
    $placeholder = Course::create([
        'code' => 'BIT-Elective3', 'name' => 'Elective placeholder', 'credits' => 3,
        'course_type_code' => CourseType::ELECTIVE_OPTION,
    ]);
    PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $placeholder->id, 'category' => 'elective']);
    offerInActiveTerm($placeholder);

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->pluck('course.code')->values()->all() === ['BIT30603', 'BIT34303'])
        ->assertSeeInOrder(['Offered elective courses', 'BIT30603', 'BIT34303']);
});

test('elective offerings use course type or absence of both year and semester in the students own plan', function (?string $type, ?int $year, ?int $semester, bool $expected) {
    [$student, $plan] = makePreRegStudent();
    addPreRegElectiveSlot($plan);
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    if ($type !== null) {
        CourseType::firstOrCreate(['code' => $type], ['name' => $type.' courses']);
    }
    $course = Course::create([
        'code' => 'POOL30103', 'name' => 'Plan-specific elective', 'credits' => 3,
        'semester' => 4, 'course_type_code' => $type,
    ]);
    PlanCourse::create([
        'course_plan_id' => $plan->id, 'course_id' => $course->id,
        'year' => $year, 'semester' => $semester, 'category' => 'elective',
    ]);
    offerInActiveTerm($course);

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->contains('course.id', $course->id) === $expected);
})->with([
    'CT07 with a term' => ['CT07', 2, 2, true],
    'specialization without a term' => ['CT04', null, null, true],
    'untyped without a term' => [null, null, null, true],
    'specialization with a term' => ['CT04', 2, 2, false],
    'missing year only' => ['CT04', null, 2, false],
    'missing semester only' => ['CT04', 2, null, false],
    'CT07A without a term' => ['CT07A', null, null, false],
    'CT07A with a term' => ['CT07A', 2, 2, false],
]);

test('untyped direct courses without a curriculum term are electives but pinned placement overrides that fallback', function () {
    [$student, $plan] = makePreRegStudent();
    addPreRegElectiveSlot($plan);
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $courses = collect();
    foreach (['DIRECT0' => 0, 'DIRECT99' => 99, 'PINNED99' => 99] as $code => $semester) {
        $course = Course::create([
            'code' => $code, 'name' => $code.' course', 'credits' => 3,
            'semester' => $semester, 'course_plan_id' => $plan->id,
        ]);
        offerInActiveTerm($course);
        $courses->put($code, $course);
    }
    PlanCourse::create([
        'course_plan_id' => $plan->id, 'course_id' => $courses['PINNED99']->id,
        'year' => 2, 'semester' => 1,
    ]);

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->pluck('course.code')->all() === ['DIRECT0', 'DIRECT99']);
    foreach (['DIRECT0', 'DIRECT99'] as $code) {
        $this->assertDatabaseMissing('study_plan_entries', ['user_id' => $student->id, 'course_id' => $courses[$code]->id]);
    }
});

test('offered unplaced specialization courses can be registered but unrelated and inactive offerings stay out of the elective panel', function () {
    [$student, $plan] = makePreRegStudent();
    addPreRegElectiveSlot($plan);
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    CourseType::firstOrCreate(['code' => 'CT04'], ['name' => 'Specialization Courses']);
    $courses = collect();
    foreach (['ELIGIBLE', 'UNPUBLISHED', 'OTHERTERM', 'UNRELATED'] as $code) {
        $course = Course::create([
            'code' => $code, 'name' => $code.' specialization', 'credits' => 3, 'course_type_code' => 'CT04',
        ]);
        if ($code !== 'UNRELATED') {
            PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $course->id, 'category' => 'required']);
        }
        $offering = Offering::create([
            'course_id' => $course->id, 'session' => '20262027',
            'semester' => $code === 'OTHERTERM' ? '1' : '2', 'is_offered' => $code !== 'UNPUBLISHED',
        ]);
        $courses->put($code, $offering);
    }

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->pluck('course.code')->all() === ['ELIGIBLE']);
    $this->post(route('student.pre-registration.store', $courses['ELIGIBLE']))->assertSessionHasNoErrors();
    $this->assertDatabaseHas('pre_registrations', [
        'user_id' => $student->id, 'offering_id' => $courses['ELIGIBLE']->id, 'status' => 'pending',
    ]);
});

test('offered elective controls respect submission locks and the credit cap', function (string $restriction) {
    [$student, $plan] = makePreRegStudent();
    addPreRegElectiveSlot($plan);
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_COURSE], ['name' => 'Elective Course']);
    $elective = Course::create([
        'code' => 'ELE20103', 'name' => 'Restricted Elective', 'credits' => 3,
        'semester' => 0, 'course_plan_id' => $plan->id, 'course_type_code' => CourseType::ELECTIVE_COURSE,
    ]);
    $offering = offerInActiveTerm($elective);
    if ($restriction === 'closed') {
        $this->travelTo(now()->setDate(2026, 12, 7)->startOfDay());
        Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, '2026-12-06');
    } elseif ($restriction === 'cap') {
        $load = Course::create(['code' => 'LOAD1800', 'name' => 'Existing Load', 'credits' => 18]);
        PreRegistration::create([
            'user_id' => $student->id, 'offering_id' => offerInActiveTerm($load)->id,
            'session' => '20262027', 'semester' => '2', 'credits' => 18, 'status' => 'pending',
        ]);
    } else {
        RegistrationSubmission::create(['user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => $restriction]);
    }

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => ! $rows->first()['addable']);
    $this->post(route('student.pre-registration.store', $offering))->assertSessionHasErrors('offering');
    $this->assertDatabaseMissing('pre_registrations', ['user_id' => $student->id, 'offering_id' => $offering->id]);
})->with(['submitted', 'approved', 'cap', 'closed']);

test('the offered elective panel is hidden when there are no offered electives', function () {
    [$student] = makePreRegStudent();
    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertDontSee('aria-label="Offered elective courses"', false)
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->isEmpty());
});

test('plans without elective slots hide offered catalogue electives even when another plan has slots', function () {
    [$student, $plan, $required] = makePreRegStudent();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    CourseType::firstOrCreate(['code' => 'CT07'], ['name' => 'Elective Courses']);
    $elective = Course::create([
        'code' => 'HIDDENCT07', 'name' => 'Catalogue elective without slots', 'credits' => 3,
        'course_plan_id' => $plan->id, 'course_type_code' => 'CT07', 'semester' => 99,
    ]);
    $unplaced = Course::create(['code' => 'HIDDENPOOL', 'name' => 'Unplaced course without slots', 'credits' => 3]);
    PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $unplaced->id, 'category' => 'elective']);
    $otherPlan = CoursePlan::create(['program_id' => $plan->program_id, 'code' => 'OTHER-SLOTS', 'name' => 'Other plan']);
    addPreRegElectiveSlot($otherPlan);
    foreach ([$elective, $unplaced, $required] as $course) {
        offerInActiveTerm($course);
    }

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->isEmpty())
        ->assertDontSee('aria-label="Offered elective courses"', false)
        ->assertDontSee($elective->name)->assertDontSee($unplaced->name)
        ->assertSee($required->name);
});

test('direct curriculum elective slots and legacy elective placeholders enable the elective offering panel', function (bool $legacy) {
    [$student, $plan] = makePreRegStudent();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    if ($legacy) {
        PlanCourse::create([
            'course_plan_id' => $plan->id, 'placeholder_key' => 'elective_1',
            'category' => 'elective', 'year' => 3, 'semester' => 1, 'credits' => 3,
        ]);
    } else {
        CourseType::firstOrCreate(['code' => 'CT07A'], ['name' => 'Elective Option']);
        Course::create([
            'code' => 'DIRECT-SLOT', 'name' => 'Direct elective slot', 'credits' => 3,
            'course_plan_id' => $plan->id, 'course_type_code' => 'CT07A', 'semester' => 5,
        ]);
    }
    CourseType::firstOrCreate(['code' => 'CT07'], ['name' => 'Elective Courses']);
    $elective = Course::create([
        'code' => 'VISIBLEPOOL', 'name' => 'Eligible catalogue elective', 'credits' => 3,
        'course_plan_id' => $plan->id, 'course_type_code' => 'CT07', 'semester' => 99,
    ]);
    offerInActiveTerm($elective);

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredElectives', fn ($rows) => $rows->pluck('course.code')->all() === ['VISIBLEPOOL'])
        ->assertSee($elective->name);
})->with([false, true]);

test('students can register despite unmet prerequisites and both student and advisor see the warning', function () {
    [$student, , $prerequisite, , $course] = makePreRegStudent();
    $advisor = User::factory()->create(['role' => 'advisor', 'is_hod' => true]);
    $student->update(['advisor_id' => $advisor->id]);
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $offering = offerInActiveTerm($course);

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk();
    $this->post(route('student.pre-registration.store', $offering))
        ->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('pre_registrations', [
        'user_id' => $student->id, 'offering_id' => $offering->id, 'status' => 'pending',
    ]);
    $this->get(route('student.pre-registration'))->assertOk()
        ->assertSee('Prerequisite warning — not yet fulfilled')->assertSee($prerequisite->code.' · '.$prerequisite->name.' · Planned');
    $this->post(route('student.pre-registration.submit'))->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($advisor)->get(route('advisor.dashboard.detail', ['student' => $student->id]))
        ->assertOk()->assertSee('Prerequisite warning — not yet fulfilled')
        ->assertSee($prerequisite->code.' · '.$prerequisite->name.' · Planned');
    $this->get(route('advisor.offering.manage'))->assertOk()
        ->assertSee('Prerequisite warning — not yet fulfilled')->assertSee($prerequisite->code.' · '.$prerequisite->name.' · Planned');
});

test('student and advisor prerequisite indicators include names outside the student plan and handle missing catalogue codes safely', function () {
    [$student, , , , $course] = makePreRegStudent();
    $advisor = User::factory()->create(['role' => 'advisor']);
    $student->update(['advisor_id' => $advisor->id]);
    $prerequisite = Course::create([
        'code' => 'EXT10103', 'name' => 'External <script>alert("unsafe")</script> Course', 'credits' => 3,
    ]);
    $course->update(['prerequisites' => $prerequisite->code.', UNKNOWN101']);
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $offering = offerInActiveTerm($course);
    $this->actingAs($student)->post(route('student.pre-registration.store', $offering))->assertSessionHasNoErrors();

    $expected = $prerequisite->code.' · '.$prerequisite->name.' · Not completed';
    $this->get(route('student.pre-registration'))->assertOk()
        ->assertSee($expected)
        ->assertSee('UNKNOWN101 · Course name unavailable · Not completed')
        ->assertDontSee('<script>alert("unsafe")</script>', false);
    foreach (['advisor.dashboard', 'advisor.dashboard.detail'] as $route) {
        $this->actingAs($advisor)->get(route($route, ['student' => $student->id]))->assertOk()
            ->assertSee($expected)->assertSee('UNKNOWN101 · Course name unavailable · Not completed')
            ->assertDontSee('<script>alert("unsafe")</script>', false);
    }
    $this->assertDatabaseMissing('study_plan_entries', ['user_id' => $student->id, 'course_id' => $prerequisite->id]);
});

test('fulfilled prerequisites show the completed or exempted status', function (string $status) {
    [$student, , $prerequisite, , $course] = makePreRegStudent();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    offerInActiveTerm($course);
    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk();
    StudyPlanEntry::where('user_id', $student->id)->where('course_id', $prerequisite->id)->update(['status' => $status]);

    $this->actingAs($student->fresh())->get(route('student.pre-registration'))->assertOk()
        ->assertSee('Prerequisites fulfilled')
        ->assertSee($prerequisite->code.' · '.$prerequisite->name.' · '.ucfirst(strtolower($status)))
        ->assertDontSee('Prerequisite warning — not yet fulfilled');
})->with(['COMPLETED', 'EXEMPTED']);

test('prerequisite warnings do not bypass the credit cap', function () {
    [$student, , $other, , $course] = makePreRegStudent();
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $existing = offerInActiveTerm($other);
    $offering = offerInActiveTerm($course);
    PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $existing->id, 'session' => '20262027',
        'semester' => '2', 'credits' => 19, 'status' => 'pending',
    ]);

    $this->actingAs($student)->post(route('student.pre-registration.store', $offering))
        ->assertSessionHasErrors('offering');

    $this->assertDatabaseCount('pre_registrations', 1);
    $this->assertDatabaseMissing('pre_registrations', ['offering_id' => $offering->id]);
});

test('student dashboard and navigation hide study plan entry points', function () {
    [$student] = makePreRegStudent();

    $this->actingAs($student)->get(route('student.dashboard'))->assertOk()
        ->assertDontSee(route('student.study-plan'), false)
        ->assertDontSee('Study Plan Status');
    $this->get(route('student.pre-registration'))->assertOk()
        ->assertDontSee(route('student.study-plan'), false);
});

test('an offered course can be added while a course that is not offered is refused', function () {
    [$student, $plan, $odd, $even] = makePreRegStudent();

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');

    $offered = offerInActiveTerm($odd);
    $hidden = offerInActiveTerm($even, offered: false);

    // Published → the student may pre-register.
    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $offered))
        ->assertSessionHasNoErrors();

    expect(PreRegistration::where('user_id', $student->id)->where('offering_id', $offered->id)->exists())->toBeTrue();

    // Withdrawn → refused, even though the offering row exists.
    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $hidden))
        ->assertSessionHasErrors('offering');

    expect(PreRegistration::where('offering_id', $hidden->id)->exists())->toBeFalse();

    // The page shows the added course as Selected; the withdrawn course and the
    // one that was never published stay disabled.
    $response = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk();

    expect($response->getContent())->toContain('Selected')
        ->and(substr_count($response->getContent(), '>Not offered<'))->toBe(2)
        ->and(substr_count($response->getContent(), 'btn-primary btn-sm'))->toBe(0);
});

test('registration is open even before the advisor approves the study plan', function () {
    [$student, $plan, $odd, $even] = makePreRegStudent();

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');

    $offered = offerInActiveTerm($odd);

    $student->update(['plan_status' => 'submitted']);

    $response = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk();

    // The plan is still listed and registration is no longer gated on approval.
    $response->assertSee($odd->code);

    expect(substr_count($response->getContent(), 'btn-primary btn-sm'))->toBe(1);

    // The server accepts the crafted request too.
    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $offered))
        ->assertSessionHasNoErrors();

    expect(PreRegistration::where('user_id', $student->id)->count())->toBe(1);
});

test('an offered course is disabled once the credit cap is reached', function () {
    [$student, $plan, $odd, $even] = makePreRegStudent();

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');

    $first = offerInActiveTerm($odd);
    offerInActiveTerm($even);

    // 19 of the 20 credits are taken, so the 3-credit course no longer fits.
    PreRegistration::create([
        'user_id' => $student->id,
        'offering_id' => $first->id,
        'session' => '20262027',
        'semester' => '2',
        'credits' => 19,
        'status' => 'pending',
    ]);

    $html = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()->getContent();

    expect($html)->toContain('Credit cap reached — remove a course before adding '.$even->code)
        ->and(substr_count($html, 'btn-primary btn-sm'))->toBe(0);
});

test('students cannot choose courses before the offering cutoff has passed', function () {
    [$student, $plan, $odd] = makePreRegStudent();

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');

    // The HoD may still change offerings today, so students wait until tomorrow.
    Setting::put(RegistrationSchedule::OFFERING_CUTOFF_KEY, now()->toDateString());

    $offered = offerInActiveTerm($odd);

    $html = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()->getContent();

    expect($html)->toContain('Course registration is not open')
        ->and($html)->toContain('Course registration opens on '.now()->addDay()->format('d M Y'))
        ->and(substr_count($html, 'btn-primary btn-sm'))->toBe(0);

    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $offered))
        ->assertSessionHasErrors('offering');

    expect(PreRegistration::where('offering_id', $offered->id)->exists())->toBeFalse();
});

test('students may choose courses between the offering and registration cutoffs', function () {
    [$student, $plan, $odd] = makePreRegStudent();

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');

    Setting::put(RegistrationSchedule::OFFERING_CUTOFF_KEY, now()->subDay()->toDateString());
    Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, now()->addDays(3)->toDateString());

    $offered = offerInActiveTerm($odd);

    $html = $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()->getContent();

    expect($html)->not->toContain('Course registration is not open')
        ->and(substr_count($html, 'btn-primary btn-sm'))->toBe(1);

    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $offered))
        ->assertSessionHasNoErrors();

    expect(PreRegistration::where('offering_id', $offered->id)->exists())->toBeTrue();
});

test('student changes are refused after the registration cutoff', function () {
    [$student, $plan, $odd, $even] = makePreRegStudent();

    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, now()->subDay()->toDateString());

    $offered = offerInActiveTerm($odd);
    $other = offerInActiveTerm($even);

    $registration = PreRegistration::create([
        'user_id' => $student->id,
        'offering_id' => $offered->id,
        'session' => '20262027',
        'semester' => '2',
        'credits' => 3,
        'status' => 'pending',
    ]);

    $this->actingAs($student)
        ->post(route('student.pre-registration.store', $other))
        ->assertSessionHasErrors('offering');

    $this->actingAs($student)
        ->delete(route('student.pre-registration.destroy', $registration))
        ->assertSessionHasErrors('registration');

    $this->actingAs($student)
        ->post(route('student.pre-registration.submit'))
        ->assertSessionHasErrors('registration');

    expect(PreRegistration::whereKey($registration->id)->exists())->toBeTrue();
});
