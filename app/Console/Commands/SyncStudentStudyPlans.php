<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentStudyPlanSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('study-plans:sync-students {--student=* : Restrict to these matric numbers} {--apply : Back up and repair mismatched planning copies}')]
#[Description('Preview or safely repair students whose saved study plan belongs to a different curriculum')]
class SyncStudentStudyPlans extends Command
{
    public function handle(StudentStudyPlanSyncService $sync): int
    {
        $students = User::where('role', User::ROLE_STUDENT)
            ->when($this->option('student'), fn ($q) => $q->whereIn('student_id', $this->option('student')))
            ->whereHas('studyPlanEntries', fn ($q) => $q->whereNotNull('course_plan_id')
                ->where(fn ($q) => $q->whereColumn('course_plan_id', '!=', 'users.plan_id')->orWhereNull('users.plan_id')))
            ->with('plan')->orderBy('id')->get();
        $this->info($students->count().' mismatched student study plan(s).');
        foreach ($students as $student) {
            if (! $this->option('apply')) {
                $this->line($student->student_id.' -> '.($student->plan?->code ?? 'no plan'));
            } else {
                $report = $sync->synchronize($student);
                $this->line(json_encode($report, JSON_THROW_ON_ERROR));
            }
        }

        return self::SUCCESS;
    }
}
