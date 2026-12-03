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
        $request->validate([
            'confirm_reset' => ['required', 'accepted'],
            'session' => ['required', 'string', Rule::in([$session])],
            'semester' => ['required', 'string', Rule::in([$semester])],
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

        return redirect()->route('admin.dashboard', ['reset_matric' => $student->student_id])
            ->with('status', $student->name."'s registration for ".$session.' · Semester '.$semester.' was reset ('.$counts['registrations'].' course registration(s) removed). Study plan and other terms were kept.');
    }
}
