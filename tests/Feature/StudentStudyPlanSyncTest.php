<?php

use App\Models\Course;
use App\Models\CourseOfferingRequest;
use App\Models\CoursePlan;
use App\Models\CourseType;
use App\Models\Department;
use App\Models\Offering;
use App\Models\PlanCourse;
use App\Models\PreRegistration;
use App\Models\Program;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\StudyPlanEntry;
use App\Models\User;
use App\Services\StudentStudyPlanSyncService;
use App\Services\StudyPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('full profile edits by admin and HoD synchronize the study plan immediately', function (bool $hod) {
    [$student, , $newPlan, $oldCourse, $newCourse] = studentPlanSyncFixture();
    $actor = User::factory()->create(['role' => $hod ? 'advisor' : 'admin', 'is_hod' => $hod]);

    $this->actingAs($actor)->put(route($hod ? 'advisor.students.update' : 'admin.students.update', $student), [
        'name' => $student->name, 'email' => $student->email, 'student_id' => $student->student_id,
        'program_id' => $newPlan->program_id, 'plan_id' => $newPlan->id,
    ])->assertSessionHasNoErrors();

    $this->assertDatabaseHas('study_plan_entries', ['user_id' => $student->id, 'course_plan_id' => $newPlan->id, 'course_id' => $newCourse->id]);
    $this->assertDatabaseMissing('study_plan_entries', ['user_id' => $student->id, 'course_id' => $oldCourse->id]);
})->with([false, true]);

test('CSV re-imports synchronize an existing students planning copy instead of leaving the old plan', function () {
    [$student, , $newPlan, $oldCourse, $newCourse] = studentPlanSyncFixture();
    $admin = User::factory()->create(['role' => 'admin']);
    $file = UploadedFile::fake()->createWithContent('students.csv',
        "matric_num,student_name,student_email,program_code,plan_code\n"
        .$student->student_id.",Sync Student,{$student->email},NEW,NEW2026\n");

    $this->actingAs($admin)->post(route('admin.students.import'), ['file' => $file])->assertSessionHasNoErrors()
        ->assertSessionHas('import_report', fn ($report) => $report['updated'] === 1 && $report['failed'] === 0);

    $this->assertDatabaseHas('study_plan_entries', ['user_id' => $student->id, 'course_plan_id' => $newPlan->id, 'course_id' => $newCourse->id]);
    $this->assertDatabaseMissing('study_plan_entries', ['user_id' => $student->id, 'course_id' => $oldCourse->id]);
});

test('all student pages repair legacy mismatches before reading academic data', function (string $route) {
    [$student, , $newPlan] = studentPlanSyncFixture();
    DB::table('users')->where('id', $student->id)->update(['plan_id' => $newPlan->id]);

    $this->actingAs($student->fresh())->get(route($route))->assertOk();

    expect(app(StudentStudyPlanSyncService::class)->needsSync($student->fresh()))->toBeFalse();
    expect(Storage::disk('local')->allFiles('study-plan-backups'))->toHaveCount(1);
})->with(['student.dashboard', 'student.pre-registration', 'student.course-requests.index']);

test('PAK detail and admin registration editor do not display a stale planning copy', function (bool $advisorView) {
    [$student, , $newPlan, $oldCourse, $newCourse] = studentPlanSyncFixture();
    $actor = User::factory()->create(['role' => $advisorView ? 'advisor' : 'admin', 'staff_id' => $advisorView ? 'SYNC-PAK' : null]);
    $student->update(['advisor_id' => $advisorView ? $actor->staff_id : null]);
    DB::table('users')->where('id', $student->id)->update(['plan_id' => $newPlan->id]);
    // A historical submission must not become the active submission on refresh.
    RegistrationSubmission::create(['user_id' => $student->id, 'session' => '20252026', 'semester' => '1', 'status' => 'approved']);

    $response = $this->actingAs($actor)->get($advisorView
        ? route('advisor.dashboard.detail', ['student' => $student->id])
        : route('admin.students.registration.edit', $student))->assertOk();

    $this->assertDatabaseHas('study_plan_entries', ['user_id' => $student->id, 'course_plan_id' => $newPlan->id, 'course_id' => $newCourse->id]);
    $this->assertDatabaseMissing('study_plan_entries', ['user_id' => $student->id, 'course_id' => $oldCourse->id]);
    if ($advisorView) {
        $response->assertViewHas('selected', fn ($row) => $row['submission'] === null);
    }
})->with([false, true]);

function studentPlanSyncFixture(): array
{
    Storage::fake('local');
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '2');
    $oldDepartment = Department::create(['code' => 'OLD', 'name' => 'Old Department']);
    $newDepartment = Department::create(['code' => 'NEW', 'name' => 'New Department']);
    $oldProgram = Program::create(['code' => 'OLD', 'name' => 'Old Programme', 'department_id' => $oldDepartment->id]);
    $newProgram = Program::create(['code' => 'NEW', 'name' => 'New Programme', 'department_id' => $newDepartment->id]);
    $oldPlan = CoursePlan::create(['program_id' => $oldProgram->id, 'code' => 'OLD2026', 'name' => 'Old plan']);
    $newPlan = CoursePlan::create(['program_id' => $newProgram->id, 'code' => 'NEW2026', 'name' => 'New plan']);
    $oldCourse = Course::create(['course_plan_id' => $oldPlan->id, 'code' => 'OLD10103', 'name' => 'Old course', 'credits' => 3, 'semester' => 1]);
    $newCourse = Course::create(['course_plan_id' => $newPlan->id, 'code' => 'NEW10103', 'name' => 'New course', 'credits' => 3, 'semester' => 3]);
    $common = Course::create(['code' => 'COMMON10103', 'name' => 'Common course', 'credits' => 3]);
    foreach ([[$oldPlan, 1, 1], [$newPlan, 2, 2]] as [$plan, $year, $semester]) {
        PlanCourse::create(['course_plan_id' => $plan->id, 'course_id' => $common->id, 'year' => $year, 'semester' => $semester]);
    }
    $student = User::factory()->create([
        'role' => 'student', 'plan_id' => $oldPlan->id, 'program_id' => $oldProgram->id,
        'department_id' => $oldDepartment->id, 'plan_status' => 'approved', 'plan_review_note' => 'Old approval',
    ]);
    app(StudyPlanService::class)->entriesFor($student);
    $student->studyPlanEntries()->where('course_id', $common->id)->update(['status' => 'COMPLETED', 'year' => 4]);

    return [$student, $oldPlan, $newPlan, $oldCourse, $newCourse, $common];
}

test('changing a student plan through admin or HoD placement immediately synchronizes the planning copy without deleting approved registration history', function (bool $hod) {
    [$student, , $newPlan, $oldCourse, $newCourse, $common] = studentPlanSyncFixture();
    $actor = User::factory()->create(['role' => $hod ? 'advisor' : 'admin', 'is_hod' => $hod]);
    $offering = Offering::create(['course_id' => $oldCourse->id, 'session' => '20262027', 'semester' => '2']);
    $registration = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $offering->id, 'session' => '20262027',
        'semester' => '2', 'credits' => 3, 'status' => 'approved',
    ]);
    $submission = RegistrationSubmission::create(['user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved']);
    $request = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $oldCourse->id, 'session' => '20262027', 'semester' => '2',
        'status' => 'pending_advisor', 'reason' => 'Existing request',
    ]);

    $this->actingAs($actor)->put(route($hod ? 'advisor.students.placement' : 'admin.students.placement', $student), [
        'program_id' => $newPlan->program_id, 'plan_id' => $newPlan->id,
    ])->assertSessionHasNoErrors();

    $student->refresh();
    expect($student->plan_id)->toBe($newPlan->id);
    expect($student->program_id)->toBe($newPlan->program_id);
    expect($student->department_id)->toBe($newPlan->program->department_id);
    expect($student->plan_status)->toBe('draft');
    expect($student->plan_review_note)->toBeNull();
    $this->assertDatabaseMissing('study_plan_entries', ['user_id' => $student->id, 'course_id' => $oldCourse->id]);
    $this->assertDatabaseHas('study_plan_entries', [
        'user_id' => $student->id, 'course_id' => $common->id, 'course_plan_id' => $newPlan->id,
        'year' => 2, 'semester' => 2, 'status' => 'COMPLETED',
    ]);
    $this->actingAs($student)->get(route('student.pre-registration'))->assertOk()
        ->assertViewHas('rows', fn ($rows) => collect($rows)->pluck('course.id')->sort()->values()->all() === collect([$newCourse->id, $common->id])->sort()->values()->all());
    expect($registration->refresh()->status)->toBe('approved');
    expect($submission->refresh()->status)->toBe('approved');
    expect($request->refresh()->status)->toBe('pending_advisor');
    $files = Storage::disk('local')->allFiles('study-plan-backups');
    expect($files)->toHaveCount(1);
    $backup = json_decode(Storage::disk('local')->get($files[0]), true, flags: JSON_THROW_ON_ERROR);
    expect(collect($backup['entries'])->pluck('course_id')->all())->toContain($oldCourse->id, $common->id);
})->with([false, true]);

test('legacy saved plans are repaired when the student page loads and are not rebuilt repeatedly', function () {
    [$student, , $newPlan, , $newCourse] = studentPlanSyncFixture();
    DB::table('users')->where('id', $student->id)->update(['plan_id' => $newPlan->id]);
    $student->refresh();

    app(StudyPlanService::class)->entriesFor($student);

    $this->assertDatabaseHas('study_plan_entries', ['user_id' => $student->id, 'course_plan_id' => $newPlan->id, 'course_id' => $newCourse->id]);
    $ids = $student->studyPlanEntries()->pluck('id')->all();
    app(StudyPlanService::class)->entriesFor($student);
    expect($student->studyPlanEntries()->pluck('id')->all())->toBe($ids);
    expect(Storage::disk('local')->allFiles('study-plan-backups'))->toHaveCount(1);
});

test('saving the same assigned plan preserves the students planned term changes and approval', function () {
    [$student, $oldPlan, , , , $common] = studentPlanSyncFixture();

    $student->update(['plan_id' => $oldPlan->id, 'phone' => '0123456789']);
    app(StudyPlanService::class)->entriesFor($student);

    $this->assertDatabaseHas('study_plan_entries', ['user_id' => $student->id, 'course_id' => $common->id, 'year' => 4, 'status' => 'COMPLETED']);
    expect($student->refresh()->plan_status)->toBe('approved');
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('clearing a plan archives the old planning copy and removes obsolete plan approval', function () {
    [$student] = studentPlanSyncFixture();

    $student->update(['plan_id' => null]);

    expect($student->studyPlanEntries()->count())->toBe(0);
    expect($student->plan_status)->toBe('draft');
    expect(Storage::disk('local')->allFiles('study-plan-backups'))->toHaveCount(1);
});

test('a backup failure rolls back the profile change as well as the planning copy', function () {
    [$student, $oldPlan, $newPlan] = studentPlanSyncFixture();
    $originalIds = $student->studyPlanEntries()->pluck('id')->all();
    Storage::shouldReceive('disk')->with('local')->once()->andReturn(new class
    {
        public function put(string $path, string $contents): bool
        {
            return false;
        }
    });

    expect(fn () => $student->update(['plan_id' => $newPlan->id]))
        ->toThrow(RuntimeException::class, 'could not be backed up');

    expect($student->fresh()->plan_id)->toBe($oldPlan->id);
    expect($student->studyPlanEntries()->pluck('id')->all())->toBe($originalIds);
});

test('the legacy repair command previews by default and only repairs selected students when applied', function () {
    [$student, , $newPlan] = studentPlanSyncFixture();
    DB::table('users')->where('id', $student->id)->update(['plan_id' => $newPlan->id]);
    $ids = $student->studyPlanEntries()->pluck('id')->all();

    $this->artisan('study-plans:sync-students', ['--student' => [$student->student_id]])->assertSuccessful();
    expect($student->studyPlanEntries()->pluck('id')->all())->toBe($ids);
    expect(Storage::disk('local')->allFiles())->toBe([]);
    $this->artisan('study-plans:sync-students', ['--student' => [$student->student_id], '--apply' => true])->assertSuccessful();

    expect(app(StudentStudyPlanSyncService::class)->needsSync($student->fresh()))->toBeFalse();
    expect(Storage::disk('local')->allFiles('study-plan-backups'))->toHaveCount(1);
});

test('elective choices carry over only when the slot and chosen course belong to the new plan', function (bool $eligible) {
    [$student, $oldPlan, $newPlan] = studentPlanSyncFixture();
    CourseType::firstOrCreate(['code' => 'CT07A'], ['name' => 'Elective Option']);
    CourseType::firstOrCreate(['code' => 'CT07'], ['name' => 'Elective Courses']);
    $slot = Course::create(['code' => 'SHARED-SLOT', 'name' => 'Shared elective slot', 'credits' => 3, 'course_type_code' => 'CT07A']);
    $choice = Course::create([
        'code' => 'SHARED-CHOICE', 'name' => 'Chosen elective', 'credits' => 3,
        'course_type_code' => 'CT07', 'course_plan_id' => $oldPlan->id,
    ]);
    PlanCourse::create(['course_plan_id' => $newPlan->id, 'course_id' => $slot->id, 'year' => 3, 'semester' => 2, 'category' => 'elective']);
    if ($eligible) {
        PlanCourse::create(['course_plan_id' => $newPlan->id, 'course_id' => $choice->id, 'category' => 'elective']);
    }
    StudyPlanEntry::create([
        'user_id' => $student->id, 'course_plan_id' => $oldPlan->id, 'course_id' => $choice->id,
        'elective_slot_id' => $slot->id, 'year' => 1, 'semester' => 1, 'status' => 'EXEMPTED',
    ]);

    $student->update(['plan_id' => $newPlan->id]);

    $this->assertDatabaseHas('study_plan_entries', [
        'user_id' => $student->id, 'course_plan_id' => $newPlan->id,
        'course_id' => $eligible ? $choice->id : $slot->id,
        'elective_slot_id' => $eligible ? $slot->id : null,
        'year' => 3, 'semester' => 2, 'status' => $eligible ? 'EXEMPTED' : 'PLANNED',
    ]);
})->with([true, false]);
