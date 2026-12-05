<?php

namespace App\Console\Commands;

use App\Models\CourseOfferingExceptionRequest;
use App\Models\User;
use App\Services\CourseOfferingExceptionWorkflowService;
use App\Support\ExceptionalOpeningWorkflow;
use Illuminate\Console\Command;
use Throwable;

/**
 * One-time catch-up after the administrative VP's approval of exceptional
 * openings was retired. Current requests that were waiting on (or returned by)
 * the administrative VP are re-evaluated on the scientific review alone:
 * scientifically approved ones open the course, the rest go back to the
 * scientific VP's queue. Dry run by default; --apply writes, and needs --actor.
 */
final class RetireAdministrativeExceptionalOpeningReview extends Command
{
    protected $signature = 'exceptional-openings:retire-administrative-review
        {--apply : Write the changes (default is a dry run)}
        {--actor= : user_id recorded on the audit events (required with --apply)}';

    protected $description = 'Re-evaluate open exceptional-opening requests on the scientific review alone, now that the administrative approval is retired.';

    public function handle(CourseOfferingExceptionWorkflowService $workflow): int
    {
        $apply = (bool) $this->option('apply');
        $actor = $this->option('actor') !== null ? User::query()->find((int) $this->option('actor')) : null;
        if ($apply && $actor === null) {
            $this->error('--apply needs --actor=<user_id> of an existing account (recorded on the audit events).');

            return self::FAILURE;
        }

        $ids = CourseOfferingExceptionRequest::query()
            ->where('current_slot', 1)
            ->whereNull('materialized_at')
            ->whereIn('status', [
                ExceptionalOpeningWorkflow::STATUS_SUBMITTED,
                ExceptionalOpeningWorkflow::STATUS_RETURNED,
                ExceptionalOpeningWorkflow::STATUS_APPROVED,
            ])
            ->orderBy('course_offering_exception_request_id')
            ->pluck('course_offering_exception_request_id');

        $this->info(($apply ? 'Applying' : 'Dry run').': '.$ids->count().' open request(s).');
        $counts = [];
        foreach ($ids as $id) {
            try {
                $result = $workflow->reconcileWithoutAdministrativeReview((int) $id, $actor ?? new User(), $apply);
            } catch (Throwable $exception) {
                $result = 'error:'.class_basename($exception).': '.$exception->getMessage();
            }
            $counts[$result] = ($counts[$result] ?? 0) + 1;
            if ($result !== 'unchanged') {
                $this->line("request #{$id}: {$result}");
            }
        }

        ksort($counts);
        $this->table(['result', 'requests'], collect($counts)->map(fn (int $count, string $result) => [$result, $count])->values()->all());
        if (! $apply) {
            $this->comment('Nothing was written. Re-run with --apply --actor=<user_id> to apply.');
        }

        return self::SUCCESS;
    }
}
