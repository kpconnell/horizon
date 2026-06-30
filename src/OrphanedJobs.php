<?php

namespace Laravel\Horizon;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Symfony\Component\Console\Terminal;

class OrphanedJobs
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The master supervisor repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\MasterSupervisorRepository
     */
    public $masters;

    /**
     * The supervisor repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\SupervisorRepository
     */
    public $supervisors;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queue;

    /**
     * Create a new orphaned jobs inspector instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\SupervisorRepository  $supervisors
     * @param  \Illuminate\Contracts\Queue\Factory  $queue
     * @return void
     */
    public function __construct(JobRepository $jobs, MasterSupervisorRepository $masters, SupervisorRepository $supervisors, QueueFactory $queue)
    {
        $this->jobs = $jobs;
        $this->masters = $masters;
        $this->supervisors = $supervisors;
        $this->queue = $queue;
    }

    /**
     * Find running jobs whose owning worker process is no longer alive and mark them as orphaned.
     *
     * @param  \Laravel\Horizon\MasterSupervisor|null  $master  The master, for console output.
     * @return array  The IDs of the jobs that were marked as orphaned.
     */
    public function monitor($master = null)
    {
        $liveMasters = $this->masters->names();
        $liveSupervisors = $this->liveSupervisors();
        $grace = static::grace();
        $now = microtime(true);

        $candidates = [];
        $found = [];

        foreach ($this->jobs->getRunning() as $job) {
            if (static::matches($job, $liveMasters, $liveSupervisors, $grace, $now)) {
                $candidates[] = ['id' => $job->id, 'worker' => $job->worker];
                $found[(string) $job->id] = $job;
            }
        }

        if (empty($candidates)) {
            return [];
        }

        $marked = $this->jobs->markJobsAsOrphaned($candidates);

        $recover = config('horizon.orphaned_job_recovery', false);

        foreach ($marked as $id) {
            $job = $found[(string) $id];

            if ($master) {
                $this->writeOutput($master, $job);
            }

            if ($recover) {
                $this->recover($job);
            }
        }

        return $marked;
    }

    /**
     * Write an orphaned-job line to the master's console output, in the worker's
     * two-column style so it sits alongside the RUNNING / DONE lines.
     *
     * @param  \Laravel\Horizon\MasterSupervisor  $master
     * @param  object  $job
     * @return void
     */
    protected function writeOutput($master, $job)
    {
        $name = (string) ($job->name ?: $job->id);

        $dots = max((new Terminal)->getWidth() - mb_strlen($name) - 34, 0);

        $master->output('info', sprintf(
            '  <fg=gray>%s</> %s %s <fg=red;options=bold>ORPHANED</>'.PHP_EOL,
            CarbonImmutable::now()->format('Y-m-d H:i:s'),
            $name,
            str_repeat('<fg=gray>.</>', $dots)
        ));
    }

    /**
     * Re-dispatch a confirmed-orphaned job back onto its queue so the work is recovered.
     *
     * @param  object  $job
     * @return void
     */
    protected function recover($job)
    {
        $connection = $this->queue->connection($job->connection);

        if (method_exists($connection, 'recover')) {
            $connection->recover(
                $job->queue, $job->payload, (int) config('horizon.orphaned_job_recovery_delay', 0)
            );
        }
    }

    /**
     * Get the live supervisors keyed by name, each mapped to its published live worker IDs.
     *
     * @return array
     */
    public function liveSupervisors()
    {
        $supervisors = [];

        foreach ($this->supervisors->all() as $supervisor) {
            $supervisors[$supervisor->name] = $supervisor->worker_ids ?? [];
        }

        return $supervisors;
    }

    /**
     * Determine whether the given running job record is orphaned.
     *
     * A job is orphaned when it is still running but the process running it is
     * no longer alive. The decision is made purely from the supplied live state, so it
     * may be evaluated anywhere and is never based on a (reusable) raw process ID.
     *
     * @param  object  $job
     * @param  array  $liveMasters
     * @param  array  $liveSupervisors  Live supervisor names mapped to their published worker IDs.
     * @param  int  $grace
     * @param  float  $now
     * @return bool
     */
    public static function matches($job, array $liveMasters, array $liveSupervisors, $grace, $now)
    {
        if (($job->status ?? null) !== JobStatus::RUNNING || empty($job->worker)) {
            return false;
        }

        // If the master that owns this job is no longer alive then the entire host -
        // and therefore the worker - is gone, so the job is orphaned regardless of
        // how recently it started running. This is the fast path for a host going down.
        $master = implode(':', explode(':', (string) $job->running_by, -1));

        if ($master !== '' && ! in_array($master, $liveMasters, true)) {
            return true;
        }

        // Otherwise the worker may have died while its supervisor stayed alive. We only
        // trust an absence from the published worker set once the grace window has passed
        // (to absorb the lag before a fresh worker's ID is published) AND the owning
        // supervisor is itself live and publishing - so an empty or partial supervisor
        // view can never falsely orphan a job whose worker is actively processing it.
        if (isset($job->running_at)
            && ($now - (float) $job->running_at) >= $grace
            && array_key_exists((string) $job->running_by, $liveSupervisors)) {
            return ! in_array($job->worker, $liveSupervisors[(string) $job->running_by], true);
        }

        return false;
    }

    /**
     * The number of seconds a job must be running before its worker liveness is trusted.
     *
     * @return int
     */
    public static function grace()
    {
        return (int) config('horizon.orphaned_job_grace', 30);
    }
}
