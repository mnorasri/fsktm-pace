<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourseType;
use App\Models\Department;
use App\Models\MqfSc;
use App\Models\Program;
use App\Models\Sdg;
use App\Models\Setting;
use App\Models\Vbe;
use App\Support\RegistrationSchedule;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ConfigController extends Controller
{
    /**
     * Registry of admin-managed configuration collections.
     *
     * @var array<string, array{label:string, model:class-string, rules:array<string,mixed>}>
     */
    protected array $types = [];

    public function __construct()
    {
        $this->types = [
            'departments' => [
                'label' => 'Departments',
                'model' => Department::class,
                'rules' => [
                    'code' => ['required', 'string', 'max:20'],
                    'name' => ['required', 'string', 'max:150'],
                    'description' => ['nullable', 'string'],
                ],
            ],
            'programs' => [
                'label' => 'Study Programmes',
                'model' => Program::class,
                'rules' => [
                    'department_id' => ['nullable', 'exists:departments,id'],
                    'code' => ['required', 'string', 'max:30'],
                    'name' => ['required', 'string', 'max:150'],
                    'level' => ['nullable', 'string', 'max:40'],
                    'duration_years' => ['required', 'numeric', 'min:1', 'max:8'],
                    'total_credits' => ['required', 'integer', 'min:1', 'max:300'],
                ],
            ],
            'course-types' => [
                'label' => 'Course Types',
                'model' => CourseType::class,
                'rules' => [
                    'code' => ['required', 'string', 'max:20'],
                    'name' => ['required', 'string', 'max:100'],
                    'description' => ['nullable', 'string'],
                ],
            ],
            'mqf' => [
                'label' => 'MQF SC',
                'model' => MqfSc::class,
                'rules' => [
                    'code' => ['required', 'string', 'max:20'],
                    'name' => ['required', 'string', 'max:100'],
                    'description' => ['nullable', 'string'],
                ],
            ],
            'vbe' => [
                'label' => 'VBE',
                'model' => Vbe::class,
                'rules' => [
                    'code' => ['required', 'string', 'max:20'],
                    'name' => ['required', 'string', 'max:100'],
                    'description' => ['nullable', 'string'],
                ],
            ],
            'sdg' => [
                'label' => 'SDG',
                'model' => Sdg::class,
                'rules' => [
                    'code' => ['required', 'string', 'max:20'],
                    'name' => ['required', 'string', 'max:100'],
                    'description' => ['nullable', 'string'],
                ],
            ],
        ];
    }

    public function index(): View
    {
        return view('admin.configs', [
            'maintenanceEnabled' => Setting::get('maintenance_enabled', '0') === '1',
            'appVersion' => Setting::get('app_version', config('app.version')),
            'activeSession' => Setting::get('active_session', '2025/2026'),
            'activeSemester' => Setting::get('active_semester', '1'),
            'offeringCutoff' => RegistrationSchedule::offeringCutoff()?->toDateString(),
            'registrationCutoff' => RegistrationSchedule::registrationCutoff()?->toDateString(),
            'advisorApprovalCutoff' => RegistrationSchedule::advisorApprovalCutoff()?->toDateString(),
            'departments' => Department::orderBy('code')->get(),
            'programs' => Program::with('department')->orderBy('code')->get(),
            'courseTypes' => CourseType::orderBy('code')->get(),
            'mqfs' => MqfSc::orderBy('code')->get(),
            'vbes' => Vbe::orderBy('code')->get(),
            'sdgs' => Sdg::ordered()->get(),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'active_session' => ['required', 'string', 'max:20'],
            'active_semester' => ['required', 'string', 'max:10'],
        ]);

        Setting::put('active_session', $data['active_session']);
        Setting::put('active_semester', $data['active_semester']);

        return back()->with('status', 'Active academic term updated to '.$data['active_session'].' Semester '.$data['active_semester'].'.');
    }

    public function updateVersion(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'app_version' => ['required', 'string', 'max:50', 'regex:/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/'],
        ], ['app_version.regex' => 'Enter a version such as 1.0.0 or 1.1.0-beta.1, without the v prefix.']);

        $previous = Setting::get('app_version', config('app.version'));
        Setting::put('app_version', $data['app_version']);
        Log::notice('Application version updated by administrator.', [
            'admin_id' => $request->user()->id, 'previous_version' => $previous, 'version' => $data['app_version'],
        ]);

        return back()->with('status', 'Application version updated to v'.$data['app_version'].'.');
    }

    public function updateMaintenance(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'maintenance_enabled' => ['required', 'boolean'],
        ]);

        $enabled = (bool) $data['maintenance_enabled'];
        $previous = Setting::get('maintenance_enabled', '0') === '1';
        Setting::put('maintenance_enabled', $enabled ? '1' : '0');
        Log::notice('System maintenance mode updated by administrator.', [
            'admin_id' => $request->user()->id,
            'previous_enabled' => $previous,
            'enabled' => $enabled,
        ]);

        return back()->with('status', $enabled
            ? 'Maintenance mode enabled. Only system administrators can access the portal.'
            : 'Maintenance mode disabled. The portal is available to all users.');
    }

    /**
     * Save the course-offering, registration and advisor-approval deadlines.
     */
    public function schedule(Request $request): RedirectResponse
    {
        $rules = [
            'offering_cutoff_date' => ['nullable', 'date_format:Y-m-d'],
            'registration_cutoff_date' => ['nullable', 'date_format:Y-m-d'],
            'advisor_approval_cutoff_date' => ['nullable', 'date_format:Y-m-d'],
        ];

        if ($request->filled('offering_cutoff_date')) {
            $rules['registration_cutoff_date'][] = 'after_or_equal:offering_cutoff_date';
        }
        if ($request->filled('registration_cutoff_date')) {
            $rules['advisor_approval_cutoff_date'][] = 'after_or_equal:registration_cutoff_date';
        }

        $input = $request->only(array_keys($rules));
        foreach ($input as $key => $value) {
            if (is_string($value) && preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $value)) {
                $date = DateTimeImmutable::createFromFormat('!d/m/Y', $value);
                if ($date && $date->format('d/m/Y') === $value) {
                    $input[$key] = $date->format('Y-m-d');
                }
            }
        }
        $data = validator($input, $rules, [
            '*.date_format' => 'Enter a valid date in dd/mm/yyyy format.',
        ])->validate();

        Setting::put(RegistrationSchedule::OFFERING_CUTOFF_KEY, ($data['offering_cutoff_date'] ?? null) ?: null);
        Setting::put(RegistrationSchedule::REGISTRATION_CUTOFF_KEY, ($data['registration_cutoff_date'] ?? null) ?: null);
        if (array_key_exists('advisor_approval_cutoff_date', $data)) {
            Setting::put(RegistrationSchedule::ADVISOR_APPROVAL_CUTOFF_KEY, $data['advisor_approval_cutoff_date'] ?: null);
        }

        return back()->with('status', 'Registration schedule updated.');
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        $config = $this->resolve($type);
        $request->validate($this->uniqueRules($config['rules'], $type));

        $config['model']::create($this->payload($request, $config['rules']));

        return back()->with('status', $config['label'].' record created.');
    }

    public function update(Request $request, string $type, int $id): RedirectResponse
    {
        $config = $this->resolve($type);
        $record = $config['model']::findOrFail($id);

        $rules = $this->uniqueRules($config['rules'], $type, $record->getKey());

        // Codes stay unique across the collection.
        foreach (['code'] as $field) {
            if (isset($rules[$field])) {
                $rules[$field] = ['required', 'string', 'max:60', Rule::unique($record->getTable(), $field)->ignore($record->getKey())];
            }
        }

        $request->validate($rules);
        $record->update($this->payload($request, $config['rules']));

        return back()->with('status', $config['label'].' record updated.');
    }

    public function destroy(string $type, int $id): RedirectResponse
    {
        $config = $this->resolve($type);
        $config['model']::findOrFail($id)->delete();

        return back()->with('status', $config['label'].' record deleted.');
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    protected function uniqueRules(array $rules, string $type, ?int $ignore = null): array
    {
        $model = $this->types[$type]['model'];
        $table = (new $model)->getTable();

        if (isset($rules['code'])) {
            $unique = Rule::unique($table, 'code');
            if ($ignore) {
                $unique->ignore($ignore);
            }
            $rules['code'] = ['required', 'string', 'max:60', $unique];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    protected function payload(Request $request, array $rules): array
    {
        return collect(array_keys($rules))
            ->mapWithKeys(fn ($key) => [$key => $request->input($key)])
            ->all();
    }

    /**
     * @return array{label:string, model:class-string, rules:array<string,mixed>}
     */
    protected function resolve(string $type): array
    {
        abort_unless(array_key_exists($type, $this->types), 404, 'Unknown configuration type.');

        return $this->types[$type];
    }
}
