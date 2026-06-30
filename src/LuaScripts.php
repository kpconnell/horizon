<?php

namespace Laravel\Horizon;

class LuaScripts
{
    /**
     * Update the metrics for a job.
     *
     * KEYS[1] - The name of the key being updated
     * KEYS[2] - The name of the key of the metrics group
     * ARGV[1] - The runtime in milliseconds of the current job
     *
     * @return string
     */
    public static function updateMetrics()
    {
        return <<<'LUA'
            redis.call('hsetnx', KEYS[1], 'throughput', 0)
            
            redis.call('sadd', KEYS[2], KEYS[1])
            
            local hash = redis.call('hmget', KEYS[1], 'throughput', 'runtime')

            local throughput = hash[1] + 1
            local runtime = 0

            if hash[2] then
                runtime = ((hash[1] * tonumber(hash[2])) + tonumber(ARGV[1])) / throughput
            else
                runtime = tonumber(ARGV[1])
            end

            redis.call('hmset', KEYS[1], 'throughput', throughput, 'runtime', runtime)
LUA;
    }

    /**
     * Get the Lua script for purging recent, pending and running jobs off of the queue.
     *
     * KEYS[1] - The name of the recent jobs sorted set
     * KEYS[2] - The name of the pending jobs sorted set
     * KEYS[3] - The name of the running jobs sorted set
     * ARGV[1] - The prefix of the Horizon keys
     * ARGV[2] - The name of the queue to purge
     *
     * @return string
     */
    public static function purge()
    {
        $pending = JobStatus::PENDING;
        $running = JobStatus::RUNNING;
        $orphaned = JobStatus::ORPHANED;

        return <<<LUA
            local count = 0
            local cursor = ARGV[3]

            -- Iterate over the recent jobs sorted set
            local scanner = redis.call('zscan', KEYS[1], cursor)
            cursor = scanner[1]

            for i = 1, #scanner[2], 2 do
                local jobid = scanner[2][i]
                local hashkey = ARGV[1] .. jobid
                local job = redis.call('hmget', hashkey, 'status', 'queue')

                -- Delete the in-flight (running / orphaned) and pending jobs in the given queue,
                -- clearing every index they may sit in so no dangling reference is left behind
                if((job[1] == '{$running}' or job[1] == '{$pending}' or job[1] == '{$orphaned}') and job[2] == ARGV[2]) then
                    redis.call('zrem', KEYS[1], jobid)
                    redis.call('zrem', KEYS[2], jobid)
                    redis.call('zrem', KEYS[3], jobid)
                    redis.call('del', hashkey)
                    count = count + 1
                end
            end

            return {count, cursor}
LUA;
    }

    /**
     * Get the Lua script for atomically marking a job as orphaned.
     *
     * The job is only transitioned if it is still running on the same worker that
     * was observed during the orphan scan, so a job that has since completed, failed,
     * been released, or been re-claimed by a live worker is never clobbered.
     *
     * KEYS[1] - The name of the running jobs sorted set
     * ARGV[1] - The prefix of the Horizon keys
     * ARGV[2] - The ID of the job
     * ARGV[3] - The worker that was observed holding the job
     * ARGV[4] - The current time
     *
     * @return string
     */
    public static function markJobAsOrphaned()
    {
        $running = JobStatus::RUNNING;
        $orphaned = JobStatus::ORPHANED;

        return <<<LUA
            local hashkey = ARGV[1] .. ARGV[2]
            local job = redis.call('hmget', hashkey, 'status', 'worker')

            if (job[1] == '{$running}' and job[2] == ARGV[3]) then
                redis.call('hmset', hashkey, 'status', '{$orphaned}', 'updated_at', ARGV[4], 'orphaned_at', ARGV[4])
                redis.call('zrem', KEYS[1], ARGV[2])

                return 1
            end

            return 0
LUA;
    }
}
