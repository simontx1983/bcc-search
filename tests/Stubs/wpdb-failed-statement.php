<?php
/**
 * How the real wpdb answers a failed statement, for the $wpdb doubles.
 *
 * Copied from wpdb::query() and wpdb::print_error(): the last result is
 * emptied, last_error gets the database's sentence, and the whole statement
 * goes to the PHP error log unless suppress_errors() is on.
 */

declare(strict_types=1);

if (!trait_exists('BccWpdbFailedStatement', false)) {
    trait BccWpdbFailedStatement
    {
        public bool $suppress_errors = false;

        /** Every statement containing this text fails. */
        public ?string $failsOn = null;

        /** The database's sentence; %s is the end of the statement, as MariaDB quotes it. */
        public string $failsWith = "You have an error in your SQL syntax; check the manual for the right syntax to use near '%s' at line 1";

        /** @var ?\Throwable thrown instead of an answer */
        public ?\Throwable $throws = null;

        public function suppress_errors(bool $suppress = true): bool
        {
            $before                = $this->suppress_errors;
            $this->suppress_errors = $suppress;

            return $before;
        }

        private function statementFails(string $sql): bool
        {
            if ($this->failsOn === null || !str_contains($sql, $this->failsOn)) {
                return false;
            }
            if ($this->throws !== null) {
                throw $this->throws;
            }
            $this->last_result = [];
            $this->last_error  = str_replace('%s', $sql, $this->failsWith);
            if (!$this->suppress_errors) {
                error_log("WordPress database error {$this->last_error} for query {$sql}");
            }

            return true;
        }
    }
}
