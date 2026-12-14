<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class StudentRegistrationResetController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, User $student): RedirectResponse
    {
        abort_unless($student->role === User::ROLE_STUDENT, 404);
        $session = Setting::get('active_session', '2025/2026');
        $semester = Setting::get('active_semester', '1');
        $data = $request->validate([
            'confirm_reset' => ['required', 'accepted'],
            'session' => ['required', 'string', Rule::in([$session])],
            'semester' => ['required', 'string', Rule::in([$semester])],
            'return_to' => ['nullable', Rule::in(['dashboard', 'students', 'by-advisor', 'registration'])],
            'return_filters' => ['nullable', 'array:search,program_id,advisor_id,page,advisor'],
            'return_filters.search' => ['nullable', 'string', 'max:255'],
            'return_filters.program_id' => ['nullable', 'integer', 'min:1'],
            'return_filters.advisor_id' => ['nullable', 'string', 'max:255'],
            'return_filters.advisor' => ['nullable', 'string', 'max:255'],
            'return_filters.page' => ['nullable', 'integer', 'min:1'],
        ], [
            'confirm_reset.accepted' => 'Please confirm that all current-term registrations, including approved courses, will be removed.',
            'session.in' => 'The active term has changed. Search for the student again before resetting.',
            'semester.in' => 'The active term has changed. Search for the student again before resetting.',
        ]);

        $counts = DB::transaction(function () use ($student, $session, $semester) {
            $lockedStudent = User::whereKey($student->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedStudent->role === User::ROLE_STUDENT, 404);
            $submissions = $lockedStudent->registrationSubmissions()->where('session', $session)->where('semester', $semester);
            $submissions->lockForUpdate()->get();
            $registrations = $lockedStudent->preRegistrations()->where('session', $session)->where('semester', $semester);
            $registrations->lockForUpdate()->get();

            return [
                'registrations' => $registrations->delete(),
                'submissions' => $submissions->delete(),
            ];
        });

        Log::notice('Student registration reset by administrator.', [
            'admin_id' => $request->user()->id, 'student_id' => $student->id,
            'session' => $session, 'semester' => $semester, ...$counts,
        ]);

        $returnRoute = match ($data['return_to'] ?? null) {
            'students' => 'admin.students.index',
            'by-advisor' => 'admin.students.by-advisor',
            'registration' => 'admin.students.registration.edit',
            default => 'admin.dashboard',
        };

        return redirect()->route(
            $returnRoute,
            match ($returnRoute) {
                'admin.students.registration.edit' => [
                    'student' => $student, ...($request->boolean('embedded') ? ['embedded' => 1] : []),
                ],
                'admin.dashboard' => ['reset_matric' => $student->student_id],
                default => $data['return_filters'] ?? [],
            },
        )
            ->with('status', $student->name."'s registration for ".$session.' · Semester '.$semester.' was reset ('.$counts['registrations'].' course registration(s) removed). Study plan and other terms were kept.');
    }
}
