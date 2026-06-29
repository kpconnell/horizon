import moment from 'moment-timezone';

const LOCALSTORAGE_AUTOLOAD_KEY = 'horizonAutoLoadsNewEntries';

export default {
    computed: {
        Horizon() {
            return Horizon;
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
                case 'completed':
                    return {label: 'Completed', class: 'bg-success'};
                case 'failed':
                    return {label: 'Failed', class: 'bg-danger'};
                case 'orphaned':
                    return {label: 'Orphaned', class: 'bg-danger'};
                case 'reserved':
                    return {label: 'Running', class: 'bg-info'};
                case 'pending':
                    if (job.payload && job.payload.retry_of) {
                        return {label: 'Pending Retry', class: 'bg-secondary'};
                    }

                    if (job.delay > 0) {
                        return {label: 'Pending - Delayed', class: 'bg-secondary'};
                    }

                    return {label: 'Pending', class: 'bg-secondary'};
                default:
                    return {label: this.upperFirst(job.status || 'unknown'), class: 'bg-secondary'};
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
