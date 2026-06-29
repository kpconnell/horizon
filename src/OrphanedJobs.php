<?php

namespace Laravel\Horizon;

use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;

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
     * Create a new orphaned jobs inspector instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\SupervisorRepository  $supervisors
     * @return void
     */
    public function __construct(JobRepository $jobs, MasterSupervisorRepository $masters, SupervisorRepository $supervisors)
    {
        $this->jobs = $jobs;
        $this->masters = $masters;
        $this->supervisors = $supervisors;
    }

    /**
     * Find reserved jobs whose owning worker process is no longer alive and mark them as orphaned.
     *
     * @return array  The IDs of the jobs that were marked as orphaned.
     */
    public function monitor()
    {
        $liveMasters = $this->masters->names();
        $liveSupervisors = $this->liveSupervisors();
        $grace = static::grace();
        $now = microtime(true);

        $candidates = [];

        foreach ($this->jobs->getReserved() as $job) {
            if (static::matches($job, $liveMasters, $liveSupervisors, $grace, $now)) {
                $candidates[] = ['id' => $job->id, 'worker' => $job->worker];
            }
        }

        return empty($candidates) ? [] : $this->jobs->markJobsAsOrphaned($candidates);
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
     * Determine whether the given reserved job record is orphaned.
     *
     * A job is orphaned when it is still reserved but the process that reserved it is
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
        if (($job->status ?? null) !== 'reserved' || empty($job->worker)) {
            return false;
        }

        // If the master that owns this job is no longer alive then the entire host -
        // and therefore the worker - is gone, so the job is orphaned regardless of
        // how recently it was reserved. This is the fast path for a host going down.
        $master = implode(':', explode(':', (string) $job->reserved_by, -1));

        if ($master !== '' && ! in_array($master, $liveMasters, true)) {
            return true;
        }

        // Otherwise the worker may have died while its supervisor stayed alive. We only
        // trust an absence from the published worker set once the grace window has passed
        // (to absorb the lag before a fresh worker's ID is published) AND the owning
        // supervisor is itself live and publishing - so an empty or partial supervisor
        // view can never falsely orphan a job whose worker is actively processing it.
        if (isset($job->reserved_at)
            && ($now - (float) $job->reserved_at) >= $grace
            && array_key_exists((string) $job->reserved_by, $liveSupervisors)) {
            return ! in_array($job->worker, $liveSupervisors[(string) $job->reserved_by], true);
        }

        return false;
    }

    /**
     * The number of seconds a job must be reserved before its worker liveness is trusted.
     *
     * @return int
     */
    public static function grace()
    {
        return (int) config('horizon.orphaned_job_grace', 30);
    }
}
