@extends('layouts.app')

@section('title', 'Manage Configs')

@php
    $deptOptions = $departments->map(fn ($d) => ['value' => $d->id, 'label' => $d->code.' — '.$d->name])->all();

    $sections = [
        'departments' => [
            'title' => 'Departments',
            'subtitle' => 'Faculties and academic departments',
            'icon' => 'building',
            'items' => $departments,
            'fields' => [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'full' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'full' => true],
            ],
        ],
        'programs' => [
            'title' => 'Study Programmes',
            'subtitle' => 'Degree and diploma programmes',
            'icon' => 'academic-cap',
            'items' => $programs,
            'fields' => [
                ['name' => 'department_id', 'label' => 'Department', 'type' => 'select', 'options' => $deptOptions],
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true],
                ['name' => 'name', 'label' => 'Programme Name', 'type' => 'text', 'required' => true, 'full' => true],
                ['name' => 'level', 'label' => 'Level', 'type' => 'text'],
                ['name' => 'duration_years', 'label' => 'Duration (years)', 'type' => 'number', 'required' => true, 'step' => '0.5', 'min' => '1', 'max' => '8'],
                ['name' => 'total_credits', 'label' => 'Total Credits', 'type' => 'number', 'required' => true],
            ],
        ],
        'course-types' => [
            'title' => 'Course Types',
            'subtitle' => 'Classification of courses',
            'icon' => 'book',
            'items' => $courseTypes,
            'fields' => [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'full' => true],
            ],
        ],
        'mqf' => [
            'title' => 'MQF SC',
            'subtitle' => 'MQF soft-skill / learning-outcome clusters',
            'icon' => 'sparkles',
            'items' => $mqfs,
            'fields' => [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'full' => true],
            ],
        ],
        'vbe' => [
            'title' => 'VBE',
            'subtitle' => 'Values-Based Education elements',
            'icon' => 'identification',
            'items' => $vbes,
            'fields' => [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'full' => true],
            ],
        ],
        'sdg' => [
            'title' => 'SDG',
            'subtitle' => 'UN Sustainable Development Goals (each course covers one)',
            'icon' => 'globe',
            'items' => $sdgs,
            'fields' => [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'full' => true],
            ],
        ],
    ];
@endphp

@section('content')
    <x-page-header title="Manage Configs" subtitle="Global academic configuration and reference collections">
        <x-slot:actions>
            <x-badge tone="brand" dot>{{ $activeSession }} · Semester {{ $activeSemester }}</x-badge>
            <x-badge :tone="$offeringCutoff ? 'amber' : 'slate'" dot>
                Offering cutoff:
                {{ $offeringCutoff ? \Illuminate\Support\Carbon::parse($offeringCutoff)->format('d/m/Y') : 'open' }}
            </x-badge>
            <x-badge :tone="$registrationCutoff ? 'emerald' : 'slate'" dot>
                Registration cutoff:
                {{ $registrationCutoff ? \Illuminate\Support\Carbon::parse($registrationCutoff)->format('d/m/Y') : 'open' }}
            </x-badge>
            <x-badge :tone="$advisorApprovalCutoff ? 'sky' : 'slate'" dot>
                Advisors approval cutoff:
                {{ $advisorApprovalCutoff ? \Illuminate\Support\Carbon::parse($advisorApprovalCutoff)->format('d/m/Y') : 'open' }}
            </x-badge>
        </x-slot:actions>
    </x-page-header>

    <x-card pad title="Maintenance Mode" subtitle="Temporarily pause access for students, advisors and heads of department" icon="cog" tone="amber">
        <form method="POST" action="{{ route('admin.configs.maintenance') }}" class="space-y-4"
            onsubmit="return confirm('Apply this maintenance mode setting? Enabling it blocks all users except system administrators.');">
            @csrf
            @method('PUT')
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <x-badge :tone="$maintenanceEnabled ? 'amber' : 'emerald'" dot>{{ $maintenanceEnabled ? 'Maintenance ON' : 'Maintenance OFF' }}</x-badge>
                    <p class="mt-3 text-sm text-slate-600">Users will see “Sorry! FSKTM PACE Under Maintenance. We will be back online shortly.” System administrators retain access.</p>
                </div>
                <label class="block">
                    <span class="label">System availability</span>
                    <select name="maintenance_enabled" class="select" required>
                        <option value="0" @selected((string) old('maintenance_enabled', $maintenanceEnabled ? '1' : '0') === '0')>OFF — Available to all users</option>
                        <option value="1" @selected((string) old('maintenance_enabled', $maintenanceEnabled ? '1' : '0') === '1')>ON — System Admin only</option>
                    </select>
                    @error('maintenance_enabled')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
                </label>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs text-slate-500">Admin recovery access: <a href="{{ route('admin.login') }}" class="font-semibold text-brand-700 underline">System Admin sign in</a>.</p>
                <button class="btn-primary"><x-icon name="check" class="size-4" /> Save maintenance mode</button>
            </div>
        </form>
    </x-card>

    {{-- Active academic term --}}
    <x-card class="mt-6" pad title="Active Academic Term" subtitle="Sets the globally active session and semester across all portals" tone="brand" icon="calendar">
        <form method="POST" action="{{ route('admin.configs.settings') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            @csrf
            @method('PUT')
            <x-field name="active_session" label="Academic Session" :value="$activeSession" placeholder="2025/2026" required />
            <label class="block">
                <span class="label">Semester</span>
                <select name="active_semester" class="select">
                    @foreach (['1' => 'Semester 1', '2' => 'Semester 2', '3' => 'Special Semester'] as $value => $label)
                        <option value="{{ $value }}" @selected((string) $activeSemester === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="flex items-end">
                <button class="btn-primary w-full"><x-icon name="check" class="size-4" /> Save active term</button>
            </div>
        </form>
    </x-card>

    <x-card class="mt-6" title="Application Version" subtitle="The version displayed in every portal footer and on the login page">
        <form method="POST" action="{{ route('admin.configs.version') }}" class="flex flex-wrap items-end gap-4">
            @csrf
            @method('PUT')
            <div class="min-w-0 flex-1">
                <x-field name="app_version" label="Version number" :value="$appVersion" placeholder="1.0.0" maxlength="50" required />
                <p class="mt-1 text-xs text-slate-500">Enter the version without the “v” prefix, for example 1.0.1 or 1.1.0-beta.1.</p>
            </div>
            <button class="btn-primary"><x-icon name="check" class="size-4" /> Save version</button>
        </form>
    </x-card>

    {{-- Registration schedule --}}
    <x-card class="mt-6" pad title="Registration Schedule"
        subtitle="Deadlines for publishing offerings, student registration and advisor approvals"
        tone="brand" icon="calendar">
        <form method="POST" action="{{ route('admin.configs.schedule') }}">
            @csrf
            @method('PUT')

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <x-calendar-date name="offering_cutoff_date" label="HoD course-offering cutoff" :value="$offeringCutoff" />
                <x-calendar-date name="registration_cutoff_date" label="Student registration cutoff" :value="$registrationCutoff" />
                <x-calendar-date name="advisor_approval_cutoff_date" label="Advisors approval cutoff date" :value="$advisorApprovalCutoff" />
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                <p class="max-w-xl text-xs text-slate-400">
                    Heads of Department may change offerings up to the offering cutoff. Students may choose
                    courses from the day after that cutoff until the registration cutoff (inclusive).
                    Advisors may approve submitted pre-registrations until the advisor approval cutoff (inclusive),
                    even after student registration closes. Administrators can still correct registrations afterwards.
                    Leave a date empty to keep that side of the window open.
                    Choose dates from the calendar; dates are displayed as dd/mm/yyyy.
                </p>
                <button class="btn-success">
                    <x-icon name="check" class="size-4" /> Save schedule
                </button>
            </div>
        </form>
    </x-card>

    <div class="mt-6 space-y-6">
        @foreach ($sections as $type => $section)
            <x-card pad :title="$section['title']" :subtitle="$section['subtitle']" :tone="'brand'" :icon="$section['icon']">
                <x-slot:actions>
                    <x-badge tone="slate">{{ $section['items']->count() }}</x-badge>
                    <button type="button" data-modal-open="add-{{ $type }}" class="btn-primary btn-sm">
                        <x-icon name="plus" class="size-3.5" /> Add
                    </button>
                </x-slot:actions>

                <div class="-mx-6 overflow-x-auto">
                    <table class="data-table">
                        <thead>
                            <tr>
                                @foreach ($section['fields'] as $field)
                                    @continue($field['type'] === 'textarea')
                                    <th>{{ $field['label'] }}</th>
                                @endforeach
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($section['items'] as $item)
                                <tr>
                                    @foreach ($section['fields'] as $field)
                                        @continue($field['type'] === 'textarea')
                                        <td>
                                            @if (($field['type'] ?? null) === 'select')
                                                @php($option = collect($field['options'] ?? [])->firstWhere('value', $item->{$field['name']}))
                                                {{ $option['label'] ?? '—' }}
                                            @else
                                                <span class="font-medium text-slate-700">{{ $item->{$field['name']} ?: '—' }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td>
                                        <div class="flex items-center justify-end gap-1.5">
                                            <button type="button" class="btn-ghost btn-sm"
                                                data-edit="edit-{{ $type }}"
                                                data-action="{{ route('admin.configs.update', [$type, $item->id]) }}"
                                                data-title="Edit {{ $section['title'] }}"
                                                @foreach ($section['fields'] as $field)
                                                    data-field-{{ $field['name'] }}="{{ $item->{$field['name']} }}"
                                                @endforeach>
                                                <x-icon name="cog" class="size-3.5" /> Edit
                                            </button>
                                            <form method="POST" action="{{ route('admin.configs.destroy', [$type, $item->id]) }}"
                                                data-confirm="Delete this record?">
                                                @csrf
                                                @method('DELETE')
                                                <button class="btn-danger btn-sm"><x-icon name="x" class="size-3.5" /></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($section['fields']) + 1 }}" class="py-6 text-center text-sm text-slate-400">No records yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-card>

            {{-- Add modal --}}
            <x-modal id="add-{{ $type }}" title="Add {{ $section['title'] }}">
                <form method="POST" action="{{ route('admin.configs.store', $type) }}" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @csrf
                    @include('admin.partials.config-fields', ['fields' => $section['fields']])
                    <div class="sm:col-span-2 flex items-center justify-end gap-2 pt-2">
                        <button type="button" data-modal-close class="btn-ghost">Cancel</button>
                        <button type="submit" class="btn-primary"><x-icon name="plus" class="size-4" /> Create</button>
                    </div>
                </form>
            </x-modal>

            {{-- Edit modal --}}
            <x-modal id="edit-{{ $type }}" title="Edit {{ $section['title'] }}">
                <form method="POST" action="">
                    @csrf
                    @method('PUT')
                    @include('admin.partials.config-fields', ['fields' => $section['fields']])
                    <div class="mt-5 flex items-center justify-end gap-2">
                        <button type="button" data-modal-close class="btn-ghost">Cancel</button>
                        <button type="submit" class="btn-primary"><x-icon name="check" class="size-4" /> Save changes</button>
                    </div>
                </form>
            </x-modal>
        @endforeach
    </div>
@endsection
