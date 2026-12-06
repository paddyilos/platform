<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 1: generated files (exports now, PDFs and scheduled reports
 * later) and Laravel's failed_jobs table, which config/queue.php already points
 * at but no migration created.
 */
class LiberiaCreateReportRuns extends AbstractMigration
{
    public function up()
    {
        $this->execute("CREATE TABLE `report_runs` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `user_id` int(11) DEFAULT NULL,
            `type` varchar(20) NOT NULL DEFAULT 'export',
            `format` varchar(10) NOT NULL,
            `params` text COMMENT 'JSON: filters and the county scope fixed at request time',
            `status` varchar(10) NOT NULL DEFAULT 'queued' COMMENT 'queued, running, done or failed',
            `file_name` varchar(150) DEFAULT NULL COMMENT 'download name',
            `file_path` varchar(255) DEFAULT NULL COMMENT 'relative to storage/app/reports',
            `row_count` int(11) DEFAULT NULL,
            `error` text,
            `created_at` int(11) NOT NULL,
            `started_at` int(11) DEFAULT NULL,
            `finished_at` int(11) DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `user_created` (`user_id`, `created_at`),
            KEY `status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");

        $this->execute("CREATE TABLE IF NOT EXISTS `failed_jobs` (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `connection` text NOT NULL,
            `queue` text NOT NULL,
            `payload` longtext NOT NULL,
            `exception` longtext NOT NULL,
            `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS `report_runs`");
        // failed_jobs is left in place: other queued jobs may have written to it.
    }
}
