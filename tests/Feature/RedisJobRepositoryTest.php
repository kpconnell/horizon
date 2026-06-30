<?php

namespace Laravel\Horizon\Tests\Feature;

use Exception;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\IntegrationTest;
use Throwable;

class RedisJobRepositoryTest extends IntegrationTest
{
    public function test_it_can_find_a_failed_job_by_its_id()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->failed(new Exception('Failed Job'), 'redis', 'default', $payload);

        $this->assertSame('1', $repository->findFailed(1)->id);
    }

    public function test_it_will_not_find_a_failed_job_if_the_job_has_not_failed()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);

        $this->assertNull($repository->findFailed(1));
    }

    public function test_it_saves_microseconds_as_a_float_and_disregards_the_locale()
    {
        $originalLocale = setlocale(LC_NUMERIC, 0);

        setlocale(LC_NUMERIC, 'fr_FR');

        try {
            $repository = $this->app->make(JobRepository::class);
            $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload);

            $result = $repository->getRecent()[0];

            $this->assertStringNotContainsString(',', $result->running_at);
        } catch (Exception $e) {
            setlocale(LC_NUMERIC, $originalLocale);

            throw $e;
        } catch (Throwable $e) {
            setlocale(LC_NUMERIC, $originalLocale);

            throw $e;
        }
    }

    public function test_it_removes_recent_jobs_when_queue_is_purged()
    {
        $repository = $this->app->make(JobRepository::class);

        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => 1, 'displayName' => 'first'])));
        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => 2, 'displayName' => 'second'])));
        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => 3, 'displayName' => 'third'])));
        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => 4, 'displayName' => 'fourth'])));
        $repository->pushed('horizon', 'email-processing', new JobPayload(json_encode(['id' => 5, 'displayName' => 'fifth'])));

        $repository->completed(new JobPayload(json_encode(['id' => 1, 'displayName' => 'first'])));
        $repository->completed(new JobPayload(json_encode(['id' => 2, 'displayName' => 'second'])));

        $this->assertEquals(3, $repository->purge('email-processing'));
        $this->assertEquals(2, $repository->countRecent());
        $this->assertEquals(0, $repository->countPending());
        $this->assertEquals(2, $repository->countCompleted());

        $recent = collect($repository->getRecent());
        $this->assertNotNull($recent->firstWhere('id', 1));
        $this->assertNotNull($recent->firstWhere('id', 2));
        $this->assertCount(2, $repository->getJobs([1, 2, 3, 4, 5]));
    }

    public function test_it_will_delete_a_failed_job()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->failed(new Exception('Failed Job'), 'redis', 'default', $payload);

        $result = $repository->deleteFailed(1);

        $this->assertSame(1, $result);
        $this->assertNull($repository->findFailed(1));
    }

    public function test_it_will_not_delete_a_job_if_the_job_has_not_failed()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);

        $result = $repository->deleteFailed(1);

        $this->assertSame(0, $result);
        $this->assertSame('1', $repository->getRecent()[0]->id);
    }

    public function test_it_stores_delay_when_job_is_released()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);
        $repository->running('redis', 'default', $payload);
        $repository->released('redis', 'default', $payload, 60);

        $job = $repository->getJobs([1])[0];

        $this->assertSame('pending', $job->status);
        $this->assertSame('60', $job->delay);
    }

    public function test_it_clears_delay_when_job_is_migrated()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);
        $repository->running('redis', 'default', $payload);
        $repository->released('redis', 'default', $payload, 60);
        $repository->migrated('redis', 'default', collect([$payload]));

        $job = $repository->getJobs([1])[0];

        $this->assertSame('pending', $job->status);
        $this->assertSame('0', $job->delay);
    }

    public function test_it_stamps_the_owning_worker_on_running_jobs()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        Horizon::$currentSupervisor = 'horizon-host:supervisor-1';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-id-123');
        } finally {
            Horizon::$currentSupervisor = null;
        }

        $job = $repository->getJobs([1])[0];

        $this->assertSame('running', $job->status);
        $this->assertSame('worker-id-123', $job->worker);
        $this->assertSame('horizon-host:supervisor-1', $job->running_by);
        $this->assertSame((string) getmypid(), $job->worker_pid);
    }

    public function test_it_does_not_stamp_an_owner_when_no_worker_is_given()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);
        $repository->running('redis', 'default', $payload);

        $job = $repository->getJobs([1])[0];

        $this->assertSame('running', $job->status);
        $this->assertEmpty($job->worker);
        $this->assertEmpty($job->running_by);
    }

    public function test_it_clears_the_owning_worker_when_a_job_is_released()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        Horizon::$currentSupervisor = 'horizon-host:supervisor-1';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-id-123');
            $repository->released('redis', 'default', $payload, 60);
        } finally {
            Horizon::$currentSupervisor = null;
        }

        $job = $repository->getJobs([1])[0];

        $this->assertSame('pending', $job->status);
        $this->assertSame('', $job->worker);
        $this->assertSame('', $job->running_by);
    }

    public function test_it_clears_the_owning_worker_when_a_job_is_migrated()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        Horizon::$currentSupervisor = 'horizon-host:supervisor-1';

        try {
            $repository->pushed('redis', 'default', $payload);
            $repository->running('redis', 'default', $payload, 'worker-id-123');
            $repository->migrated('redis', 'default', collect([$payload]));
        } finally {
            Horizon::$currentSupervisor = null;
        }

        $job = $repository->getJobs([1])[0];

        $this->assertSame('pending', $job->status);
        $this->assertSame('', $job->worker);
    }

    public function test_running_job_record_has_no_expiry_so_it_survives_an_outage()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'default', $payload);

        // A pending job carries the GC expiry - it may have been dispatched to a dead
        // queue and never run, so it must not leak.
        $this->assertGreaterThan(0, Redis::connection('horizon')->ttl($payload->id()));

        $repository->running('redis', 'default', $payload, 'worker-1');

        // A running job must NOT expire: if its worker dies and Horizon is down past the
        // GC window, the record still has to be there for the orphan scan to find on
        // restart. -1 = persistent / no expiry.
        $this->assertSame(-1, Redis::connection('horizon')->ttl($payload->id()));

        // Once it goes back to pending, the GC clock restarts.
        $repository->released('redis', 'default', $payload);
        $this->assertGreaterThan(0, Redis::connection('horizon')->ttl($payload->id()));
    }

    public function test_purging_a_queue_clears_running_jobs_from_the_index()
    {
        $repository = $this->app->make(JobRepository::class);
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo']));

        $repository->pushed('redis', 'sales', $payload);
        $repository->running('redis', 'sales', $payload, 'worker-1');

        $this->assertSame(['1'], Redis::connection('horizon')->zrange('running_jobs', 0, -1));

        $repository->purge('sales');

        // Purging a queue deletes the job hash; it must also drop the running_jobs index
        // entry, or the orphan scan is left with a ghost pointing at a deleted record.
        $this->assertEmpty(Redis::connection('horizon')->zrange('running_jobs', 0, -1));
        $this->assertEmpty($repository->getRunning());
    }
}
