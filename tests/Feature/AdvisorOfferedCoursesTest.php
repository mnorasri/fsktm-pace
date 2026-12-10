<?php

use App\Models\Course;
use App\Models\CoursePlan;
use App\Models\CourseType;
use App\Models\Offering;
use App\Models\PlanCourse;
use App\Models\Program;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function advisorOfferingContext(): array
{
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $program = Program::create(['code' => 'AO', 'name' => 'Advisor Offering Programme']);
    $advisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'offered-advisor']);
    $plans = [];
    foreach (['AO2023', 'AO2024', 'OTHER2024'] as $code) {
        $plans[] = CoursePlan::create(['program_id' => $program->id, 'code' => $code, 'name' => $code.' plan']);
    }
    foreach ([$plans[0], $plans[0], $plans[1]] as $plan) {
        User::factory()->create(['role' => 'student', 'plan_id' => $plan->id, 'advisor_id' => $advisor->staff_id]);
    }
    $otherAdvisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'unrelated-advisor']);
    User::factory()->create(['role' => 'student', 'plan_id' => $plans[2]->id, 'advisor_id' => $otherAdvisor->staff_id]);

    return [$advisor, ...$plans];
}

test('advisors see current offered courses from both course and study plan detail mappings only for supervisee plans', function () {
    [$advisor, $first, $second, $other] = advisorOfferingContext();
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_COURSE], ['name' => 'Elective Course']);
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_OPTION], ['name' => 'Elective Option']);
    $direct = Course::create(['code' => 'AO10103', 'name' => 'Direct Course', 'credits' => 3, 'course_plan_id' => $first->id]);
    $mapped = Course::create([
        'code' => 'AO30603', 'name' => 'Shared Elective', 'credits' => 3, 'course_plan_id' => $other->id,
        'course_type_code' => CourseType::ELECTIVE_COURSE,
    ]);
    foreach ([$first, $second] as $plan) {
        PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $mapped->id, 'category' => 'elective']);
    }
    // Duplicate membership must not duplicate an offered course within a plan.
    PlanCourse::create(['course_plan_id' => $first->id, 'course_id' => $direct->id, 'year' => 1, 'semester' => 1]);
    $hidden = [
        Course::create(['code' => 'OTHER10103', 'name' => 'Other Advisor Only', 'credits' => 3, 'course_plan_id' => $other->id]),
        Course::create(['code' => 'AO-Elective1', 'name' => 'Placeholder Slot', 'credits' => 3, 'course_plan_id' => $first->id, 'course_type_code' => CourseType::ELECTIVE_OPTION]),
        Course::create(['code' => 'AO20203', 'name' => 'Unpublished Course', 'credits' => 3, 'semester' => 1, 'course_plan_id' => $first->id]),
        Course::create(['code' => 'AO20303', 'name' => 'Past Term Course', 'credits' => 3, 'semester' => 1, 'course_plan_id' => $first->id]),
    ];
    foreach ([$direct, $mapped, ...$hidden] as $course) {
        Offering::create([
            'course_id' => $course->id, 'session' => $course->is($hidden[3]) ? '20252026' : '20262027',
            'semester' => '2', 'is_offered' => ! $course->is($hidden[2]),
        ]);
    }

    $response = $this->actingAs($advisor)->get(route('advisor.offered-courses.index'))
        ->assertOk()->assertSee('Offered Courses')
        ->assertSee($first->code)->assertSee($second->code)
        ->assertSee($direct->code)->assertSee($mapped->code)
        ->assertDontSee($other->code)
        ->assertViewHas('offeredCourseCount', 2)
        ->assertViewHas('planOfferings', fn ($groups) => $groups->count() === 2
            && $groups[0]['plan']->supervisees_count === 2
            && $groups[0]['offerings']->count() === 2
            && $groups[1]['offerings']->count() === 1);
    $response->assertDontSee($hidden[0]->name)
        ->assertSee($hidden[1]->name)->assertSee('Elective slot')
        ->assertSee($hidden[2]->name)->assertSee($hidden[3]->name)
        ->assertSee('Not offered')
        ->assertViewHas('planOfferings', fn ($groups) => ! $groups[0]['offeringsByCourse']->has($hidden[1]->id)
            && ! $groups[0]['offeringsByCourse']->has($hidden[2]->id)
            && ! $groups[0]['offeringsByCourse']->has($hidden[3]->id));
    $this->get(route('advisor.offered-courses.index', ['plan_id' => $second->id, 'search' => 'Shared']))
        ->assertOk()->assertDontSee($direct->code)->assertSee($mapped->code)
        ->assertViewHas('planOfferings', fn ($groups) => $groups->count() === 1 && $groups[0]['plan']->id === $second->id);
});

test('advisor offerings use year and semester grids with special semester last and offered electives below', function () {
    [$advisor, $plan] = advisorOfferingContext();
    CourseType::firstOrCreate(['code' => CourseType::ELECTIVE_COURSE], ['name' => 'Elective Course']);
    foreach ([1 => 'GRID10103', 2 => 'GRID10203', 3 => 'GRID10303'] as $semester => $code) {
        $course = Course::create(['code' => $code, 'name' => $code.' course', 'credits' => 3]);
        PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $course->id, 'year' => 1, 'semester' => $semester]);
        if ($semester === 3) {
            Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
        }
    }
    $elective = Course::create(['code' => 'GRID30603', 'name' => 'Grid Elective', 'credits' => 3, 'course_type_code' => CourseType::ELECTIVE_COURSE]);
    PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $elective->id, 'category' => 'elective']);
    Offering::create(['course_id' => $elective->id, 'session' => '20262027', 'semester' => '2']);

    $this->actingAs($advisor)->get(route('advisor.offered-courses.index', ['plan_id' => $plan->id]))->assertOk()
        ->assertSeeInOrder(['Year 1', 'Semester 1', 'GRID10103', 'Semester 2', 'GRID10203', 'Special Semester', 'GRID10303', 'Offered elective courses', 'GRID30603'])
        ->assertSee('Read-only study plan view')
        ->assertSee('lg:grid-cols-3')
        ->assertViewHas('planOfferings', fn ($groups) => $groups[0]['grid']['semesters'] === [1, 2, 3]
            && $groups[0]['electives']->count() === 1
            && $groups[0]['grid']['years'][1][3]['rows']->first()['code'] === 'GRID10303');
});

test('an advisor cannot browse plans belonging only to another advisor even when they are a HoD', function (bool $isHod) {
    [$advisor, , , $other] = advisorOfferingContext();
    $advisor->update(['is_hod' => $isHod]);
    $this->actingAs($advisor)->get(route('advisor.offered-courses.index', ['plan_id' => $other->id]))->assertNotFound();
})->with([false, true]);

test('advisor offered electives follow placement in each plan rather than specialization type or category', function () {
    [$advisor, $first, $second] = advisorOfferingContext();
    CourseType::firstOrCreate(['code' => 'CT04'], ['name' => 'Specialization Courses']);
    $course = Course::create([
        'code' => 'BIS33203', 'name' => 'Information Security Standard', 'credits' => 3,
        'course_type_code' => 'CT04',
    ]);
    PlanCourse::create(['course_plan_id' => $first->id, 'course_id' => $course->id, 'category' => 'required']);
    PlanCourse::create(['course_plan_id' => $second->id, 'course_id' => $course->id, 'year' => 2, 'semester' => 1, 'category' => 'elective']);
    Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);

    $this->actingAs($advisor)->get(route('advisor.offered-courses.index'))->assertOk()
        ->assertViewHas('planOfferings', fn ($groups) => $groups[0]['electives']->pluck('code')->all() === ['BIS33203']
            && $groups[1]['electives']->isEmpty()
            && $groups[1]['grid']['years'][2][1]['rows']->pluck('code')->all() === ['BIS33203']);
});

test('offered courses handles an advisor without supervisee plans and plans without offerings', function () {
    [$advisor, $plan] = advisorOfferingContext();
    $this->actingAs($advisor)->get(route('advisor.offered-courses.index'))->assertOk()
        ->assertSee('No offered courses match this study plan')
        ->assertSee($plan->code);
    $emptyAdvisor = User::factory()->create(['role' => 'advisor', 'staff_id' => 'no-plans-advisor']);
    User::factory()->create(['role' => 'student', 'advisor_id' => $emptyAdvisor->staff_id, 'plan_id' => null]);
    $this->actingAs($emptyAdvisor)->get(route('advisor.offered-courses.index'))->assertOk()
        ->assertSee('No supervisee study plans')->assertViewHas('offeredCourseCount', 0);
});

test('offered courses is restricted to authenticated academic advisors', function () {
    $this->get(route('advisor.offered-courses.index'))->assertRedirect(route('login'));
    foreach (['student', 'admin'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))
            ->get(route('advisor.offered-courses.index'))->assertForbidden();
    }
});
