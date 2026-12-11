<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class StudentStudyPlanSyncService
{
    public function needsSync(User $student): bool
    {
        return $student->isStudent() && $student->studyPlanEntries()->whereNotNull('course_plan_id')
            ->when($student->plan_id !== null, fn ($q) => $q->where('course_plan_id', '!=', $student->plan_id))
            ->exists();
    }

    /**
     * Replace the active planning copy, not registration or request history.
     * The complete old copy is archived before any rows are replaced.
     */
    public function synchronize(User $student, bool $force = false): ?array
    {
        if (! $student->isStudent() || (! $force && ! $this->needsSync($student))) {
            return null;
        }

        $report = DB::transaction(function () use ($student, $force) {
            $locked = User::whereKey($student->id)->lockForUpdate()->firstOrFail();
            if (! $force && ! $this->needsSync($locked)) {
                return null;
            }
            $entries = $locked->studyPlanEntries()->orderBy('id')->lockForUpdate()->get();
            $locked->load('plan.program');
            $backup = null;
            if ($entries->isNotEmpty()) {
                $backup = 'study-plan-backups/'.now()->format('Ymd-His').'-'.Str::uuid().'.json';
                $json = json_encode([
                    'created_at' => now()->toIso8601String(), 'student_id' => $locked->id,
                    'target_plan_id' => $locked->plan_id,
                    'previous_plan_ids' => $entries->pluck('course_plan_id')->unique()->values()->all(),
                    'previous_review' => $locked->only(['plan_status', 'plan_submitted_at', 'plan_reviewed_by', 'plan_review_note']),
                    'entries' => $entries->map(fn ($entry) => $entry->getAttributes())->all(),
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                $disk = Storage::disk('local');
                if (! $disk->put($backup, $json) || ! hash_equals(hash('sha256', $json), hash('sha256', $disk->get($backup)))) {
                    throw new RuntimeException('The old study plan could not be backed up. No plan entries were replaced.');
                }
                $disk->setVisibility($backup, 'private');
            }

            $locked->studyPlanEntries()->delete();
            $attributes = [
                'plan_status' => 'draft', 'plan_submitted_at' => null,
                'plan_reviewed_by' => null, 'plan_review_note' => null,
            ];
            if ($locked->plan) {
                $attributes['program_id'] = $locked->plan->program_id;
                $attributes['department_id'] = $locked->plan->program?->department_id;
            }
            $locked->forceFill($attributes)->saveQuietly();
            $locked->unsetRelation('studyPlanEntries');
            $plans = app(StudyPlanService::class);
            $newEntries = $plans->entriesFor($locked);
            $progress = $entries->whereNotNull('course_id')->groupBy('course_id')
                ->map(fn ($rows) => $rows->sortBy(fn ($entry) => match ($entry->status) {
                    'COMPLETED' => 0, 'EXEMPTED' => 1, default => 2,
                })->first());
            $electiveIds = $plans->electiveCoursesFor($locked)->pluck('id');
            foreach ($newEntries as $entry) {
                // Carry a selected elective only if its slot and course are
                // both still valid in the newly assigned curriculum.
                $choice = $entries->first(fn ($old) => $old->elective_slot_id !== null
                    && $old->elective_slot_id === $entry->course_id && $electiveIds->contains($old->course_id));
                if ($choice) {
                    $entry->update([
                        'elective_slot_id' => $entry->course_id, 'course_id' => $choice->course_id,
                        'status' => $choice->status,
                    ]);
                } elseif ($old = $progress->get($entry->course_id)) {
                    $entry->update(['status' => $old->status]);
                }
            }

            return [
                'student_id' => $locked->id, 'plan_id' => $locked->plan_id,
                'previous_plan_ids' => $entries->pluck('course_plan_id')->unique()->values()->all(),
                'old_entries' => $entries->count(), 'new_entries' => $newEntries->count(),
                'backup' => $backup,
            ];
        });
        if ($report !== null) {
            $student->refresh();
            Log::notice('Student study plan synchronized with assigned curriculum.', $report);
        }

        return $report;
    }
}
