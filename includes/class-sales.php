<?php
/**
 * Reads paid ticket sales for a product from WooCommerce orders. Read-only.
 *
 * One grouped SQL query per draw, so it stays quick on shops with tens of thousands of orders.
 * Works with both order storage types (classic posts table and HPOS custom tables).
 * Refunds are stored by WooCommerce as child "orders" whose line items carry negative quantity and
 * total for the same product, so summing them against the parent order gives the net figures.
 *
 * @package DrawPnL
 */

namespace DrawPnL;

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

class Sales {

	/** Order statuses that count as paid. */
	public static function paid_statuses() {
		/**
		 * Filter the order statuses counted as paid ticket sales.
		 *
		 * @param string[] $statuses Status slugs without the wc- prefix.
		 */
		return apply_filters( 'drawpnl_paid_statuses', array( 'processing', 'completed' ) );
	}

	private static function hpos() {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * @param int      $product_id Draw product ID.
	 * @param int|null $since      Only orders created on or after this timestamp.
	 * @param int|null $until      Only orders created before this timestamp (used when one product is relisted for several draws).
	 * @return array{paid_tickets:int,ticket_income:float,orders:int}
	 */
	public static function for_product( $product_id, $since = null, $until = null ) {
		global $wpdb;

		$statuses = implode(
			',',
			array_map(
				static function ( $s ) {
					return 'wc-' . sanitize_key( $s );
				},
				self::paid_statuses()
			)
		);
		$from  = gmdate( 'Y-m-d H:i:s', $since ? (int) $since : 0 );
		$to    = $until ? gmdate( 'Y-m-d H:i:s', (int) $until ) : '9999-12-31 23:59:59';
		$items = $wpdb->prefix . 'woocommerce_order_items';
		$meta  = $wpdb->prefix . 'woocommerce_order_itemmeta';

		$cache_key = 'sales_' . md5( implode( '|', array( (int) $product_id, $from, $to, $statuses, self::hpos() ? 'h' : 'p' ) ) );
		$rows      = wp_cache_get( $cache_key, 'drawpnl' );

		if ( false === $rows ) {
			if ( self::hpos() ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- aggregate report over order line items; no WooCommerce API returns per-product net sums.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT par.id AS oid, par.status AS st,
							SUM( CAST( q.meta_value AS DECIMAL(19,4) ) ) AS qty,
							SUM( CAST( t.meta_value AS DECIMAL(19,4) ) + COALESCE( CAST( tx.meta_value AS DECIMAL(19,4) ), 0 ) ) AS income
						FROM %i oi
						JOIN %i pid ON pid.order_item_id = oi.order_item_id AND pid.meta_key = '_product_id' AND pid.meta_value = %d
						JOIN %i q ON q.order_item_id = oi.order_item_id AND q.meta_key = '_qty'
						JOIN %i t ON t.order_item_id = oi.order_item_id AND t.meta_key = '_line_total'
						LEFT JOIN %i tx ON tx.order_item_id = oi.order_item_id AND tx.meta_key = '_line_tax'
						JOIN %i o ON o.id = oi.order_id
						JOIN %i par ON par.id = IF( o.type = 'shop_order_refund', o.parent_order_id, o.id )
						WHERE oi.order_item_type = 'line_item' AND par.type = 'shop_order'
							AND par.date_created_gmt >= %s AND par.date_created_gmt < %s
						GROUP BY par.id, par.status",
						$items,
						$meta,
						(int) $product_id,
						$meta,
						$meta,
						$meta,
						$wpdb->prefix . 'wc_orders',
						$wpdb->prefix . 'wc_orders',
						$from,
						$to
					),
					ARRAY_A
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- aggregate report over order line items; no WooCommerce API returns per-product net sums.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT par.ID AS oid, par.post_status AS st,
							SUM( CAST( q.meta_value AS DECIMAL(19,4) ) ) AS qty,
							SUM( CAST( t.meta_value AS DECIMAL(19,4) ) + COALESCE( CAST( tx.meta_value AS DECIMAL(19,4) ), 0 ) ) AS income
						FROM %i oi
						JOIN %i pid ON pid.order_item_id = oi.order_item_id AND pid.meta_key = '_product_id' AND pid.meta_value = %d
						JOIN %i q ON q.order_item_id = oi.order_item_id AND q.meta_key = '_qty'
						JOIN %i t ON t.order_item_id = oi.order_item_id AND t.meta_key = '_line_total'
						LEFT JOIN %i tx ON tx.order_item_id = oi.order_item_id AND tx.meta_key = '_line_tax'
						JOIN %i o ON o.ID = oi.order_id
						JOIN %i par ON par.ID = IF( o.post_type = 'shop_order_refund', o.post_parent, o.ID )
						WHERE oi.order_item_type = 'line_item' AND par.post_type = 'shop_order'
							AND par.post_date_gmt >= %s AND par.post_date_gmt < %s
						GROUP BY par.ID, par.post_status",
						$items,
						$meta,
						(int) $product_id,
						$meta,
						$meta,
						$meta,
						$wpdb->posts,
						$wpdb->posts,
						$from,
						$to
					),
					ARRAY_A
				);
			}
			wp_cache_set( $cache_key, $rows, 'drawpnl', 5 * MINUTE_IN_SECONDS );
		}

		$out = array(
			'paid_tickets'  => 0,
			'ticket_income' => 0.0,
			'orders'        => 0,
		);
		$paid = explode( ',', $statuses );
		foreach ( (array) $rows as $row ) {
			if ( ! in_array( $row['st'], $paid, true ) ) {
				continue; // Not a paid status (pending, cancelled, failed, refunded...).
			}
			$qty = (int) round( (float) $row['qty'] );
			if ( $qty <= 0 ) {
				continue; // Fully refunded order.
			}
			$out['paid_tickets']  += $qty;
			$out['ticket_income'] += (float) $row['income'];
			++$out['orders'];
		}
		$out['ticket_income'] = round( $out['ticket_income'], 2 );
		return $out;
	}
}
