<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobRunning;
use Laravel\Horizon\Horizon;

class MarkJobAsRunning
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return void
     */
    public function __construct(JobRepository $jobs)
    {
        $this->jobs = $jobs;
    }

    /**
     * Handle the event.
     *
     * @param  \Laravel\Horizon\Events\JobRunning  $event
     * @return void
     */
    public function handle(JobRunning $event)
    {
        $this->jobs->running(
            $event->connectionName, $event->queue, $event->payload, Horizon::$currentWorkerId
        );
    }
}
