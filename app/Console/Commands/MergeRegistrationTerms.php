<?php

namespace App\Console\Commands;

use App\Services\RegistrationTermMergeService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

#[Signature('registrations:merge-terms
    {session : Exact academic session}
    {from : Source semester, whose registration decisions take priority}
    {to : Destination semester}
    {--apply : Apply the merge; otherwise only preview}
    {--expected-hash= : Snapshot hash from a fresh preview}
    {--activate : Set the destination as the active term when applying}')]
#[Description('Back up and merge registration terms, preserving source course approvals and target-only courses')]
class MergeRegistrationTerms extends Command
{
    public function handle(RegistrationTermMergeService $merge): int
    {
        if ($this->option('apply') && ! app()->runningUnitTests() && ! app()->isDownForMaintenance()) {
            $this->error('Put the application in maintenance mode before applying a term merge.');

            return self::FAILURE;
        }
        try {
            $report = $merge->run(
                $this->argument('session'), $this->argument('from'), $this->argument('to'),
                (bool) $this->option('apply'), (bool) $this->option('activate'), $this->option('expected-hash'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if ($report['applied']) {
            Log::notice('Registration terms merged by administrative repair.', $report);
        }

        return self::SUCCESS;
    }
}
