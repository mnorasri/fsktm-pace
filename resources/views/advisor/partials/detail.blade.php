<style>
    .supervisee-tabs { position: relative; }
    .supervisee-tabs > input[type="radio"] { position: absolute; opacity: 0; pointer-events: none; width: 0; height: 0; }
    .supervisee-tabs .tab-labels { display: flex; gap: 0.25rem; border-bottom: 1px solid #e2e8f0; margin-bottom: 1rem; }
    .supervisee-tabs .tab-labels label { display: inline-flex; align-items: center; gap: 0.375rem; cursor: pointer; padding: 0.5rem 0.75rem; font-size: 0.75rem; font-weight: 600; color: #64748b; border-bottom: 2px solid transparent; margin-bottom: -1px; transition: color 0.15s ease, border-color 0.15s ease; }
    .supervisee-tabs .tab-labels label:hover { color: #334155; }
    .supervisee-tabs > input:nth-of-type(1):checked ~ .tab-labels label:nth-of-type(1),
    .supervisee-tabs > input:nth-of-type(2):checked ~ .tab-labels label:nth-of-type(2) { color: #4f46e5; border-bottom-color: #6366f1; }
    .supervisee-tabs .tab-panel { display: none; }
    .supervisee-tabs > input:nth-of-type(1):checked ~ .panel-pre { display: block; }
    .supervisee-tabs > input:nth-of-type(2):checked ~ .panel-plan { display: block; }
</style>
@php
    $planTone = ['approved' => 'emerald', 'submitted' => 'amber', 'rejected' => 'rose', 'draft' => 'slate'];
    $student = $selected['student'] ?? null;
    $row = $selected;
    $tab = $tab ?? 'registrations';
@endphp

@if (! $student)
    <x-empty-state title="Select a supervisee" icon="users"
        message="Choose a student from the list to review their pre-registration." />
@else
    <section class="card mb-3 p-3 sm:p-4" aria-label="Selected student information">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div class="min-w-0">
                <h2 class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Student information</h2>
                <p class="break-words text-sm font-bold text-slate-900">{{ $student->name }}</p>
            </div>
            <x-badge tone="brand">{{ $student->student_id ?? 'No matric number' }}</x-badge>
        </div>
        <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2 lg:grid-cols-3">
            <div class="min-w-0">
                <dt class="text-[10px] font-semibold text-slate-400">Email</dt>
                <dd class="break-words text-xs text-slate-700">{{ $student->email ?? '—' }}</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-[10px] font-semibold text-slate-400">Phone</dt>
                <dd class="text-xs text-slate-700">{{ $student->phone ?: '—' }}</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-[10px] font-semibold text-slate-400">Department</dt>
                <dd class="break-words text-xs text-slate-700">{{ $student->department?->name ?? 'Not assigned' }}</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-[10px] font-semibold text-slate-400">Programme</dt>
                <dd class="break-words text-xs text-slate-700">
                    {{ $student->program ? $student->program->code.' — '.$student->program->name : 'Not assigned' }}
                </dd>
            </div>
            <div class="min-w-0 sm:col-span-2">
                <dt class="text-[10px] font-semibold text-slate-400">Study plan</dt>
                <dd class="break-words text-xs text-slate-700">
                    {{ $student->plan ? $student->plan->code.' — '.$student->plan->name : 'Not assigned' }}
                </dd>
            </div>
        </dl>
    </section>

    <div class="supervisee-tabs">
        <input type="radio" name="supervisee-tab-{{ $student->id }}"
            id="supervisee-{{ $student->id }}-pre"
            {{ $tab !== 'plan' ? 'checked' : '' }}>
        <input type="radio" name="supervisee-tab-{{ $student->id }}"
            id="supervisee-{{ $student->id }}-plan"
            {{ $tab === 'plan' ? 'checked' : '' }}>

        <div class="tab-labels">
            <label for="supervisee-{{ $student->id }}-pre">
                <x-icon name="book" class="size-3.5" /> Pre-Registration
                @if ($row['pending_registrations'] > 0)
                    <span class="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-700">
                        {{ $row['pending_registrations'] }}
                    </span>
                @endif
            </label>
            <label for="supervisee-{{ $student->id }}-plan">
                <x-icon name="calendar" class="size-3.5" /> Study Plan
                @if ($student->plan_status === 'submitted')
                    <span class="size-1.5 rounded-full bg-amber-500"></span>
                @endif
            </label>
        </div>

        <div class="tab-panel panel-pre">
            @php($submission = $row['submission'])
            @php($submitted = $submission?->status === 'submitted')
            @php($termRequests = $row['term_registrations'])
            @php($termCredits = $row['registration_totals']['credits'])

            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-xs font-bold uppercase tracking-widest text-slate-400">Pre-Registration Requests</h3>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-[11px] font-semibold text-slate-400">{{ $activeSession }} · Semester {{ $activeSemester }}</span>
                    @if ($submission)
                        <x-badge :tone="match ($submission->status) {
                            'approved' => 'emerald',
                            'returned', 'rejected' => 'rose',
                            default => 'amber',
                        }" dot>
                            {{ match ($submission->status) { 'submitted' => 'Awaiting your approval', 'returned', 'rejected' => 'Rejected — revision required', default => ucfirst($submission->status) } }}
                            @if ($submission->submitted_at) · submitted {{ $submission->submitted_at->format('d M Y') }} @endif
                        </x-badge>
                    @else
                        <x-badge tone="slate">Not submitted yet</x-badge>
                    @endif
                </div>
            </div>

            <div class="mt-3 overflow-x-auto rounded-2xl border border-slate-200">
                <table class="w-full min-w-[40rem] border-collapse text-xs">
                    <thead>
                        <tr class="bg-slate-100 text-left uppercase tracking-wide text-slate-500">
                            <th class="border-b border-slate-200 px-3 py-2">#</th>
                            <th class="border-b border-slate-200 px-3 py-2">Course Code</th>
                            <th class="border-b border-slate-200 px-3 py-2">Course Title</th>
                            <th class="border-b border-slate-200 px-3 py-2 text-center">Section</th>
                            <th class="border-b border-slate-200 px-3 py-2 text-center">Credits</th>
                            <th class="border-b border-slate-200 px-3 py-2 text-center">Status</th>
                            <th class="border-b border-slate-200 px-3 py-2 text-center">Approval</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($termRequests as $registration)
                            <tr class="border-b border-slate-100 last:border-b-0">
                                <td class="px-3 py-2 text-slate-400">{{ $loop->iteration }}</td>
                                <td class="px-3 py-2 font-mono font-semibold text-slate-700">{{ $registration->offering->course->code }}</td>
                                <td class="px-3 py-2 text-slate-600">
                                    {{ $registration->offering->course->name }}
                                    <x-prerequisite-indicator :prerequisites="$row['registration_prerequisites'][$registration->id]" />
                                    @if ($registration->status === 'rejected' && $registration->note)
                                        <p class="mt-2 text-xs text-rose-700"><span class="font-semibold">Reason for rejection:</span> {{ $registration->note }}</p>
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-center text-slate-500">{{ $registration->offering->section }}</td>
                                <td class="px-3 py-2 text-center font-semibold text-slate-700">{{ $registration->credits }}</td>
                                <td class="px-3 py-2 text-center">
                                    <x-badge :tone="match ($registration->status) {
                                        'approved' => 'emerald',
                                        'rejected' => 'rose',
                                        default => 'amber',
                                    }">{{ ucfirst($registration->status) }}</x-badge>
                                </td>
                                <td class="px-3 py-2">
                                    @if ($registration->status === 'pending' && ! $submitted)
                                        <div class="flex justify-center gap-1.5">
                                            <form method="POST" action="{{ route('advisor.registrations.approve', $registration) }}">
                                                @csrf
                                                <button class="rounded-lg p-1.5 text-emerald-500 transition hover:bg-emerald-50 hover:text-emerald-700"
                                                    title="Approve {{ $registration->offering->course->code }}">
                                                    <x-icon name="check" class="size-4" />
                                                </button>
                                            </form>
                                        </div>
                                    @else
                                        <span class="block text-center text-slate-300">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-3 py-6 text-center text-slate-400">
                                    No pre-registration requests for {{ $activeSession }} · Semester {{ $activeSemester }}.
                                </td>
                            </tr>
                        @endforelse
                        <tr class="bg-slate-50 font-semibold">
                            <td colspan="4" class="px-3 py-2 text-right text-slate-500">Total Credits</td>
                            <td class="px-3 py-2 text-center text-slate-800">{{ $termCredits }}</td>
                            <td colspan="2" class="px-3 py-2"></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="mt-2 text-xs text-slate-400">
                Maximum load per term: <span class="font-semibold text-slate-500">{{ \App\Services\CurriculumService::MAX_CREDITS_PER_TERM }} credits</span> ·
                Committed load: <span class="font-semibold text-slate-500">{{ $termCredits }} credits</span>
            </p>

            @if ($submitted)
                <x-registration-decision :student="$student" :courses="$row['registration_totals']['courses']" :credits="$termCredits" />
            @elseif ($submission?->note)
                <p class="mt-3 rounded-2xl bg-slate-50 px-3.5 py-3 text-xs text-slate-500">
                    <span class="font-semibold">{{ in_array($submission->status, ['returned', 'rejected'], true) ? 'Reason for rejection:' : 'Your note:' }}</span> {{ $submission->note }}
                </p>
            @endif

            @if ($row['other_registrations']->isNotEmpty())
                <p class="mt-3 text-xs text-slate-400">
                    Also recorded in other terms:
                    <span class="font-medium text-slate-500">
                        {{ $row['other_registrations']->map(fn ($r) => $r->offering->course->code.' · '.$r->session.' Sem '.$r->semester.' ('.ucfirst($r->status).')')->implode(', ') }}
                    </span>
                </p>
            @endif
        </div>

        <div class="tab-panel panel-plan">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-xs font-bold uppercase tracking-widest text-slate-400">Study Plan</h3>
                @if (\count($row['warnings']) > 0)
                    <span class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-[10px] font-bold text-amber-700">
                        <x-icon name="warning" class="size-3" />
                        {{ \count($row['warnings']) }} prerequisite violation(s)
                    </span>
                @endif
            </div>

            <div class="mt-3 grid grid-cols-3 gap-2 text-center">
                <div class="rounded-2xl bg-slate-50 px-2 py-3">
                    <p class="text-lg font-bold text-slate-800">{{ $row['credits']['required'] }}</p>
                    <p class="text-[10px] font-semibold uppercase text-slate-400">Required</p>
                </div>
                <div class="rounded-2xl bg-emerald-50 px-2 py-3">
                    <p class="text-lg font-bold text-emerald-600">{{ $row['credits']['earned'] }}</p>
                    <p class="text-[10px] font-semibold uppercase text-slate-400">Earned</p>
                </div>
                <div class="rounded-2xl bg-amber-50 px-2 py-3">
                    <p class="text-lg font-bold text-amber-600">{{ $row['credits']['remaining'] }}</p>
                    <p class="text-[10px] font-semibold uppercase text-slate-400">Remaining</p>
                </div>
            </div>

            @if ($student->plan_status === 'submitted')
                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-3.5">
                    <p class="min-w-[12rem] flex-1 text-xs font-bold text-amber-800">
                        This study plan is awaiting your approval.
                    </p>
                    <form method="POST" action="{{ route('advisor.plans.approve', $student) }}">
                        @csrf
                        <button class="btn-success btn-sm"><x-icon name="check" class="size-3.5" /> Approve</button>
                    </form>
                    <form method="POST" action="{{ route('advisor.plans.reject', $student) }}">
                        @csrf
                        <button class="btn-danger btn-sm"><x-icon name="x" class="size-3.5" /> Return study plan</button>
                    </form>
                </div>
            @elseif ($student->plan_review_note)
                <p class="mt-4 rounded-2xl bg-slate-50 px-3.5 py-3 text-xs text-slate-500">
                    <span class="font-semibold">Last note:</span> {{ $student->plan_review_note }}
                </p>
            @endif

            @if (! $row['has_plan'] && $row['curriculum'] && $row['curriculum']['courses'] > 0)
                @php($curriculum = $row['curriculum'])
                @php($curriculumHasSpecial = \in_array(3, $curriculum['grid']['semesters'], true))

                {{-- No personal plan yet: show the curriculum the student was
                     assigned, read-only, so the advisor can still review it. --}}
                <div class="mt-4 rounded-2xl border border-sky-200 bg-sky-50 px-3.5 py-3 text-xs text-sky-800">
                    <p>
                        <span class="font-bold">{{ $student->name }}</span> has not built their own study plan yet.
                        Showing the curriculum for <span class="font-semibold">{{ $curriculum['plan']->code }}</span>
                        — {{ $curriculum['courses'] }} course(s) · {{ $curriculum['credits'] }} credits.
                    </p>
                    <p class="mt-1 text-[11px] text-sky-700/80">
                        Read-only: the student chooses the terms when they build their own plan.
                    </p>
                </div>

                <div class="mt-5 space-y-5">
                    @foreach ($curriculum['grid']['years'] as $year => $terms)
                        <section class="space-y-3">
                            <div class="flex items-center gap-2.5">
                                <span class="grid size-8 place-items-center rounded-xl bg-slate-900 text-[11px] font-bold text-white">Y{{ $year }}</span>
                                <h4 class="text-sm font-bold text-slate-700">Year {{ $year }}</h4>
                            </div>

                            <div class="grid grid-cols-1 gap-4 {{ $curriculumHasSpecial ? 'lg:grid-cols-3' : 'lg:grid-cols-2' }}">
                                @foreach ($curriculum['grid']['semesters'] as $semester)
                                    @php($term = $terms[$semester])
                                    <div class="min-w-0 rounded-2xl border border-slate-100 bg-slate-50/60 p-4">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="text-xs font-bold text-slate-600">{{ $semesterLabels[$semester] }}</p>
                                            <span class="text-[11px] font-semibold text-slate-400">
                                                {{ $term['rows']->count() }} course(s) · {{ $term['credits'] }} cr
                                            </span>
                                        </div>

                                        @if ($term['rows']->isEmpty())
                                            <p class="mt-3 rounded-xl border border-dashed border-slate-200 px-3 py-4 text-center text-[11px] text-slate-400">
                                                No courses in this term
                                            </p>
                                        @else
                                            <ul class="mt-3 space-y-2">
                                                @foreach ($term['rows'] as $row)
                                                    <li class="flex flex-wrap items-start gap-2.5 rounded-xl border border-slate-200/70 bg-white p-3">
                                                        <span class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-lg bg-slate-50 text-slate-400">
                                                            <x-icon name="book" class="size-3.5" />
                                                        </span>
                                                        <div class="min-w-0 flex-1">
                                                            <p class="flex flex-wrap items-center gap-1.5 text-xs font-semibold text-slate-800">
                                                                <span class="break-words">{{ $row['code'] }} · {{ $row['name'] }}</span>
                                                                <x-badge :tone="match ($row['category']) {
                                                                    'elective' => 'brand',
                                                                    'university' => 'sky',
                                                                    default => 'slate',
                                                                }">{{ ucfirst($row['category']) }}</x-badge>
                                                            </p>
                                                            <p class="mt-0.5 text-[11px] text-slate-400">
                                                                {{ $row['credits'] }} credits
                                                                @if ($row['course']?->prerequisites)
                                                                    · Prereq: {{ $row['course']->prerequisites }}
                                                                @endif
                                                            </p>
                                                        </div>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>

                @if ($curriculum['unplaced']->isNotEmpty())
                    <div class="mt-4 rounded-2xl border border-dashed border-slate-200 p-3.5">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Courses without a term</p>
                        <ul class="mt-2 flex flex-wrap gap-1.5">
                            @foreach ($curriculum['unplaced'] as $row)
                                <li class="rounded-lg bg-slate-100 px-2 py-1 text-[11px] font-semibold text-slate-600">
                                    {{ $row['code'] }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @elseif (! $row['has_plan'] && $row['curriculum'])
                <p class="mt-4 rounded-2xl border border-dashed border-amber-200 bg-amber-50 px-4 py-6 text-center text-xs text-amber-700">
                    {{ $row['curriculum']['plan']->code }} has no courses in its curriculum yet.
                    Ask the Head of Department to add them.
                </p>
            @elseif (! $row['has_plan'])
                <p class="mt-4 rounded-2xl border border-dashed border-slate-200 px-4 py-8 text-center text-xs text-slate-400">
                    This student has not built a study plan yet.
                </p>
            @else
                @php($hasSpecial = \in_array(3, $row['semesters'], true))

                <div class="mt-5 space-y-5">
                    @foreach ($row['years'] as $year => $terms)
                        <section class="space-y-3">
                            <div class="flex items-center gap-2.5">
                                <span class="grid size-8 place-items-center rounded-xl bg-slate-900 text-[11px] font-bold text-white">Y{{ $year }}</span>
                                <h4 class="text-sm font-bold text-slate-700">Year {{ $year }}</h4>
                            </div>

                            <div class="grid grid-cols-1 gap-4 {{ $hasSpecial ? 'lg:grid-cols-3' : 'lg:grid-cols-2' }}">
                                @foreach ($row['semesters'] as $semester)
                                    @php($term = $terms[$semester])
                                    <div class="min-w-0 rounded-2xl border border-slate-100 bg-slate-50/60 p-4">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="text-xs font-bold text-slate-600">{{ $semesterLabels[$semester] }}</p>
                                            <span class="text-[11px] font-semibold text-slate-400">
                                                {{ $term['entries']->count() }} course(s) · {{ $term['credits'] }} cr
                                            </span>
                                        </div>

                                        @if ($term['entries']->isEmpty())
                                            <p class="mt-3 rounded-xl border border-dashed border-slate-200 px-3 py-4 text-center text-[11px] text-slate-400">
                                                No courses in this term
                                            </p>
                                        @else
                                            <ul class="mt-3 space-y-2">
                                                @foreach ($term['entries'] as $entry)
                                                    @php($course = $entry->course)
                                                    @php($isPlaceholder = $course === null)
                                                    {{-- A chosen "Elective Course" (CT07) replaced the
                                                         "Elective Option" slot it was picked for — keep
                                                         the slot's name visible for the advisor. --}}
                                                    @php($previousElective = (! $isPlaceholder && $entry->isElectiveCourse() && $entry->hasElectiveChoice()) ? $entry->electiveSlotCourse() : null)
                                                    @php($late = $row['warnings'][$entry->id] ?? [])
                                                    @php($dot = match ($entry->status) {
                                                        'COMPLETED' => 'bg-emerald-500',
                                                        'EXEMPTED' => 'bg-amber-500',
                                                        default => 'bg-sky-500',
                                                    })
                                                    <li data-plan-entry class="flex flex-wrap items-start gap-2.5 rounded-xl border border-slate-200/70 bg-white p-3">
                                                        <span class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-lg {{ $isPlaceholder ? 'bg-brand-100 text-brand-600' : 'bg-slate-50 text-slate-400' }}">
                                                            <x-icon :name="$isPlaceholder ? 'sparkles' : 'book'" class="size-3.5" />
                                                        </span>

                                                        <div class="min-w-0 flex-1">
                                                            <p class="flex flex-wrap items-center gap-1.5 text-xs font-semibold text-slate-800">
                                                                <span class="break-words">{{ $isPlaceholder ? ($entry->placeholder_key ?: 'Elective slot') : $course->code.' · '.$course->name }}</span>
                                                                @if (! $isPlaceholder && $entry->placeholder_key)
                                                                    <x-badge tone="brand">Elective</x-badge>
                                                                @endif
                                                                @if ($previousElective)
                                                                    <x-badge tone="sky"
                                                                        title="The elective course chosen for the {{ $previousElective->name }} slot ({{ $previousElective->code }})">
                                                                        Previously: {{ $previousElective->name }}
                                                                    </x-badge>
                                                                @endif
                                                                @if ($course?->alternative_group)
                                                                    <x-badge tone="brand">{{ $course->alternative_group }}</x-badge>
                                                                @endif
                                                                @if (! empty($late))
                                                                    <span class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-700">
                                                                        <x-icon name="warning" class="size-3" />
                                                                        Prereq misplaced: {{ collect($late)->pluck('code')->implode(', ') }}
                                                                    </span>
                                                                @endif
                                                            </p>
                                                            <p class="mt-0.5 text-[11px] text-slate-400">
                                                                @if ($isPlaceholder)
                                                                    Elective placeholder — replace with a real course
                                                                @else
                                                                    {{ $course->credits }} credits
                                                                    @if ($course->courseType)
                                                                        · {{ $course->courseType->name }}
                                                                    @endif
                                                                    @if ($course->prerequisites)
                                                                        · Prereq: {{ $course->prerequisites }}
                                                                    @endif
                                                                @endif
                                                            </p>
                                                        </div>

                                                        <span class="inline-flex shrink-0 items-center gap-1 text-[10px] font-bold uppercase tracking-wide text-slate-400">
                                                            <span class="size-1.5 rounded-full {{ $dot }}"></span>
                                                            {{ $entry->status }}
                                                        </span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
@endif
