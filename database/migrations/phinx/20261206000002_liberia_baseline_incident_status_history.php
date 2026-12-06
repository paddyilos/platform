<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 0: give every existing post a starting point in
 * incident_status_history. One 'baseline' row per post and field holding the
 * value the post has right now (from_value NULL). Baseline rows record the
 * state at go-live, not a real change, so response-time metrics ignore them.
 *
 * Idempotent: a post/field that already has any history row is skipped, so it
 * is safe to rerun and does not duplicate rows for posts created after the
 * history triggers were installed.
 */
class LiberiaBaselineIncidentStatusHistory extends AbstractMigration
{
    public function up()
    {
        $this->execute("INSERT INTO `incident_status_history`
                (`post_id`, `field`, `from_value`, `to_value`, `user_id`, `changed_at`, `origin`)
            SELECT p.`id`, 'status', NULL, p.`status`, NULL, UNIX_TIMESTAMP(), 'baseline'
            FROM `posts` p
            WHERE p.`status` IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1 FROM `incident_status_history` h
                  WHERE h.`post_id` = p.`id` AND h.`field` = 'status'
              )");

        $this->execute("INSERT INTO `incident_status_history`
                (`post_id`, `field`, `from_value`, `to_value`, `user_id`, `changed_at`, `origin`)
            SELECT p.`id`, 'incident_status', NULL, p.`incident_status`, NULL, UNIX_TIMESTAMP(), 'baseline'
            FROM `posts` p
            WHERE p.`incident_status` IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1 FROM `incident_status_history` h
                  WHERE h.`post_id` = p.`id` AND h.`field` = 'incident_status'
              )");
    }

    public function down()
    {
        $this->execute("DELETE FROM `incident_status_history` WHERE `origin` = 'baseline'");
    }
}
