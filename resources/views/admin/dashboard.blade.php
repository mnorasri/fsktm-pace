@extends('layouts.app')

@section('title', 'Admin Dashboard')

@section('content')
    <x-page-header title="Administration Overview"
        subtitle="{{ \App\Models\Setting::get('active_session', '2025/2026') }} · Semester {{ \App\Models\Setting::get('active_semester', '1') }}">
        <x-slot:actions>
            <a href="{{ route('admin.configs.index') }}" class="btn-ghost"><x-icon name="cog" class="size-4" /> Configs</a>
            <a href="{{ route('curriculum.courses.index') }}" class="btn-primary"><x-icon name="book" class="size-4" /> Courses</a>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat-card label="Students" :value="$stats['students']" icon="users" tone="brand" />
        <x-stat-card label="Lecturers" :value="$stats['lecturers']" icon="briefcase" tone="emerald" />
        <x-stat-card label="Heads of Dept." :value="$stats['hods']" icon="identification" tone="amber" />
        <x-stat-card label="Courses" :value="$stats['courses']" icon="book" tone="sky" />
    </div>

    <div class="mt-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat-card label="Departments" :value="$stats['departments']" icon="building" tone="slate" />
        <x-stat-card label="Programmes" :value="$stats['programs']" icon="academic-cap" tone="brand" />
        <x-stat-card label="Course Plans" :value="$stats['plans']" icon="layers" tone="sky" />
        <x-stat-card label="Offerings (active)" :value="$stats['offerings']" icon="clipboard" tone="emerald" />
    </div>

    <x-card pad class="mt-6" title="Reset student registration"
        subtitle="Search by matric number to clear a student's registrations for the current term only.">
        <form method="GET" action="{{ route('admin.dashboard') }}" class="flex flex-wrap items-end gap-3">
            <label class="block min-w-0 flex-1">
                <span class="label">Matric number</span>
                <input type="search" name="reset_matric" value="{{ request('reset_matric') }}" required maxlength="255"
                    class="input" placeholder="e.g. AI280028">
            </label>
            <button class="btn-primary"><x-icon name="search" class="size-4" /> Find student</button>
            @if (request()->filled('reset_matric'))
                <a href="{{ route('admin.dashboard') }}" class="btn-ghost">Clear search</a>
            @endif
        </form>

        @if (request()->filled('reset_matric') && ! $registrationStudent)
            <p class="mt-4 text-sm text-slate-500">No student found with that matric number.</p>
        @elseif ($registrationStudent)
            <div class="mt-4 space-y-4 rounded-2xl border border-slate-200 p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="break-words font-semibold text-slate-900">{{ $registrationStudent->name }}</p>
                        <p class="break-words text-sm text-slate-500">{{ $registrationStudent->student_id }} · {{ $registrationStudent->email }}</p>
                        <p class="mt-1 text-xs text-slate-400">{{ $registrationStudent->program?->code ?? 'No programme' }} · {{ $registrationStudent->plan?->code ?? 'No study plan' }}</p>
                    </div>
                    <x-badge tone="brand">{{ $activeSession }} · Semester {{ $activeSemester }}</x-badge>
                </div>
                <p class="text-sm text-slate-600">
                    {{ $registrationStudent->preRegistrations->count() }} course registration(s),
                    {{ $registrationStudent->preRegistrations->where('status', 'approved')->count() }} approved ·
                    Submission: {{ ucfirst($registrationStudent->registrationSubmissions->first()?->status ?? 'Not submitted') }}
                </p>
                @if ($registrationStudent->preRegistrations->isNotEmpty())
                    <ul class="space-y-1 text-xs text-slate-500">
                        @foreach ($registrationStudent->preRegistrations as $registration)
                            <li>{{ $registration->offering?->course?->code ?? 'Course unavailable' }} — {{ $registration->offering?->course?->name }} ({{ ucfirst($registration->status) }})</li>
                        @endforeach
                    </ul>
                @endif
                @if ($registrationStudent->preRegistrations->isNotEmpty() || $registrationStudent->registrationSubmissions->isNotEmpty())
                    <form method="POST" action="{{ route('admin.students.reset-registration', $registrationStudent) }}"
                        class="space-y-3 rounded-xl border border-rose-200 bg-rose-50 p-3"
                        data-confirm="Clear this student's current-term registration, including approved courses? This cannot be undone.">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="session" value="{{ $activeSession }}">
                        <input type="hidden" name="semester" value="{{ $activeSemester }}">
                        <p class="text-xs text-rose-800">This removes all course registrations and the submission for this term, including approved courses. The study plan, course requests and other terms are not changed. This cannot be undone.</p>
                        <label class="flex items-start gap-2 text-xs font-medium text-rose-900">
                            <input type="checkbox" name="confirm_reset" value="1" required class="checkbox mt-0.5">
                            I confirm that this student's current-term registration should be cleared.
                        </label>
                        <button class="btn-danger btn-sm"><x-icon name="arrow-path" class="size-4" /> Reset current-term registration</button>
                    </form>
                @else
                    <p class="text-sm text-slate-500">No registration to reset for this term.</p>
                @endif
            </div>
        @endif
    </x-card>

    <div class="mt-6 grid grid-cols-1 gap-6 xl:grid-cols-3">
        <x-card class="xl:col-span-2" pad title="Distribution by Department" subtitle="Courses, students and lecturers per department">
            <div class="-mx-6 overflow-x-auto">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Department</th>
                            <th class="text-center">Courses</th>
                            <th class="text-center">Students</th>
                            <th class="text-center">Lecturers</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($byDepartment as $department)
                            <tr>
                                <td>
                                    <p class="font-semibold text-slate-800">{{ $department->code }}</p>
                                    <p class="text-xs text-slate-400">{{ $department->name }}</p>
                                </td>
                                <td class="text-center font-semibold">{{ $department->courses_count }}</td>
                                <td class="text-center font-semibold">{{ $department->students_count }}</td>
                                <td class="text-center font-semibold">{{ $department->lecturers_count }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>

        <x-card pad title="Quick Actions">
            <div class="space-y-2.5">
                @foreach ([
                    ['admin.configs.index', 'cog', 'Manage Configs', 'Departments, programmes, plans'],
                    ['curriculum.courses.index', 'book', 'Manage Courses', 'Curriculum course directory'],
                    ['admin.lecturers.index', 'briefcase', 'Manage Lecturers', 'Accounts and PAK mapping'],
                    ['admin.students.index', 'users', 'Manage Students', 'Directory and CSV import'],
                    ['admin.hod.index', 'identification', 'Manage HoD', 'Assign department heads'],
                    ['admin.head-of-program.index', 'academic-cap', 'Manage Head of Program', 'Assign a head per programme'],
                ] as [$route, $icon, $label, $desc])
                    <a href="{{ route($route) }}" class="flex items-center gap-3 rounded-2xl border border-slate-200 bg-white p-3.5 transition hover:border-brand-300 hover:bg-brand-50/50">
                        <span class="grid size-9 place-items-center rounded-xl bg-brand-50 text-brand-600">
                            <x-icon :name="$icon" class="size-4" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm font-semibold text-slate-800">{{ $label }}</span>
                            <span class="block truncate text-xs text-slate-400">{{ $desc }}</span>
                        </span>
                        <x-icon name="chevron-down" class="size-4 -rotate-90 text-slate-300" />
                    </a>
                @endforeach
            </div>
        </x-card>
    </div>
@endsection
