<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\OrphanedJobs;
use Laravel\Horizon\Tests\IntegrationTest;

class OrphanedJobsTest extends IntegrationTest
{
    public function test_it_marks_a_running_job_as_orphaned_when_no_master_is_alive()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        Horizon::$currentSupervisor = 'host-a:default';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-1');
        } finally {
            Horizon::$currentSupervisor = null;
        }

        // No master supervisor is alive (simulating a host that has gone down), so the
        // worker that was running the job cannot be alive either.
        $orphaned = $this->app->make(OrphanedJobs::class)->monitor();

        $this->assertSame(['1'], $orphaned);
        $this->assertSame('orphaned', $repository->getJobs([1])[0]->status);
    }

    public function test_it_writes_an_orphaned_line_to_the_master_console()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'App\\Jobs\\SyncOrders']));

        Horizon::$currentSupervisor = 'host-a:default';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-1');
        } finally {
            Horizon::$currentSupervisor = null;
        }

        // A stand-in for the master that captures whatever is written to its output - the
        // real master forwards this to the same console as the worker RUNNING/DONE lines.
        $master = new class
        {
            public $lines = [];

            public function output($type, $line)
            {
                $this->lines[] = $line;
            }
        };

        $this->app->make(OrphanedJobs::class)->monitor($master);

        $this->assertCount(1, $master->lines);
        $this->assertStringContainsString('App\\Jobs\\SyncOrders', $master->lines[0]);
        $this->assertStringContainsString('ORPHANED', $master->lines[0]);
    }

    public function test_it_does_not_orphan_a_running_job_that_carries_no_owner_stamp()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);
        $repository->running('redis', 'default', $payload);

        $orphaned = $this->app->make(OrphanedJobs::class)->monitor();

        $this->assertSame([], $orphaned);
        $this->assertSame('running', $repository->getJobs([1])[0]->status);
    }

    public function test_it_does_not_orphan_a_job_whose_worker_is_still_published_by_a_live_supervisor()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        Horizon::$currentSupervisor = 'host-a:default';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-1');
        } finally {
            Horizon::$currentSupervisor = null;
        }

        // Age the reservation past the grace window so the worker-liveness check runs.
        Redis::connection('horizon')->hset($payload->id(), 'running_at', microtime(true) - 100);

        // Simulate a live master and a supervisor publishing worker-1 as alive.
        $now = now()->getTimestamp();
        $redis = Redis::connection('horizon');
        $redis->zadd('masters', $now, 'host-a');
        $redis->zadd('supervisors', $now, 'host-a:default');
        $redis->hmset('supervisor:host-a:default', [
            'name' => 'host-a:default', 'master' => 'host-a', 'pid' => 1,
            'status' => 'running', 'processes' => '{}', 'options' => '{}',
            'worker_ids' => json_encode(['worker-1']),
        ]);

        $orphaned = $this->app->make(OrphanedJobs::class)->monitor();

        $this->assertSame([], $orphaned);
        $this->assertSame('running', $repository->getJobs([1])[0]->status);
    }

    public function test_marking_orphaned_does_not_clobber_a_job_that_completed_since_the_scan()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        Horizon::$currentSupervisor = 'host-a:default';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-1');
        } finally {
            Horizon::$currentSupervisor = null;
        }

        // The job legitimately completes between the scan and the write.
        $repository->completed($payload);

        // The reconciler still tries to mark it orphaned using the worker it saw.
        $marked = $repository->markJobsAsOrphaned([['id' => 1, 'worker' => 'worker-1']]);

        $this->assertSame([], $marked);
        $this->assertSame('completed', $repository->getJobs([1])[0]->status);
    }

    public function test_marking_orphaned_does_not_clobber_a_job_re_running_by_a_new_worker()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        Horizon::$currentSupervisor = 'host-a:default';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-1');
            // The job is released and re-claimed by a different, live worker.
            $repository->running('redis', 'default', $payload, 'worker-2');
        } finally {
            Horizon::$currentSupervisor = null;
        }

        $marked = $repository->markJobsAsOrphaned([['id' => 1, 'worker' => 'worker-1']]);

        $this->assertSame([], $marked);
        $this->assertSame('running', $repository->getJobs([1])[0]->status);
        $this->assertSame('worker-2', $repository->getJobs([1])[0]->worker);
    }

    public function test_it_recovers_orphaned_jobs_when_recovery_is_enabled()
    {
        config(['horizon.orphaned_job_recovery' => true]);

        // Push and reserve a real job, stamped to a worker whose host is not alive.
        Horizon::$currentWorkerId = 'worker-1';
        Horizon::$currentSupervisor = 'host-a:default';

        try {
            $id = Queue::push(new Jobs\BasicJob);
            $queue = Queue::connection();
            $queue->pop();
        } finally {
            Horizon::$currentWorkerId = null;
            Horizon::$currentSupervisor = null;
        }

        $this->assertSame('running', Redis::connection('horizon')->hget($id, 'status'));

        // No master is alive, so the worker is gone: the job is orphaned and, with recovery
        // enabled, re-dispatched back onto its queue.
        $this->app->make(OrphanedJobs::class)->monitor();

        $this->assertSame('pending', Redis::connection('horizon')->hget($id, 'status'));
        $this->assertNotNull($queue->pop());
    }
}
