<?php

/**
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v2.1
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 *
 */
class UpdateMysqlCommand extends CConsoleCommand
{

    public $debug = 0;
    public $config;

    public function run($args)
    {
        $this->config = LoadConfig::getConfig();

        if (file_exists('/var/spool/cron/root')) {
            $CRONPATH = '/var/spool/cron/root';
        } elseif (file_exists('/var/spool/cron/crontabs/root')) {
            $CRONPATH = '/var/spool/cron/crontabs/root';
        }

        if (empty($this->config['global']['version'])) {
            throw new RuntimeException('Unable to determine the current MagnusBilling database version.');
        }

        $version = trim($this->config['global']['version']);
        $this->logMessage('Current database version: ' . $version);

        if (! preg_match('/^(7|8)(\.|$)/', $version)) {
            throw new RuntimeException(
                'Unsupported source database version: ' . $version . '. Expected MagnusBilling 7 or 8.'
            );
        }

        if (preg_match('/^7/', $version)) {
            $this->logMessage('Migrating MagnusBilling 7 trunk technology values to PJSIP.');
            $this->executeDB("UPDATE pkg_trunk SET providertech = 'pjsip' WHERE providertech = 'sip'");
            $this->migrateLegacySipReferences();
            $version = '8.0.0.0';
            $this->update($version);
        }

        if ($version == '8.0.0.0') {
            $this->logMessage('Applying database migration 8.0.0.0 -> 8.0.0.1.');
            if (! $this->columnExists('pkg_sip', 'max_contacts')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_sip` ADD `max_contacts` INT(11) NOT NULL DEFAULT '1' AFTER `cnl`"
                );
            }

            $version = '8.0.0.1';
            $this->update($version);
        }

        //2026-06-24
        if ($version == '8.0.0.1') {
            $this->logMessage('Applying database migration 8.0.0.1 -> 8.0.0.2.');
            if (! $this->rowExists('pkg_configuration', 'id', 4)) {
                throw new RuntimeException('Expected pkg_configuration row id=4 was not found.');
            }
            $this->executeDB(
                "UPDATE pkg_configuration
                 SET `config_title` = 'hash', `config_key` = 'hash', `config_description` = 'hash'
                 WHERE id = 4"
            );

            $version = '8.0.0.2';
            $this->update($version);
        }

        //2026-07-13
        if ($version == '8.0.0.2') {
            $this->logMessage('Applying database migration 8.0.0.2 -> 8.0.0.3.');
            $this->executeDB(
                'ALTER TABLE `pkg_configuration` MODIFY `config_value` VARCHAR(400) NULL DEFAULT NULL'
            );

            if (! $this->columnExists('pkg_campaign', 'whatsapp_template_name')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_campaign` ADD `whatsapp_template_name` VARCHAR(512) NOT NULL DEFAULT 'hello_world' AFTER `description`"
                );
            }
            if (! $this->columnExists('pkg_campaign', 'whatsapp_template_language')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_campaign` ADD `whatsapp_template_language` VARCHAR(20) NOT NULL DEFAULT 'en_US' AFTER `whatsapp_template_name`"
                );
            }

            $whatsappSettings = [
                ['WhatsApp Phone Number ID', 'whatsapp_phone_number_id', '', 'Phone Number ID from Meta WhatsApp Manager.'],
                ['WhatsApp Access Token', 'whatsapp_access_token', '', 'Permanent access token for the WhatsApp Business Cloud API.'],
                ['WhatsApp API Version', 'whatsapp_api_version', 'v25.0', 'Meta Graph API version used to send WhatsApp messages.'],
                ['WhatsApp API Timeout', 'whatsapp_timeout', '30', 'WhatsApp API request timeout in seconds.'],
            ];

            foreach ($whatsappSettings as $setting) {
                $command = Yii::app()->db->createCommand(
                    'INSERT INTO pkg_configuration
                        (config_title, config_key, config_value, config_description, config_group_title, status)
                     SELECT :title, :key, :value, :description, \'global\', 1
                     FROM DUAL
                     WHERE NOT EXISTS (
                        SELECT 1 FROM pkg_configuration WHERE config_key = :existingKey
                     )'
                );
                $command->bindValue(':title', $setting[0], PDO::PARAM_STR);
                $command->bindValue(':key', $setting[1], PDO::PARAM_STR);
                $command->bindValue(':value', $setting[2], PDO::PARAM_STR);
                $command->bindValue(':description', $setting[3], PDO::PARAM_STR);
                $command->bindValue(':existingKey', $setting[1], PDO::PARAM_STR);
                $command->execute();
            }

            $this->executeDB(
                "UPDATE pkg_configuration SET config_value = 'v25.0'
                 WHERE config_key = 'whatsapp_api_version' AND config_value = 'v23.0'"
            );

            if (isset($CRONPATH) && file_exists($CRONPATH)) {
                $cronLine = '* * * * * php /var/www/html/mbilling/cron.php WhatsappCampaign';
                $cron     = file_get_contents($CRONPATH);
                if (strpos($cron, $cronLine) === false) {
                    file_put_contents($CRONPATH, "\n" . $cronLine . "\n", FILE_APPEND);
                }
            }

            $version = '8.0.0.3';
            $this->update($version);
        }

        //2026-07-13
        if ($version == '8.0.0.3') {
            $this->logMessage('Applying database migration 8.0.0.3 -> 8.0.0.4.');
            if (! $this->columnExists('pkg_sms', 'channel')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_sms` ADD `channel` VARCHAR(20) NOT NULL DEFAULT 'sms' AFTER `status`"
                );
            }
            if (! $this->columnExists('pkg_sms', 'provider_message_id')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_sms` ADD `provider_message_id` VARCHAR(191) NULL DEFAULT NULL AFTER `channel`'
                );
            }
            if (! $this->columnExists('pkg_sms', 'id_campaign')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_sms` ADD `id_campaign` INT NULL DEFAULT NULL AFTER `id_user`'
                );
            }
            if (! $this->indexExists('pkg_sms', 'uq_pkg_sms_channel_provider_message')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_sms` ADD UNIQUE KEY `uq_pkg_sms_channel_provider_message` (`channel`, `provider_message_id`)'
                );
            }
            if (! $this->indexExists('pkg_sms', 'idx_pkg_sms_id_campaign')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_sms` ADD KEY `idx_pkg_sms_id_campaign` (`id_campaign`)'
                );
            }

            $whatsappWebhookSettings = [
                ['WhatsApp Webhook Verify Token', 'whatsapp_webhook_verify_token', '', 'Private token used by Meta to verify the webhook URL.'],
                ['WhatsApp App Secret', 'whatsapp_app_secret', '', 'Meta application secret used to validate webhook signatures.'],
            ];

            foreach ($whatsappWebhookSettings as $setting) {
                $command = Yii::app()->db->createCommand(
                    'INSERT INTO pkg_configuration
                        (config_title, config_key, config_value, config_description, config_group_title, status)
                     SELECT :title, :key, :value, :description, \'global\', 1
                     FROM DUAL
                     WHERE NOT EXISTS (
                        SELECT 1 FROM pkg_configuration WHERE config_key = :existingKey
                     )'
                );
                $command->bindValue(':title', $setting[0], PDO::PARAM_STR);
                $command->bindValue(':key', $setting[1], PDO::PARAM_STR);
                $command->bindValue(':value', $setting[2], PDO::PARAM_STR);
                $command->bindValue(':description', $setting[3], PDO::PARAM_STR);
                $command->bindValue(':existingKey', $setting[1], PDO::PARAM_STR);
                $command->execute();
            }

            $this->executeDB(
                "UPDATE pkg_module SET text = 't(\\'Received Messages\\')' WHERE module = 'sms'"
            );

            $version = '8.0.0.4';
            $this->update($version);
        }


        //2026-07-27
        if ($version == '8.0.0.4') {
            $this->logMessage('Applying database migration 8.0.0.4 -> 8.0.0.5.');
            $sql = "INSERT INTO pkg_module (text,module,icon_cls,id_module,priority) SELECT 't(''Call diagnostics'')','callDiagnostic','x-fa fa-stethoscope',12,99 WHERE NOT EXISTS (SELECT 1 FROM pkg_module WHERE module='callDiagnostic');";
            $this->executeDB($sql);

            $sql = "INSERT INTO pkg_group_module (id_group,id_module,action,show_menu,createShortCut,createQuickStart)
                SELECT 1,m.id,'r',0,0,0 FROM pkg_module m
                WHERE m.module='callDiagnostic'
                AND NOT EXISTS (
                    SELECT 1 FROM pkg_group_module gm WHERE gm.id_group=1 AND gm.id_module=m.id
                )";
            $this->executeDB($sql);
            $version = '8.0.0.5';
            $this->update($version);
        }

        //2026-07-29
        if ($version == '8.0.0.5') {
            $this->logMessage('Applying database migration 8.0.0.5 -> 8.0.0.6.');
            $affected = $this->executeDB(
                "UPDATE pkg_sip
                 SET insecure = 'port,invite'
                 WHERE LOWER(TRIM(COALESCE(host, ''))) NOT IN ('', 'dynamic')
                   AND TRIM(COALESCE(secret, '')) = ''
                   AND LOWER(COALESCE(insecure, '')) NOT LIKE '%invite%'"
            );
            $this->logMessage(
                'Normalized ' . (int) $affected
                    . ' fixed-IP SIP account(s) for IP-only PJSIP authentication.'
            );
            $version = '8.0.0.6';
            $this->update($version);

            $this->logMessage('Regenerating PJSIP users after authentication migration.');
            AsteriskAccess::instance()->generateSipPeers();
        }

        //2026-07-31
        if ($version == '8.0.0.6') {
            $this->logMessage('Applying system migration 8.0.0.6 -> 8.0.0.7.');
            $changed = AsteriskModulesConfig::ensureNoload(
                '/etc/asterisk/modules.conf',
                'res_pjsip_endpoint_identifier_anonymous.so'
            );
            $this->logMessage(
                $changed
                    ? 'Disabled the anonymous PJSIP endpoint identifier in modules.conf. Restart Asterisk to apply this change.'
                    : 'The anonymous PJSIP endpoint identifier was already disabled in modules.conf.'
            );
            $version = '8.0.0.7';
            $this->update($version);
        }

        //2026-08-05
        if ($version == '8.0.0.7') {
            $this->logMessage('Applying database migration 8.0.0.7 -> 8.0.0.8.');
            if (! $this->columnExists('pkg_sipura', 'provision_token_hash')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_sipura` ADD `provision_token_hash` CHAR(64) NOT NULL DEFAULT '' AFTER `macadr`"
                );
            }
            if (! $this->columnExists('pkg_sipura', 'provision_token_created_at')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_sipura` ADD `provision_token_created_at` DATETIME NULL DEFAULT NULL AFTER `provision_token_hash`'
                );
            }
            if (! $this->indexExists('pkg_sipura', 'idx_pkg_sipura_provision')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_sipura` ADD KEY `idx_pkg_sipura_provision` (`macadr`, `provision_token_hash`)'
                );
            }
            // Existing rows intentionally receive no token. MAC-only provisioning is
            // disabled until an administrator rotates the token and updates the ATA.
            $version = '8.0.0.8';
            $this->update($version);
        }

        //2026-08-12
        if ($version == '8.0.0.8') {
            $this->logMessage('Applying database migration 8.0.0.8 -> 8.0.0.9.');
            $this->executeDB(
                "INSERT INTO pkg_configuration
                    (config_title, config_key, config_value, config_description, config_group_title, status)
                 SELECT 'Disable mobile template', 'disable_mobile_template', '0',
                    'Set to 1 to always use the desktop template on mobile devices.', 'global', 1
                 FROM DUAL
                 WHERE NOT EXISTS (
                    SELECT 1 FROM pkg_configuration WHERE config_key = 'disable_mobile_template'
                 )"
            );
            $version = '8.0.0.9';
            $this->update($version);
        }

        //2026-08-14
        if ($version == '8.0.0.9') {
            $this->logMessage('Applying database migration 8.0.0.9 -> 8.0.0.10.');
            $this->executeDB(
                "CREATE TABLE IF NOT EXISTS pkg_trace (
                id int(11) NOT NULL AUTO_INCREMENT,
                filter varchar(50) NOT NULL,
                status tinyint(1) NOT NULL DEFAULT '1',
                timeout int(11) NOT NULL DEFAULT '60',
                in_use tinyint(1) DEFAULT NULL,
                port varchar(7) NOT NULL DEFAULT '5060',
                PRIMARY KEY (id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;"
            );

            $WAN_IF = trim(shell_exec(
                "ip -4 route show default | awk '{for(i=1;i<=NF;i++) if(\$i==\"dev\"){print \$(i+1); exit}}'"
            ));

            $command = 'php /var/www/html/mbilling/cron.php SipTrace';

            $cronLine = '*/2 * * * * root flock -n /tmp/siptrace.lock '
                . $command
                . ($WAN_IF !== '' ? ' ' . $WAN_IF : '');

            exec(
                "grep -F " . escapeshellarg($command) . " /etc/crontab "
                    . "| grep -qv '^[[:space:]]*#' "
                    . "|| printf '%s\n' " . escapeshellarg($cronLine)
                    . " >> /etc/crontab"
            );

            $version = '8.0.0.10';
            $this->update($version);
        }

        //2026-08-15
        if ($version == '8.0.0.10') {
            $this->logMessage('Applying database migration 8.0.0.10 -> 8.0.0.11.');
            $this->executeDB(
                "INSERT INTO pkg_configuration
                    (config_title, config_key, config_value, config_description, config_group_title, status)
                 SELECT 'GitHub star prompt dismissed', 'github_star_prompt_dismissed', '0',
                    'Internal flag set after an administrator confirms support on GitHub.', 'global', 0
                 FROM DUAL
                 WHERE NOT EXISTS (
                    SELECT 1 FROM pkg_configuration WHERE config_key = 'github_star_prompt_dismissed'
                 )"
            );
            $version = '8.0.0.11';
            $this->update($version);
        }

        //2026-08-24
        if ($version == '8.0.0.11') {
            $this->logMessage('Applying database migration 8.0.0.11 -> 8.0.0.12.');

            $legacyCheckpointTable = ! $this->columnExists('pkg_cdr_summary_ids', 'summary_name');
            if ($legacyCheckpointTable) {
                $this->executeDB(
                    'ALTER TABLE `pkg_cdr_summary_ids`
                     ADD `summary_name` VARCHAR(100) NULL AFTER `id`'
                );
                // Rows from the old schema are not associated with a specific summary.
                $this->executeDB('DELETE FROM `pkg_cdr_summary_ids`');
            } else {
                $this->executeDB(
                    "DELETE FROM `pkg_cdr_summary_ids`
                     WHERE `summary_name` IS NULL OR `summary_name` = ''"
                );
            }

            if (! $this->columnExists('pkg_cdr_summary_ids', 'updated_at')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_cdr_summary_ids`
                     ADD `updated_at` DATETIME NULL DEFAULT NULL AFTER `cdr_falide_id`'
                );
            }

            $this->executeDB(
                'ALTER TABLE `pkg_cdr_summary_ids`
                 MODIFY `summary_name` VARCHAR(100) NOT NULL,
                 MODIFY `cdr_id` BIGINT UNSIGNED NOT NULL,
                 MODIFY `cdr_falide_id` BIGINT UNSIGNED NOT NULL'
            );

            if ($this->indexExists('pkg_cdr_summary_ids', 'day')) {
                $this->executeDB('ALTER TABLE `pkg_cdr_summary_ids` DROP INDEX `day`');
            }
            $this->ensureSummaryUniqueIndex(
                'pkg_cdr_summary_ids',
                'uq_summary_name',
                ['summary_name']
            );

            $summaryIndexes = [
                ['pkg_cdr_summary_day_user', 'uq_day_user', ['day', 'id_user']],
                ['pkg_cdr_summary_day_trunk', 'uq_day_trunk', ['day', 'id_trunk']],
                ['pkg_cdr_summary_day_agent', 'uq_day_agent', ['day', 'id_user']],
                ['pkg_cdr_summary_month_user', 'uq_month_user', ['month', 'id_user']],
                ['pkg_cdr_summary_month_trunk', 'uq_month_trunk', ['month', 'id_trunk']],
                ['pkg_cdr_summary_month_did', 'uq_month_id_did', ['month', 'id_did']],
                ['pkg_cdr_summary_user', 'uq_summary_user', ['id_user']],
                ['pkg_cdr_summary_trunk', 'uq_summary_trunk', ['id_trunk']],
            ];
            foreach ($summaryIndexes as $summaryIndex) {
                $this->ensureSummaryUniqueIndex($summaryIndex[0], $summaryIndex[1], $summaryIndex[2]);
            }

            if (! $this->tableExists('pkg_cdr_summary_month_did_stage')) {
                $this->executeDB(
                    'CREATE TABLE `pkg_cdr_summary_month_did_stage`
                     LIKE `pkg_cdr_summary_month_did`'
                );
            }
            $this->ensureSummaryUniqueIndex(
                'pkg_cdr_summary_month_did_stage',
                'uq_month_id_did',
                ['month', 'id_did']
            );

            $version = '8.0.0.12';
            $this->update($version);
        }

        //2026-08-24
        if ($version == '8.0.0.12') {
            $this->logMessage('Applying database migration 8.0.0.12 -> 8.0.0.13.');
            if (! $this->columnExists('pkg_sip', 'webrtc')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_sip` ADD `webrtc` ENUM('yes','no') NOT NULL DEFAULT 'no' AFTER `max_contacts`"
                );
            }

            $version = '8.0.0.13';
            $this->update($version);
        }

        //2026-09-10
        if ($version == '8.0.0.13' || $version == '8.0.0.14') {
            if (! $this->columnExists('pkg_call_online', 'callerid')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_call_online` ADD `callerid` VARCHAR(50) DEFAULT NULL AFTER `server`'
                );
            }
            $version = '8.0.0.15';
            $this->update($version);
        }

        //2026-09-23
        if ($version == '8.0.0.15') {
            // Remove group permissions before deleting the Sentinel menu module.
            $this->executeDB(
                "DELETE FROM pkg_group_module WHERE id_module IN (
                    SELECT id FROM pkg_module WHERE module = 'magnussentinel'
                )"
            );
            $this->executeDB("DELETE FROM pkg_module WHERE module = 'magnussentinel'");
            $version = '8.0.0.16';
            $this->update($version);
        }

        //2026-10-02
        if ($version == '8.0.0.16') {
            $this->executeDB("INSERT INTO pkg_configuration VALUES
                (NULL, 'total_analysis_time', 'total_analysis_time', '2900', 'total_analysis_time', 'global', '1'),
                (NULL, 'wait_when_silence', 'wait_when_silence', '3900', 'wait_when_silence', 'global', '1'),
                (NULL, 'min_word_length', 'min_word_length', '150', 'min_word_length', 'global', '1'),
                (NULL, 'maximum_number_of_words', 'maximum_number_of_words', '2', 'maximum_number_of_words', 'global', '1'),
                (NULL, 'maximum_number_of_words_ringing', 'maximum_number_of_words_ringing', '6', 'maximum_number_of_words_ringing', 'global', '1'),
                (NULL, 'total_analysis_time_ringing', 'total_analysis_time_ringing', '40000', 'total_analysis_time_ringing', 'global', '1'),
                (NULL, 'hangup_after_total_time_ringing', 'hangup_after_total_time_ringing', '1', 'hangup_after_total_time_ringing', 'global', '1');
                ");
            $version = '8.0.0.17';
            $this->update($version);
        }

        //2026-11-11
        if ($version == '8.0.0.17') {
            if (! $this->tableExists('pkg_ivr')) {
                return;
            }

            foreach (['option_', 'option_out_'] as $prefix) {
                for ($option = 0; $option <= 10; $option++) {
                    $column = $prefix . $option;
                    if (! $this->columnExists('pkg_ivr', $column)) {
                        continue;
                    }

                    $this->executeDB(
                        "UPDATE `pkg_ivr` SET `$column` = CONCAT('pjsip|', SUBSTRING(`$column`, 5))" .
                            " WHERE LOWER(SUBSTRING(`$column`, 1, 4)) = 'sip|'"
                    );
                }
            }
            $version = '8.0.0.18';
            $this->update($version);
        }

        //2026-11-13
        if ($version == '8.0.0.18') {
            if ($this->tableExists('pkg_queue_member') && $this->columnExists('pkg_queue_member', 'interface')) {
                $this->executeDB(
                    "UPDATE `pkg_queue_member` SET `interface` = CONCAT('PJSIP/', SUBSTRING(`interface`, 5))" .
                        " WHERE LOWER(SUBSTRING(`interface`, 1, 4)) = 'sip/'"
                );
            }

            $version = '8.0.0.19';
            $this->update($version);
        }

        //2026-11-16
        if ($version == '8.0.0.19') {
            if ($this->tableExists('pkg_sip') && $this->columnExists('pkg_sip', 'forward')) {
                $this->executeDB(
                    "UPDATE `pkg_sip` SET `forward` = CONCAT('pjsip|', SUBSTRING(`forward`, 5))" .
                        " WHERE LOWER(SUBSTRING(`forward`, 1, 4)) = 'sip|'"
                );
            }

            $version = '8.0.0.20';
            $this->update($version);
        }

        //2026-12-02
        if ($version == '8.0.0.20') {
            $this->logMessage('Applying database migration 8.0.0.20 -> 8.0.0.21 for native AI agents.');

            $this->executeDB(
                "CREATE TABLE IF NOT EXISTS `pkg_ia_agent` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `id_user` int(11) NOT NULL,
                    `name` varchar(100) NOT NULL,
                    `model` varchar(80) NOT NULL DEFAULT 'gpt-realtime-2.1-mini',
                    `language` varchar(20) NOT NULL DEFAULT 'pt-BR',
                    `voice` varchar(80) NOT NULL DEFAULT 'marin',
                    `activated` tinyint(1) NOT NULL DEFAULT '1',
                    `record_call` tinyint(1) NOT NULL DEFAULT '0',
                    `backend_url` varchar(512) NOT NULL DEFAULT '',
                    PRIMARY KEY (`id`),
                    KEY `idx_ia_agent_user` (`id_user`),
                    CONSTRAINT `fk_ia_agent_user` FOREIGN KEY (`id_user`) REFERENCES `pkg_user` (`id`)
                        ON DELETE RESTRICT ON UPDATE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            if (! $this->columnExists('pkg_ia_agent', 'backend_url')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_ia_agent` ADD `backend_url` varchar(512) NOT NULL DEFAULT ''"
                );
            }
            if (! $this->indexExists('pkg_ia_agent', 'idx_ia_agent_user')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_ia_agent` ADD KEY `idx_ia_agent_user` (`id_user`)'
                );
            }
            if (! $this->constraintExists('pkg_ia_agent', 'fk_ia_agent_user')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_ia_agent` ADD CONSTRAINT `fk_ia_agent_user`' .
                        ' FOREIGN KEY (`id_user`) REFERENCES `pkg_user` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }

            if (! $this->columnExists('pkg_did_destination', 'id_ia_agent')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_did_destination` ADD `id_ia_agent` int(11) DEFAULT NULL AFTER `voip_call`'
                );
            }
            if (! $this->indexExists('pkg_did_destination', 'idx_did_destination_ia_agent')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_did_destination` ADD KEY `idx_did_destination_ia_agent` (`id_ia_agent`)'
                );
            }
            if (! $this->constraintExists('pkg_did_destination', 'fk_did_destination_ia_agent')) {
                $this->executeDB(
                    'ALTER TABLE `pkg_did_destination` ADD CONSTRAINT `fk_did_destination_ia_agent`' .
                        ' FOREIGN KEY (`id_ia_agent`) REFERENCES `pkg_ia_agent` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT'
                );
            }

            $moduleId = (int) Yii::app()->db->createCommand(
                "SELECT id FROM `pkg_module` WHERE `module` = 'iaagent' LIMIT 1"
            )->queryScalar();
            if ($moduleId === 0) {
                $this->executeDB(
                    'INSERT INTO `pkg_module` (`text`, `module`, `icon_cls`, `id_module`, `priority`)' .
                        ' SELECT ' . Yii::app()->db->quoteValue("t('AI Agents')") . ", 'iaagent', 'x-fa fa-desktop', 5, 17" .
                        ' FROM DUAL WHERE NOT EXISTS (' .
                        " SELECT 1 FROM `pkg_module` WHERE `module` = 'iaagent'" .
                        ')'
                );
                $moduleId = (int) Yii::app()->db->createCommand(
                    "SELECT id FROM `pkg_module` WHERE `module` = 'iaagent' LIMIT 1"
                )->queryScalar();
            }
            if ($moduleId <= 0) {
                throw new RuntimeException('Unable to register the iaagent menu module.');
            }
            $groupModuleCommand = Yii::app()->db->createCommand(
                "INSERT INTO `pkg_group_module` (`id_group`, `id_module`, `action`, `show_menu`, `createShortCut`, `createQuickStart`)
                 SELECT 1, :moduleIdInsert, 'crud', 1, 0, 0 FROM DUAL
                 WHERE NOT EXISTS (
                     SELECT 1 FROM `pkg_group_module` WHERE `id_group` = 1 AND `id_module` = :moduleIdExists
                 )"
            );
            $groupModuleCommand->bindValue(':moduleIdInsert', $moduleId, PDO::PARAM_INT);
            $groupModuleCommand->bindValue(':moduleIdExists', $moduleId, PDO::PARAM_INT);
            $groupModuleCommand->execute();

            $version = '8.0.0.21';
            $this->update($version);
        }

        //2026-12-03
        if ($version == '8.0.0.21') {
            $this->logMessage('Applying database migration 8.0.0.21 -> 8.0.0.22 for optional OpenAI credential sharing.');

            if (! $this->tableExists('pkg_ia_agent')) {
                throw new RuntimeException('AI agent registry does not exist before credential-sharing migration.');
            }
            if (! $this->columnExists('pkg_ia_agent', 'share_openai_credentials')) {
                $this->executeDB(
                    "ALTER TABLE `pkg_ia_agent` ADD `share_openai_credentials` tinyint(1) NOT NULL DEFAULT '0' AFTER `backend_url`"
                );
            }

            $version = '8.0.0.22';
            $this->update($version);
        }

        //2026-12-08
        if ($version == '8.0.0.22') {
            $this->logMessage('Applying database migration 8.0.0.22 -> 8.0.0.23 for CDR prefix summaries.');

            $summaryTables = [
                'pkg_cdr_summary_day_prefix' => "CREATE TABLE IF NOT EXISTS `pkg_cdr_summary_day_prefix` (
                    `id` int NOT NULL AUTO_INCREMENT,
                    `day` varchar(10) NOT NULL,
                    `id_prefix` int NOT NULL,
                    `sessiontime` bigint NOT NULL,
                    `aloc_all_calls` int NOT NULL,
                    `nbcall` int NOT NULL,
                    `nbcall_fail` int NOT NULL DEFAULT '0',
                    `buycost` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `sessionbill` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `lucro` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `asr` decimal(8,4) NOT NULL DEFAULT '0.0000',
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_day_prefix` (`day`,`id_prefix`),
                    KEY `day` (`day`),
                    KEY `id_prefix` (`id_prefix`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3",
                'pkg_cdr_summary_month_prefix' => "CREATE TABLE IF NOT EXISTS `pkg_cdr_summary_month_prefix` (
                    `id` int NOT NULL AUTO_INCREMENT,
                    `month` varchar(20) NOT NULL,
                    `id_prefix` int NOT NULL,
                    `sessiontime` bigint NOT NULL,
                    `aloc_all_calls` int NOT NULL,
                    `nbcall` int NOT NULL,
                    `nbcall_fail` int NOT NULL DEFAULT '0',
                    `buycost` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `sessionbill` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `lucro` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `asr` decimal(8,4) NOT NULL DEFAULT '0.0000',
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_month_prefix` (`month`,`id_prefix`),
                    KEY `month` (`month`),
                    KEY `id_prefix` (`id_prefix`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3",
                'pkg_cdr_summary_prefix' => "CREATE TABLE IF NOT EXISTS `pkg_cdr_summary_prefix` (
                    `id` int NOT NULL AUTO_INCREMENT,
                    `id_prefix` int NOT NULL,
                    `sessiontime` bigint NOT NULL,
                    `aloc_all_calls` int NOT NULL,
                    `nbcall` int NOT NULL,
                    `nbcall_fail` int NOT NULL DEFAULT '0',
                    `buycost` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `sessionbill` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `lucro` decimal(18,6) NOT NULL DEFAULT '0.000000',
                    `asr` decimal(8,4) NOT NULL DEFAULT '0.0000',
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_summary_prefix` (`id_prefix`),
                    KEY `id_prefix` (`id_prefix`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3",
            ];
            foreach ($summaryTables as $table => $sql) {
                $this->executeDB($sql);
            }

            $summaryIndexes = [
                ['pkg_cdr_summary_day_prefix', 'uq_day_prefix', ['day', 'id_prefix']],
                ['pkg_cdr_summary_month_prefix', 'uq_month_prefix', ['month', 'id_prefix']],
                ['pkg_cdr_summary_prefix', 'uq_summary_prefix', ['id_prefix']],
            ];
            foreach ($summaryIndexes as $summaryIndex) {
                $this->ensureSummaryUniqueIndex($summaryIndex[0], $summaryIndex[1], $summaryIndex[2]);
            }

            $modules = [
                ["t('Summary Day Prefix')", 'callsummarydayprefix', 15],
                ["t('Summary Month Prefix')", 'callsummarymonthprefix', 16],
                ["t('Summary per Prefix')", 'callsummaryperprefix', 17],
            ];
            foreach ($modules as $module) {
                $command = Yii::app()->db->createCommand(
                    'INSERT INTO `pkg_module` (`text`, `module`, `icon_cls`, `id_module`, `priority`)
                     SELECT :text, :module, \'x-fa fa-desktop\', 9, :priority FROM DUAL
                     WHERE NOT EXISTS (SELECT 1 FROM `pkg_module` WHERE `module` = :existingModule)'
                );
                $command->bindValue(':text', $module[0], PDO::PARAM_STR);
                $command->bindValue(':module', $module[1], PDO::PARAM_STR);
                $command->bindValue(':priority', $module[2], PDO::PARAM_INT);
                $command->bindValue(':existingModule', $module[1], PDO::PARAM_STR);
                $command->execute();

                $moduleId = (int) Yii::app()->db->createCommand(
                    'SELECT id FROM `pkg_module` WHERE `module` = :module LIMIT 1'
                )->queryScalar([':module' => $module[1]]);
                if ($moduleId <= 0) {
                    throw new RuntimeException('Unable to register prefix summary module ' . $module[1] . '.');
                }
                $permission = Yii::app()->db->createCommand(
                    "INSERT INTO `pkg_group_module`
                        (`id_group`, `id_module`, `action`, `show_menu`, `createShortCut`, `createQuickStart`)
                     SELECT 1, :moduleIdInsert, 'r', 1, 1, 1 FROM DUAL
                     WHERE NOT EXISTS (
                         SELECT 1 FROM `pkg_group_module`
                         WHERE `id_group` = 1 AND `id_module` = :moduleIdExists
                     )"
                );
                $permission->bindValue(':moduleIdInsert', $moduleId, PDO::PARAM_INT);
                $permission->bindValue(':moduleIdExists', $moduleId, PDO::PARAM_INT);
                $permission->execute();
            }

            $version = '8.0.0.23';
            $this->update($version);
        }

        if ($version == '8.0.0.23') {
            $this->logMessage('Applying database migration 8.0.0.23 -> 8.0.0.24 for native NOWPayments.');
            $transaction = Yii::app()->db->beginTransaction();
            try {
                $this->executeDB("DELETE FROM `pkg_method_pay` WHERE LOWER(`payment_method`) = 'nowpayments'");
                $this->executeDB(
                    "INSERT INTO `pkg_method_pay`
                        (`id_user`, `payment_method`, `show_name`, `country`, `active`, `active_agent`,
                         `url`, `username`, `pagseguro_TOKEN`, `fee`, `client_id`, `client_secret`, `min`, `max`, `showFields`)
                     VALUES (1, 'nowpayments', 'Now Payments', 'Global', 0, 0,
                             '', '', '', 0, NULL, NULL, 10, 20,
                             'payment_method,show_name,id_user,country,active,min,max,client_id,client_secret,fee')"
                );
                $transaction->commit();
            } catch (Exception $e) {
                if ($transaction->active) {
                    $transaction->rollback();
                }
                throw $e;
            }

            $version = '8.0.0.24';
            $this->update($version);
        }

        if ($version == '8.0.0.24') {
            $this->logMessage('Applying database migration 8.0.0.24 -> 8.0.0.25 for Stripe account webhooks.');
            if (! $this->columnExists('pkg_method_pay', 'stripe_webhook_secret')) {
                $this->executeDB("ALTER TABLE `pkg_method_pay` ADD `stripe_webhook_secret` VARCHAR(500) NULL AFTER `client_secret`");
            }
            $this->executeDB(
                "UPDATE `pkg_method_pay`
                 SET `showFields` = CONCAT_WS(',', NULLIF(`showFields`, ''), 'stripe_webhook_secret')
                 WHERE LOWER(`payment_method`) = 'stripe'
                   AND FIND_IN_SET('stripe_webhook_secret', COALESCE(`showFields`, '')) = 0"
            );
            $version = '8.0.0.25';
            $this->update($version);
        }

        if ($version == '8.0.0.25') {
                           $this->logMessage('Applying database migration 8.0.0.25 -> 8.0.0.26 for actual NOWPayments credit and decimal fees.');
                           $this->executeDB("ALTER TABLE `pkg_method_pay` MODIFY `fee` DECIMAL(5,2) NOT NULL DEFAULT '0.00'");
                           $this->executeDB(
                               "CREATE TABLE IF NOT EXISTS `pkg_nowpayments_credit` (
                 `id_method` INT NOT NULL,
                 `order_hash` CHAR(64) NOT NULL,
                 `payment_id` VARCHAR(64) NOT NULL,
                 `id_user` INT NOT NULL,
                 `currency` CHAR(3) NOT NULL,
                 `pay_currency` VARCHAR(32) NOT NULL,
                 `exchange_rate` DECIMAL(50,24) NOT NULL,
                 `fee_percent` DECIMAL(5,2) NOT NULL,
                 `actually_paid` DECIMAL(50,24) NOT NULL,
                 `provider_fee` DECIMAL(30,12) NOT NULL,
                 `credited_amount` DECIMAL(24,8) NOT NULL,
                 `payment_status` VARCHAR(32) NOT NULL,
                 `updated_at` DATETIME NOT NULL,
                 PRIMARY KEY (`id_method`, `order_hash`),
                 UNIQUE KEY `nowpayments_method_payment` (`id_method`, `payment_id`),
                 KEY `nowpayments_credit_user` (`id_user`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3"
                           );
            $version = '8.0.0.26';
            $this->update($version);
        }

        if ($version == '8.0.0.26') {
            $this->logMessage('Applying database migration 8.0.0.26 -> 8.0.0.27 for payment notification email.');
            if (! $this->columnExists('pkg_method_pay', 'notification_email')) {
                $this->executeDB("ALTER TABLE `pkg_method_pay` ADD `notification_email` VARCHAR(254) NULL AFTER `client_secret`");
            }
            $this->executeDB(
                "UPDATE `pkg_method_pay`
                 SET `showFields` = CONCAT_WS(',', NULLIF(`showFields`, ''), 'notification_email')
                 WHERE `payment_method` = 'nowpayments'
                   AND FIND_IN_SET('notification_email', COALESCE(`showFields`, '')) = 0"
            );
            $version = '8.0.0.27';
            $this->update($version);
        }

        if ($version == '8.0.0.27') {
            $this->logMessage('Applying database migration 8.0.0.27 -> 8.0.0.28 for Telegram contact fields.');
            if (! $this->columnExists('pkg_user', 'telegram_id')) {
                $this->executeDB("ALTER TABLE `pkg_user` ADD `telegram_id` varchar(20) DEFAULT ''");
            }
            if (! $this->columnExists('pkg_user', 'telegram_username')) {
                $this->executeDB("ALTER TABLE `pkg_user` ADD `telegram_username` varchar(33) DEFAULT ''");
            }
            $version = '8.0.0.28';
            $this->update($version);
        }

        if ($version == '8.0.0.28') {
            $this->logMessage('Applying database migration 8.0.0.28 -> 8.0.0.29 for ProxyPay.');
            foreach ([
                'proxypay_key' => 'VARCHAR(500) NULL',
                'proxypay_entity' => 'VARCHAR(5) NULL',
                'proxypay_hours' => 'INT NOT NULL DEFAULT 24',
                'proxypay_sandbox' => 'TINYINT NOT NULL DEFAULT 1',
            ] as $column => $definition) {
                if (! $this->columnExists('pkg_method_pay', $column)) {
                    $this->executeDB("ALTER TABLE pkg_method_pay ADD `$column` $definition");
                }
            }
            $this->executeDB("CREATE TABLE IF NOT EXISTS `pkg_proxypay_payment` (
              `order_id` CHAR(32) NOT NULL PRIMARY KEY,
              `id_method` INT NOT NULL,
              `id_user` INT NOT NULL,
              `owner_id` INT NOT NULL,
              `sandbox` TINYINT NOT NULL,
              `entity_id` INT NOT NULL,
              `reference_id` BIGINT UNSIGNED NOT NULL,
              `payment_id` BIGINT UNSIGNED NULL,
              `amount` DECIMAL(10,2) NOT NULL,
              `credit` DECIMAL(10,2) NOT NULL,
              `created_at` DATETIME NOT NULL,
              `expires_at` DATETIME NOT NULL,
              `paid_at` DATETIME NULL,
              `id_refill` INT NULL,
              UNIQUE KEY `proxypay_event` (`sandbox`,`entity_id`,`payment_id`),
              KEY `proxypay_customer` (`id_user`,`created_at`)
            ) ENGINE=InnoDB");
            $this->executeDB("INSERT INTO `pkg_method_pay`
            (id_user, payment_method, show_name, country, active, active_agent, url, username, pagseguro_TOKEN, fee, min, max, showFields)
            SELECT 1, 'proxypay', 'ProxyPay (Multicaixa)', 'Global', 0, 0, '', '', '', 0, 500, 100000,
            'payment_method,show_name,id_user,country,active,min,max,fee,proxypay_key,proxypay_entity,proxypay_hours,proxypay_sandbox'
            FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM pkg_method_pay WHERE payment_method = 'proxypay' AND id_user = 1)");
            $version = '8.0.0.29';
            $this->update($version);
        }

        if ($version == '8.0.0.29') {
            $this->logMessage('Applying database migration 8.0.0.29 -> 8.0.0.30 for Nano payments.');
            $this->executeDB("CREATE TABLE IF NOT EXISTS `pkg_nano_payment` (
              `order_id` CHAR(32) NOT NULL PRIMARY KEY,
              `id_method` INT NOT NULL,
              `id_user` INT NOT NULL,
              `owner_id` INT NOT NULL,
              `address` CHAR(65) NOT NULL,
              `credit` DECIMAL(15,8) NOT NULL,
              `micro_xno` BIGINT UNSIGNED NOT NULL,
              `created_at` BIGINT NOT NULL,
              `reserved` TINYINT NULL,
              `send_hash` CHAR(64) NULL,
              UNIQUE KEY `nano_amount` (`address`, `micro_xno`, `reserved`),
              UNIQUE KEY `nano_transfer` (`send_hash`),
              KEY `nano_pending` (`reserved`, `created_at`)
            ) ENGINE=InnoDB");
            $version = '8.0.0.30';
            $this->update($version);
        }

        if ($version == '8.0.0.30') {
            $this->logMessage('Applying database migration 8.0.0.30 -> 8.0.0.31 for archived CDR caller ID.');
            if (! $this->columnExists('pkg_cdr_archive', 'callerid')) {
                $lockWaitTimeout = (int) Yii::app()->db->createCommand('SELECT @@SESSION.lock_wait_timeout')->queryScalar();
                $this->executeDB('SET SESSION lock_wait_timeout = 5');
                try {
                    // Require a metadata-only change even on large archives.
                    $this->executeDB('ALTER TABLE `pkg_cdr_archive`
                        ADD COLUMN `callerid` VARCHAR(40) DEFAULT NULL, ALGORITHM=INSTANT');
                } finally {
                    $this->executeDB('SET SESSION lock_wait_timeout = ' . $lockWaitTimeout);
                }
            }

            $version = '8.0.0.31';
            $this->update($version);
        }
    }



    private function tableExists($table)
    {
        $command = Yii::app()->db->createCommand(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tableName'
        );
        $command->bindValue(':tableName', $table, PDO::PARAM_STR);
        return (int) $command->queryScalar() === 1;
    }

    private function columnExists($table, $column)
    {
        $command = Yii::app()->db->createCommand(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tableName AND COLUMN_NAME = :columnName'
        );
        $command->bindValue(':tableName', $table, PDO::PARAM_STR);
        $command->bindValue(':columnName', $column, PDO::PARAM_STR);
        return (int) $command->queryScalar() === 1;
    }

    private function indexExists($table, $index)
    {
        $command = Yii::app()->db->createCommand(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tableName AND INDEX_NAME = :indexName'
        );
        $command->bindValue(':tableName', $table, PDO::PARAM_STR);
        $command->bindValue(':indexName', $index, PDO::PARAM_STR);
        return (int) $command->queryScalar() > 0;
    }

    private function constraintExists($table, $constraint)
    {
        $command = Yii::app()->db->createCommand(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :tableName AND CONSTRAINT_NAME = :constraintName'
        );
        $command->bindValue(':tableName', $table, PDO::PARAM_STR);
        $command->bindValue(':constraintName', $constraint, PDO::PARAM_STR);
        return (int) $command->queryScalar() > 0;
    }

    private function ensureSummaryUniqueIndex($table, $index, array $columns)
    {
        if ($this->indexExists($table, $index)) {
            return;
        }

        $this->deduplicateSummaryTable($table, $columns);
        $quotedColumns = [];
        foreach ($columns as $column) {
            $quotedColumns[] = '`' . $column . '`';
        }
        $this->executeDB(
            'ALTER TABLE `' . $table . '` ADD UNIQUE KEY `' . $index . '` (' .
                implode(', ', $quotedColumns) . ')'
        );
    }

    private function deduplicateSummaryTable($table, array $columns)
    {
        $identifiers = array_merge([$table], $columns);
        foreach ($identifiers as $identifier) {
            if (! preg_match('/^[a-z0-9_]+$/i', $identifier)) {
                throw new InvalidArgumentException('Invalid summary table identifier: ' . $identifier);
            }
        }

        $conditions = [];
        foreach ($columns as $column) {
            $conditions[] = 'older.`' . $column . '` = newer.`' . $column . '`';
        }
        $conditions[] = 'older.`id` < newer.`id`';

        $this->executeDB(
            'DELETE older FROM `' . $table . '` AS older
             INNER JOIN `' . $table . '` AS newer ON ' . implode(' AND ', $conditions)
        );
    }

    private function rowExists($table, $column, $value)
    {
        $command = Yii::app()->db->createCommand(
            'SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` = :value'
        );
        $command->bindValue(':value', $value, PDO::PARAM_INT);
        return (int) $command->queryScalar() > 0;
    }

    /**
     * Convert only legacy technology tokens. SIP usernames, table names, and
     * arbitrary descriptions must remain unchanged.
     */
    private function migrateLegacySipReferences()
    {
        $references = [
            ['pkg_did_destination', 'destination', ['SIP/', 'sip/', 'Sip/']],
            ['pkg_campaign', 'forward_number', ['SIP|', 'sip|', 'Sip|', 'SIP/', 'sip/', 'Sip/']],
        ];

        foreach ($references as $reference) {
            [$table, $column, $tokens] = $reference;
            $expression = '`' . $column . '`';
            foreach ($tokens as $token) {
                $replacement = strpos($token, '|') !== false
                    ? 'pjsip|'
                    : (substr($token, -1) === ':' ? 'pjsip:' : 'PJSIP/');
                $expression = 'REPLACE(' . $expression . ', ' .
                    Yii::app()->db->quoteValue($token) . ', ' .
                    Yii::app()->db->quoteValue($replacement) . ')';
            }

            $affected = $this->executeDB(
                'UPDATE `' . $table . '` SET `' . $column . '` = ' . $expression .
                    ' WHERE `' . $column . '` IS NOT NULL AND `' . $column . '` <> ' . $expression
            );
            $this->logMessage('Converted ' . (int) $affected . ' legacy SIP reference(s) in ' . $table . '.' . $column . '.');
        }

        // pkg_sip is still the MBilling table name in version 8. It has no
        // pkg_sip technology column; sip_config is the only free-text field
        // where a legacy SIP dial/URI token may need conversion.
        if ($this->columnExists('pkg_sip', 'sip_config')) {
            $tokens = ['SIP/', 'sip/', 'Sip/'];
            $expression = '`sip_config`';
            foreach ($tokens as $token) {
                $replacement = substr($token, -1) === ':' ? 'pjsip:' : 'PJSIP/';
                $expression = 'REPLACE(' . $expression . ', ' .
                    Yii::app()->db->quoteValue($token) . ', ' .
                    Yii::app()->db->quoteValue($replacement) . ')';
            }

            $affected = $this->executeDB(
                'UPDATE `pkg_sip` SET `sip_config` = ' . $expression .
                    ' WHERE `sip_config` IS NOT NULL AND `sip_config` <> ' . $expression
            );
            $this->logMessage('Converted ' . (int) $affected . ' legacy SIP reference(s) in pkg_sip.sip_config.');
        }
    }

    public function executeDB($sql)
    {
        try {
            return Yii::app()->db->createCommand($sql)->execute();
        } catch (Exception $e) {
            $this->logMessage('Database migration failed: ' . $e->getMessage(), true);
            throw $e;
        }
    }

    public function update($version = '')
    {
        if (! preg_match('/^\d+\.\d+\.\d+\.\d+$/', $version)) {
            throw new InvalidArgumentException('Invalid MagnusBilling database version: ' . $version);
        }

        $command = Yii::app()->db->createCommand(
            "UPDATE pkg_configuration SET config_value = :version WHERE config_key = 'version'"
        );
        $command->bindValue(':version', $version, PDO::PARAM_STR);
        $command->execute();

        $storedVersion = Yii::app()->db->createCommand(
            "SELECT config_value FROM pkg_configuration WHERE config_key = 'version' LIMIT 1"
        )->queryScalar();

        if ($storedVersion !== $version) {
            throw new RuntimeException('Unable to persist database version ' . $version . '.');
        }

        $this->logMessage('Database version updated to ' . $version . '.');
    }

    private function logMessage($message, $error = false)
    {
        $stream = $error ? STDERR : STDOUT;
        fwrite($stream, '[UpdateMysql] ' . $message . PHP_EOL);
    }
}
