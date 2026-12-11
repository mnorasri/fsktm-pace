@php($programmeRows = $row['program_groups'] ?? collect())
<details class="rounded-xl border border-sky-200 bg-sky-50/50 p-2" open>
    <summary class="cursor-pointer text-[11px] font-bold text-sky-800">
        Students by programme · {{ $programmeRows->count() }} group(s)
    </summary>
    <p class="mt-1 text-[10px] text-sky-700">Programmes within this PAK group. Section assignments remain unchanged.</p>
    <div class="mt-2 space-y-2">
        @forelse ($programmeRows as $programmeRow)
            <details class="rounded-lg border border-sky-100 bg-white p-2">
                <summary class="cursor-pointer text-[11px] font-semibold text-slate-700">
                    {{ $programmeRow['program']?->code ?? 'No programme assigned' }} · {{ $programmeRow['students'] }} student(s)
                </summary>
                @if ($programmeRow['program'])
                    <p class="mt-1 break-words text-[10px] text-slate-500">{{ $programmeRow['program']->name }}</p>
                @endif
                <div class="mt-2 flex flex-wrap gap-1">
                    @foreach ($programmeRow['statuses'] as $status => $count)
                        <x-badge :tone="['approved' => 'emerald', 'pending' => 'amber', 'rejected' => 'rose'][$status] ?? 'slate'">
                            {{ $count }} {{ ucfirst($status) }}
                        </x-badge>
                    @endforeach
                </div>
                <ul class="mt-2 space-y-2">
                    @foreach ($programmeRow['student_list'] as $programmeStudent)
                        <li class="border-t border-slate-100 pt-2 text-[11px]">
                            <div class="flex flex-wrap justify-between gap-1 text-slate-700">
                                <span class="break-words font-medium">{{ $programmeStudent['name'] }}</span>
                                <span class="font-mono text-[10px] text-slate-500">{{ $programmeStudent['matric'] }}</span>
                            </div>
                            <p class="mt-0.5 break-words text-[10px] text-slate-500">
                                Section {{ $programmeStudent['section'] ?: 'Unassigned' }}
                            </p>
                        </li>
                    @endforeach
                </ul>
            </details>
        @empty
            <p class="text-[10px] text-slate-500">No programme groups yet — students appear here after registering.</p>
        @endforelse
    </div>
</details>
