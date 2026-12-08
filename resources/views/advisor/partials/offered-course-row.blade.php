@php
    $course = $curriculumRow['course'];
    $isPlaceholder = $course === null || $course->isElectiveOption();
    $courseOfferings = $isPlaceholder ? collect() : $offeringsByCourse->get($course->id, collect());
    $offered = $courseOfferings->isNotEmpty();
@endphp

<li class="space-y-2 rounded-2xl border p-3.5 {{ $offered ? 'border-brand-200 bg-brand-50/40' : 'border-slate-200 bg-slate-50/60' }}">
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0 flex-1">
            <p class="break-words text-sm font-semibold text-slate-800">{{ $curriculumRow['code'] }} · {{ $curriculumRow['name'] }}</p>
            <p class="mt-1 text-xs text-slate-400">{{ $curriculumRow['credits'] }} credits</p>
        </div>
        <x-badge :tone="$offered ? 'brand' : 'slate'">{{ $isPlaceholder ? 'Elective slot' : ($offered ? 'Offered' : 'Not offered') }}</x-badge>
    </div>
    @if ($course?->courseType)
        <p class="text-xs text-slate-500">{{ $course->courseType->name }}</p>
    @endif
    @foreach ($courseOfferings as $offering)
        <div class="space-y-1 text-xs text-slate-500">
            @forelse ($offering->sections as $section)
                <p>Section {{ $section->section }} · {{ $section->lecturer?->name ?? 'Lecturer not assigned' }}</p>
            @empty
                <p>Section {{ $offering->section }} · {{ $offering->lecturer?->name ?? 'Lecturer not assigned' }}</p>
            @endforelse
            @if ($offering->day)<p>{{ $offering->day }} {{ $offering->time }}</p>@endif
            @if ($offering->venue)<p>{{ $offering->venue }}</p>@endif
        </div>
    @endforeach
</li>
