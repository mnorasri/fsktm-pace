@extends(request()->boolean('embedded') ? 'layouts.embedded' : 'layouts.app')
@section('title', 'Edit Student Registration')
@section('content')
    @php
        $restoreChanges = old('snapshot') === $snapshot;
        $registeredCredits = (int) $registrations->whereIn('status', ['pending', 'approved'])->sum('credits');
        $currentSubmissionStatus = $submission?->status === 'returned' ? 'rejected' : ($submission?->status ?? 'draft');
        $statusLabels = ['draft' => 'Not submitted', 'submitted' => 'Submitted', 'approved' => 'Approved', 'rejected' => 'Rejected'];
        $statusTones = ['draft' => 'slate', 'submitted' => 'sky', 'approved' => 'emerald', 'rejected' => 'rose'];
    @endphp
    <x-page-header title="Student Registration"
        subtitle="{{ $student->student_id }} · {{ $student->name }} · {{ $activeSession }} · Semester {{ $activeSemester }}">
        <x-slot:actions>
            @if ($registrations->isNotEmpty() || $submission)
                <button type="button" data-modal-open="reset-registration-{{ $student->id }}" class="btn-danger">
                    <x-icon name="arrow-path" class="size-4" /> Reset Registration
                </button>
            @endif
            @unless (request()->boolean('embedded'))
                <a href="{{ route('admin.students.index', ['search' => $student->student_id]) }}" class="btn-ghost">Back to students</a>
            @endunless
        </x-slot:actions>
    </x-page-header>

    <div class="mb-5 flex flex-wrap gap-2">
        <x-badge tone="brand">{{ $student->plan?->code ?? 'No study plan' }}</x-badge>
        <x-badge tone="slate">PAK: {{ $student->advisor?->name ?? 'Not assigned' }}</x-badge>
    </div>

    <x-card title="Credit summary" class="mb-5">
        <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Current registration credit summary">
            <div class="rounded-xl border border-sky-200 bg-sky-50 p-4">
                <dt class="text-xs font-semibold text-sky-700">Total registered credits</dt>
                <dd class="mt-2 text-3xl font-bold tabular-nums text-sky-900" data-credit-total="registered">{{ $registeredCredits }}</dd>
                <p class="mt-1 text-xs text-sky-700">Approved + Pending</p>
            </div>
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                <dt class="text-xs font-semibold text-emerald-700">Approved credits</dt>
                <dd class="mt-2 text-3xl font-bold tabular-nums text-emerald-900" data-credit-total="approved">{{ $registrations->where('status', 'approved')->sum('credits') }}</dd>
            </div>
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
                <dt class="text-xs font-semibold text-amber-700">Pending credits</dt>
                <dd class="mt-2 text-3xl font-bold tabular-nums text-amber-900" data-credit-total="pending">{{ $registrations->where('status', 'pending')->sum('credits') }}</dd>
            </div>
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                <dt class="text-xs font-semibold text-slate-600">Total committed credits</dt>
                <dd class="mt-2 text-3xl font-bold tabular-nums text-slate-900" data-credit-total="committed">{{ $committedCredits }}</dd>
                <p class="mt-1 text-xs text-slate-500">Includes {{ max(0, $committedCredits - $registeredCredits) }} credits from outstanding course requests</p>
            </div>
        </dl>
        <div class="mt-4 flex flex-wrap items-center gap-2 text-sm">
            <x-badge tone="brand">Credit limit: {{ $creditLimit }}</x-badge>
            @if ($committedCredits > $creditLimit)
                <x-badge tone="rose">{{ $committedCredits - $creditLimit }} credits over the limit</x-badge>
            @else
                <x-badge tone="slate">{{ $creditLimit - $committedCredits }} credits remaining</x-badge>
            @endif
            <span class="text-xs text-slate-500">Saved values for the active term. Totals refresh after saving changes.</span>
        </div>
    </x-card>

    <form method="POST" action="{{ route('admin.students.registration.update', ['student' => $student, ...(request()->boolean('embedded') ? ['embedded' => 1] : [])]) }}" class="space-y-5"
        data-confirm="Save these administrative registration changes? Changing the overall registration status also changes all remaining course statuses.">
        @csrf
        @method('PUT')
        <input type="hidden" name="session" value="{{ $activeSession }}">
        <input type="hidden" name="semester" value="{{ $activeSemester }}">
        <input type="hidden" name="snapshot" value="{{ $snapshot }}">
        <x-card title="Registration Status" subtitle="System administrators can change the student's overall registration status for the active term.">
            <div class="mb-4 flex flex-wrap items-center gap-2">
                <span class="text-sm text-slate-500">Current registration status:</span>
                <x-badge :tone="$statusTones[$currentSubmissionStatus] ?? 'slate'" dot>{{ $statusLabels[$currentSubmissionStatus] ?? ucfirst($currentSubmissionStatus) }}</x-badge>
            </div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <label class="block" for="registration-status">
                    <span class="label">Change registration status</span>
                    <select id="registration-status" name="submission_status" class="select" required aria-describedby="registration-status-help">
                        @foreach ($statusLabels as $value => $label)
                            <option value="{{ $value }}" @selected(($restoreChanges ? old('submission_status', $currentSubmissionStatus) : $currentSubmissionStatus) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <span id="registration-status-help" class="mt-1 block text-xs text-slate-500">Changing this status also updates all remaining courses, including a course added in this edit.</span>
                </label>
                <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                    Approved sets every course to Approved. Rejected sets every course to Rejected.
                    Submitted and Not submitted set every course to Pending and clear previous course approvals.
                    Courses marked Remove are deleted. If the overall status is unchanged, the individual course selections below are used.
                </div>
                <label class="block md:col-span-2">
                    <span class="label">Reason for changes (required)</span>
                    <textarea name="reason" rows="3" maxlength="2000" required class="input">{{ old('reason') }}</textarea>
                    <span class="mt-1 block text-xs text-slate-500">Status changes and previous values are recorded in the system audit log.</span>
                </label>
            </div>
            <div class="mt-4 flex justify-end">
                <button class="btn-primary">Save registration changes</button>
            </div>
        </x-card>
        <x-card title="Current-term courses" subtitle="Changes apply only to this student's active-term registration. Study plans and course requests are not changed.">
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead><tr><th>Course</th><th>Credits</th><th>Current status</th><th>Action / new status</th></tr></thead>
                    <tbody>
                        @forelse ($registrations as $index => $registration)
                            <tr>
                                <td>
                                    <p class="font-semibold">{{ $registration->offering->course->code }} · {{ $registration->offering->course->name }}</p>
                                    @if ($registration->note)<p class="text-xs text-slate-500">{{ $registration->note }}</p>@endif
                                </td>
                                <td>{{ $registration->credits }}</td>
                                <td><x-badge :tone="['approved' => 'emerald', 'rejected' => 'rose'][$registration->status] ?? 'amber'">{{ ucfirst($registration->status) }}</x-badge></td>
                                <td>
                                    <input type="hidden" name="registrations[{{ $index }}][id]" value="{{ $registration->id }}">
                                    <select name="registrations[{{ $index }}][status]" class="select" aria-label="Action for {{ $registration->offering->course->code }}">
                                        @foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'remove' => 'Remove course'] as $value => $label)
                                            <option value="{{ $value }}" @selected(($restoreChanges ? old("registrations.$index.status", $registration->status) : $registration->status) === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-slate-500">No registrations in the active term.</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="bg-slate-50 font-semibold">
                            <td>Total registered credits</td>
                            <td class="tabular-nums">{{ $registeredCredits }}</td>
                            <td colspan="2" class="text-xs text-slate-500">Approved + Pending only; rejected courses are excluded.</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </x-card>
        <x-card title="Administrative changes">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <label class="block">
                    <span class="label">Add an offered course (optional)</span>
                    <select name="offering_id" class="select">
                        <option value="">Do not add a course</option>
                        @foreach ($offerings as $offering)
                            <option value="{{ $offering->id }}" @selected($restoreChanges && (string) old('offering_id') === (string) $offering->id)>
                                {{ $offering->course->code }} · {{ $offering->course->name }} · {{ $offering->course->credits }} credits
                            </option>
                        @endforeach
                    </select>
                    <span class="mt-1 block text-xs text-slate-500">Only active-term offered courses in the student's assigned study plan, including its elective pool, are listed. New courses follow a changed overall registration status; otherwise they start as Pending.</span>
                    @unless ($student->plan)
                        <span class="mt-1 block text-xs text-amber-700">Assign a study plan before adding courses.</span>
                    @endunless
                </label>
                <div class="text-xs text-slate-500">
                    <p>System Admin corrections may exceed the term credit limit without an Extra Credit request. Review the credit summary before saving; a reason is required and changes are audited.</p>
                    <span class="mt-1 block text-xs text-slate-500">Removing a course does not cancel its course request. An approved request may register the course again when synchronized.</span>
                </div>
            </div>
            <div class="mt-5 flex justify-end gap-2">
                <a href="{{ route('admin.students.index', ['search' => $student->student_id]) }}" class="btn-ghost">Cancel</a>
                <button class="btn-primary">Save registration changes</button>
            </div>
        </x-card>
    </form>
    @include('admin.partials.student-course-requests')
    @if ($registrations->isNotEmpty() || $submission)
        @include('admin.partials.registration-reset-modal', [
            'resetReturnTo' => 'registration',
            'resetFilters' => [],
        ])
    @endif
@endsection
