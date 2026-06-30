<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\OrphanedJobs;

class MarkOrphanedJobs
{
    /**
     * The last time orphaned jobs were reconciled.
     *
     * @var \Carbon\CarbonImmutable|null
     */
    public static $lastRunAt;

    /**
     * The number of seconds to wait between reconciliation passes.
     *
     * @var int
     */
    public static $throttle = 15;

    /**
     * Handle the event.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorLooped  $event
     * @return void
     */
    public function handle(MasterSupervisorLooped $event)
    {
        $now = CarbonImmutable::now();

        $interval = (int) config('horizon.orphaned_job_reconcile_interval', static::$throttle);

        if (static::$lastRunAt && static::$lastRunAt->addSeconds($interval)->gt($now)) {
            return;
        }

        static::$lastRunAt = $now;

        app(OrphanedJobs::class)->monitor($event->master);
    }
}
