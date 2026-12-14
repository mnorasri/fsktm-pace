@extends('layouts.app')

@section('title', 'Pre-Registration Status')

@section('content')
    @php
        $percentage = fn ($count, $total) => number_format($total > 0 ? $count / $total * 100 : 0, 1);
    @endphp
    <x-page-header title="Pre-Registration Status"
        subtitle="Student pre-registration progress by PAK advisor · {{ $activeSession }} · Semester {{ $activeSemester }}">
        <x-slot:actions>
            <a href="{{ route('advisor.pre-registration.status') }}" class="btn-primary">
                <x-icon name="arrow-path" class="size-4" /> Refresh status
            </a>
            <a href="{{ route('advisor.offering.manage') }}" class="btn-ghost">
                <x-icon name="arrow-left" class="size-4" /> Manage Offering
            </a>
        </x-slot:actions>
    </x-page-header>

    <section aria-labelledby="overall-status-heading" class="mb-6 space-y-4">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div>
                <h2 id="overall-status-heading" class="text-lg font-bold text-slate-900">Overall Pre-Registration Status</h2>
                <p class="text-sm text-slate-500">All students, including those without a PAK · {{ $activeSession }} · Semester {{ $activeSemester }}</p>
            </div>
            <p class="text-xs text-slate-500">Last updated: <time datetime="{{ $updatedAt->toIso8601String() }}">{{ $updatedAt->format('d/m/Y H:i:s T') }}</time></p>
        </div>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <x-stat-card label="Total Students" :value="$overallStats['students']" icon="users" tone="brand" hint="Each student counted once" />
            <x-stat-card label="Not submitted" :value="$overallStats['pending']" :percentage="$percentage($overallStats['pending'], $overallStats['students'])" icon="clipboard" tone="amber" hint="Yet to submit pre-registration" />
            <x-stat-card label="Submitted" :value="$overallStats['submitted']" :percentage="$percentage($overallStats['submitted'], $overallStats['students'])" icon="calendar" tone="sky" hint="Awaiting advisor review" />
            <x-stat-card label="Rejected" :value="$overallStats['rejected']" :percentage="$percentage($overallStats['rejected'], $overallStats['students'])" icon="x" tone="rose" hint="Includes returned submissions" />
            <x-stat-card label="Approved" :value="$overallStats['approved']" :percentage="$percentage($overallStats['approved'], $overallStats['students'])" icon="check" tone="emerald" hint="Pre-registration approved" />
        </div>
        <div class="rounded-2xl border border-emerald-100 bg-emerald-50 p-5">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h3 class="text-sm font-semibold text-emerald-900">Overall approval progress</h3>
                <p class="text-sm font-bold text-emerald-800">{{ number_format($approvalPercentage, 1) }}% approved · {{ $overallStats['approved'] }} / {{ $overallStats['students'] }} students</p>
            </div>
            <div class="mt-3 h-3 overflow-hidden rounded-full bg-emerald-100" role="progressbar"
                aria-label="Overall approval progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $approvalPercentage }}">
                <div class="h-full rounded-full bg-emerald-500" style="width: {{ $approvalPercentage }}%"></div>
            </div>
            <p class="mt-3 text-xs text-emerald-900">Based on current-term submission status, not individual course approvals. Not submitted includes students with no courses yet. Refresh to load the latest figures.</p>
        </div>
    </section>

    <x-card pad title="Registrations by PAK group"
        subtitle="Each percentage is based on that PAK group's total students. Pending includes students who have not submitted yet, including those who have not added courses.">
        <x-slot:actions>
            <x-badge tone="brand">{{ $totalsByAdvisor->sum('students') }} student(s)</x-badge>
        </x-slot:actions>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @forelse ($totalsByAdvisor as $row)
                <div class="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
                    <div class="min-w-0">
                        <h2 class="break-words text-sm font-semibold text-slate-700">{{ $row['advisor']?->name ?? 'No advisor assigned' }}</h2>
                        <p class="text-[11px] text-slate-400">{{ $row['advisor']?->staff_id ?? 'Students without an advisor' }}</p>
                    </div>
                    <dl class="grid grid-cols-2 gap-2 text-xs sm:grid-cols-3">
                        @foreach ([
                            ['students', 'Total Students', 'text-slate-800'],
                            ['pending', 'Pending', 'text-amber-700'],
                            ['submitted', 'Submitted', 'text-sky-700'],
                            ['rejected', 'Rejected', 'text-rose-700'],
                            ['approved', 'Approved', 'text-emerald-700'],
                        ] as [$key, $label, $tone])
                            <div class="rounded-xl bg-slate-50 px-3 py-2">
                                <dt class="text-[11px] text-slate-500">{{ $label }}</dt>
                                <dd class="mt-1 flex flex-wrap items-baseline gap-x-1 text-lg font-bold {{ $tone }}">
                                    @if ($key === 'students')
                                        {{ $row[$key] }}
                                    @else
                                        {{ $percentage($row[$key], $row['students']) }}%
                                        <span class="text-xs font-medium text-slate-500">({{ $row[$key] }} students)</span>
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @empty
                <div class="sm:col-span-2 xl:col-span-3">
                    <x-empty-state title="No students yet" icon="users" message="Student pre-registration totals will appear here once student accounts are added." />
                </div>
            @endforelse
        </div>
    </x-card>
@endsection
