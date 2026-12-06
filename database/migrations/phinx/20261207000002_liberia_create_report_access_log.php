<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 1: who read or exported report data, so access can be reviewed.
 * Parameters are stored as JSON (filters only, never report content).
 */
class LiberiaCreateReportAccessLog extends AbstractMigration
{
    public function up()
    {
        $this->execute("CREATE TABLE `report_access_log` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `user_id` int(11) DEFAULT NULL,
            `action` varchar(40) NOT NULL COMMENT 'e.g. export, status_history',
            `params` text COMMENT 'JSON filters',
            `row_count` int(11) DEFAULT NULL,
            `created` int(11) NOT NULL,
            PRIMARY KEY (`id`),
            KEY `user_created` (`user_id`, `created`),
            KEY `action_created` (`action`, `created`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS `report_access_log`");
    }
}
