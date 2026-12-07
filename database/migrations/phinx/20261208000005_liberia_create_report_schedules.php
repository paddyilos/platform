<?php

use Phinx\Migration\AbstractMigration;

/** Reporting Phase 6: reports emailed weekly or monthly, and a log of what was sent. */
class LiberiaCreateReportSchedules extends AbstractMigration
{
    const OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci';

    public function up()
    {
        $this->execute("CREATE TABLE `report_schedules` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `name` varchar(150) NOT NULL,
            `frequency` varchar(10) NOT NULL COMMENT 'weekly or monthly',
            `hour` tinyint NOT NULL DEFAULT 6 COMMENT 'UTC',
            `format` varchar(10) NOT NULL DEFAULT 'pdf',
            `filters` text NOT NULL COMMENT 'JSON, ReportFilters::toArray() without dates',
            `recipients` text NOT NULL COMMENT 'JSON list of email addresses',
            `active` tinyint(1) NOT NULL DEFAULT 1,
            `active_since` int(11) NOT NULL COMMENT 'periods due before this are not sent',
            `user_id` int(11) NOT NULL COMMENT 'whose county scope the report uses',
            `created_at` int(11) NOT NULL,
            `updated_at` int(11) NOT NULL,
            PRIMARY KEY (`id`),
            KEY `user` (`user_id`)
        ) " . self::OPTIONS);

        $this->execute("CREATE TABLE `report_schedule_sends` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `schedule_id` int(11) NOT NULL,
            `period_key` varchar(40) NOT NULL,
            `period_from` int(11) NOT NULL,
            `period_to` int(11) NOT NULL,
            `run_id` int(11) DEFAULT NULL,
            `status` varchar(10) NOT NULL DEFAULT 'pending' COMMENT 'pending, sent or failed',
            `attempts` tinyint NOT NULL DEFAULT 0,
            `results` text COMMENT 'JSON: per address status and error',
            `error` varchar(500) DEFAULT NULL,
            `created_at` int(11) NOT NULL,
            `updated_at` int(11) NOT NULL,
            `sent_at` int(11) DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `once_per_period` (`schedule_id`, `period_key`),
            KEY `status` (`status`, `updated_at`)
        ) " . self::OPTIONS);
    }

    public function down()
    {
        $this->execute('DROP TABLE IF EXISTS report_schedule_sends, report_schedules');
    }
}
