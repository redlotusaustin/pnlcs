<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Watch the queue for the two failures that are otherwise completely silent.
 *
 * 1. A job that threw instead of refusing. A provisioning *refusal* is already
 *    covered - the service stays pending, pnlcs:module-queue retries it and
 *    staff are told - but an exception in the job wrapper (serialisation, OOM,
 *    a timeout kill) lands in failed_jobs with nobody looking at it.
 *
 * 2. A queue nobody is working. Found the hard way on 2026-11-25: the scheduled
 *    worker had been running every minute against the `sync` connection, which
 *    has no backing store, so it processed nothing and reported success for as
 *    long as the schedule had existed. A dead worker and an idle one look
 *    identical from the outside - a job sitting unclaimed is the only signal.
 *
 * Both checks are deliberately cheap: two indexed counts against small tables,
 * so this can run often without being a load source of its own.
 */
class QueueHealthCommand extends Command
{
    protected $signature = 'pnlcs:queue-health
        {--stale=15 : minutes an unclaimed job may wait before it is an alert}';

    protected $description = 'Alert on failed queued jobs and on queues nothing is working';

    public function handle(): int
    {
        $this->checkFailed();
        $this->checkUnclaimed((int) $this->option('stale'));

        return self::SUCCESS;
    }

    /**
     * Alert when failed_jobs grows. Rows already reported are not re-reported,
     * or every run would repeat the same failure until someone cleared it.
     */
    private function checkFailed(): void
    {
        $count = DB::table('failed_jobs')->count();
        $seen = (int) Cache::get('queue-health.failed-seen', 0);

        if ($count <= $seen) {
            // The count falls when somebody prunes or retries the table. Follow
            // it down so the next genuine failure is noticed again.
            if ($count < $seen) {
                Cache::forever('queue-health.failed-seen', $count);
            }

            return;
        }

        $new = $count - $seen;
        $job = $this->jobName(DB::table('failed_jobs')->orderByDesc('failed_at')->first());

        Log::error("Queue: {$new} job(s) failed with an exception", [
            'failed_jobs_total' => $count,
            'latest_job' => $job,
        ]);

        $this->alert_operator('queue.jobs_failed', 'Queued job failed',
            "{$new} queued job(s) threw an exception and are sitting in failed_jobs "
            ."({$count} total). Most recent: {$job}.\n\n"
            ."Inspect with 'php artisan queue:failed'; retry with 'php artisan queue:retry all'.\n"
            ."A provisioning *refusal* is not this: that path leaves the service pending and "
            ."pnlcs:module-queue retries it. This is the job itself throwing.");

        Cache::forever('queue-health.failed-seen', $count);
        $this->error("{$new} newly failed job(s); {$count} total");
    }

    /**
     * Alert when a job sits unclaimed, which is the signal that no worker is
     * consuming that queue - a misnamed --queue flag, a stopped service, or a
     * connection with no backing store.
     */
    private function checkUnclaimed(int $minutes): void
    {
        $cutoff = now()->subMinutes(max(1, $minutes))->getTimestamp();

        $rows = DB::table('jobs')
            ->where('attempts', 0)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $cutoff)
            ->selectRaw('queue, COUNT(*) as pending, MIN(available_at) as oldest')
            ->groupBy('queue')
            ->get();

        foreach ($rows as $row) {
            $age = (int) round((time() - (int) $row->oldest) / 60);

            // One alert per queue per hour. A stuck queue stays stuck, and
            // repeating on every run would bury the first report.
            if (! Cache::add("queue-health.unclaimed.{$row->queue}", true, 3600)) {
                continue;
            }

            Log::error("Queue '{$row->queue}' has unclaimed jobs; nothing appears to be working it", [
                'queue' => $row->queue,
                'pending' => $row->pending,
                'oldest_minutes' => $age,
            ]);

            $this->alert_operator('queue.not_consumed',
                "Queue '{$row->queue}' is not being worked",
                "{$row->pending} job(s) on queue '{$row->queue}' have waited {$age} minute(s) "
                ."unclaimed, which means nothing is consuming that queue.\n\n"
                ."Expected workers: the scheduled one takes --queue=default; "
                ."pnlcs-queue-long.service takes --queue=long. A job dispatched to any other "
                ."queue name has no worker at all.\n"
                ."Check: systemctl status pnlcs-queue-long, and 'php artisan schedule:list | grep queue'.");

            $this->error("queue '{$row->queue}': {$row->pending} unclaimed, oldest {$age}m");
        }
    }

    /**
     * Mail is the delivery path, not NotificationService.
     *
     * This installation has **no** notification providers and **no** rules — not
     * even for the pre-existing module.failed_permanently event — so
     * NotificationService::dispatch() is a no-op here and an alert sent only
     * that way reaches nobody. RegistrarBalanceCheckCommand already settled this
     * ("No rules configured yet - the email above is the delivery path"); this
     * follows the same shape so there is one pattern to change if rules ever
     * get configured.
     */
    private function alert_operator(string $event, string $subject, string $body): void
    {
        $to = (string) (Setting::get('QueueHealthAlertEmail') ?: Setting::get('SystemEmailAddress'));

        if ($to === '') {
            $this->warn('No address to warn: set SystemEmailAddress. Alert is in the log only.');
        } else {
            try {
                Mail::raw($body, fn ($m) => $m->to($to)->subject($subject));
                $this->info("Alert mailed to {$to}.");
            } catch (\Throwable $e) {
                Log::error('Queue health alert could not be mailed: '.$e->getMessage());
                $this->error('Could not send the alert: '.$e->getMessage());
            }
        }

        try {
            app(NotificationService::class)->dispatch($event, [
                'event_type' => $event,
                'subject' => $subject,
                'message' => $body,
            ]);
        } catch (\Throwable) {
            // No rules configured yet - the email above is the delivery path.
        }
    }

    private function jobName(?object $row): string
    {
        if (! $row) {
            return 'unknown';
        }

        $payload = json_decode($row->payload ?? '{}', true) ?: [];

        return $payload['displayName'] ?? $payload['job'] ?? 'unknown';
    }
}
