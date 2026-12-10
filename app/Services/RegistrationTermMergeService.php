<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Administrative data repair, not part of the normal registration workflow.
 * Registration conflicts retain the source row, including its approval history.
 */
class RegistrationTermMergeService
{
    public function run(string $session, string $from, string $to, bool $apply = false, bool $activate = false, ?string $expectedHash = null): array
    {
        if ($from === $to || ! in_array($from, ['1', '2', '3'], true) || ! in_array($to, ['1', '2', '3'], true)) {
            throw new RuntimeException('Choose two different valid semesters.');
        }

        return DB::transaction(function () use ($session, $from, $to, $apply, $activate, $expectedHash): array {
            $tables = [];
            foreach (['offerings', 'pre_registrations', 'registration_submissions', 'course_offering_requests'] as $table) {
                $tables[$table] = DB::table($table)->where('session', $session)
                    ->whereIn('semester', [$from, $to])->orderBy('id')->lockForUpdate()->get();
            }
            foreach (['offering_groups', 'offering_sections'] as $table) {
                $tables[$table] = DB::table($table)->whereIn('offering_id', $tables['offerings']->pluck('id'))
                    ->orderBy('id')->lockForUpdate()->get();
            }
            $tables['settings'] = DB::table('settings')->whereIn('key', ['active_session', 'active_semester'])
                ->orderBy('id')->lockForUpdate()->get();

            $offerings = $tables['offerings']->keyBy('id');
            $targetOfferings = $tables['offerings']->where('semester', $to)->keyBy('course_id');
            $regs = $tables['pre_registrations'];
            $source = $regs->where('semester', $from);
            foreach ($regs as $row) {
                $offering = $offerings->get($row->offering_id);
                if (! $offering || $offering->semester !== $row->semester || $offering->session !== $row->session) {
                    throw new RuntimeException('A registration does not match its offering term.');
                }
            }
            $target = $regs->where('semester', $to)->keyBy(fn ($r) => $r->user_id.'|'.$offerings[$r->offering_id]->course_id);
            $this->assertUnique($tables['offerings'], fn ($o) => $o->semester.'|'.$o->course_id);
            $this->assertUnique($regs, fn ($r) => $r->semester.'|'.$r->user_id.'|'.$offerings[$r->offering_id]->course_id);

            $sourceOfferingIds = $source->pluck('offering_id')->unique();
            $missing = $tables['offerings']->whereIn('id', $sourceOfferingIds)
                ->reject(fn ($o) => $targetOfferings->has($o->course_id));
            $blocked = DB::table('courses')->whereIn('id', $source->map(fn ($r) => $offerings[$r->offering_id]->course_id))
                ->where('course_type_code', 'CT07A')->exists();
            if ($blocked) {
                throw new RuntimeException('Source registrations contain CT07A slots; resolve these before merging.');
            }
            foreach ($source as $row) {
                $match = $targetOfferings->get($offerings[$row->offering_id]->course_id);
                if ($match && ! $match->is_offered) {
                    throw new RuntimeException('A destination offering is unpublished; resolve it before merging.');
                }
            }

            $requestTargets = $tables['course_offering_requests']->where('semester', $to)->keyBy(fn ($r) => $r->user_id.'|'.$r->course_id);
            $requestChoices = [];
            foreach ($tables['course_offering_requests']->where('semester', $from) as $row) {
                $other = $requestTargets->get($row->user_id.'|'.$row->course_id);
                $requestChoices[$row->id] = $this->requestWinner($row, $other);
            }
            $overlaps = $source->filter(fn ($r) => $target->has($r->user_id.'|'.$offerings[$r->offering_id]->course_id));
            $hash = hash('sha256', json_encode($tables, JSON_THROW_ON_ERROR));
            $report = [
                'session' => $session, 'from' => $from, 'to' => $to, 'snapshot_hash' => $hash,
                'source_registrations' => $source->count(), 'registration_overlaps' => $overlaps->count(),
                'registrations_to_move' => $source->count() - $overlaps->count(),
                'expected_target_registrations' => $target->count() + $source->count() - $overlaps->count(),
                'source_submissions' => $tables['registration_submissions']->where('semester', $from)->count(),
                'source_requests' => $tables['course_offering_requests']->where('semester', $from)->count(),
                'expected_target_submissions' => $tables['registration_submissions']->pluck('user_id')->unique()->count(),
                'expected_target_requests' => $tables['course_offering_requests']->map(fn ($r) => $r->user_id.'|'.$r->course_id)->unique()->count(),
                'target_requests_kept_for_progress' => collect($requestChoices)->filter(fn ($choice, $id) => $choice->id !== $id)->count(),
                'offerings_to_create' => $missing->pluck('course_id')->values()->all(),
                'applied' => false, 'backup' => null,
            ];
            if (! $apply) {
                return $report;
            }
            if ($expectedHash === null || ! hash_equals($hash, $expectedHash)) {
                throw new RuntimeException('Data changed or the preview hash is missing. Run a fresh preview first.');
            }
            if ($source->isEmpty() && $report['source_submissions'] === 0 && $report['source_requests'] === 0) {
                return $report;
            }

            // Refuse destructive consolidation if another table acquired a
            // reference to these rows since this repair was implemented.
            foreach (Schema::getTables() as $table) {
                foreach (Schema::getForeignKeys($table['name']) as $key) {
                    if (in_array($key['foreign_table'], ['pre_registrations', 'registration_submissions', 'course_offering_requests'], true)) {
                        throw new RuntimeException('Dependent rows in '.$table['name'].' require a separate merge policy.');
                    }
                }
            }

            $path = 'registration-merge-backups/'.now()->format('Ymd-His').'-'.Str::uuid().'.json';
            $json = json_encode([
                'created_at' => now()->toIso8601String(), 'database' => DB::connection()->getDatabaseName(),
                'policy' => 'source registrations and submissions win; preserve advanced request review; reopen mixed approvals',
                'preview' => $report, 'tables' => $tables,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $disk = Storage::disk('local');
            if (! $disk->put($path, $json) || ! hash_equals(hash('sha256', $json), hash('sha256', $disk->get($path)))) {
                throw new RuntimeException('Backup could not be written and verified; no data was merged.');
            }
            $disk->setVisibility($path, 'private');
            $report['backup'] = $disk->path($path);

            foreach ($missing as $offering) {
                $attributes = (array) $offering;
                unset($attributes['id']);
                $attributes['semester'] = $to;
                $newId = DB::table('offerings')->insertGetId($attributes);
                $targetOfferings->put($offering->course_id, (object) [...$attributes, 'id' => $newId]);
                foreach (['offering_groups', 'offering_sections'] as $table) {
                    foreach ($tables[$table]->where('offering_id', $offering->id) as $child) {
                        $attributes = (array) $child;
                        unset($attributes['id']);
                        $attributes['offering_id'] = $newId;
                        DB::table($table)->insert($attributes);
                    }
                }
            }
            foreach ($source as $row) {
                $courseId = $offerings[$row->offering_id]->course_id;
                $duplicate = $target->get($row->user_id.'|'.$courseId);
                if ($duplicate) {
                    DB::table('pre_registrations')->where('id', $duplicate->id)->delete();
                }
                DB::table('pre_registrations')->where('id', $row->id)
                    ->update(['semester' => $to, 'offering_id' => $targetOfferings[$courseId]->id]);
            }
            $this->moveSubmissions($tables['registration_submissions'], $from, $to);
            foreach ($tables['course_offering_requests']->where('semester', $from) as $row) {
                $other = $requestTargets->get($row->user_id.'|'.$row->course_id);
                $winner = $requestChoices[$row->id];
                if ($other && $winner->id === $other->id) {
                    DB::table('course_offering_requests')->where('id', $row->id)->delete();
                } else {
                    if ($other) {
                        DB::table('course_offering_requests')->where('id', $other->id)->delete();
                    }
                    DB::table('course_offering_requests')->where('id', $row->id)->update(['semester' => $to]);
                }
            }

            $affected = $source->pluck('user_id')
                ->merge($tables['registration_submissions']->where('semester', $from)->pluck('user_id'))
                ->merge($tables['course_offering_requests']->where('semester', $from)->pluck('user_id'))->unique();
            $unapproved = DB::table('pre_registrations')->where('session', $session)->where('semester', $to)
                ->whereIn('user_id', $affected)->where('status', '!=', 'approved')->pluck('user_id')->unique();
            $report['submissions_reopened'] = DB::table('registration_submissions')->where('session', $session)
                ->where('semester', $to)->whereIn('user_id', $unapproved)->where('status', 'approved')
                ->update([
                    'status' => 'submitted', 'reviewed_by' => null, 'reviewed_at' => null,
                    'note' => 'Reopened for advisor review after semester merge; individual course approvals are preserved.',
                    'updated_at' => now(),
                ]);

            foreach (['pre_registrations', 'registration_submissions', 'course_offering_requests'] as $table) {
                if (DB::table($table)->where('session', $session)->where('semester', $from)->exists()) {
                    throw new RuntimeException('Source rows remain; merge rolled back.');
                }
            }
            if (DB::table('pre_registrations')->where('session', $session)->where('semester', $to)->count() !== $report['expected_target_registrations']) {
                throw new RuntimeException('Registration totals do not reconcile; merge rolled back.');
            }
            foreach (['registration_submissions' => 'expected_target_submissions', 'course_offering_requests' => 'expected_target_requests'] as $table => $expected) {
                if (DB::table($table)->where('session', $session)->where('semester', $to)->count() !== $report[$expected]) {
                    throw new RuntimeException('Submission/request totals do not reconcile; merge rolled back.');
                }
            }
            if ($activate) {
                Setting::put('active_session', $session);
                Setting::put('active_semester', $to);
            }
            $report['applied'] = true;

            return $report;
        });
    }

    private function assertUnique(Collection $rows, callable $key): void
    {
        if ($rows->count() !== $rows->map($key)->unique()->count()) {
            throw new RuntimeException('Duplicate courses within a term require manual resolution.');
        }
    }

    private function moveSubmissions(Collection $rows, string $from, string $to): void
    {
        $targets = $rows->where('semester', $to)->keyBy('user_id');
        foreach ($rows->where('semester', $from) as $row) {
            if ($duplicate = $targets->get($row->user_id)) {
                DB::table('registration_submissions')->where('id', $duplicate->id)->delete();
            }
            DB::table('registration_submissions')->where('id', $row->id)->update(['semester' => $to]);
        }
    }

    private function requestWinner(object $source, ?object $target): object
    {
        if (! $target) {
            return $source;
        }
        $final = ['approved', 'rejected'];
        if (in_array($source->status, $final, true) && in_array($target->status, $final, true) && $source->status !== $target->status) {
            throw new RuntimeException('Conflicting final course-request decisions require manual resolution.');
        }
        // Never discard an extra-credit decision when preserving review progress.
        if (($source->extra_credit_status ?? null) !== ($target->extra_credit_status ?? null)
            || ($source->extra_credits ?? 0) !== ($target->extra_credits ?? 0)) {
            throw new RuntimeException('Overlapping requests have different extra-credit decisions.');
        }
        $rank = ['pending_advisor' => 0, 'pending_hod' => 1, 'approved' => 2, 'rejected' => 2];

        return $rank[$target->status] > $rank[$source->status] ? $target : $source;
    }
}
