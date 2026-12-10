@props(['name', 'label', 'value' => null])
@php
    $dateValue = old($name, $value) ?? '';
    $dateValue = is_string($dateValue) ? $dateValue : '';
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $dateValue, $parts)
        && checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3])) {
        $dateValue = $parts[3].'-'.$parts[2].'-'.$parts[1];
    }
    $displayValue = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateValue, $parts)
        ? $parts[3].'/'.$parts[2].'/'.$parts[1]
        : '';
@endphp
<div>
    <label class="label" for="{{ $name }}">{{ $label }}</label>
    <div class="flex items-center gap-2" data-calendar-date>
        <div class="relative min-w-0 flex-1 rounded-xl focus-within:ring-2 focus-within:ring-brand-500">
            <input type="text" value="{{ $displayValue }}" placeholder="dd/mm/yyyy" readonly tabindex="-1"
                aria-hidden="true" class="input pr-10" data-calendar-display>
            <x-icon name="calendar" class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-slate-500" />
            <input type="date" id="{{ $name }}" name="{{ $name }}" value="{{ $dateValue }}"
                aria-label="{{ $label }}" class="absolute inset-0 h-full w-full cursor-pointer opacity-0" data-calendar-input>
        </div>
        <button type="button" class="btn-ghost btn-sm" data-calendar-clear aria-label="Clear {{ $label }}">Clear</button>
    </div>
    @error($name)<span class="mt-1 block text-xs font-medium text-rose-600">{{ $message }}</span>@enderror
</div>

@once
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                document.querySelectorAll('[data-calendar-date]').forEach((field) => {
                    const input = field.querySelector('[data-calendar-input]');
                    const display = field.querySelector('[data-calendar-display]');
                    const sync = () => {
                        const parts = input.value.split('-');
                        display.value = parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : '';
                    };
                    input.addEventListener('input', sync);
                    input.addEventListener('change', sync);
                    input.addEventListener('click', () => {
                        try { input.showPicker?.(); } catch { /* Native date controls remain available. */ }
                    });
                    field.querySelector('[data-calendar-clear]').addEventListener('click', () => {
                        input.value = '';
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    });
                    sync();
                });
            });
        </script>
    @endpush
@endonce
