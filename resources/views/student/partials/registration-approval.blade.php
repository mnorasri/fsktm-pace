{{-- Shared by the page header and the bottom of My Registration. --}}
@if ($planApproved)
    @php($requestedCredits = (int) $registrations->whereIn('status', ['pending', 'approved'])->sum('credits'))
    @if ($submission?->status === 'submitted')
        <div class="flex flex-wrap items-start gap-3 rounded-3xl border border-amber-200 bg-amber-50 p-5">
            <span class="grid size-9 shrink-0 place-items-center rounded-2xl bg-amber-100 text-amber-600">
                <x-icon name="arrow-path" class="size-5" />
            </span>
            <div class="min-w-0 flex-1 basis-64">
                <p class="text-sm font-bold text-amber-900">Pre-registration submitted — awaiting your advisor&rsquo;s approval</p>
                <p class="mt-1 text-sm text-amber-800">
                    Sent {{ $submission->submitted_at?->format('d M Y, H:i') }} ·
                    {{ $registrationCount }} course(s) · {{ $requestedCredits }} credits.
                    Your selection is locked until {{ $student->advisor?->name ?? 'your advisor' }} responds.
                </p>
            </div>
            <x-badge tone="amber" dot>Awaiting approval</x-badge>
        </div>
    @elseif ($submission?->status === 'approved')
        <div class="flex flex-wrap items-start gap-3 rounded-3xl border border-emerald-200 bg-emerald-50 p-5">
            <span class="grid size-9 shrink-0 place-items-center rounded-2xl bg-emerald-100 text-emerald-600">
                <x-icon name="check" class="size-5" />
            </span>
            <div class="min-w-0 flex-1 basis-64">
                <p class="text-sm font-bold text-emerald-900">Pre-registration approved by {{ $submission->reviewer?->name ?? 'your advisor' }}</p>
                <p class="mt-1 text-sm text-emerald-800">
                    Approved {{ $submission->reviewed_at?->format('d M Y, H:i') }} ·
                    {{ $registrationCount }} course(s) · {{ $requestedCredits }} credits.
                    This is your confirmed registration for {{ $activeSession }} · Semester {{ $activeSemester }}.
                </p>
            </div>
            <x-badge tone="emerald" dot>Approved</x-badge>
        </div>
    @else
        <div class="flex flex-wrap items-start gap-3 rounded-3xl border p-5
            {{ $registrationRejected ? 'border-rose-200 bg-rose-50' : 'border-brand-200 bg-brand-50' }}">
            <span class="grid size-9 shrink-0 place-items-center rounded-2xl
                {{ $registrationRejected ? 'bg-rose-100 text-rose-600' : 'bg-brand-100 text-brand-600' }}">
                <x-icon :name="$registrationRejected ? 'warning' : 'clipboard'" class="size-5" />
            </span>
            <div class="min-w-0 flex-1 basis-64">
                @if ($registrationRejected)
                    <p class="text-sm font-bold text-rose-900">Rejected by your advisor — please revise and resubmit</p>
                    <p class="mt-1 text-sm text-rose-800">
                        &ldquo;{{ $submission->note }}&rdquo;
                        @if ($submission->reviewed_at) · {{ $submission->reviewed_at->format('d M Y, H:i') }} @endif
                    </p>
                @else
                    <p class="text-sm font-bold text-brand-900">Send your pre-registration to your advisor for approval</p>
                    <p class="mt-1 text-sm text-brand-800">
                        {{ $registrationCount > 0
                            ? $registrationCount.' course(s) · '.$requestedCredits.' credits ready to submit.'
                            : 'Add at least one course, then submit it for approval.' }}
                    </p>
                @endif
            </div>
            <form method="POST" action="{{ route('student.pre-registration.submit') }}" data-scroll-keep>
                @csrf
                <button class="btn-primary" @disabled($registrationCount === 0 || ! $windowOpen)>
                    <x-icon name="check" class="size-4" /> Submit for approval
                </button>
            </form>
        </div>
    @endif
@endif
