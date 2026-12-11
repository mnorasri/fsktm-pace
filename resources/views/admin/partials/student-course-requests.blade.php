<x-card class="mt-5" title="Request Course"
    subtitle="Read-only course requests for {{ $activeSession }} · Semester {{ $activeSemester }}. Editing registration does not change these requests.">
    <div class="overflow-x-auto">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Course</th>
                    <th>Credits</th>
                    <th>Request status</th>
                    <th>Extra Credit</th>
                    <th>Reason / review feedback</th>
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
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-slate-500">No course requests for this student in the active term.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-card>
