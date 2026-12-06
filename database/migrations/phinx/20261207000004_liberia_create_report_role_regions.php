<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 1: which counties a role may see in reports and exports.
 * A role with no rows here sees every county; admin always does.
 */
class LiberiaCreateReportRoleRegions extends AbstractMigration
{
    public function up()
    {
        $this->execute("CREATE TABLE `report_role_regions` (
            `role` varchar(50) NOT NULL,
            `county` varchar(100) NOT NULL,
            PRIMARY KEY (`role`, `county`),
            CONSTRAINT `report_role_regions_role_fk` FOREIGN KEY (`role`)
                REFERENCES `roles` (`name`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS `report_role_regions`");
    }
}
