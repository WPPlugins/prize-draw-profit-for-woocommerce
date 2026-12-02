<?php
/**
 * Removes only what this plugin stored: its settings and the costs typed in per draw.
 * Shop orders, products and competition data are never touched.
 *
 * @package DrawPnL
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'drawpnl_settings' );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( '_drawpnl_prize_cost', '_drawpnl_prize_vat_reclaim', '_drawpnl_other_costs', '_drawpnl_free_entries', '_drawpnl_round_inputs', '_drawpnl_is_draw', '_drawpnl_max_tickets', '_drawpnl_start', '_drawpnl_end' )" );
