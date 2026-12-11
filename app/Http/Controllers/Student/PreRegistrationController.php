<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseOfferingRequest;
use App\Models\CourseType;
use App\Models\Offering;
use App\Models\PreRegistration;
use App\Models\RegistrationSubmission;
use App\Models\Setting;
use App\Models\User;
use App\Services\CurriculumService;
use App\Services\StudyPlanService;
use App\Support\RegistrationSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PreRegistrationController extends Controller
{
    public function __construct(
        private readonly CurriculumService $curriculum,
        private readonly StudyPlanService $plans,
    ) {}

    public function index(): View
    {
        /** @var User $student */
        $student = auth()->user();

        [$session, $semester] = $this->activeTerm();

        // Course registration is open regardless of study-plan approval: a student
        // may pre-register for offered courses straight away.
        $planApproved = true;

        // The term's pre-registration sits with the advisor: while it is with
        // them (or already approved) the student cannot change it.
        $submission = RegistrationSubmission::forTerm($student, $session, $semester);
        $registrationLocked = $submission?->isLocked() ?? false;

        $registrations = $student->preRegistrations()
            ->with('offering.course')
            ->where('session', $session)
            ->where('semester', $semester)
            ->get()
            ->keyBy('offering_id');

        // The administrator's schedule decides when students may choose courses:
        // from the day after the offering cutoff until the registration cutoff.
        $windowReason = RegistrationSchedule::studentClosedReason();
        $windowOpen = $windowReason === null;

        // The courses the HoD published for the active term, keyed by course.
        $offerings = Offering::with(['course.courseType', 'lecturer', 'coordinator'])
            ->whereDoesntHave('course', fn ($query) => $query->where('course_type_code', CourseType::ELECTIVE_OPTION))
            ->where('session', $session)
            ->where('semester', $semester)
            ->where('is_offered', true)
            ->get()
            ->keyBy('course_id');

        // The saved study plan supplies the list; show special semester last
        // on this page without changing the ordering on other plan screens.
        // offering decides which rows may actually be added this term.
        $entries = $this->plans->entriesFor($student);
        $grid = $this->plans->grid($student, $entries);
        $semesters = $grid['semesters'];
        sort($semesters);

        $committed = $this->curriculum->totalCommittedCredits($student, $session, $semester);
        $requestedCourseIds = CourseOfferingRequest::where('user_id', $student->id)
            ->where('session', $session)->where('semester', $semester)
            ->whereIn('status', [CourseOfferingRequest::PENDING_ADVISOR, CourseOfferingRequest::PENDING_HOD, CourseOfferingRequest::APPROVED])
            ->pluck('course_id')->flip();
        $cap = $this->curriculum->creditLimit($student, $session, $semester);

        $rows = [];

        $buildRow = function (?Course $course) use ($offerings, $registrations, $student, $registrationLocked, $submission, $windowOpen, $windowReason, $planApproved, $committed, $requestedCourseIds, $cap, $session, $semester): array {
            $offering = $course ? $offerings->get($course->id) : null;
            $registration = $offering ? $registrations->get($offering->id) : null;
            $selected = $registration !== null && in_array($registration->status, ['pending', 'approved'], true);
            $prerequisites = $course ? $this->curriculum->prerequisiteStanding($student, $course) : [];

            $eligible = false;
            $capBlocked = false;
            $reason = null;

            if (! $course) {
                $reason = 'Elective placeholder — replace it in your study plan first.';
            } elseif ($course->isElectiveOption()) {
                $reason = 'Elective option slot — choose an offered elective course below.';
            } elseif (! $offering) {
                $reason = 'Not offered in '.$session.' · Semester '.$semester.'.';
            } elseif (! $selected) {
                if ($registrationLocked) {
                    $reason = $submission->status === RegistrationSubmission::STATUS_APPROVED
                        ? 'Registration approved — locked for this term.'
                        : 'Awaiting your advisor’s approval.';
                } elseif (! $windowOpen) {
                    $reason = $windowReason;
                } elseif (! $planApproved) {
                    $reason = 'Awaiting approval of your study plan.';
                } else {
                    $eligible = true;
                    if ($committed - ($requestedCourseIds->has($course->id) ? $course->credits : 0) + $course->credits > $cap) {
                        $capBlocked = true;
                        $reason = 'Credit cap reached — remove a course before adding '.$course->code.'.';
                    }
                }
            }

            return [
                'course' => $course,
                'electiveOption' => $course?->isElectiveOption() ?? false,
                'offering' => $offering,
                'registration' => $registration,
                'selected' => $selected,
                'prerequisites' => $prerequisites,
                'capBlocked' => $capBlocked,
                'awaitingPlan' => $offering !== null && ! $selected && ! $planApproved && ! $registrationLocked,
                'addable' => $windowOpen && ! $registrationLocked && $planApproved && $offering !== null && ! $selected && $eligible && ! $capBlocked,
                'reason' => $reason,
            ];
        };
        foreach ($entries as $entry) {
            $rows[$entry->id] = $buildRow($entry->course);
        }
        $offeredElectives = $this->plans->hasElectiveSlots($student)
            ? $this->plans->electiveCoursesFor($student)
                ->filter(fn (Course $course) => $offerings->has($course->id))
                ->map(fn (Course $course) => $buildRow($course))
            : collect();

        return view('student.pre-registration', [
            'student' => $student,
            'years' => $grid['years'],
            'semesters' => $semesters,
            'semesterLabels' => StudyPlanService::SEMESTER_LABELS,
            'rows' => $rows,
            'offeredElectives' => $offeredElectives,
            'registrations' => $registrations,
            'registrationPrerequisites' => $registrations->mapWithKeys(fn (PreRegistration $registration) => [
                $registration->id => $this->curriculum->prerequisiteStanding($student, $registration->offering->course),
            ]),
            'offeredCount' => $offerings->count(),
            'offeredInPlan' => collect($rows)->filter(fn (array $row) => $row['offering'] !== null)->count(),
            'committedCredits' => $committed,
            'cap' => $cap,
            'remainingCredits' => max(0, $cap - $committed),
            'planApproved' => $planApproved,
            'submission' => $submission,
            'registrationLocked' => $registrationLocked,
            'windowOpen' => $windowOpen,
            'windowClosedReason' => $windowReason,
            'registrationCount' => $registrations->whereIn('status', ['pending', 'approved'])->count(),
            'activeSession' => $session,
            'activeSemester' => $semester,
        ]);
    }

    public function store(Offering $offering): RedirectResponse
    {
        return DB::transaction(function () use ($offering) {
            /** @var User $student */
            $student = User::whereKey(auth()->id())->lockForUpdate()->firstOrFail();

            [$session, $semester] = $this->activeTerm();

            if ($reason = RegistrationSchedule::studentClosedReason()) {
                return back()->withErrors(['offering' => $reason]);
            }

            $submission = RegistrationSubmission::forTerm($student, $session, $semester);

            if ($submission?->isLocked()) {
                return back()->withErrors([
                    'offering' => $submission->status === RegistrationSubmission::STATUS_APPROVED
                        ? 'Your pre-registration has been approved by your advisor and is now locked.'
                        : 'Your pre-registration is with your advisor for approval. You cannot change it until they respond.',
                ]);
            }

            if ($offering->session !== $session || $offering->semester !== $semester || ! $offering->is_offered) {
                return back()->withErrors(['offering' => 'That course is not offered in the active term.']);
            }

            if ($offering->course->isElectiveOption()) {
                return back()->withErrors([
                    'offering' => 'Elective option slots (CT07A) cannot be registered. Choose an actual elective course (CT07) instead.',
                ]);
            }

            $existing = $student->preRegistrations()
                ->where('offering_id', $offering->id)
                ->first();

            if ($existing && in_array($existing->status, ['pending', 'approved'], true)) {
                return back()->withErrors(['offering' => 'You have already pre-registered for '.$offering->course->code.'.']);
            }

            $committed = $this->curriculum->totalCommittedCredits($student, $session, $semester, $offering->course_id);

            $limit = $this->curriculum->creditLimit($student, $session, $semester, $offering->course_id);
            if ($committed + $offering->course->credits > $limit) {
                $remaining = max(0, $limit - $committed);

                return back()->withErrors([
                    'offering' => 'Credit cap reached. You may only add '.$remaining.' more credit(s) this term (maximum '.$limit.').',
                ]);
            }

            // Idempotent: re-requesting a previously rejected course resets it to pending.
            PreRegistration::updateOrCreate(
                ['user_id' => $student->id, 'offering_id' => $offering->id],
                [
                    'session' => $session,
                    'semester' => $semester,
                    'credits' => $offering->course->credits,
                    'status' => 'pending',
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ],
            );

            return back()->with('status', $offering->course->code.' added to your pre-registration (pending approval).');
        });
    }

    public function destroy(PreRegistration $registration): RedirectResponse
    {
        abort_unless($registration->user_id === auth()->id(), 403);
        abort_unless(in_array($registration->status, ['pending', 'rejected'], true), 403, 'Approved registrations cannot be removed.');

        /** @var User $student */
        $student = auth()->user();
        [$session, $semester] = $this->activeTerm();

        if ($reason = RegistrationSchedule::studentClosedReason()) {
            return back()->withErrors(['registration' => $reason]);
        }

        $submission = RegistrationSubmission::forTerm($student, $session, $semester);

        abort_if(
            $submission?->isLocked(),
            403,
            $submission?->status === RegistrationSubmission::STATUS_APPROVED
                ? 'Your pre-registration has been approved and can no longer be changed.'
                : 'Your pre-registration is awaiting your advisor\'s approval and can no longer be changed.',
        );

        $registration->delete();

        return back()->with('status', 'Pre-registration request removed.');
    }

    /**
     * Send the term's pre-registration to the advisor as one batch.
     */
    public function submit(): RedirectResponse
    {
        /** @var User $student */
        $student = auth()->user();

        [$session, $semester] = $this->activeTerm();

        if ($reason = RegistrationSchedule::studentClosedReason()) {
            return back()->withErrors(['registration' => $reason]);
        }

        $submission = RegistrationSubmission::forTerm($student, $session, $semester);

        if ($submission?->isLocked()) {
            return back()->withErrors([
                'registration' => $submission->status === RegistrationSubmission::STATUS_APPROVED
                    ? 'Your pre-registration for this term has already been approved.'
                    : 'Your pre-registration is already with your advisor for approval.',
            ]);
        }

        $requests = $student->preRegistrations()
            ->where('session', $session)
            ->where('semester', $semester)
            ->whereIn('status', ['pending', 'approved'])
            ->count();

        if ($requests === 0) {
            return back()->withErrors([
                'registration' => 'Add at least one course before submitting your pre-registration to your advisor.',
            ]);
        }

        RegistrationSubmission::updateOrCreate(
            ['user_id' => $student->id, 'session' => $session, 'semester' => $semester],
            [
                'status' => RegistrationSubmission::STATUS_SUBMITTED,
                'submitted_at' => now(),
                'reviewed_by' => null,
                'reviewed_at' => null,
                'note' => null,
            ],
        );

        return back()->with('status', 'Pre-registration submitted to your advisor for approval.');
    }

    /**
     * @return array{0:string,1:string}
     */
    private function activeTerm(): array
    {
        return [
            Setting::get('active_session', '2025/2026'),
            Setting::get('active_semester', '1'),
        ];
    }
}
