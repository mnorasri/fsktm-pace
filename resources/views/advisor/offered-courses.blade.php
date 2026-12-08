@extends('layouts.app')

@section('title', 'Offered Courses')

@section('content')
    <x-page-header title="Offered Courses"
        subtitle="Active-term courses for the study plans assigned to your supervisees · {{ $activeSession }} · Semester {{ $activeSemester }}">
        <x-slot:actions>
            <x-badge tone="brand">{{ $offeredCourseCount }} offered course(s)</x-badge>
            <a href="{{ route('advisor.dashboard') }}" class="btn-ghost"><x-icon name="users" class="size-4" /> My Supervisees</a>
        </x-slot:actions>
    </x-page-header>

    <form method="GET" action="{{ route('advisor.offered-courses.index') }}" class="card card-pad mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <label class="block">
            <span class="label">Search courses</span>
            <input type="search" name="search" value="{{ request('search') }}" maxlength="180" class="input" placeholder="Course code or name…">
        </label>
        <label class="block">
            <span class="label">Study plan</span>
            <select name="plan_id" data-auto-submit class="select">
                <option value="">All supervisee study plans</option>
                @foreach ($plans as $plan)
                    <option value="{{ $plan->id }}" @selected($selectedPlan === $plan->id)>{{ $plan->code }} ({{ $plan->supervisees_count }} supervisee(s))</option>
                @endforeach
            </select>
        </label>
        <div class="flex items-end gap-2">
            <button class="btn-primary">Filter</button>
            <a href="{{ route('advisor.offered-courses.index') }}" class="btn-ghost">Reset</a>
        </div>
    </form>

    <div class="space-y-5">
        @forelse ($planOfferings as $group)
            <x-card pad :title="$group['plan']->code"
                subtitle="{{ $group['plan']->name }} · {{ $group['plan']->program?->code }} · {{ $group['plan']->supervisees_count }} supervisee(s)">
                <x-slot:actions>
                    <x-badge tone="sky">{{ $group['offerings']->pluck('course_id')->unique()->count() }} course(s)</x-badge>
                </x-slot:actions>
                <div class="mb-4 flex flex-wrap gap-4 text-xs text-slate-500">
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-brand-500"></span> Offered</span>
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-slate-300"></span> Not offered</span>
                    <span>Read-only study plan view</span>
                </div>
                @if ($group['offerings']->isEmpty())
                    <p class="mb-4 text-sm text-slate-400">No offered courses match this study plan and the current filters.</p>
                @endif
                <div class="space-y-6">
                    @foreach ($group['grid']['years'] as $year => $terms)
                        <section class="space-y-3">
                            <div class="flex items-center gap-3">
                                <span class="grid size-9 place-items-center rounded-2xl bg-slate-900 text-xs font-bold text-white">Y{{ $year }}</span>
                                <h2 class="text-lg font-bold text-slate-800">Year {{ $year }}</h2>
                            </div>
                            <div class="grid grid-cols-1 gap-4 {{ count($group['grid']['semesters']) === 3 ? 'lg:grid-cols-3' : 'lg:grid-cols-2' }}">
                                @foreach ($group['grid']['semesters'] as $semester)
                                    <x-card pad title="{{ \App\Services\StudyPlanService::SEMESTER_LABELS[$semester] }}"
                                        subtitle="{{ $terms[$semester]['rows']->count() }} course(s) · {{ $terms[$semester]['credits'] }} credits">
                                        <ul class="space-y-2.5">
                                            @forelse ($terms[$semester]['rows'] as $curriculumRow)
                                                @include('advisor.partials.offered-course-row', ['curriculumRow' => $curriculumRow, 'offeringsByCourse' => $group['offeringsByCourse']])
                                            @empty
                                                <li class="py-6 text-center text-xs text-slate-400">No courses planned for this term.</li>
                                            @endforelse
                                        </ul>
                                    </x-card>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                    @if ($group['unplaced']->isNotEmpty())
                        <x-card pad title="Courses without a term">
                            <ul class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                @foreach ($group['unplaced'] as $curriculumRow)
                                    @include('advisor.partials.offered-course-row', ['curriculumRow' => $curriculumRow, 'offeringsByCourse' => $group['offeringsByCourse']])
                                @endforeach
                            </ul>
                        </x-card>
                    @endif
                    @if ($group['electives']->isNotEmpty())
                        <x-card pad title="Offered elective courses" subtitle="Actual elective courses offered for this study plan in the active term">
                            <ul class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                @foreach ($group['electives'] as $curriculumRow)
                                    @include('advisor.partials.offered-course-row', ['curriculumRow' => $curriculumRow, 'offeringsByCourse' => $group['offeringsByCourse']])
                                @endforeach
                            </ul>
                        </x-card>
                    @endif
                </div>
            </x-card>
        @empty
            <x-empty-state title="No supervisee study plans" icon="book"
                message="Study plans will appear here once a study plan is assigned to one of your supervisees." />
        @endforelse
    </div>
@endsection
