@extends('layouts.app')
@section('title', 'Edit Student Registration')
@section('content')
    @php($restoreChanges = old('snapshot') === $snapshot)
    <x-page-header title="Student Registration"
        subtitle="{{ $student->student_id }} · {{ $student->name }} · {{ $activeSession }} · Semester {{ $activeSemester }}">
        <x-slot:actions>
            <a href="{{ route('admin.students.index', ['search' => $student->student_id]) }}" class="btn-ghost">Back to students</a>
        </x-slot:actions>
    </x-page-header>

    <div class="mb-5 flex flex-wrap gap-2">
        <x-badge tone="brand">{{ $student->plan?->code ?? 'No study plan' }}</x-badge>
        <x-badge tone="slate">PAK: {{ $student->advisor?->name ?? 'Not assigned' }}</x-badge>
        <x-badge tone="sky">{{ $registrations->whereIn('status', ['pending', 'approved'])->sum('credits') }} registered credits</x-badge>
        <x-badge tone="emerald">{{ $registrations->where('status', 'approved')->sum('credits') }} approved credits</x-badge>
        <x-badge tone="slate">{{ $registrations->where('status', 'pending')->sum('credits') }} pending credits</x-badge>
        <x-badge tone="amber">{{ $committedCredits }} committed credits, including requests · limit {{ $creditLimit }}</x-badge>
    </div>

    <form method="POST" action="{{ route('admin.students.registration.update', $student) }}" class="space-y-5"
        data-confirm="Save these administrative registration changes? Course approvals and submission status may change.">
        @csrf
        @method('PUT')
        <input type="hidden" name="session" value="{{ $activeSession }}">
        <input type="hidden" name="semester" value="{{ $activeSemester }}">
        <input type="hidden" name="snapshot" value="{{ $snapshot }}">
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
                    <span class="mt-1 block text-xs text-slate-500">Admin correction: all active-term offered courses are available. New courses are Pending. Verify study-plan suitability.</span>
                </label>
                <label class="block">
                    <span class="label">Submission status</span>
                    <select name="submission_status" class="select" required>
                        @foreach (['draft' => 'Not submitted / reopen for student editing', 'submitted' => 'Submitted — awaiting PAK review', 'approved' => 'Approved — all courses must be approved', 'rejected' => 'Rejected — student must revise'] as $value => $label)
                            @php($currentSubmissionStatus = $submission?->status === 'returned' ? 'rejected' : ($submission?->status ?? 'draft'))
                            <option value="{{ $value }}" @selected(($restoreChanges ? old('submission_status', $currentSubmissionStatus) : $currentSubmissionStatus) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="mt-1 block text-xs text-slate-500">When adding a course to an approved submission, choose Submitted or Not submitted.</span>
                </label>
                <label class="block md:col-span-2">
                    <span class="label">Reason for changes (required)</span>
                    <textarea name="reason" rows="3" maxlength="2000" required class="input">{{ old('reason') }}</textarea>
                    <span class="mt-1 block text-xs text-slate-500">Changes and previous values are recorded in the system audit log. Credit limits still apply; reducing an existing overload is allowed.</span>
                    <span class="mt-1 block text-xs text-slate-500">Removing a course does not cancel its course request. An approved request may register the course again when synchronized.</span>
                </label>
            </div>
            <div class="mt-5 flex justify-end gap-2">
                <a href="{{ route('admin.students.index', ['search' => $student->student_id]) }}" class="btn-ghost">Cancel</a>
                <button class="btn-primary">Save registration changes</button>
            </div>
        </x-card>
    </form>
@endsection
