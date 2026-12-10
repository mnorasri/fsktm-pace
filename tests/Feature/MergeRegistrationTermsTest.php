<?php

use App\Models\Course;
use App\Models\CourseOfferingRequest;
use App\Models\Offering;
use App\Models\OfferingGroup;
use App\Models\OfferingSection;
use App\Models\PreRegistration;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Services\RegistrationTermMergeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function termMergeFixture(): array
{
    Storage::fake('local');
    Setting::put('active_session', '20262027');
    Setting::put('active_semester', '1');
    $student = User::factory()->create(['role' => 'student']);
    $advisor = User::factory()->create(['role' => 'advisor']);
    $course = Course::create(['code' => 'MERGE10103', 'name' => 'Merge Course', 'credits' => 3]);
    $sourceOffering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '1']);
    $targetOffering = Offering::create(['course_id' => $course->id, 'session' => '20262027', 'semester' => '2']);
    $source = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $sourceOffering->id,
        'session' => '20262027', 'semester' => '1', 'credits' => 3, 'status' => 'approved',
        'note' => 'Source approval', 'reviewed_by' => $advisor->id, 'reviewed_at' => now()->subDay(),
    ]);
    $target = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $targetOffering->id,
        'session' => '20262027', 'semester' => '2', 'credits' => 3, 'status' => 'pending',
    ]);

    return [$student, $advisor, $course, $sourceOffering, $targetOffering, $source, $target];
}

test('the merge previews without changing records settings or writing a backup', function () {
    [, , , , , $source, $target] = termMergeFixture();

    $this->artisan('registrations:merge-terms 20262027 1 2')->assertSuccessful();

    expect($source->fresh()->semester)->toBe('1');
    $this->assertModelExists($target);
    expect(Setting::get('active_semester'))->toBe('1');
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('merge keeps the source registration id approval history and target-only courses then reopens mixed submissions', function () {
    [$student, $advisor, $course, , $targetOffering, $source, $target] = termMergeFixture();
    $extra = Course::create(['code' => 'MERGE10203', 'name' => 'Target Only', 'credits' => 3]);
    $extraOffering = Offering::create(['course_id' => $extra->id, 'session' => '20262027', 'semester' => '2']);
    $targetOnly = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $extraOffering->id,
        'session' => '20262027', 'semester' => '2', 'credits' => 3, 'status' => 'pending',
    ]);
    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '1', 'status' => 'approved',
        'submitted_at' => now()->subDays(2), 'reviewed_by' => $advisor->id, 'reviewed_at' => now()->subDay(),
    ]);
    $duplicateSubmission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted',
    ]);
    $original = $source->toArray();
    $merge = app(RegistrationTermMergeService::class);
    $preview = $merge->run('20262027', '1', '2');

    $this->artisan('registrations:merge-terms', [
        'session' => '20262027', 'from' => '1', 'to' => '2', '--apply' => true, '--activate' => true,
        '--expected-hash' => $preview['snapshot_hash'],
    ])->assertSuccessful();

    $this->assertModelMissing($target);
    $this->assertModelExists($targetOnly);
    $this->assertModelMissing($duplicateSubmission);
    expect($source->refresh()->semester)->toBe('2');
    expect($source->offering_id)->toBe($targetOffering->id);
    foreach (['status', 'note', 'reviewed_by', 'reviewed_at', 'created_at', 'updated_at'] as $field) {
        expect($source->toArray()[$field])->toBe($original[$field]);
    }
    expect($submission->refresh()->status)->toBe('submitted');
    expect($submission->reviewed_by)->toBeNull();
    expect(Setting::get('active_semester'))->toBe('2');
    $files = Storage::disk('local')->allFiles('registration-merge-backups');
    expect($files)->toHaveCount(1);
    $backup = json_decode(Storage::disk('local')->get($files[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($backup['tables']['pre_registrations'])->toHaveCount(3);
    expect($backup['tables']['settings'][1]['value'])->toBe('1');
    $this->assertDatabaseMissing('pre_registrations', ['session' => '20262027', 'semester' => '1']);

    $secondPreview = $merge->run('20262027', '1', '2');
    $result = $merge->run('20262027', '1', '2', true, true, $secondPreview['snapshot_hash']);
    expect($result['applied'])->toBeFalse();
    expect(Storage::disk('local')->allFiles('registration-merge-backups'))->toHaveCount(1);
});

test('merge creates missing destination offerings with sections and advisor groups and leaves other sessions untouched', function () {
    [$student, $advisor, $course, $sourceOffering, $targetOffering, $source, $target] = termMergeFixture();
    $target->delete();
    $targetOffering->delete();
    OfferingSection::create(['offering_id' => $sourceOffering->id, 'section' => '02', 'lecturer_id' => $advisor->id]);
    OfferingGroup::create(['offering_id' => $sourceOffering->id, 'advisor_id' => $advisor->id, 'section' => '02', 'lecturer_id' => $advisor->id]);
    $otherOffering = Offering::create(['course_id' => $course->id, 'session' => '20252026', 'semester' => '1']);
    $other = PreRegistration::create([
        'user_id' => $student->id, 'offering_id' => $otherOffering->id,
        'session' => '20252026', 'semester' => '1', 'status' => 'pending', 'credits' => 3,
    ]);
    $merge = app(RegistrationTermMergeService::class);
    $preview = $merge->run('20262027', '1', '2');

    $result = $merge->run('20262027', '1', '2', true, false, $preview['snapshot_hash']);

    expect($result['applied'])->toBeTrue();
    $newOfferingId = $source->refresh()->offering_id;
    expect($newOfferingId)->not->toBe($sourceOffering->id);
    $this->assertDatabaseHas('offering_sections', ['offering_id' => $newOfferingId, 'section' => '02', 'lecturer_id' => $advisor->id]);
    $this->assertDatabaseHas('offering_groups', ['offering_id' => $newOfferingId, 'advisor_id' => $advisor->id]);
    $this->assertDatabaseHas('pre_registrations', ['id' => $other->id, 'semester' => '1', 'offering_id' => $otherOffering->id]);
    expect(Setting::get('active_semester'))->toBe('1');
});

test('merge preserves the most advanced course request and source submission rejection', function () {
    [$student, $advisor, $course] = termMergeFixture();
    $attributes = ['user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'reason' => 'Required course'];
    $sourceRequest = CourseOfferingRequest::create([...$attributes, 'semester' => '1', 'status' => 'pending_advisor']);
    $advanced = CourseOfferingRequest::create([
        ...$attributes, 'semester' => '2', 'status' => 'pending_hod', 'advisor_reviewed_by' => $advisor->id,
        'advisor_note' => 'Forwarded', 'forwarded_at' => now(),
    ]);
    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '1', 'status' => 'rejected', 'note' => 'Rejection reason',
    ]);
    RegistrationSubmission::create(['user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'submitted']);
    $merge = app(RegistrationTermMergeService::class);
    $preview = $merge->run('20262027', '1', '2');

    $result = $merge->run('20262027', '1', '2', true, false, $preview['snapshot_hash']);

    expect($result['target_requests_kept_for_progress'])->toBe(1);
    $this->assertModelMissing($sourceRequest);
    expect($advanced->refresh()->status)->toBe('pending_hod');
    expect($advanced->advisor_note)->toBe('Forwarded');
    expect($submission->refresh()->status)->toBe('rejected');
    expect($submission->note)->toBe('Rejection reason');
});

test('merge refuses stale previews before changing records or writing backups', function () {
    [, , , , , $source, $target] = termMergeFixture();
    $merge = app(RegistrationTermMergeService::class);
    $preview = $merge->run('20262027', '1', '2');
    $source->update(['note' => 'Changed after preview']);

    $this->artisan('registrations:merge-terms', [
        'session' => '20262027', 'from' => '1', 'to' => '2', '--apply' => true,
        '--expected-hash' => $preview['snapshot_hash'],
    ])->assertFailed();

    expect($source->fresh()->semester)->toBe('1');
    $this->assertModelExists($target);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('merge aborts when backup cannot be written', function () {
    [, , , , , $source, $target] = termMergeFixture();
    $merge = app(RegistrationTermMergeService::class);
    $preview = $merge->run('20262027', '1', '2');
    Storage::shouldReceive('disk')->with('local')->once()->andReturn(new class
    {
        public function put(string $path, string $contents): bool
        {
            return false;
        }
    });

    expect(fn () => $merge->run('20262027', '1', '2', true, true, $preview['snapshot_hash']))
        ->toThrow(RuntimeException::class, 'Backup could not be written');

    expect($source->fresh()->semester)->toBe('1');
    $this->assertModelExists($target);
    expect(Setting::get('active_semester'))->toBe('1');
});

test('source pending registrations replace target approvals and reopen a target approved submission', function () {
    [$student, , , , , $source, $target] = termMergeFixture();
    $source->update(['status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null]);
    $target->update(['status' => 'approved']);
    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '2', 'status' => 'approved',
    ]);
    $merge = app(RegistrationTermMergeService::class);
    $preview = $merge->run('20262027', '1', '2');

    $result = $merge->run('20262027', '1', '2', true, false, $preview['snapshot_hash']);

    expect($result['submissions_reopened'])->toBe(1);
    expect($source->refresh()->status)->toBe('pending');
    expect($submission->refresh()->status)->toBe('submitted');
    $this->assertModelMissing($target);
});

test('all-approved source submissions and extra-credit request decisions survive the move', function () {
    [$student, $advisor, $course] = termMergeFixture();
    $submission = RegistrationSubmission::create([
        'user_id' => $student->id, 'session' => '20262027', 'semester' => '1', 'status' => 'approved',
        'reviewed_by' => $advisor->id, 'reviewed_at' => now(), 'note' => 'Approved by PAK',
    ]);
    $request = CourseOfferingRequest::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027', 'semester' => '1',
        'status' => 'approved', 'reason' => 'Extra course', 'extra_credit_status' => 'approved', 'extra_credits' => 3,
        'hod_reviewed_by' => $advisor->id, 'hod_note' => 'Granted', 'hod_reviewed_at' => now(),
    ]);
    $merge = app(RegistrationTermMergeService::class);
    $preview = $merge->run('20262027', '1', '2');

    $result = $merge->run('20262027', '1', '2', true, false, $preview['snapshot_hash']);

    expect($result['submissions_reopened'])->toBe(0);
    expect($submission->refresh()->status)->toBe('approved');
    expect($submission->reviewed_by)->toBe($advisor->id);
    expect($request->refresh()->semester)->toBe('2');
    expect($request->extra_credit_status)->toBe('approved');
    expect($request->extra_credits)->toBe(3);
    expect($request->hod_note)->toBe('Granted');
});

test('merge refuses contradictory final request decisions rather than dropping a review', function () {
    [$student, , $course, , , $source, $target] = termMergeFixture();
    foreach (['1' => 'approved', '2' => 'rejected'] as $semester => $status) {
        CourseOfferingRequest::create([
            'user_id' => $student->id, 'course_id' => $course->id, 'session' => '20262027',
            'semester' => (string) $semester, 'status' => $status, 'reason' => 'Review conflict',
        ]);
    }

    $this->artisan('registrations:merge-terms 20262027 1 2')->assertFailed();

    expect($source->fresh()->semester)->toBe('1');
    $this->assertModelExists($target);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});
