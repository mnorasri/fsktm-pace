@extends('layouts.app')

@section('title', 'Manage Students')

@section('content')
    <x-page-header title="Manage Students" subtitle="Student directory with programme, plan and PAK advisor mapping">
        <x-slot:actions>
            <a href="{{ route($studentRoutePrefix.'by-advisor') }}" class="btn-ghost">
                <x-icon name="users" class="size-4" /> By PAK Advisor
            </a>
            <button type="button" data-modal-open="import-students" class="btn-ghost">
                <x-icon name="upload" class="size-4" /> Import CSV
            </button>
            <button type="button" data-modal-open="add-student" class="btn-primary">
                <x-icon name="plus" class="size-4" /> New student
            </button>
        </x-slot:actions>
    </x-page-header>

    @include('partials.import-report')

    <form method="GET" class="card card-pad mb-5 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div class="relative lg:col-span-2">
            <x-icon name="search" class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" />
            <input type="search" name="search" value="{{ request('search') }}" placeholder="Search name, email or matric no…" class="input pl-9">
        </div>
        <select name="program_id" data-auto-submit class="select">
            <option value="">All programmes</option>
            @foreach ($programs as $program)
                <option value="{{ $program->id }}" @selected(request('program_id') == $program->id)>{{ $program->code }}</option>
            @endforeach
        </select>
        <select name="advisor_id" data-auto-submit class="select" aria-label="Filter by advisor">
            <option value="">All advisors</option>
            @foreach ($advisors as $advisor)
                <option value="{{ $advisor->staff_id }}" @selected(request('advisor_id') === $advisor->staff_id)>{{ $advisor->name }} ({{ $advisor->staff_id }})</option>
            @endforeach
        </select>
        <div class="flex gap-2">
            <button class="btn-primary flex-1">Filter</button>
            <a href="{{ route($studentRoutePrefix.'index') }}" class="btn-ghost">Reset</a>
        </div>
    </form>

    <x-card pad>
        @if (auth()->user()->isAdmin())
            <p class="mb-4 text-xs text-slate-500">Registration status and credits: {{ $activeSession }} · Semester {{ $activeSemester }}. Registered credits include Pending + Approved courses only.</p>
        @endif
        <div class="-mx-6 overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Matric No.</th>
                        <th>Student</th>
                        <th>Programme / Plan</th>
                        <th>PAK Advisor</th>
                        <th>Plan Status</th>
                        @if (auth()->user()->isAdmin())
                            <th>Registration Status</th>
                            <th class="text-right">Registered Credits</th>
                        @endif
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($students as $student)
                        <tr>
                            <td class="font-mono text-xs font-semibold text-slate-600">{{ $student->student_id ?? '—' }}</td>
                            <td>
                                <p class="font-semibold text-slate-800">{{ $student->name }}</p>
                                <p class="text-xs text-slate-400">{{ $student->email }}</p>
                            </td>
                            <td class="text-xs text-slate-500">
                                {{ $student->program?->code ?? '—' }}
                                <span class="text-slate-300">/</span>
                                {{ $student->plan?->code ?? '—' }}
                            </td>
                            <td class="text-xs text-slate-500">
                                <p class="text-slate-600">{{ $student->advisor?->name ?? '—' }}</p>
                                @if ($student->advisor_id)
                                    <p class="font-mono text-[11px] text-slate-400">{{ $student->advisor_id }}</p>
                                @endif
                            </td>
                            <td>
                                @php
                                    $tone = ['approved' => 'emerald', 'submitted' => 'amber', 'rejected' => 'rose', 'draft' => 'slate'][$student->plan_status] ?? 'slate';
                                @endphp
                                <x-badge :tone="$tone">{{ ucfirst($student->plan_status) }}</x-badge>
                            </td>
                            @if (auth()->user()->isAdmin())
                                @php
                                    $registrationStatus = $student->registrationSubmissions->first()?->status ?? 'draft';
                                    $registrationLabel = ['draft' => 'Not submitted', 'submitted' => 'Submitted', 'approved' => 'Approved', 'rejected' => 'Rejected', 'returned' => 'Returned'][$registrationStatus] ?? ucfirst($registrationStatus);
                                    $registrationTone = ['submitted' => 'sky', 'approved' => 'emerald', 'rejected' => 'rose', 'returned' => 'amber'][$registrationStatus] ?? 'slate';
                                @endphp
                                <td><x-badge :tone="$registrationTone">{{ $registrationLabel }}</x-badge></td>
                                <td class="text-right font-semibold tabular-nums text-slate-700">{{ (int) $student->registered_credits }}</td>
                            @endif
                            <td>
                                <div class="flex flex-wrap items-center justify-end gap-1.5">
                                    <button type="button" class="btn-ghost btn-sm"
                                        data-edit="edit-student"
                                        data-action="{{ route($studentRoutePrefix.'update', $student) }}"
                                        data-title="Edit {{ $student->name }}"
                                        data-field-name="{{ $student->name }}"
                                        data-field-email="{{ $student->email }}"
                                        data-field-student_id="{{ $student->student_id }}"
                                        data-field-program_id="{{ $student->program_id }}"
                                        data-field-plan_id="{{ $student->plan_id }}"
                                        data-field-advisor_id="{{ $student->advisor_id }}"
                                        data-field-phone="{{ $student->phone }}"
                                        data-field-status="{{ $student->status }}"
                                        data-delete-action="{{ route($studentRoutePrefix.'destroy', $student) }}">
                                        <x-icon name="cog" class="size-3.5" /> Edit
                                    </button>
                                    @unless (auth()->user()->isAdmin())
                                        <form method="POST" action="{{ route($studentRoutePrefix.'reset-password', $student) }}" data-confirm="Reset password for {{ $student->name }}?">
                                            @csrf
                                            <button class="btn-subtle btn-sm"><x-icon name="lock" class="size-3.5" /> Reset password</button>
                                        </form>
                                    @endunless
                                    @if (auth()->user()->isAdmin())
                                        <a href="{{ route('admin.students.registration.edit', $student) }}" class="btn-subtle btn-sm"
                                            data-modal-open="student-registration-modal"
                                            data-modal-url="{{ route('admin.students.registration.edit', ['student' => $student, 'embedded' => 1]) }}">
                                            <x-icon name="clipboard" class="size-3.5" /> View / Edit Registration
                                        </a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ auth()->user()->isAdmin() ? 8 : 6 }}" class="py-8 text-center text-sm text-slate-400">No students found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $students->links() }}</div>
    </x-card>

    @php
        $studentForm = function (bool $showStatus = false) use ($programs, $plans, $advisors) {
            return view('admin.partials.student-fields', [
                'programs' => $programs,
                'plans' => $plans,
                'advisors' => $advisors,
                'showStatus' => $showStatus,
            ])->render();
        };
    @endphp

    @if (auth()->user()->isAdmin())
        @include('admin.partials.student-registration-modal')
    @endif

    {{-- Add --}}
    <x-modal id="add-student" title="New student" size="lg">
        <form method="POST" action="{{ route($studentRoutePrefix.'store') }}">
            @csrf
            {!! $studentForm() !!}
            <div class="mt-5 flex items-center justify-end gap-2">
                <button type="button" data-modal-close class="btn-ghost">Cancel</button>
                <button type="submit" class="btn-primary"><x-icon name="plus" class="size-4" /> Create student</button>
            </div>
        </form>
    </x-modal>

    {{-- Edit --}}
    <x-modal id="edit-student" title="Edit student" size="lg">
        <form method="POST" action="">
            @csrf
            @method('PUT')
            {!! $studentForm(true) !!}
            <div class="mt-5 flex items-center justify-end gap-2">
                <button type="submit" form="delete-student-form" disabled class="btn-danger mr-auto"><x-icon name="x" class="size-4" /> Delete student</button>
                <button type="button" data-modal-close class="btn-ghost">Cancel</button>
                <button type="submit" class="btn-primary"><x-icon name="check" class="size-4" /> Save changes</button>
            </div>
        </form>
        <form method="POST" id="delete-student-form" data-edit-delete action="" data-confirm="Delete this student? This cannot be undone.">
            @csrf
            @method('DELETE')
        </form>
    </x-modal>

    {{-- Import --}}
    <x-modal id="import-students" title="Bulk import students"
        subtitle="CSV columns: matric_num, student_name, student_email, program_code, plan_code, advisor_id, password — only matric_num is required">
        <form method="POST" action="{{ route($studentRoutePrefix.'import') }}" enctype="multipart/form-data" class="space-y-4">
            @csrf
            <input type="file" name="file" accept=".csv,text/csv" class="input" required>
            <div class="rounded-2xl bg-slate-50 p-3.5 text-xs text-slate-500">
                <p class="font-mono">matric_num,student_name,student_email,program_code,plan_code,advisor_id,password</p>
                <p class="mt-2 font-mono">A210001,Aina Rahman,aina@student.fsktm.test,BIP,BIP20232024-LOCAL,norasri,secret123</p>
                <p class="mt-1 font-mono">A210002,Aina Rahman,aina2@student.fsktm.test,BIP,,norasri,</p>
                <p class="mt-2"><span class="font-semibold">matric_num</span> is the student's primary key. <span class="font-semibold">program_code</span> and <span class="font-semibold">plan_code</span> are matched by code, and <span class="font-semibold">advisor_id</span> is the PAK advisor's <span class="font-semibold">staff ID</span> (foreign key).</p>
                <p class="mt-1"><span class="font-semibold">plan_code is optional</span> — leave the column out (or blank) and the student keeps no plan, which can then be set from <span class="font-semibold">By PAK Advisor</span>. A plan that is given must belong to the row's programme.</p>
                <p class="mt-1">Columns may be left out entirely; omitting programme, plan or advisor leaves an existing student's current placement untouched. Rows are matched on <span class="font-semibold">matric_num</span> (or email). A blank password defaults to <span class="font-semibold">R@hsi4</span>.</p>
                <p class="mt-1">A row that fails (missing matric, unknown programme/plan/advisor, mismatched plan, clashing email) is skipped; the rest of the file still imports and the summary lists every skipped row.</p>
            </div>
            <div class="flex items-center justify-end gap-2">
                <button type="button" data-modal-close class="btn-ghost">Cancel</button>
                <button type="submit" class="btn-primary"><x-icon name="upload" class="size-4" /> Import</button>
            </div>
        </form>
    </x-modal>
@endsection
