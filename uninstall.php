<?php
/**
 * Uninstall SMSTunnel Member SMS Alerts
 *
 * @author NARBOWEB SRL <support@smstunnel.io>
 * @copyright 2024-2026 NARBOWEB SRL
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('smstunnel_msa_settings');
delete_option('smstunnel_msa_last_texts');
delete_option('smstunnel_msa_recent');

// How many texts of each kind each member got (the request keys); kept on the members' accounts.
delete_metadata('user', 0, 'smstunnel_msa_texts', '', true);
