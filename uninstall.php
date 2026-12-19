<?php
/**
 * Uninstall handler for ProtocolCart AI Shopping.
 *
 * @package ProtocolCart_AI_Shopping
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pcart_dir_settings' );
delete_option( 'pcart_dir_bot_counts' );
delete_option( 'pcart_dir_recent_visits' );
delete_option( 'pcart_dir_ai_orders_summary' );
delete_option( 'pcart_dir_card_shield_stats' );
delete_option( 'pcart_dir_indexnow_key' );
delete_transient( 'pcart_dir_cache_ucp' );
delete_transient( 'pcart_dir_cache_acp' );
