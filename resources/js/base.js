import moment from 'moment-timezone';
import { JobStatus } from './job-status';

const LOCALSTORAGE_AUTOLOAD_KEY = 'horizonAutoLoadsNewEntries';

export default {
    computed: {
        Horizon() {
            return Horizon;
        },

        JobStatus() {
            return JobStatus;
        },
    },

    methods: {
        /**
         * Format the given date with respect to timezone.
         */
        formatDate(unixTime) {
            return moment(unixTime * 1000).add(new Date().getTimezoneOffset() / 60);
        },

        /**
         * Format the given date with respect to timezone.
         */
        formatDateIso(date) {
            return moment(date).add(new Date().getTimezoneOffset() / 60);
        },

        /**
         * Extract the job base name.
         */
        jobBaseName(name) {
            if (!name.includes('\\')) return name;

            var parts = name.split('\\');

            return parts[parts.length - 1];
        },

        /**
         * Autoload new entries in listing screens.
         */
        autoLoadNewEntries() {
            this.autoLoadsNewEntries = !this.autoLoadsNewEntries;
            localStorage[LOCALSTORAGE_AUTOLOAD_KEY] = Number(this.autoLoadsNewEntries);
        },

        /**
         * Convert to human readable timestamp.
         */
        readableTimestamp(timestamp) {
            return this.formatDate(timestamp).format('YYYY-MM-DD HH:mm:ss');
        },

        /**
         * Uppercase the first character of the string.
         */
        upperFirst(string) {
            return string.charAt(0).toUpperCase() + string.slice(1);
        },

        /**
         * Get a human readable status label and badge style for a job.
         */
        jobStatus(job) {
            switch (job.status) {
                case JobStatus.COMPLETED:
                    return {key: 'completed', label: 'Completed', class: 'bg-success', badge: false};
                case JobStatus.FAILED:
                    return {key: 'failed', label: 'Failed', class: 'bg-danger', badge: false};
                case JobStatus.ORPHANED:
                    return {key: 'orphaned', label: 'Orphaned', class: 'bg-danger', badge: true};
                case JobStatus.RUNNING:
                    return {key: 'running', label: 'Running', class: 'bg-info', badge: true};
                case JobStatus.PENDING:
                    if (job.payload && job.payload.retry_of) {
                        return {key: 'pending-retry', label: 'Pending Retry', class: 'bg-secondary', badge: true};
                    }

                    if (job.delay > 0) {
                        return {key: 'pending-delayed', label: 'Pending - Delayed', class: 'bg-secondary', badge: false};
                    }

                    return {key: 'pending', label: 'Pending', class: 'bg-secondary', badge: false};
                default:
                    return {key: job.status || 'unknown', label: this.upperFirst(job.status || 'unknown'), class: 'bg-secondary', badge: false};
            }
        },

        /**
         * Group array entries by a given key.
         */
        groupBy(array, key) {
            return array.reduce(
                (grouped, entry) => ({
                    ...grouped,
                    [entry[key]]: [...(grouped[entry[key]] || []), entry],
                }),
                {}
            );
        },
    },
};
