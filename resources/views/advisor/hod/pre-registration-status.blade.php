@extends('layouts.app')

@section('title', 'Pre-Registration Status')

@section('content')
    <x-page-header title="Pre-Registration Status"
        subtitle="Student pre-registration progress by PAK advisor · {{ $activeSession }} · Semester {{ $activeSemester }}">
        <x-slot:actions>
            <a href="{{ route('advisor.offering.manage') }}" class="btn-ghost">
                <x-icon name="arrow-left" class="size-4" /> Manage Offering
            </a>
        </x-slot:actions>
    </x-page-header>

    <x-card pad title="Registrations by PAK group"
        subtitle="All assigned students are counted once. Pending includes students who have not submitted yet, including those who have not added courses.">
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
                                <dd class="mt-1 text-lg font-bold {{ $tone }}">{{ $row[$key] }}</dd>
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
