<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 0: record every change to a post's `status` and
 * `incident_status`. Written by database triggers so that every write path is
 * covered (V5 API, V3/Kohana, SMS intake, imports, raw SQL).
 *
 * Who made the change comes from the session variable @reporting_actor_id
 * (set by the Reporting addon for authenticated Eloquent saves); where the
 * change came from comes from @reporting_origin (default 'live').
 */
class LiberiaCreateIncidentStatusHistory extends AbstractMigration
{
    public function up()
    {
        $this->execute("CREATE TABLE `incident_status_history` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `post_id` int(11) NOT NULL,
            `field` varchar(20) NOT NULL COMMENT 'status or incident_status',
            `from_value` varchar(30) DEFAULT NULL,
            `to_value` varchar(30) DEFAULT NULL,
            `user_id` int(11) DEFAULT NULL COMMENT 'NULL when unknown or system',
            `changed_at` int(11) NOT NULL COMMENT 'unix seconds, UTC',
            `origin` varchar(20) NOT NULL DEFAULT 'live' COMMENT 'live, baseline, mapping, recovered',
            PRIMARY KEY (`id`),
            KEY `post_changed` (`post_id`, `changed_at`),
            KEY `field_value_changed` (`field`, `to_value`, `changed_at`),
            CONSTRAINT `incident_status_history_post_fk` FOREIGN KEY (`post_id`)
                REFERENCES `posts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");

        $this->execute("CREATE TRIGGER `posts_status_history_ai` AFTER INSERT ON `posts`
            FOR EACH ROW
            BEGIN
                INSERT INTO `incident_status_history`
                    (`post_id`, `field`, `from_value`, `to_value`, `user_id`, `changed_at`, `origin`)
                SELECT NEW.`id`, f.`field`, NULL, f.`value`, @reporting_actor_id,
                       UNIX_TIMESTAMP(), IFNULL(@reporting_origin, 'live')
                FROM (
                    SELECT 'status' AS `field`, NEW.`status` AS `value`
                    UNION ALL
                    SELECT 'incident_status', NEW.`incident_status`
                ) f
                WHERE f.`value` IS NOT NULL;
            END");

        $this->execute("CREATE TRIGGER `posts_status_history_au` AFTER UPDATE ON `posts`
            FOR EACH ROW
            BEGIN
                IF NOT (OLD.`status` <=> NEW.`status`) THEN
                    INSERT INTO `incident_status_history`
                        (`post_id`, `field`, `from_value`, `to_value`, `user_id`, `changed_at`, `origin`)
                    VALUES (NEW.`id`, 'status', OLD.`status`, NEW.`status`, @reporting_actor_id,
                            UNIX_TIMESTAMP(), IFNULL(@reporting_origin, 'live'));
                END IF;
                IF NOT (OLD.`incident_status` <=> NEW.`incident_status`) THEN
                    INSERT INTO `incident_status_history`
                        (`post_id`, `field`, `from_value`, `to_value`, `user_id`, `changed_at`, `origin`)
                    VALUES (NEW.`id`, 'incident_status', OLD.`incident_status`, NEW.`incident_status`,
                            @reporting_actor_id, UNIX_TIMESTAMP(), IFNULL(@reporting_origin, 'live'));
                END IF;
            END");
    }

    public function down()
    {
        $this->execute("DROP TRIGGER IF EXISTS `posts_status_history_au`");
        $this->execute("DROP TRIGGER IF EXISTS `posts_status_history_ai`");
        $this->execute("DROP TABLE IF EXISTS `incident_status_history`");
    }
}
