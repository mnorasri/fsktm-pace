<?php

namespace App\Http\Controllers\Advisor;

use App\Http\Controllers\Controller;
use App\Models\CoursePlan;
use App\Models\CourseType;
use App\Models\Offering;
use App\Models\Setting;
use App\Models\User;
use App\Support\StudyPlanRows;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OfferedCourseController extends Controller
{
    public function index(Request $request, StudyPlanRows $planRows): View
    {
        $request->validate([
            'plan_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:180'],
        ]);
        $advisor = $request->user();
        $session = Setting::get('active_session', '2025/2026');
        $semester = Setting::get('active_semester', '1');
        $plans = CoursePlan::query()
            ->whereIn('id', $advisor->advisees()->where('role', User::ROLE_STUDENT)->whereNotNull('plan_id')->select('plan_id'))
            ->with(['program', 'courses.courseType', 'planCourses.course.courseType'])
            ->withCount(['students as supervisees_count' => fn ($query) => $query
                ->where('role', User::ROLE_STUDENT)->where('advisor_id', $advisor->staff_id)])
            ->orderBy('code')->get();

        $selectedPlan = $request->integer('plan_id') ?: null;
        abort_if($selectedPlan !== null && ! $plans->contains('id', $selectedPlan), 404);
        $visiblePlans = $selectedPlan ? $plans->where('id', $selectedPlan) : $plans;
        $courseIdsByPlan = $visiblePlans->mapWithKeys(fn (CoursePlan $plan) => [
            $plan->id => $plan->courses->pluck('id')->merge($plan->planCourses->pluck('course_id'))->filter()->unique()->values(),
        ]);
        $offerings = Offering::query()
            ->where('session', $session)->where('semester', $semester)->where('is_offered', true)
            ->whereIn('course_id', $courseIdsByPlan->flatten()->unique())
            ->whereDoesntHave('course', fn ($query) => $query->where('course_type_code', CourseType::ELECTIVE_OPTION))
            ->when($request->filled('search'), fn ($query) => $query->whereHas('course', fn ($course) => $course
                ->where(fn ($fields) => $fields->where('course_code', 'like', '%'.$request->input('search').'%')
                    ->orWhere('course_name_en', 'like', '%'.$request->input('search').'%'))))
            ->with(['course.courseType', 'lecturer', 'sections.lecturer'])
            ->get()->sortBy(fn (Offering $offering) => $offering->course->code)->values();

        return view('advisor.offered-courses', [
            'plans' => $plans,
            'selectedPlan' => $selectedPlan,
            'planOfferings' => $visiblePlans->map(function (CoursePlan $plan) use ($offerings, $courseIdsByPlan, $planRows, $request) {
                $rows = $planRows->for($plan);
                // Search filters curriculum rows too, so non-matching offered
                // courses are not mislabelled as unavailable.
                if ($request->filled('search')) {
                    $term = mb_strtolower($request->input('search'));
                    $rows = $rows->filter(fn ($row) => str_contains(mb_strtolower($row['code'].' '.$row['name']), $term));
                }
                $electives = $rows->filter(fn ($row) => $row['course']?->course_type_code === CourseType::ELECTIVE_COURSE);
                $curriculumRows = $rows->reject(fn ($row) => $row['course']?->course_type_code === CourseType::ELECTIVE_COURSE);
                $planOfferings = $offerings->whereIn('course_id', $courseIdsByPlan[$plan->id])->values();
                $grid = $planRows->grid($curriculumRows, $plan->program?->duration_years);
                sort($grid['semesters']);

                return [
                    'plan' => $plan,
                    'offerings' => $planOfferings,
                    'offeringsByCourse' => $planOfferings->groupBy('course_id'),
                    'grid' => $grid,
                    'unplaced' => $curriculumRows->where('placed', false),
                    'electives' => $electives->filter(fn ($row) => $planOfferings->contains('course_id', $row['course']->id)),
                ];
            })->values(),
            'offeredCourseCount' => $offerings->pluck('course_id')->unique()->count(),
            'activeSession' => $session,
            'activeSemester' => $semester,
        ]);
    }
}
