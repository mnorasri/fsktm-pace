@extends('layouts.app')

@section('title', $mode === 'hod' ? 'Course Request Approvals' : 'Course Requests')

@section('content')
    <x-page-header :title="$mode === 'hod' ? 'Course Request Approvals' : 'Course Requests'"
        subtitle="Student request → academic advisor review → Head of Department approval">
        <x-slot:actions>
            <x-badge tone="brand" dot>{{ $activeSession }} · Semester {{ $activeSemester }}</x-badge>
            @if ($mode === 'student')
                <a href="{{ route('student.pre-registration') }}" class="btn-ghost">Pre-Registration</a>
            @elseif ($mode === 'hod')
                <a href="{{ route('advisor.offering.manage') }}" class="btn-ghost">Manage Offering</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($mode === 'hod')
        @php
            $requestPercentage = fn ($count, $total) => number_format($total > 0 ? $count / $total * 100 : 0, 1);
        @endphp
        <section class="mb-6 space-y-4" aria-labelledby="department-request-heading">
            <div>
                <h2 id="department-request-heading" class="text-lg font-bold text-slate-900">Request status by department</h2>
                <p class="text-sm text-slate-500">All departments · {{ $activeSession }} · Semester {{ $activeSemester }}. Advisor-forwarded requests only, grouped by the student's department. Dashboard totals are independent of the list filter.</p>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <x-stat-card label="Total requests" :value="$requestTotals['total']" icon="clipboard" tone="brand" />
                <x-stat-card label="Pending review" :value="$requestTotals['pending']" icon="calendar" tone="amber" />
                <x-stat-card label="Approved" :value="$requestTotals['approved']" icon="check" tone="emerald" />
                <x-stat-card label="Rejected" :value="$requestTotals['rejected']" icon="x" tone="rose" />
            </div>
            <x-card title="Department summary">
                <div class="overflow-x-auto">
                    <table class="data-table">
                        <thead><tr><th>Department</th><th>Total requests</th><th>Pending review</th><th>Approved</th><th>Rejected</th></tr></thead>
                        <tbody>
                            @forelse ($departmentStats as $department)
                                <tr>
                                    <td class="font-semibold">{{ $department['label'] }}</td>
                                    <td class="font-bold tabular-nums">{{ $department['total'] }}</td>
                                    @foreach (['pending' => 'text-amber-700', 'approved' => 'text-emerald-700', 'rejected' => 'text-rose-700'] as $key => $tone)
                                        <td class="tabular-nums">
                                            <span class="font-bold {{ $tone }}">{{ $requestPercentage($department[$key], $department['total']) }}%</span>
                                            <span class="text-xs text-slate-500">({{ $department[$key] }})</span>
                                        </td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-slate-500">No departments or forwarded requests yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-card>
        </section>
        <form method="GET" action="{{ route('advisor.course-requests.hod.index') }}" class="card card-pad mb-5 flex flex-wrap items-end gap-3">
            <label class="block min-w-0 flex-1">
                <span class="label">Department</span>
                <select name="department_id" data-auto-submit class="select">
                    <option value="">All departments</option>
                    @foreach ($departments as $department)
                        <option value="{{ $department->id }}" @selected((string) request('department_id') === (string) $department->id)>{{ $department->code }} — {{ $department->name }}</option>
                    @endforeach
                    <option value="unassigned" @selected(request('department_id') === 'unassigned')>Unassigned department</option>
                </select>
            </label>
            <label class="block min-w-0 flex-1">
                <span class="label">Request status</span>
                <select name="status" data-auto-submit class="select">
                    <option value="">All statuses</option>
                    @foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $value => $label)
                        <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <noscript><button class="btn-primary">Filter requests</button></noscript>
            <a href="{{ route('advisor.course-requests.hod.index') }}" class="btn-ghost">Reset filter</a>
        </form>
    @endif

    <div class="mb-5 rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-800">
        Only advisor-forwarded requests reach the Head of Department. Final approval makes the course offered
        and automatically registers the requesting student with approved status for that term.
        The registration appears in Manage Offering, the student's registration list and registration slip.
        Prerequisites are highlighted for review, but do not block registration.
        Requests exceeding the standard 20-credit limit are marked Extra Credit.
        Final HoD approval also approves the additional credits needed for that course.
    </div>

    @if ($requestsClosed)
        <p class="mb-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
            The registration deadline has passed. New requests and final approvals are closed for this term.
        </p>
    @endif

    @if ($mode === 'student')
        <section class="mb-5 flex items-start gap-3 rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
            aria-labelledby="course-request-alert-title">
            <x-icon name="warning" class="mt-0.5 size-5 shrink-0 text-amber-600" />
            <div class="min-w-0 space-y-2">
                <h2 id="course-request-alert-title" class="font-bold">Important: genuine academic reasons only</h2>
                <p>Only course requests supported by a genuine academic reason will be considered.</p>
                <p>For example, you are in your <strong>final semester</strong> and need the course to complete the
                    <strong>credit requirements for graduation</strong>.</p>
                <p>Clearly explain your circumstances. Requests without a valid justification may be rejected.
                    All requests remain subject to academic advisor review and Head of Department approval.</p>
            </div>
        </section>
        <p class="mb-4 rounded-2xl bg-slate-50 p-4 text-sm text-slate-600">
            <span class="font-semibold">Committed: {{ $committedCredits }} / {{ $creditLimit }} credits</span>
            — pre-registered courses plus outstanding course requests. Rejected requests do not reserve credits.
            You may submit a course request even if you have already registered 20 credits.
            Extra credit requires final HoD approval before registration above the standard limit.
        </p>
        <x-card class="mb-6" title="Request an unoffered course" subtitle="One request per course per term. Explain why you need the course.">
            @if (! auth()->user()->advisor_id)
                <p class="text-sm text-amber-700">You need an assigned academic advisor before requesting a course.</p>
            @elseif ($courses->isEmpty())
                <p class="text-sm text-slate-500">There are no unrequested, incomplete, unoffered courses in your study plan.</p>
            @else
                <form method="POST" action="{{ route('student.course-requests.store') }}" class="space-y-4">
                    @csrf
                    <label class="block">
                        <span class="label">Course from your study plan</span>
                        <select name="course_id" class="select" required @disabled($requestsClosed)>
                            <option value="">Choose a course…</option>
                            @foreach ($courses as $course)
                                <option value="{{ $course->id }}" @selected((string) old('course_id', request('course_id')) === (string) $course->id)>
                                    {{ $course->code }} · {{ $course->name }} · {{ $course->credits }} credits
                                    {{ $committedCredits + $course->credits > $creditLimit ? ' · Extra Credit approval required' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block">
                        <span class="label">Reason for requesting this course (required)</span>
                        <textarea name="reason" class="input" rows="3" maxlength="2000" required
                            placeholder="For example: this course is needed to graduate on time." @disabled($requestsClosed)>{{ old('reason') }}</textarea>
                    </label>
                    <button class="btn-primary" @disabled($requestsClosed)>
                        <x-icon name="plus" class="size-4" /> Send to advisor
                    </button>
                </form>
            @endif
        </x-card>
    @endif

    <div class="space-y-4">
        @if ($mode === 'hod')
            <div class="card overflow-x-auto">
                <table class="data-table" aria-label="Course Request Approvals">
                    <thead>
                        <tr><th scope="col">Course Code</th><th scope="col">Course Name</th><th scope="col">Requested By</th><th scope="col">Action</th></tr>
                    </thead>
                    <tbody>
        @endif
        @forelse ($requests as $record)
            @php
                $isActiveTerm = $record->session === $activeSession && $record->semester === $activeSemester;
                $advisorAction = $mode === 'advisor' && $record->status === 'pending_advisor' && $isActiveTerm;
                $hodAction = $mode === 'hod' && $record->status === 'pending_hod' && $isActiveTerm;
                $isRegistered = \in_array($record->id, $registeredRequestIds, true);
                $tone = match ($record->status) {
                    'approved' => $isRegistered ? 'emerald' : 'amber',
                    'rejected' => 'rose',
                    'pending_hod' => 'sky',
                    default => 'amber',
                };
            @endphp
            @if ($mode === 'hod')
                <tr>
                    <td class="align-top font-mono font-semibold">{{ $record->course->code }}</td>
                    <td class="align-top font-semibold">{{ $record->course->name }}</td>
                    <td class="align-top">
                        <p class="font-semibold">{{ $record->student->name }}</p>
                        <p class="text-xs text-slate-500">{{ $record->student->student_id }} · {{ $record->student->program?->code ?? 'No programme' }} · {{ $record->student->department?->code ?? 'Unassigned department' }}</p>
                    </td>
                    <td class="align-top">
                        <button type="button" data-modal-open="review-request-{{ $record->id }}" class="btn-primary btn-sm">
                            View Request
                        </button>
                        <div class="mt-2"><x-badge :tone="$tone">{{ $record->statusLabel($isRegistered) }}</x-badge></div>
                    </td>
                </tr>
            @endif
            @push('request-details-'.$record->id)
                <x-dynamic-component :component="$mode === 'hod' ? 'modal' : 'card'"
                    id="review-request-{{ $record->id }}" :title="$mode === 'hod' ? 'Course Request #'.$record->id : null"
                    subtitle="{{ $record->course->code }} · {{ $record->student->student_id }}" size="xl">
                        @if ($mode === 'hod' && (string) old('review_request_id') === (string) $record->id)
                            <span hidden data-modal-reopen="review-request-{{ $record->id }}"></span>
                        @endif
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="break-words text-base font-bold text-slate-800">{{ $record->course->code }} · {{ $record->course->name }}</h2>
                        <p class="mt-1 text-xs text-slate-500">
                            {{ $record->session }} · Semester {{ $record->semester }} ·
                            Requested {{ $record->created_at?->format('d M Y, H:i') }}
                        </p>
                        @if ($mode !== 'student')
                            <p class="mt-2 text-sm text-slate-600">
                                {{ $record->student->name }} · {{ $record->student->student_id }}
                                @if ($record->student->program) · {{ $record->student->program->code }} @endif
                                @if ($mode === 'hod') · {{ $record->student->department?->code ?? 'Unassigned department' }} @endif
                            </p>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <x-badge :tone="$tone" dot>{{ $record->statusLabel($isRegistered) }}</x-badge>
                        @if ($record->extra_credit_status)
                            <x-badge :tone="match ($record->extra_credit_status) { 'approved' => 'emerald', 'rejected' => 'rose', default => 'amber' }">
                                Extra Credit — {{ ucfirst($record->extra_credit_status) }}
                                @if ($record->extra_credits > 0) · +{{ $record->extra_credits }} credit(s) @endif
                            </x-badge>
                        @endif
                    </div>
                </div>
                @if ($record->status === 'approved' && ! $isRegistered)
                    <p class="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-800">
                        Approval is recorded, but this course has no approved registration yet.
                        Contact the academic advisor to resolve any registration or credit-limit issues.
                    </p>
                @endif

                <x-prerequisite-indicator :prerequisites="$requestPrerequisites[$record->id]" />
                <div class="mt-4 rounded-xl bg-slate-50 p-3">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Student's reason</p>
                    <p class="mt-1 whitespace-pre-line break-words text-sm text-slate-700">{{ $record->reason }}</p>
                </div>

                <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                    <div class="rounded-xl border border-slate-100 p-3">
                        <p class="text-xs font-semibold text-slate-600">1. Academic advisor</p>
                        <p class="mt-1 text-xs text-slate-500">
                            @if ($record->advisor_reviewed_at)
                                {{ $record->advisorReviewer?->name ?? 'Advisor' }} · {{ $record->advisor_reviewed_at->format('d M Y, H:i') }}
                                · {{ $record->forwarded_at ? 'Forwarded to Head of Department' : 'Rejected' }}
                            @elseif ($record->admin_rejected_at)
                                Closed by administrator before advisor review
                            @else
                                Awaiting {{ $record->student->advisor?->name ?? 'academic advisor' }}
                            @endif
                        </p>
                        @if ($record->advisor_note)
                            <p class="mt-2 whitespace-pre-line break-words text-sm text-slate-700">{{ $record->advisor_note }}</p>
                        @endif
                    </div>
                    <div class="rounded-xl border border-slate-100 p-3">
                        <p class="text-xs font-semibold text-slate-600">2. Head of Department</p>
                        <p class="mt-1 text-xs text-slate-500">
                            @if ($record->hod_reviewed_at)
                                {{ $record->hodReviewer?->name ?? 'Head of Department' }} · {{ $record->hod_reviewed_at->format('d M Y, H:i') }}
                                · {{ $record->status === 'approved' ? 'Approved' : 'Rejected' }}
                            @elseif ($record->admin_rejected_at)
                                Closed by administrator
                            @elseif ($record->forwarded_at)
                                Awaiting final decision
                            @else
                                Advisor forwarding required first
                            @endif
                        </p>
                        @if ($record->hod_note)
                            <p class="mt-2 whitespace-pre-line break-words text-sm text-slate-700">{{ $record->hod_note }}</p>
                        @endif
                    </div>
                </div>

                @if ($record->admin_rejected_at)
                    <div class="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-3">
                        <p class="text-xs font-semibold text-rose-800">Administrator rejection</p>
                        <p class="mt-1 text-xs text-rose-700">{{ $record->adminRejector?->name ?? 'Administrator' }} · {{ $record->admin_rejected_at->format('d M Y, H:i') }}</p>
                        <p class="mt-2 whitespace-pre-line break-words text-sm text-rose-800">{{ $record->admin_rejection_note }}</p>
                    </div>
                @endif

                @if ($advisorAction || $hodAction)
                    <form method="POST" action="{{ route($advisorAction ? 'advisor.course-requests.review' : 'advisor.course-requests.hod.review', $record) }}"
                        class="mt-4 space-y-3 border-t border-slate-100 pt-4">
                        @csrf
                        <input type="hidden" name="review_request_id" value="{{ $record->id }}">
                        <label class="block">
                            <span class="label">Review reason <span class="font-normal text-slate-400">{{ $advisorAction ? '(required for forwarding or rejecting)' : '(required when rejecting)' }}</span></span>
                            <textarea name="note" rows="2" maxlength="2000" class="input" @required($advisorAction) placeholder="Explain your decision for the student and the next reviewer.">{{ (string) old('review_request_id') === (string) $record->id ? old('note') : '' }}</textarea>
                            @if ((string) old('review_request_id') === (string) $record->id)
                                @error('note')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
                                @error('course_request')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
                            @endif
                        </label>
                        <div class="flex flex-wrap gap-2">
                            @if ($advisorAction)
                                <button name="decision" value="forward" class="btn-primary">Forward to Head of Department</button>
                            @else
                                <button name="decision" value="approve" class="btn-success" @disabled($requestsClosed)>
                                    {{ $record->extra_credit_status === 'pending' ? 'Approve Extra Credit & register student' : 'Approve & register student' }}
                                </button>
                            @endif
                            <button name="decision" value="reject" class="btn-danger" data-confirm="Reject this course request?">Reject request</button>
                        </div>
                    </form>
                @endif
                </x-dynamic-component>
            @endpush
            @if ($mode === 'hod')
                @push('modals')
                    @stack('request-details-'.$record->id)
                @endpush
            @else
                @stack('request-details-'.$record->id)
            @endif
        @empty
            @if ($mode === 'hod')
                <tr><td colspan="4">
            @endif
            <x-empty-state title="No course requests" icon="clipboard"
                :message="$mode === 'hod' ? 'Requests will appear here after an academic advisor forwards them.' : 'No course requests have been submitted yet.'" />
            @if ($mode === 'hod')
                </td></tr>
            @endif
        @endforelse
        @if ($mode === 'hod')
                    </tbody>
                </table>
            </div>
        @endif
    </div>
    <div class="mt-5">{{ $requests->links() }}</div>
@endsection
