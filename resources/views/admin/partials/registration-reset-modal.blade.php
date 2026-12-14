<x-modal id="reset-registration-{{ $student->id }}" title="Reset registration"
    subtitle="{{ $student->student_id }} · {{ $student->name }}">
    <form method="POST" action="{{ route('admin.students.reset-registration', ['student' => $student, ...(request()->boolean('embedded') ? ['embedded' => 1] : [])]) }}" class="space-y-4"
        data-confirm="Reset the current-term registration for {{ $student->student_id }}? Approved courses will also be removed. This cannot be undone.">
        @csrf
        @method('DELETE')
        <input type="hidden" name="session" value="{{ $activeSession }}">
        <input type="hidden" name="semester" value="{{ $activeSemester }}">
        <input type="hidden" name="return_to" value="{{ $resetReturnTo }}">
        @foreach ($resetFilters as $filter => $value)
            <input type="hidden" name="return_filters[{{ $filter }}]" value="{{ $value }}">
        @endforeach
        <x-badge tone="brand">{{ $activeSession }} · Semester {{ $activeSemester }}</x-badge>
        <p class="text-sm text-slate-600">Reset registration for <strong>{{ $student->name }} ({{ $student->student_id }})</strong>?</p>
        <p class="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
            All current-term course registrations, including approved courses, and the submission will be removed.
            The study plan, course requests and other terms will not be changed. This cannot be undone.
        </p>
        <label class="flex items-start gap-2 text-sm text-slate-700">
            <input type="checkbox" name="confirm_reset" value="1" required class="checkbox mt-0.5">
            I confirm that this student's current-term registration should be cleared.
        </label>
        <div class="flex flex-wrap justify-end gap-2">
            <button type="button" data-modal-close class="btn-ghost">Cancel</button>
            <button type="submit" class="btn-danger">Reset Registration</button>
        </div>
    </form>
</x-modal>
