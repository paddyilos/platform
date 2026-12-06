<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 2: saved report definitions (a report type plus its filters).
 * The filters hold no data, so a saved report always reads the viewer's own
 * regional scope.
 */
class LiberiaCreateReportDefinitions extends AbstractMigration
{
    public function up()
    {
        $this->execute("CREATE TABLE `report_definitions` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `name` varchar(150) NOT NULL,
            `type` varchar(20) NOT NULL COMMENT 'place, category, channel, status or compare',
            `filters` text NOT NULL COMMENT 'JSON, ReportFilters::toArray()',
            `options` text COMMENT 'JSON, per type: level, basis',
            `created_by` int(11) unsigned DEFAULT NULL,
            `created_at` int(11) NOT NULL,
            `updated_at` int(11) NOT NULL,
            PRIMARY KEY (`id`),
            KEY `type` (`type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS `report_definitions`");
    }
}
