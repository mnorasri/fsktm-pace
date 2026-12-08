<?php

use App\Models\Course;
use App\Models\CourseOfferingRequest;
use App\Models\CoursePlan;
use App\Models\CourseType;
use App\Models\Offering;
use App\Models\PlanCourse;
use App\Models\Program;
use App\Models\Setting;
use App\Models\User;
use App\Services\CourseRequestRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function electiveOfferingContext(): array
{
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $program = Program::create(['code' => 'EO', 'name' => 'Elective Offering']);
    $plan = CoursePlan::create(['program_id' => $program->id, 'code' => 'EO2026', 'name' => 'Elective Plan']);
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_OPTION], ['name' => 'Elective Option']);
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_COURSE], ['name' => 'Elective Course']);
    $slot = Course::create([
        'code' => 'BIT-Elective3', 'name' => 'Elective III', 'credits' => 3, 'semester' => 1,
        'course_plan_id' => $plan->id, 'course_type_code' => CourseType::ELECTIVE_OPTION,
    ]);
    $elective = Course::create([
        'code' => 'BIT30603', 'name' => 'Actual Elective', 'credits' => 3, 'semester' => 0,
        'course_plan_id' => $plan->id, 'course_type_code' => CourseType::ELECTIVE_COURSE,
    ]);
    $advisor = User::factory()->create(['role' => 'advisor', 'is_hod' => true, 'staff_id' => 'elective-hod']);
    $student = User::factory()->create(['role' => 'student', 'plan_id' => $plan->id, 'program_id' => $program->id, 'advisor_id' => $advisor->staff_id]);

    return [$advisor, $student, $slot, $elective, $plan];
}

test('elective option slots appear as read-only labels in the offering grid and cannot be published', function (bool $placed) {
    [$advisor, , $slot, $elective, $plan] = electiveOfferingContext();
    if ($placed) {
        PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $slot->id, 'year' => 1, 'semester' => 2, 'category' => 'elective']);
    } else {
        $slot->update(['semester' => 0]);
    }
    $this->actingAs($advisor)->get(route('advisor.offering.grid'))
        ->assertOk()->assertSee($slot->code)->assertSee('Elective option slot')->assertSee($elective->code)
        ->assertDontSee('name="course_id" value="'.$slot->id.'"', false);
    $this->post(route('advisor.offering.toggle'), ['course_id' => $slot->id, 'course_plan_id' => $plan->id])
        ->assertSessionHasErrors(['course_id' => 'Elective option slots (CT07A) cannot be offered. Offer an actual elective course (CT07) instead.']);
    $this->assertDatabaseMissing('offerings', ['course_id' => $slot->id]);
    $this->post(route('advisor.offering.toggle'), ['course_id' => $elective->id, 'course_plan_id' => $plan->id])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('offerings', ['course_id' => $elective->id, 'is_offered' => true]);
})->with([true, false]);

test('legacy published elective slots cannot be added by students or shown as offered', function () {
    [, $student, $slot] = electiveOfferingContext();
    $offering = Offering::create(['course_id' => $slot->id, 'session' => '20262027', 'semester' => '2', 'is_offered' => true]);

    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('offeredCount', 0)
        ->assertSee('Elective option slot — choose an offered elective course below.')
        ->assertDontSee(route('student.pre-registration.store', $offering), false)
        ->assertDontSee(route('student.course-requests.index', ['course_id' => $slot->id]), false);
    $this->post(route('student.pre-registration.store', $offering))
        ->assertSessionHasErrors(['offering' => 'Elective option slots (CT07A) cannot be registered. Choose an actual elective course (CT07) instead.']);
    $this->assertDatabaseMissing('pre_registrations', ['offering_id' => $offering->id]);
});

test('students cannot request elective slots as unoffered courses', function () {
    [, $student, $slot, $elective] = electiveOfferingContext();
    $this->actingAs($student)->get(route('student.course-requests.index'))
        ->assertOk()->assertViewHas('courses', fn ($courses) => ! $courses->contains('id', $slot->id) && $courses->contains('id', $elective->id));
    $this->post(route('student.course-requests.store'), ['course_id' => $slot->id, 'reason' => 'Please offer it.'])
        ->assertSessionHasErrors('course_id');
    $this->assertDatabaseMissing('course_offering_requests', ['course_id' => $slot->id]);
});

test('a legacy approved slot request cannot create an offering through automatic registration', function () {
    [, $student, $slot] = electiveOfferingContext();
    $request = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $slot->id, 'session' => '20262027',
        'semester' => '2', 'status' => CourseOfferingRequest::APPROVED, 'reason' => 'Legacy request',
    ]);

    expect(fn () => app(CourseRequestRegistrationService::class)->register($request))
        ->toThrow(ValidationException::class, 'Elective option slots (CT07A) cannot be offered or registered.');
    $this->assertDatabaseMissing('offerings', ['course_id' => $slot->id]);
    $this->assertDatabaseMissing('pre_registrations', ['user_id' => $student->id]);
});
