<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\OrphanedJobs;
use Laravel\Horizon\Tests\UnitTest;

class OrphanedJobsTest extends UnitTest
{
    /**
     * Build a fake reserved job record.
     *
     * @param  array  $attributes
     * @return object
     */
    protected function job(array $attributes = [])
    {
        return (object) array_merge([
            'id' => '1',
            'status' => 'reserved',
            'worker' => 'worker-1',
            'reserved_by' => 'host-a:default',
            'reserved_at' => 1000.0,
        ], $attributes);
    }

    public function test_a_running_job_with_a_live_owner_is_not_orphaned()
    {
        $this->assertFalse(OrphanedJobs::matches(
            $this->job(), ['host-a'], ['host-a:default' => ['worker-1']], 30, 2000.0
        ));
    }

    public function test_a_job_is_orphaned_when_its_master_is_not_alive()
    {
        // Reserved a moment ago (within the grace window), but a dead master means
        // the entire host is gone, so the job is orphaned immediately.
        $this->assertTrue(OrphanedJobs::matches(
            $this->job(['reserved_at' => 1999.0]), [], ['host-a:default' => ['worker-1']], 30, 2000.0
        ));
    }

    public function test_a_job_is_orphaned_when_its_worker_is_gone_from_a_live_supervisor_after_grace()
    {
        $this->assertTrue(OrphanedJobs::matches(
            $this->job(['reserved_at' => 1000.0]), ['host-a'], ['host-a:default' => ['another-worker']], 30, 2000.0
        ));
    }

    public function test_a_job_is_not_orphaned_when_its_worker_is_gone_but_still_within_grace()
    {
        $this->assertFalse(OrphanedJobs::matches(
            $this->job(['reserved_at' => 1990.0]), ['host-a'], ['host-a:default' => ['another-worker']], 30, 2000.0
        ));
    }

    public function test_a_job_is_not_orphaned_when_its_supervisor_is_absent_from_the_live_view()
    {
        // Master alive, grace elapsed, but the owning supervisor is not in the (possibly
        // partial/empty) live view - we must not trust the absence and orphan a job whose
        // worker may still be processing it.
        $this->assertFalse(OrphanedJobs::matches(
            $this->job(['reserved_at' => 1000.0]), ['host-a'], [], 30, 2000.0
        ));
    }

    public function test_a_job_without_a_worker_stamp_is_never_orphaned()
    {
        $this->assertFalse(OrphanedJobs::matches(
            $this->job(['worker' => '']), [], [], 30, 2000.0
        ));
    }

    public function test_a_job_that_is_not_reserved_is_never_orphaned()
    {
        $this->assertFalse(OrphanedJobs::matches(
            $this->job(['status' => 'pending']), [], [], 30, 2000.0
        ));
    }
}
