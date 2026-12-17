<?php

namespace App\Http\Controllers\Advisor;

use App\Http\Controllers\Controller;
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
use App\Services\CurriculumService;
use App\Support\RegistrationSchedule;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HodOfferingController extends Controller
{
    /**
     * What coordinating a course adds to the coordinator's load.
     */
    private const COORDINATOR_LOAD = 1.0;

    /**
     * Manage Offering — registration statistics grouped by course-code
     * prefix plus inline section / lecturer / coordinator assignment.
     */
    public function manage(Request $request, CurriculumService $curriculum): View
    {
        [$session, $semester] = $this->activeTerm();

        $courseGroup = $request->string('group')->trim()->value() ?: null;

        $offerings = Offering::query()
            ->with([
                'course.department', 'lecturer', 'coordinator', 'adviseeGroup', 'program',
                // The per-PAK-group sections of this offering, if any.
                'groups.advisor', 'groups.lecturer',
                // Standalone sections created in Step 1.
                'sections.lecturer',
                // Standalone sections created in Step 1.
                'sections.lecturer',
            ])
            ->withCount([
                'preRegistrations',
                'preRegistrations as approved_count' => fn ($q) => $q->where('status', 'approved'),
            ])
            ->where('session', $session)
            ->where('semester', $semester)
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->string('search').'%';
                $q->where(fn ($inner) => $inner
                    ->whereHas('course', fn ($c) => $c->where('course_code', 'like', $term)->orWhere('course_name_en', 'like', $term)));
            })
            // Course groups are the course-code prefixes, e.g. "BIC".
            ->when($courseGroup, fn ($q) => $q->whereHas('course', fn ($c) => $c->where('course_code', 'like', $courseGroup.'%')))
            ->get();

        $groups = $offerings
            ->groupBy(fn (Offering $offering) => $this->courseGroup($offering->course->code))
            ->sortKeys();

        // Every course group offered this term, so the filter can list them
        // even while one of them is selected.
        $groupOptions = Course::query()
            ->whereIn('id', Offering::query()
                ->where('session', $session)
                ->where('semester', $semester)
                ->select('course_id'))
            ->pluck('course_code')
            ->map(fn (?string $code) => $this->courseGroup($code))
            ->unique()
            ->sort()
            ->values();

        // Students already registered, counted per PAK group — the academic
        // advisor each student belongs to.
        $registeredStudents = PreRegistration::query()
            ->whereIn('offering_id', $offerings->pluck('id'))
            ->with(['student.advisor', 'student.program'])
            ->get();
        $programmeGroups = fn ($rows) => $rows
            ->groupBy(fn (PreRegistration $registration) => $registration->student?->program_id ?? 'unassigned')
            ->map(fn ($group) => [
                'program' => $group->first()->student?->program,
                'students' => $group->count(),
                'statuses' => $group->countBy('status'),
                'student_list' => $group->sortBy(fn ($r) => $r->student?->name)->map(fn (PreRegistration $r) => [
                    'name' => $r->student?->name, 'matric' => $r->student?->student_id,
                    'section' => $r->section, 'status' => $r->status,
                ])->values(),
            ])
            ->sortBy(fn ($row) => $row['program']?->code ?? 'zzzz')->values();
        $registered = $registeredStudents
            ->groupBy('offering_id')
            ->map(fn ($rows) => $rows
                ->groupBy(fn (PreRegistration $registration) => $registration->student?->advisor?->id ?? 0)
                ->map(fn ($group) => [
                    'advisor' => $group->first()->student?->advisor,
                    'students' => $group->count(),
                    'program_groups' => $programmeGroups($group),
                    'student_list' => $group->map(fn (PreRegistration $r) => [
                        'id' => $r->student?->id,
                        'name' => $r->student?->name,
                        'matric' => $r->student?->student_id,
                        'status' => $r->status,
                        'section' => $r->section,
                    ])->values(),
                ])
                ->sortByDesc('students')
                ->values());

        // Per offering: the registration breakdown next to the section and
        // lecturer already given to that group.
        $groupPanels = $offerings->mapWithKeys(function (Offering $offering) use ($registered) {
            $byAdvisor = $registered->get($offering->id, collect())->keyBy(fn ($row) => $row['advisor']?->id ?? 0);
            $assigned = $offering->groups->keyBy('advisor_id');

            $rows = $byAdvisor->keys()
                ->map(fn ($advisorId) => [
                    'advisor' => $byAdvisor[$advisorId]['advisor'],
                    'students' => $byAdvisor[$advisorId]['students'],
                    'student_list' => $byAdvisor[$advisorId]['student_list'] ?? collect(),
                    'program_groups' => $byAdvisor[$advisorId]['program_groups'] ?? collect(),
                    'assignments' => $assigned->get($advisorId, collect()),
                ])
                ->merge($assigned
                    ->reject(fn (OfferingGroup $group) => $byAdvisor->has($group->advisor_id))
                    ->map(fn (OfferingGroup $group) => [
                        'advisor' => $group->advisor,
                        'students' => 0,
                        'student_list' => collect(),
                        'program_groups' => collect(),
                        'assignments' => collect([$group]),
                    ]))
                ->sortByDesc('students')
                ->values();

            return [$offering->id => $rows];
        });

        // A coordinator is chosen from the lecturers already assigned to the
        // course — its own lecturer plus every PAK group's lecturer.
        $assignedLecturers = $offerings->mapWithKeys(fn (Offering $offering) => [
            $offering->id => $offering->groups
                ->filter(fn (OfferingGroup $group) => filled($group->section))
                ->pluck('lecturer')
                ->concat($offering->sections->pluck('lecturer'))
                ->filter()
                ->unique('id')
                ->sortBy('name')
                ->values(),
        ]);

        $advisors = User::where('role', User::ROLE_ADVISOR)->orderBy('name')->get();

        // Students whose pre-registration for the active term is awaiting the
        // advisor's decision. An advisor sees only their own advisees; an
        // administrator sees every submitted registration.
        $advisor = auth()->user();
        $pendingQuery = RegistrationSubmission::query()
            ->where('session', $session)
            ->where('semester', $semester)
            ->where('status', RegistrationSubmission::STATUS_SUBMITTED)
            ->with(['student' => fn ($q) => $q->with(['program', 'department', 'studyPlanEntries.course'])])
            ->orderBy('submitted_at', 'asc');

        if (! $advisor->isAdmin()) {
            $pendingQuery->whereHas('student', fn ($q) => $q->where('advisor_id', $advisor->staff_id));
        }

        $pendingRegistrations = $pendingQuery->get()->map(fn (RegistrationSubmission $submission) => [
            'submission' => $submission,
            'student' => $submission->student,
            'termRequests' => $submission->student->preRegistrations()
                ->where('session', $session)
                ->where('semester', $semester)
                ->where('status', 'pending')
                ->with('offering.course')
                ->get(),
        ])->map(fn (array $row): array => $row + [
            'termCredits' => $row['termRequests']->sum('credits'),
            'termCourses' => $row['termRequests']->count(),
            'prerequisites' => $row['termRequests']->mapWithKeys(fn (PreRegistration $registration) => [
                $registration->id => $curriculum->prerequisiteStanding($row['student'], $registration->offering->course),
            ]),
        ]);

        return view('advisor.hod.manage', [
            'groups' => $groups,
            'groupOptions' => $groupOptions,
            'courseGroup' => $courseGroup,
            'offerings' => $offerings,
            'advisors' => $advisors,
            'groupPanels' => $groupPanels,
            'assignedLecturers' => $assignedLecturers,
            'pendingRegistrations' => $pendingRegistrations,
            'offeringSections' => OfferingSection::whereIn('offering_id', $offerings->pluck('id'))
                ->orderBy('section')
                ->get()
                ->groupBy('offering_id'),
            // Sections 01–10 — the address a PAK group can be given.
            'sectionOptions' => collect(range(1, 10))
                ->map(fn (int $number) => str_pad((string) $number, 2, '0', STR_PAD_LEFT)),
            'activeSession' => $session,
            'activeSemester' => $semester,
            'offeringWindowOpen' => RegistrationSchedule::offeringWindowOpen(),
            'offeringCutoff' => RegistrationSchedule::offeringCutoff(),
        ]);
    }

    public function preRegistrationStatus(Request $request): View
    {
        $departments = Department::orderBy('code')->get();
        $request->validate(['department_id' => ['nullable', Rule::in([...$departments->pluck('id')->all(), 'unassigned'])]]);
        [$session, $semester] = $this->activeTerm();
        $advisorsByStaffId = User::with('department')->where('role', User::ROLE_ADVISOR)->get()->keyBy('staff_id');
        $totalsByAdvisor = DB::table('users')
            ->leftJoin('registration_submissions', function (JoinClause $join) use ($session, $semester) {
                $join->on('registration_submissions.user_id', '=', 'users.id')
                    ->where('registration_submissions.session', $session)
                    ->where('registration_submissions.semester', $semester);
            })
            ->where('users.role', User::ROLE_STUDENT)
            ->select('users.advisor_id', 'registration_submissions.status')
            ->selectRaw('COUNT(*) as students')
            ->groupBy('users.advisor_id', 'registration_submissions.status')
            ->get()
            ->groupBy(fn ($row) => $row->advisor_id ?? '')
            ->map(function ($rows, $staffId) use ($advisorsByStaffId) {
                $counts = ['pending' => 0, 'submitted' => 0, 'rejected' => 0, 'approved' => 0];
                foreach ($rows as $row) {
                    $status = match ($row->status) {
                        'submitted' => 'submitted',
                        'rejected', 'returned' => 'rejected',
                        'approved' => 'approved',
                        default => 'pending',
                    };
                    $counts[$status] += (int) $row->students;
                }

                return [
                    'advisor' => $advisorsByStaffId->get($staffId),
                    'students' => array_sum($counts),
                    ...$counts,
                ];
            })
            ->sort(fn (array $a, array $b) => strcasecmp($a['advisor']?->name ?? 'No advisor assigned', $b['advisor']?->name ?? 'No advisor assigned')
                ?: strcmp($a['advisor']?->staff_id ?? '', $b['advisor']?->staff_id ?? ''))
            ->values();

        $overallStats = collect(['students', 'pending', 'submitted', 'rejected', 'approved'])
            ->mapWithKeys(fn (string $key) => [$key => (int) $totalsByAdvisor->sum($key)])
            ->all();

        if ($request->filled('department_id')) {
            $totalsByAdvisor = $totalsByAdvisor->filter(fn (array $row) => $request->input('department_id') === 'unassigned'
                ? $row['advisor']?->department === null
                : (string) $row['advisor']?->department_id === (string) $request->input('department_id'))->values();
        }

        return view('advisor.hod.pre-registration-status', [
            'totalsByAdvisor' => $totalsByAdvisor,
            'departments' => $departments,
            'overallStats' => $overallStats,
            'approvalPercentage' => $overallStats['students'] > 0
                ? round($overallStats['approved'] / $overallStats['students'] * 100, 1)
                : 0,
            'updatedAt' => now(),
            'activeSession' => $session,
            'activeSemester' => $semester,
        ]);
    }

    /**
     * Give one PAK (advisor) group of an offering its own section and lecturer.
     */
    public function assignGroup(Request $request, Offering $offering): RedirectResponse
    {
        $data = $request->validate([
            'advisor_id' => ['required', 'exists:users,id'],
            'section' => ['nullable', 'string', 'max:10'],
            'lecturer_id' => ['nullable', 'exists:users,id'],
        ]);

        $group = OfferingGroup::updateOrCreate(
            ['offering_id' => $offering->id, 'advisor_id' => $data['advisor_id']],
            ['section' => $data['section'] ?: null, 'lecturer_id' => $data['lecturer_id'] ?: null],
        );

        $section = $group->section ? 'Section '.$group->section : 'no section yet';

        return back()->with('status', ($group->advisor?->name ?? 'PAK group').' · '.$section.' saved for '.$offering->course->code.'.');
    }

    /**
     * Create or update a standalone section for an offering.
     */
    public function storeSection(Request $request, Offering $offering): RedirectResponse
    {
        $data = $request->validate([
            'section' => ['required', 'string', 'max:10'],
            'lecturer_id' => ['nullable', 'exists:users,id'],
        ]);

        OfferingSection::updateOrCreate(
            ['offering_id' => $offering->id, 'section' => $data['section']],
            ['lecturer_id' => $data['lecturer_id'] ?: null],
        );

        return back()->with('status', 'Section '.$data['section'].' saved for '.$offering->course->code.'.');
    }

    /**
     * Remove a standalone section.
     */
    public function deleteSection(OfferingSection $section): RedirectResponse
    {
        $code = $section->offering?->course?->code;
        $section->delete();

        return back()->with('status', 'Section removed from '.$code.'.');
    }

    /**
     * Revoke the coordinator assigned to an offering.
     */
    public function revokeCoordinator(Offering $offering): RedirectResponse
    {
        $offering->update(['coordinator_id' => null]);

        return back()->with('status', 'Coordinator revoked for '.$offering->course->code.'.');
    }

    /**
     * Reset every section setting of an offering: the standalone sections, the
     * section and lecturer each PAK group was given, the section each student
     * was distributed into, and the course coordinator.
     */
    public function resetSections(Offering $offering): RedirectResponse
    {
        DB::transaction(function () use ($offering) {
            // Older deployments may predate the sections feature: only touch
            // the tables and columns that exist rather than failing with a 500.
            if (Schema::hasTable('offering_sections')) {
                DB::table('offering_sections')
                    ->where('offering_id', $offering->id)
                    ->delete();
            }

            if (Schema::hasTable('offering_groups')) {
                $values = ['section' => null];

                if (Schema::hasColumn('offering_groups', 'lecturer_id')) {
                    $values['lecturer_id'] = null;
                }

                DB::table('offering_groups')
                    ->where('offering_id', $offering->id)
                    ->update($values);
            }

            if (Schema::hasTable('pre_registrations') && Schema::hasColumn('pre_registrations', 'section')) {
                DB::table('pre_registrations')
                    ->where('offering_id', $offering->id)
                    ->update(['section' => null]);
            }

            $offering->update([
                'section' => '01',
                'coordinator_id' => null,
            ]);
        });

        return back()->with('status', 'Section settings reset for '.$offering->course->code.'.');
    }

    /**
     * Randomly distribute the students of a PAK group across the sections
     * the HoD has defined for the offering.
     */
    public function distributeSections(Request $request, Offering $offering): RedirectResponse
    {
        $data = $request->validate([
            'advisor_id' => ['required', 'exists:users,id'],
            'sections' => ['required', 'array', 'min:1'],
            'sections.*' => ['required', 'string', 'max:10'],
            'counts' => ['required', 'array'],
            'counts.*' => ['required', 'integer', 'min:0'],
        ]);

        $advisorId = (string) $data['advisor_id'];
        $sections = $data['sections'];
        $counts = $data['counts'];

        if (count($sections) !== count($counts)) {
            return back()->withErrors(['counts' => 'Section and count lists must match.']);
        }

        $advisor = User::find($advisorId);
        $registrations = PreRegistration::query()
            ->where('offering_id', $offering->id)
            ->whereHas('student', fn ($q) => $q->where('advisor_id', $advisor?->staff_id))
            ->get();

        $total = (int) array_sum($counts);
        if ($total > $registrations->count()) {
            return back()->withErrors(['counts' => 'Requested '.$total.' students but only '.$registrations->count().' registered.']);
        }

        $shuffled = $registrations->shuffle()->values();
        $cursor = 0;

        foreach ($sections as $i => $section) {
            $n = (int) $counts[$i];
            for ($k = 0; $k < $n && $cursor < $shuffled->count(); $k++, $cursor++) {
                $shuffled[$cursor]->update(['section' => $section]);
            }
        }

        return back()->with('status', $cursor.' student(s) distributed across '.count($sections).' section(s) for '.$offering->course->code.'.');
    }

    /**
     * Merge two or more PAK groups into a single section + lecturer.
     */
    public function mergeGroups(Request $request, Offering $offering): RedirectResponse
    {
        $data = $request->validate([
            'advisor_ids' => ['required', 'array', 'min:2'],
            'advisor_ids.*' => ['required', 'exists:users,id'],
            'section' => ['nullable', 'string', 'max:10'],
            'lecturer_id' => ['nullable', 'exists:users,id'],
        ]);

        $section = $data['section'] ?: null;
        $lecturerId = $data['lecturer_id'] ?: null;
        $advisors = User::whereIn('id', $data['advisor_ids'])->get()->keyBy('id');

        foreach ($data['advisor_ids'] as $advisorId) {
            OfferingGroup::updateOrCreate(
                ['offering_id' => $offering->id, 'advisor_id' => $advisorId],
                ['section' => $section, 'lecturer_id' => $lecturerId],
            );
        }

        $names = collect($data['advisor_ids'])
            ->map(fn ($id) => $advisors->get($id)?->name)
            ->filter()
            ->implode(', ');

        $label = $section ? 'Section '.$section : 'no section';

        return back()->with('status', count($data['advisor_ids']).' PAK groups ('.$names.') merged into '.$label.' for '.$offering->course->code.'.');
    }

    public function grid(Request $request): View
    {
        [$session, $semester] = $this->activeTerm();

        $selectedPlan = $request->integer('plan_id') ?: null;
        $selectedDepartment = $request->integer('department_id') ?: null;
        $selectedProgram = $request->integer('program_id') ?: null;

        // A programme from another department cannot be combined with the
        // chosen department, so the department wins.
        if ($selectedDepartment && $selectedProgram) {
            $programBelongs = Department::whereKey($selectedDepartment)
                ->whereHas('programs', fn ($q) => $q->whereKey($selectedProgram))
                ->exists();

            if (! $programBelongs) {
                $selectedProgram = null;
            }
        }

        // Likewise a plan outside the chosen department or programme is dropped,
        // so the more specific stale filter cannot empty the page.
        if ($selectedPlan) {
            $planBelongs = CoursePlan::whereKey($selectedPlan)
                ->when($selectedProgram, fn ($q) => $q->where('program_id', $selectedProgram))
                ->when($selectedDepartment, fn ($q) => $q->whereHas(
                    'program',
                    fn ($program) => $program->where('department_id', $selectedDepartment)
                ))
                ->exists();

            if (! $planBelongs) {
                $selectedPlan = null;
            }
        }

        $plans = CoursePlan::query()
            ->with([
                'program.department',
                'courses' => fn ($q) => $q->with('courseType')->orderBy('semester')->orderBy('course_code'),
                'planCourses.course.courseType',
            ])
            ->when($selectedPlan, fn ($q) => $q->whereKey($selectedPlan))
            ->when($selectedProgram, fn ($q) => $q->where('program_id', $selectedProgram))
            ->when($selectedDepartment, fn ($q) => $q->whereHas(
                'program',
                fn ($program) => $program->where('department_id', $selectedDepartment)
            ))
            ->orderBy('code')
            ->get();

        // A plan's courses come from two sources: those attached to it through
        // their course_plan_id, and those placed on it in the study plan grid
        // (plan_courses). Union them so every course related to the plan shows
        // up here, even when it was only added through the study plan. Placement
        // (year + semester) is taken from plan_courses, not from the course's
        // own curriculum semester.
        foreach ($plans as $plan) {
            $map = $plan->planCourses->keyBy('course_id');

            $attached = $plan->courses;
            $fromPlan = $plan->planCourses
                ->map(fn ($row) => $row->course)
                ->filter()
                ->unique('id')
                ->reject(fn ($course) => $attached->contains('id', $course->id));

            $merged = $attached
                ->concat($fromPlan)
                ->sortBy('course_code')
                ->values();

            foreach ($merged as $course) {
                $row = $map->get($course->id);
                $course->plan_year = $row?->year;
                $course->plan_semester = $row?->semester;
            }

            $plan->setRelation('courses', $merged);
        }

        $existing = Offering::where('session', $session)
            ->where('semester', $semester)
            ->get()
            ->keyBy('course_id');

        return view('advisor.hod.grid', [
            'plans' => $plans,
            'planOptions' => CoursePlan::query()
                ->when($selectedProgram, fn ($q) => $q->where('program_id', $selectedProgram))
                ->when($selectedDepartment, fn ($q) => $q->whereHas(
                    'program',
                    fn ($program) => $program->where('department_id', $selectedDepartment)
                ))
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            'selectedPlan' => $selectedPlan,
            'selectedDepartment' => $selectedDepartment,
            'selectedProgram' => $selectedProgram,
            'departments' => Department::orderBy('code')->get(['id', 'code', 'name']),
            'programs' => Program::query()
                ->when($selectedDepartment, fn ($q) => $q->where('department_id', $selectedDepartment))
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'department_id']),
            'existing' => $existing,
            'activeSession' => $session,
            'activeSemester' => $semester,
            'offeringWindowOpen' => RegistrationSchedule::offeringWindowOpen(),
            'offeringCutoff' => RegistrationSchedule::offeringCutoff(),
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        [$session, $semester] = $this->activeTerm();

        $validated = $request->validate([
            'course_id' => ['required', 'exists:courses,id'],
            'course_plan_id' => ['nullable', 'exists:course_plans,id'],
            'year' => ['nullable', 'integer', 'min:1', 'max:8'],
        ]);

        if (Course::findOrFail($validated['course_id'])->isElectiveOption()) {
            return back()->withErrors([
                'course_id' => 'Elective option slots (CT07A) cannot be offered. Offer an actual elective course (CT07) instead.',
            ]);
        }

        $offering = Offering::where('session', $session)
            ->where('semester', $semester)
            ->where('course_id', $validated['course_id'])
            ->first();

        if ($offering) {
            // Removing an offering also removes its student registrations, so the
            // grid asks for confirmation first. A Head of Department may still
            // add or remove courses until the administrator's cutoff date.
            $offering->delete();

            return back()->with('status', 'Course removed from the offering grid for '.$session.' Semester '.$semester.'.');
        }

        Offering::create([
            'course_id' => $validated['course_id'],
            'session' => $session,
            'semester' => $semester,
            'section' => '01',
            'course_plan_id' => $validated['course_plan_id'] ?? null,
            'year' => $validated['year'] ?? null,
            'capacity' => 40,
            'is_offered' => true,
        ]);

        return back()->with('status', 'Course added to the offering grid for '.$session.' Semester '.$semester.'.');
    }

    /**
     * Lecturer Load Dashboard — the teaching load each lecturer carries in the
     * active term, taken from the assignments made in Manage Offering: the
     * course as a whole, each PAK group's own section, and coordinating a
     * course, which counts one extra load.
     */
    public function workload(Request $request): View
    {
        [$session, $semester] = $this->activeTerm();

        $selectedDepartment = $request->integer('department_id') ?: null;

        $departments = Department::with([
            'users' => fn ($q) => $q->where('role', User::ROLE_ADVISOR)->orderBy('name'),
        ])
            ->when($selectedDepartment, fn ($q) => $q->whereKey($selectedDepartment))
            ->orderBy('code')
            ->get();

        $assignments = $this->termAssignments($session, $semester)->groupBy('lecturer_id');

        $load = $departments->map(function ($department) use ($assignments) {
            return [
                'department' => $department,
                'lecturers' => $department->users->map(function (User $lecturer) use ($assignments) {
                    $mine = $assignments->get($lecturer->id, collect());
                    $teaching = $mine->reject->coordinating->values();

                    return [
                        'lecturer' => $lecturer,
                        'sections' => $teaching->count(),
                        'courses' => $teaching->pluck('course_id')->unique()->count(),
                        'load' => $mine->sum('load'),
                        'assignments' => $teaching,
                        'coordinations' => $mine->filter->coordinating->values(),
                        'advisees' => $lecturer->advisees()->count(),
                    ];
                }),
            ];
        });

        return view('advisor.hod.workload', [
            'departments' => $load,
            'departmentOptions' => Department::orderBy('code')->get(['id', 'code', 'name']),
            'selectedDepartment' => $selectedDepartment,
            'totalSections' => $load->sum(fn ($d) => $d['lecturers']->sum('sections')),
            'totalLoad' => $load->sum(fn ($d) => $d['lecturers']->sum('load')),
            'coordinatorLoad' => self::COORDINATOR_LOAD,
            'activeSession' => $session,
            'activeSemester' => $semester,
        ]);
    }

    /**
     * Every lecturer attached to a course in the term, one row per assignment:
     * a whole course, a PAK group's own section, or coordinating the course.
     *
     * @return Collection<int, array{lecturer_id: string, course_id: int, code: string, section: string|null, pak: string|null, coordinating: bool, load: float}>
     */
    private function termAssignments(string $session, string $semester): Collection
    {
        $offerings = Offering::with(['course', 'groups.advisor'])
            ->where('session', $session)
            ->where('semester', $semester)
            ->get();

        $rows = collect();

        foreach ($offerings as $offering) {
            $course = $offering->course;

            // What one section of this course is worth to its lecturer.
            $units = (float) ($course->course_load ?? $course->credits ?? 0);

            if ($offering->lecturer_id) {
                $rows->push([
                    'lecturer_id' => $offering->lecturer_id,
                    'course_id' => $course->id,
                    'code' => $course->code,
                    'section' => $offering->section,
                    'pak' => null,
                    'coordinating' => false,
                    'load' => $units,
                ]);
            }

            foreach ($offering->groups as $group) {
                if ($group->lecturer_id) {
                    $rows->push([
                        'lecturer_id' => $group->lecturer_id,
                        'course_id' => $course->id,
                        'code' => $course->code,
                        'section' => $group->section,
                        'pak' => $group->advisor?->name,
                        'coordinating' => false,
                        'load' => $units,
                    ]);
                }
            }

            if ($offering->coordinator_id) {
                $rows->push([
                    'lecturer_id' => $offering->coordinator_id,
                    'course_id' => $course->id,
                    'code' => $course->code,
                    'section' => $offering->section,
                    'pak' => null,
                    'coordinating' => true,
                    'load' => self::COORDINATOR_LOAD,
                ]);
            }
        }

        return $rows;
    }

    public function assign(Request $request, Offering $offering): RedirectResponse
    {
        $data = $request->validate([
            'section' => ['nullable', 'string', 'max:10'],
            'lecturer_id' => ['nullable', 'exists:users,id'],
            'coordinator_id' => ['nullable', 'exists:users,id'],
            'advisee_group_id' => ['nullable', 'exists:users,id'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:500'],
            'day' => ['nullable', 'string', 'max:20'],
            'time' => ['nullable', 'string', 'max:40'],
            'venue' => ['nullable', 'string', 'max:40'],
        ]);

        // An empty select means "clear it", not an empty string in an id column.
        $offering->update(array_map(fn ($value) => $value === '' ? null : $value, $data));

        return back()->with('status', 'Offering for '.$offering->course->code.' updated.');
    }

    public function export(): StreamedResponse
    {
        [$session, $semester] = $this->activeTerm();

        $offerings = Offering::with(['course', 'coordinator', 'groups', 'sections'])
            ->where('session', $session)
            ->where('semester', $semester)
            ->get()
            ->sortBy(fn ($o) => $o->course->code);

        $filename = 'offering-report-'.str_replace('/', '-', $session).'-sem'.$semester.'.csv';

        return Response::streamDownload(function () use ($offerings) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Course Code', 'Course Name', 'Section', 'Assigned Lecturer', 'Assigned Coordinator', 'Student Matric No', 'Student Advisor'], ',', '"', '\\');

            foreach ($offerings as $offering) {
                // Lecturer lookup per section: prefer standalone OfferingSection,
                // then fall back to the PAK group's OfferingGroup.
                $lecturerBySection = [];
                foreach ($offering->sections as $section) {
                    $lecturerBySection[$section->section] = $section->lecturer?->name;
                }
                foreach ($offering->groups as $group) {
                    if ($group->section && ! isset($lecturerBySection[$group->section])) {
                        $lecturerBySection[$group->section] = $group->lecturer?->name;
                    }
                }

                $registrations = $offering->preRegistrations()->with('student.advisor')->get();

                if ($registrations->isEmpty()) {
                    // Keep the course visible even with no registrations.
                    fputcsv($out, [
                        $offering->course->code,
                        $offering->course->name,
                        $offering->section,
                        $lecturerBySection[$offering->section] ?? null,
                        $offering->coordinator?->name,
                        '',
                        '',
                    ], ',', '"', '\\');

                    continue;
                }

                foreach ($registrations as $registration) {
                    $section = $registration->section ?: $offering->section;
                    fputcsv($out, [
                        $offering->course->code,
                        $offering->course->name,
                        $section,
                        $lecturerBySection[$section] ?? null,
                        $offering->coordinator?->name,
                        $registration->student?->student_id,
                        $registration->student?->advisor?->name,
                    ], ',', '"', '\\');
                }
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * The course group a code belongs to — its prefix, e.g. "BIC" or "UQ*".
     */
    private function courseGroup(?string $code): string
    {
        return strtoupper(trim(substr((string) $code, 0, 4)));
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
