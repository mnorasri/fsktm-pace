@extends('layouts.app')

@section('title', 'My Supervisees')

@section('topbar-actions')
    <div class="flex flex-wrap items-center gap-2">
        <dl class="flex flex-wrap items-center gap-2" aria-label="Supervisee summary">
            <div class="flex items-center gap-2 rounded-xl bg-brand-50 px-3 py-2">
                <dt class="text-xs font-semibold text-brand-700">Total Advisees</dt>
                <dd class="text-lg font-bold leading-none text-brand-800">{{ $summary['advisees'] }}</dd>
            </div>
            <div class="flex items-center gap-2 rounded-xl bg-sky-50 px-3 py-2">
                <dt class="text-xs font-semibold text-sky-700">Registrations to Approve</dt>
                <dd class="text-lg font-bold leading-none text-sky-800">{{ $summary['pending_registrations'] }}</dd>
            </div>
        </dl>
        <a href="{{ route('advisor.course-requests.index') }}" class="btn-ghost btn-sm">
            <x-icon name="clipboard" class="size-4" /> Course Requests
        </a>
    </div>
@endsection

@section('content')
    <div class="grid grid-cols-1 items-start gap-4 xl:grid-cols-[19rem_minmax(0,1fr)]">

        {{-- ---------------------------------------------------------------
           | Supervisee list (master)
           --------------------------------------------------------------- --}}
        <aside class="card overflow-hidden xl:sticky xl:top-6">
            <div class="border-b border-slate-100 px-4 py-3">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-bold uppercase tracking-widest text-slate-400">Supervisees</p>
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-500">
                        {{ $students->count() }}
                    </span>
                </div>

                @if ($students->count() > 5)
                    <div class="relative mt-2.5">
                        <span class="pointer-events-none absolute inset-y-0 left-2.5 grid place-items-center text-slate-400">
                            <x-icon name="search" class="size-4" />
                        </span>
                        <input type="search" id="supervisee-search" placeholder="Search name or ID"
                            class="input h-9 pl-8 text-xs" autocomplete="off">
                    </div>
                @endif
            </div>

            <div id="supervisee-list" data-visible-limit="35" class="overflow-y-auto scroll-thin">
                @foreach ($planGroups as $group)
                    <div data-supervisee-group>
                        {{-- One section per study plan assigned to the supervisees. --}}
                        <div class="sticky top-0 z-10 flex items-center justify-between gap-2 border-y border-slate-100 bg-slate-50/95 px-4 py-2 backdrop-blur">
                            <div class="min-w-0">
                                <p class="truncate font-mono text-[11px] font-bold tracking-wide text-slate-600">{{ $group['label'] }}</p>
                                @if ($group['name'])
                                    <p class="truncate text-[10px] text-slate-400">{{ $group['name'] }}</p>
                                @endif
                            </div>
                            <span class="shrink-0 rounded-full bg-white px-2 py-0.5 text-[10px] font-semibold text-slate-500 ring-1 ring-slate-200">
                                {{ $group['students']->count() }}
                            </span>
                        </div>

                        <ul class="divide-y divide-slate-100">
                            @foreach ($group['students'] as $row)
                                @php($item = $row['student'])
                                @php($isActive = $selected && $selected['student']->id === $item->id)
                                @php($registrationStatus = $row['registration_status'])
                                <li data-supervisee-item data-search="{{ strtolower($item->name.' '.$item->student_id) }}">
                                    <a href="{{ route('advisor.dashboard', ['student' => $item->id]) }}#detail"
                                        data-student-id="{{ $item->id }}"
                                        data-swap-detail="{{ route('advisor.dashboard.detail', ['student' => $item->id, 'tab' => $tab]) }}"
                                        @class([
                                            'flex items-center gap-3 border-l-4 px-3 py-2.5 transition',
                                            'bg-brand-50' => $isActive,
                                            'hover:bg-slate-50' => ! $isActive,
                                            'border-l-slate-300' => $registrationStatus['tone'] === 'slate',
                                            'border-l-amber-400' => $registrationStatus['tone'] === 'amber',
                                            'border-l-sky-400' => $registrationStatus['tone'] === 'sky',
                                            'border-l-emerald-500' => $registrationStatus['tone'] === 'emerald',
                                            'border-l-rose-500' => $registrationStatus['tone'] === 'rose',
                                        ])>
                                        <span class="grid size-9 shrink-0 place-items-center rounded-full text-xs font-bold text-white
                                                {{ $isActive ? 'bg-gradient-to-br from-brand-500 to-brand-700' : 'bg-gradient-to-br from-slate-600 to-slate-800' }}">
                                            {{ strtoupper(substr($item->name, 0, 1)) }}
                                        </span>

                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-semibold {{ $isActive ? 'text-brand-700' : 'text-slate-700' }}">
                                                {{ $item->name }}
                                            </span>
                                            <span class="block truncate text-[11px] text-slate-400">{{ $item->student_id }}</span>
                                            <span class="mt-1 block" data-registration-status="{{ $registrationStatus['tone'] }}">
                                                <x-badge :tone="$registrationStatus['tone']" dot
                                                    title="Pre-registration: {{ $registrationStatus['label'] }}">
                                                    {{ $registrationStatus['label'] }}
                                                </x-badge>
                                            </span>
                                        </span>

                                        <span class="flex shrink-0 items-center gap-1.5">
                                            @if ($item->plan_status === 'submitted')
                                                <span class="size-2 rounded-full bg-sky-500" title="Study plan awaiting approval"></span>
                                            @endif
                                            <x-icon name="chevron-right"
                                                class="size-4 {{ $isActive ? 'text-brand-500' : 'text-slate-300' }}" />
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>

            <p id="supervisee-empty" class="hidden px-4 py-6 text-center text-xs text-slate-400">
                No supervisee matches your search.
            </p>

            @if ($students->isEmpty())
                <div class="p-4">
                    <x-empty-state title="No supervisees yet" icon="users"
                        message="Students assigned to you as their academic advisor will appear here." />
                </div>
            @endif
        </aside>

        {{-- ---------------------------------------------------------------
           | Selected supervisee (detail) — swapped in place, no page reload
           --------------------------------------------------------------- --}}
        <section id="detail" class="min-w-0">
            @if ($selected)
                @include('advisor.partials.detail')
            @else
                <x-empty-state title="Select a supervisee" icon="users"
                    message="Choose a student from the list to review their pre-registration." />
            @endif
        </section>
    </div>
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const search = document.getElementById('supervisee-search');
            const items = document.querySelectorAll('#supervisee-list [data-supervisee-item]');
            const empty = document.getElementById('supervisee-empty');
            const detail = document.getElementById('detail');
            const list = document.getElementById('supervisee-list');
            const resizeList = () => {
                if (!list) return;
                const visibleItems = Array.from(items).filter((item) => !item.classList.contains('hidden'));
                const limit = Number(list.dataset.visibleLimit);
                if (visibleItems.length <= limit) {
                    list.style.maxHeight = '';
                    return;
                }
                const lastVisible = visibleItems[limit - 1];
                const height = lastVisible.getBoundingClientRect().bottom - list.getBoundingClientRect().top + list.scrollTop;
                list.style.maxHeight = `${Math.ceil(height)}px`;
            };
            resizeList();
            window.addEventListener('resize', resizeList);
            document.fonts?.ready.then(resizeList);

            if (search && items.length) {
                const groups = document.querySelectorAll('#supervisee-list [data-supervisee-group]');

                search.addEventListener('input', () => {
                    const term = search.value.trim().toLowerCase();
                    let visible = 0;

                    items.forEach((item) => {
                        const match = !term || (item.dataset.search || '').includes(term);
                        item.classList.toggle('hidden', !match);
                        if (match) visible++;
                    });

                    // A plan heading disappears with its last hidden student.
                    groups.forEach((group) => {
                        const anyVisible = Array.from(group.querySelectorAll('[data-supervisee-item]'))
                            .some((item) => !item.classList.contains('hidden'));
                        group.classList.toggle('hidden', !anyVisible);
                    });

                    if (empty) empty.classList.toggle('hidden', visible > 0);
                    if (list) list.scrollTop = 0;
                    resizeList();
                });
            }

            if (!detail) return;

            const setActive = (studentId) => {
                document.querySelectorAll('#supervisee-list [data-supervisee-item]').forEach((li) => {
                    const link = li.querySelector('a');
                    if (!link) return;
                    const active = link.dataset.studentId === studentId;

                    link.classList.toggle('bg-brand-50', active);
                    link.classList.toggle('hover:bg-slate-50', !active);

                    const avatar = link.querySelector('span.grid');
                    if (avatar) {
                        avatar.classList.toggle('from-brand-500', active);
                        avatar.classList.toggle('to-brand-700', active);
                        avatar.classList.toggle('from-slate-600', !active);
                        avatar.classList.toggle('to-slate-800', !active);
                    }

                    const name = link.querySelector('span.min-w-0 span');
                    if (name) {
                        name.classList.toggle('text-brand-700', active);
                        name.classList.toggle('text-slate-700', !active);
                    }

                    const chevron = link.querySelector('svg');
                    if (chevron) {
                        chevron.classList.toggle('text-brand-500', active);
                        chevron.classList.toggle('text-slate-300', !active);
                    }
                });
            };

            const loadDetail = (url, pushUrl = null) => {
                fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then((response) => {
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        return response.text();
                    })
                    .then((html) => {
                        detail.innerHTML = html;
                        window.bindDynamicBehaviours?.(detail);
                        const studentId = new URL(url, window.location.origin).searchParams.get('student');
                        setActive(studentId);
                        if (pushUrl) history.pushState(null, '', pushUrl);
                    })
                    .catch(() => {
                        window.location.href = pushUrl ?? url;
                    });
            };

            document.addEventListener('click', (event) => {
                const link = event.target.closest?.('[data-swap-detail], [data-swap-tab]');
                if (!link) return;
                event.preventDefault();
                loadDetail(link.dataset.swapDetail ?? link.dataset.swapTab, link.getAttribute('href'));
            });
        });
    </script>
@endpush
