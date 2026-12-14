<x-card class="mt-5" title="Request Course"
    subtitle="Course requests for {{ $activeSession }} · Semester {{ $activeSemester }}. Admins can reject pending requests; existing registrations are not removed.">
    <div class="overflow-x-auto">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Course</th>
                    <th>Credits</th>
                    <th>Request status</th>
                    <th>Extra Credit</th>
                    <th>Reason / review feedback</th>
                    <th>Admin action</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($courseRequests as $courseRequest)
                    <tr>
                        <td class="align-top">
                            <p class="font-semibold">{{ $courseRequest->course->code }} · {{ $courseRequest->course->name }}</p>
                            <p class="mt-1 text-xs text-slate-500">#{{ $courseRequest->id }} · {{ $courseRequest->created_at?->format('d/m/Y H:i') }}</p>
                        </td>
                        <td class="align-top tabular-nums">{{ $courseRequest->course->credits }}</td>
                        <td class="align-top">
                            <x-badge :tone="match ($courseRequest->status) {
                                'approved' => 'emerald',
                                'rejected' => 'rose',
                                'pending_hod' => 'sky',
                                default => 'amber',
                            }">
                                {{ $courseRequest->statusLabel(in_array($courseRequest->course_id, $approvedRequestCourseIds, true)) }}
                            </x-badge>
                            @if ($courseRequest->status === 'rejected')
                                <p class="mt-1 text-xs text-slate-500">Rejected requests do not reserve credits.</p>
                            @endif
                        </td>
                        <td class="align-top">
                            @if ($courseRequest->extra_credit_status)
                                <x-badge :tone="['approved' => 'emerald', 'rejected' => 'rose'][$courseRequest->extra_credit_status] ?? 'amber'">
                                    {{ ucfirst($courseRequest->extra_credit_status) }} · {{ $courseRequest->extra_credits }} extra credit(s)
                                </x-badge>
                            @else
                                <span class="text-xs text-slate-400">Not requested</span>
                            @endif
                        </td>
                        <td class="min-w-64 space-y-2 align-top text-xs text-slate-600">
                            <p class="whitespace-pre-line break-words"><span class="font-semibold">Student:</span> {{ $courseRequest->reason }}</p>
                            @if ($courseRequest->advisor_note)
                                <div>
                                    <p class="whitespace-pre-line break-words"><span class="font-semibold">PAK:</span> {{ $courseRequest->advisor_note }}</p>
                                    <p class="text-slate-400">{{ $courseRequest->advisorReviewer?->name ?? 'Advisor' }} · {{ $courseRequest->advisor_reviewed_at?->format('d/m/Y H:i') }}</p>
                                </div>
                            @endif
                            @if ($courseRequest->hod_note)
                                <div>
                                    <p class="whitespace-pre-line break-words"><span class="font-semibold">HoD:</span> {{ $courseRequest->hod_note }}</p>
                                    <p class="text-slate-400">{{ $courseRequest->hodReviewer?->name ?? 'Head of Department' }} · {{ $courseRequest->hod_reviewed_at?->format('d/m/Y H:i') }}</p>
                                </div>
                            @endif
                            @if ($courseRequest->admin_rejection_note)
                                <div class="rounded-xl bg-rose-50 p-2 text-rose-800">
                                    <p class="whitespace-pre-line break-words"><span class="font-semibold">Admin:</span> {{ $courseRequest->admin_rejection_note }}</p>
                                    <p class="text-rose-600">{{ $courseRequest->adminRejector?->name ?? 'Administrator' }} · {{ $courseRequest->admin_rejected_at?->format('d/m/Y H:i') }}</p>
                                </div>
                            @endif
                        </td>
                        <td class="min-w-64 align-top">
                            @if (in_array($courseRequest->status, ['pending_advisor', 'pending_hod'], true))
                                <form method="POST" action="{{ route('admin.students.registration.requests.reject', ['student' => $student, 'courseRequest' => $courseRequest, ...(request()->boolean('embedded') ? ['embedded' => 1] : [])]) }}" class="space-y-2"
                                    data-confirm="Reject {{ $courseRequest->course->code }} for {{ $student->student_id }}? Existing course registrations will not be removed.">
                                    @csrf
                                    <input type="hidden" name="session" value="{{ $activeSession }}">
                                    <input type="hidden" name="semester" value="{{ $activeSemester }}">
                                    <input type="hidden" name="reject_request_id" value="{{ $courseRequest->id }}">
                                    <label class="block">
                                        <span class="label">Rejection reason (required)</span>
                                        <textarea name="note" rows="2" maxlength="2000" required class="input"
                                            aria-label="Reason for rejecting {{ $courseRequest->course->code }}">{{ (string) old('reject_request_id') === (string) $courseRequest->id ? old('note') : '' }}</textarea>
                                    </label>
                                    <button class="btn-danger btn-sm">Reject Request</button>
                                </form>
                            @else
                                <span class="text-xs text-slate-500">Final decision recorded</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-slate-500">No course requests for this student in the active term.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-card>
