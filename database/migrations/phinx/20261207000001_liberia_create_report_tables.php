<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 1: flat reporting tables, refresh log and settings.
 *
 * report_post_facts holds one row per report and deliberately has no title,
 * content, author or contact columns. It is rebuilt from `posts` by
 * `reporting:refresh` (full, idempotent, swapped in atomically), so it can be
 * dropped and recreated at any time.
 */
class LiberiaCreateReportTables extends AbstractMigration
{
    public function up()
    {
        $this->execute("CREATE TABLE `report_post_facts` (
            `post_id` int(11) NOT NULL,
            `form_id` int(11) DEFAULT NULL,
            `received_at` int(11) NOT NULL COMMENT 'posts.created, unix seconds UTC',
            `occurred_at` int(11) NOT NULL COMMENT 'posts.post_date, else received_at',
            `county` varchar(100) NOT NULL DEFAULT '',
            `district` varchar(100) NOT NULL DEFAULT '',
            `location_source` varchar(10) NOT NULL DEFAULT 'none' COMMENT 'point, recorded or none',
            `recorded_county` varchar(100) NOT NULL DEFAULT '',
            `recorded_district` varchar(100) NOT NULL DEFAULT '',
            `channel` varchar(10) NOT NULL COMMENT 'sms, web or imported',
            `status` varchar(20) NOT NULL,
            `incident_status` varchar(30) DEFAULT NULL,
            PRIMARY KEY (`post_id`),
            KEY `occurred_at` (`occurred_at`),
            KEY `received_at` (`received_at`),
            KEY `place` (`county`, `district`),
            KEY `channel` (`channel`),
            KEY `status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");

        $this->execute("CREATE TABLE `report_post_categories` (
            `post_id` int(11) NOT NULL,
            `tag_id` int(11) NOT NULL,
            PRIMARY KEY (`post_id`, `tag_id`),
            KEY `tag_id` (`tag_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");

        $this->execute("CREATE TABLE `report_refresh_log` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `started_at` int(11) NOT NULL,
            `finished_at` int(11) DEFAULT NULL,
            `status` varchar(10) NOT NULL DEFAULT 'running' COMMENT 'running, ok or failed',
            `report_rows` int(11) DEFAULT NULL,
            `category_rows` int(11) DEFAULT NULL,
            `error` text,
            PRIMARY KEY (`id`),
            KEY `status_finished` (`status`, `finished_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");

        $this->execute("CREATE TABLE `report_settings` (
            `key` varchar(100) NOT NULL,
            `value` text NOT NULL COMMENT 'JSON',
            PRIMARY KEY (`key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");

        // Reports from the historical survey are 'imported', not 'web'. Seed it from
        // the survey whose name mentions 2018-2022 (empty list if there is none).
        $ids = array_map('intval', array_column(
            $this->fetchAll("SELECT id FROM forms WHERE name LIKE '%2018-2022%' ORDER BY id"),
            'id'
        ));
        $this->execute("INSERT INTO `report_settings` (`key`, `value`) VALUES
            ('imported_form_ids', '" . json_encode($ids) . "'),
            ('location_precedence', '\"point\"')");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS `report_settings`");
        $this->execute("DROP TABLE IF EXISTS `report_refresh_log`");
        $this->execute("DROP TABLE IF EXISTS `report_post_categories`");
        $this->execute("DROP TABLE IF EXISTS `report_post_facts`");
    }
}
