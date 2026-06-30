<?php

namespace Laravel\Horizon;

/**
 * The first-class set of stored job statuses.
 *
 * These constants are the only values ever written to a job's "status" field, so the
 * job state lives in one place instead of being repeated as string literals across the
 * repository, Lua scripts, controllers and front-end. The richer dashboard taxonomy
 * (Pending, Pending - Delayed, Pending Retry, Running, Orphaned, Completed, Failed) is
 * derived from these plus the job's delay / retry attributes.
 */
class JobStatus
{
    /**
     * The job is waiting for a worker (freshly pushed, released, or migrated).
     */
    const PENDING = 'pending';

    /**
     * The job has been picked up by a worker that is actively running it.
     */
    const RUNNING = 'running';

    /**
     * The job is was being run by a worker that is no longer alive.
     */
    const ORPHANED = 'orphaned';

    /**
     * The job finished successfully.
     */
    const COMPLETED = 'completed';

    /**
     * The job failed.
     */
    const FAILED = 'failed';
}
