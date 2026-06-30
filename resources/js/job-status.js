// The first-class set of stored job statuses. Mirrors Laravel\Horizon\JobStatus
// so the front-end resolves states from one place instead of bare string literals.
export const JobStatus = {
    PENDING: 'pending',
    RUNNING: 'running',
    ORPHANED: 'orphaned',
    COMPLETED: 'completed',
    FAILED: 'failed',
};
