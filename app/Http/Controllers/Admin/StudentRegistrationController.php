<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourseOfferingRequest;
use App\Models\Offering;
use App\Models\PreRegistration;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Services\CurriculumService;
use App\Services\StudentStudyPlanSyncService;
use App\Support\StudyPlanRows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StudentRegistrationController extends Controller
{
    public function edit(User $student, CurriculumService $curriculum): View
    {
        abort_unless($student->role === User::ROLE_STUDENT, 404);
        app(StudentStudyPlanSyncService::class)->synchronize($student);
        [$session, $semester] = $this->term();
        $student->load(['plan', 'program', 'advisor']);
        $registrations = $student->preRegistrations()->where('session', $session)->where('semester', $semester)
            ->with('offering.course.courseType')->orderBy('id')->get();
        $submission = RegistrationSubmission::forTerm($student, $session, $semester);

        return view('admin.student-registration', [
            'student' => $student, 'registrations' => $registrations, 'submission' => $submission,
            'activeSession' => $session, 'activeSemester' => $semester,
            'snapshot' => $this->snapshot($registrations, $submission),
            'courseRequests' => CourseOfferingRequest::where('user_id', $student->id)
                ->where('session', $session)->where('semester', $semester)
                ->with(['course', 'advisorReviewer', 'hodReviewer', 'adminRejector'])->latest('id')->get(),
            'approvedRequestCourseIds' => $registrations->where('status', 'approved')
                ->map(fn ($registration) => $registration->offering->course_id)->all(),
            'offerings' => Offering::where('session', $session)->where('semester', $semester)->where('is_offered', true)
                ->whereIn('course_id', $this->planCourseIds($student))
                ->whereHas('course', fn ($q) => $q->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('course_type_code')->orWhere('course_type_code', '!=', 'CT07A')))
                ->whereNotIn('course_id', $registrations->map(fn ($r) => $r->offering->course_id))
                ->with('course')->get()->sortBy('course.code'),
            'committedCredits' => $curriculum->totalCommittedCredits($student, $session, $semester),
            'creditLimit' => $curriculum->creditLimit($student, $session, $semester),
        ]);
    }

    public function update(Request $request, User $student): RedirectResponse
    {
        abort_unless($student->role === User::ROLE_STUDENT, 404);
        [$session, $semester] = $this->term();
        $data = $request->validate([
            'session' => ['required', Rule::in([$session])],
            'semester' => ['required', Rule::in([$semester])],
            'snapshot' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'max:2000'],
            'registrations' => ['nullable', 'array'],
            'registrations.*' => ['array:id,status'],
            'registrations.*.id' => ['required', 'integer', 'distinct'],
            'registrations.*.status' => ['required', Rule::in(['pending', 'approved', 'rejected', 'remove'])],
            'offering_id' => ['nullable', 'integer'],
            'submission_status' => ['required', Rule::in(['draft', 'submitted', 'approved', 'rejected'])],
        ]);

        $audit = DB::transaction(function () use ($request, $student, $session, $semester, $data) {
            if ($this->term() !== [$session, $semester]) {
                throw ValidationException::withMessages(['semester' => 'The active term changed. Reload the registration editor.']);
            }
            $student = User::whereKey($student->id)->lockForUpdate()->firstOrFail();
            $rows = $student->preRegistrations()->where('session', $session)->where('semester', $semester)
                ->orderBy('id')->lockForUpdate()->get();
            $submission = RegistrationSubmission::where('user_id', $student->id)->where('session', $session)
                ->where('semester', $semester)->lockForUpdate()->first();
            if (! hash_equals($this->snapshot($rows, $submission), $data['snapshot'])) {
                throw ValidationException::withMessages(['snapshot' => 'Registration changed since this page was opened. Reload before editing.']);
            }
            $changes = collect($data['registrations'] ?? [])->keyBy('id');
            if ($changes->keys()->sort()->values()->all() !== $rows->pluck('id')->sort()->values()->all()) {
                throw ValidationException::withMessages(['registrations' => 'The course list is incomplete or contains another student’s registration. Reload this page.']);
            }
            $before = ['registrations' => $rows->toArray(), 'submission' => $submission?->toArray()];
            $previousStatus = $submission?->status === 'returned' ? 'rejected' : ($submission?->status ?? 'draft');
            $synchronizedStatus = $data['submission_status'] !== $previousStatus
                ? match ($data['submission_status']) {
                    'approved' => 'approved',
                    'rejected' => 'rejected',
                    default => 'pending',
                }
            : null;
            foreach ($rows as $row) {
                $status = $changes[$row->id]['status'] === 'remove'
                    ? 'remove'
                    : ($synchronizedStatus ?? $changes[$row->id]['status']);
                if ($status === 'remove') {
                    $row->delete();
                } elseif ($row->status !== $status || $synchronizedStatus !== null) {
                    $row->update([
                        'status' => $status, 'note' => $data['reason'],
                        'reviewed_by' => $status !== 'pending' ? $request->user()->id : null,
                        'reviewed_at' => $status !== 'pending' ? now() : null,
                    ]);
                }
            }
            if (! empty($data['offering_id'])) {
                $offering = Offering::with('course')->whereKey($data['offering_id'])->where('session', $session)
                    ->where('semester', $semester)->where('is_offered', true)->lockForUpdate()->first();
                if (! $offering || ! $offering->course->is_active || $offering->course->isElectiveOption()) {
                    throw ValidationException::withMessages(['offering_id' => 'Choose an active offered course for the current term, not an elective slot.']);
                }
                if (! in_array($offering->course_id, $this->planCourseIds($student), true)) {
                    throw ValidationException::withMessages(['offering_id' => 'Choose an offered course from the student’s assigned study plan.']);
                }
                if ($student->preRegistrations()->where('session', $session)->where('semester', $semester)
                    ->whereHas('offering', fn ($q) => $q->where('course_id', $offering->course_id))->exists()) {
                    throw ValidationException::withMessages(['offering_id' => 'This course is already registered.']);
                }
                PreRegistration::create([
                    'user_id' => $student->id, 'offering_id' => $offering->id, 'session' => $session, 'semester' => $semester,
                    'credits' => $offering->course->credits, 'status' => $synchronizedStatus ?? 'pending', 'note' => $data['reason'],
                    'reviewed_by' => in_array($synchronizedStatus, ['approved', 'rejected'], true) ? $request->user()->id : null,
                    'reviewed_at' => in_array($synchronizedStatus, ['approved', 'rejected'], true) ? now() : null,
                ]);
            }
            $remaining = $student->preRegistrations()->where('session', $session)->where('semester', $semester)->get();
            if ($data['submission_status'] === 'approved' && ($remaining->isEmpty() || $remaining->contains(fn ($r) => $r->status !== 'approved'))) {
                throw ValidationException::withMessages(['submission_status' => 'Every remaining course must be approved before approving the submission. New courses are added as Pending.']);
            }
            if ($data['submission_status'] !== 'draft' && $remaining->isEmpty()) {
                throw ValidationException::withMessages(['submission_status' => 'An empty registration must use Not submitted.']);
            }
            if ($data['submission_status'] === 'draft') {
                $submission?->delete();
            } else {
                RegistrationSubmission::updateOrCreate(
                    ['user_id' => $student->id, 'session' => $session, 'semester' => $semester],
                    [
                        'status' => $data['submission_status'], 'submitted_at' => $submission?->submitted_at ?? now(),
                        'note' => $data['reason'],
                        'reviewed_by' => in_array($data['submission_status'], ['approved', 'rejected'], true) ? $request->user()->id : null,
                        'reviewed_at' => in_array($data['submission_status'], ['approved', 'rejected'], true) ? now() : null,
                    ],
                );
            }

            return [
                'admin_id' => $request->user()->id, 'student_id' => $student->id,
                'session' => $session, 'semester' => $semester, 'reason' => $data['reason'], 'before' => $before,
                'synchronized_course_status' => $synchronizedStatus,
                'after' => [
                    'registrations' => $remaining->toArray(),
                    'submission' => RegistrationSubmission::forTerm($student, $session, $semester)?->toArray(),
                ],
            ];
        }, 3);
        Log::notice('Student registration edited by administrator.', $audit);

        return redirect()->route('admin.students.registration.edit', [
            'student' => $student, ...($request->boolean('embedded') ? ['embedded' => 1] : []),
        ])->with('status', 'Student registration updated.');
    }

    public function rejectRequest(Request $request, User $student, CourseOfferingRequest $courseRequest): RedirectResponse
    {
        abort_unless($student->role === User::ROLE_STUDENT && $courseRequest->user_id === $student->id, 404);
        [$session, $semester] = $this->term();
        $data = $request->validate([
            'session' => ['required', Rule::in([$session])],
            'semester' => ['required', Rule::in([$semester])],
            'note' => ['required', 'string', 'max:2000'],
        ], ['note.required' => 'Please provide a reason for rejecting this course request.']);

        $previousStatus = DB::transaction(function () use ($courseRequest, $student, $request, $data, $session, $semester) {
            $record = CourseOfferingRequest::whereKey($courseRequest->id)->lockForUpdate()->firstOrFail();
            abort_unless($record->user_id === $student->id, 404);
            if ($this->term() !== [$session, $semester] || $record->session !== $session || $record->semester !== $semester
                || ! in_array($record->status, [CourseOfferingRequest::PENDING_ADVISOR, CourseOfferingRequest::PENDING_HOD], true)) {
                throw ValidationException::withMessages(['course_request' => 'Only pending course requests for the active term can be rejected here. Reload the page.']);
            }
            $previous = $record->status;
            $record->update([
                'status' => CourseOfferingRequest::REJECTED,
                'admin_rejected_by' => $request->user()->id,
                'admin_rejection_note' => $data['note'],
                'admin_rejected_at' => now(),
                'extra_credit_status' => $record->extra_credit_status !== null ? 'rejected' : null,
            ]);

            return $previous;
        }, 3);
        Log::notice('Course request rejected by administrator.', [
            'admin_id' => $request->user()->id, 'student_id' => $student->id, 'request_id' => $courseRequest->id,
            'session' => $session, 'semester' => $semester, 'previous_status' => $previousStatus, 'reason' => $data['note'],
        ]);

        return redirect()->route('admin.students.registration.edit', [
            'student' => $student, ...($request->boolean('embedded') ? ['embedded' => 1] : []),
        ])
            ->with('status', 'Course request rejected. Existing registrations were not changed.');
    }

    private function planCourseIds(User $student): array
    {
        if (! $student->plan) {
            return [];
        }

        return app(StudyPlanRows::class)->for($student->plan)
            ->pluck('course')->filter()->pluck('id')->unique()->values()->all();
    }

    private function term(): array
    {
        return [Setting::get('active_session', '2025/2026'), Setting::get('active_semester', '1')];
    }

    private function snapshot(Collection $rows, ?RegistrationSubmission $submission): string
    {
        return hash('sha256', json_encode([
            $rows->map(fn ($r) => $r->getAttributes())->all(), $submission?->getAttributes(),
        ], JSON_THROW_ON_ERROR));
    }
}
