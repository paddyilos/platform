<?php

use Phinx\Migration\AbstractMigration;

/**
 * Reporting Phase 5: spike alert rules, recipients, alert history and
 * delivery status. Seeds the recommended default rule, which can be changed
 * or switched off in the UI. It sends nothing until recipients are added.
 */
class LiberiaCreateAlertTables extends AbstractMigration
{
    const OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci';

    public function up()
    {
        $this->execute("CREATE TABLE `alert_rules` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `name` varchar(150) NOT NULL,
            `county` varchar(100) NOT NULL DEFAULT '' COMMENT 'empty = every county',
            `district` varchar(100) NOT NULL DEFAULT '' COMMENT 'empty = each district',
            `tag_id` int(11) DEFAULT NULL COMMENT 'category; null = all reports',
            `window_days` smallint NOT NULL,
            `multiplier` decimal(5,2) NOT NULL,
            `baseline_days` smallint NOT NULL,
            `min_count` int(11) NOT NULL,
            `cooldown_days` smallint NOT NULL,
            `send_email` tinyint(1) NOT NULL DEFAULT 1,
            `send_sms` tinyint(1) NOT NULL DEFAULT 1,
            `all_recipients` tinyint(1) NOT NULL DEFAULT 1,
            `active` tinyint(1) NOT NULL DEFAULT 1,
            `created_at` int(11) NOT NULL,
            `updated_at` int(11) NOT NULL,
            PRIMARY KEY (`id`)
        ) " . self::OPTIONS);

        $this->execute("CREATE TABLE `alert_recipients` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `name` varchar(150) NOT NULL,
            `email` varchar(150) DEFAULT NULL,
            `phone` varchar(20) DEFAULT NULL,
            `active` tinyint(1) NOT NULL DEFAULT 1,
            `created_at` int(11) NOT NULL,
            `updated_at` int(11) NOT NULL,
            PRIMARY KEY (`id`)
        ) " . self::OPTIONS);

        $this->execute("CREATE TABLE `alert_rule_recipients` (
            `rule_id` int(11) NOT NULL,
            `recipient_id` int(11) NOT NULL,
            PRIMARY KEY (`rule_id`, `recipient_id`)
        ) " . self::OPTIONS);

        // Copies of the rule's name and values: history stays readable after a rule changes.
        $this->execute("CREATE TABLE `alert_events` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `rule_id` int(11) NOT NULL,
            `rule_name` varchar(150) NOT NULL,
            `county` varchar(100) NOT NULL,
            `district` varchar(100) NOT NULL,
            `category` varchar(255) DEFAULT NULL,
            `window_days` smallint NOT NULL,
            `report_count` int(11) NOT NULL,
            `expected` decimal(10,2) NOT NULL,
            `started_at` int(11) NOT NULL,
            `last_seen_at` int(11) NOT NULL,
            `ended_at` int(11) DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `episode` (`rule_id`, `county`, `district`, `started_at`),
            KEY `started` (`started_at`)
        ) " . self::OPTIONS);

        $this->execute("CREATE TABLE `alert_deliveries` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `event_id` int(11) NOT NULL,
            `recipient_id` int(11) NOT NULL,
            `recipient_name` varchar(150) NOT NULL,
            `channel` varchar(5) NOT NULL COMMENT 'email or sms',
            `address` varchar(150) NOT NULL,
            `status` varchar(10) NOT NULL DEFAULT 'queued' COMMENT 'queued, sending, sent or failed',
            `attempts` tinyint NOT NULL DEFAULT 0,
            `error` varchar(500) DEFAULT NULL,
            `created_at` int(11) NOT NULL,
            `updated_at` int(11) NOT NULL,
            `sent_at` int(11) DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `once` (`event_id`, `recipient_id`, `channel`),
            KEY `status` (`status`, `updated_at`)
        ) " . self::OPTIONS);

        $now = time();
        $this->execute("INSERT INTO `alert_rules`
            (`name`, `window_days`, `multiplier`, `baseline_days`, `min_count`, `cooldown_days`, `created_at`, `updated_at`)
            VALUES ('District spike (recommended)', 7, 2, 56, 5, 7, $now, $now)");
    }

    public function down()
    {
        $this->execute('DROP TABLE IF EXISTS alert_deliveries, alert_events, alert_rule_recipients,
            alert_recipients, alert_rules');
    }
}
