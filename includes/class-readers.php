<?php
/**
 * Readers: each one knows how a competition plugin stores its draws.
 * A reader returns a list of draws in one shape, so the report doesn't care where they came from.
 *
 * @package DrawPnL
 */

namespace DrawPnL;

defined( 'ABSPATH' ) || exit;

interface Reader {
	/** Short label shown in the report. */
	public function label();

	/** Is the competition plugin this reader understands active? */
	public function available();

	/**
	 * @return array[] Each: product_id, name, price, max_tickets, start_ts, end_ts, status, free_entries (int|null = not recorded).
	 */
	public function draws();
}

/**
 * Any WooCommerce product ticked "This product is a draw" on its edit screen.
 * Works with no competition plugin at all.
 */
class Reader_Generic implements Reader {

	private static function local_ts( $local ) {
		try {
			return ( new \DateTime( $local, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	public function label() {
		return __( 'Marked as draw', 'prize-draw-profit-for-woocommerce' );
	}

	public function available() {
		return true;
	}

	public function draws() {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'meta_key'       => '_drawpnl_is_draw', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$start = get_post_meta( $id, '_drawpnl_start', true );
			$end   = get_post_meta( $id, '_drawpnl_end', true );
			$out[] = array(
				'product_id'   => $id,
				'name'         => $p->get_name(),
				'price'        => (float) $p->get_price(),
				'max_tickets'  => (int) get_post_meta( $id, '_drawpnl_max_tickets', true ),
				'start_ts'     => $start ? self::local_ts( $start . ' 00:00:00' ) : (int) get_post_time( 'U', true, $id ),
				'end_ts'       => $end ? self::local_ts( $end . ' 23:59:59' ) : 0,
				'status'       => '',
				'free_entries' => null,
			);
		}
		return $out;
	}
}

/**
 * WooCommerce Lottery by wpgenie (CodeCanyon) — also the data layout Quantum Competitions migrates from.
 * Draws are products of type "lottery". The same product can be relisted for a new draw:
 * each relist date is kept in _lottery_relisted_history, so one product can hold several draws ("rounds").
 * Dates are stored as local site time, "YYYY-MM-DD HH:MM". No postal-entry record in the core plugin.
 */
class Reader_WPGenie implements Reader {

	const MAX_PAST_ROUNDS = 5;

	public function label() {
		return 'WooCommerce Lottery';
	}

	public function available() {
		return class_exists( 'WC_Product_Lottery' ) || taxonomy_exists( 'product_type' ) && term_exists( 'lottery', 'product_type' );
	}

	private static function ts( $local ) {
		if ( ! $local ) {
			return 0;
		}
		try {
			return ( new \DateTime( $local, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	public function draws() {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'taxonomy' => 'product_type',
						'field'    => 'slug',
						'terms'    => 'lottery',
					),
				),
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$closed = (string) get_post_meta( $id, '_lottery_closed', true );
			$status = '1' === $closed ? __( 'failed', 'prize-draw-profit-for-woocommerce' ) : ( '2' === $closed ? __( 'finished', 'prize-draw-profit-for-woocommerce' ) : '' );

			// Round boundaries: each relist starts a new draw on the same product.
			$relists = array_filter( array_map( array( __CLASS__, 'ts' ), (array) get_post_meta( $id, '_lottery_relisted_history', false ) ) );
			sort( $relists );
			$bounds = array_merge( array( 0 ), $relists );
			$rounds = count( $bounds );

			for ( $i = $rounds - 1; $i >= max( 0, $rounds - 1 - self::MAX_PAST_ROUNDS ); $i-- ) {
				$current = ( $i === $rounds - 1 );
				$since   = $bounds[ $i ];
				$until   = $current ? null : $bounds[ $i + 1 ];
				$out[]   = array(
					'product_id'   => $id,
					'round'        => $since,
					'since'        => $since ? $since : null,
					'until'        => $until,
					'name'         => $p->get_name() . ( $rounds > 1 ? ' — ' . sprintf( /* translators: %d: draw number */ __( 'draw %d', 'prize-draw-profit-for-woocommerce' ), $i + 1 ) : '' ),
					'price'        => (float) $p->get_price(),
					'max_tickets'  => (int) get_post_meta( $id, '_max_tickets', true ),
					'start_ts'     => $current ? self::ts( get_post_meta( $id, '_lottery_dates_from', true ) ) : $since,
					'end_ts'       => $current ? self::ts( get_post_meta( $id, '_lottery_dates_to', true ) ) : (int) $until,
					'status'       => $current ? $status : __( 'finished', 'prize-draw-profit-for-woocommerce' ),
					'free_entries' => null,
				);
			}
		}
		return $out;
	}
}

/**
 * WPHostee Competitions for WooCommerce (free on WordPress.org).
 * Draw details live in {prefix}wphc_competitions; every ticket is a row in {prefix}wphc_entries.
 */
class Reader_WPHostee implements Reader {

	public function label() {
		return 'WPHostee';
	}

	public function available() {
		// WPHC_DB_VERSION is defined while WPHostee is active and its tables are installed.
		return defined( 'WPHC_DB_VERSION' );
	}

	public function draws() {
		global $wpdb;
		// WPHostee keeps draws in its own table; there is no API to list them.
		$rows = wp_cache_get( 'wphc_competitions', 'drawpnl' );
		if ( false === $rows ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, status, max_tickets, starts_at, closes_at FROM %i', $wpdb->prefix . 'wphc_competitions' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			wp_cache_set( 'wphc_competitions', $rows, 'drawpnl', MINUTE_IN_SECONDS );
		}
		$out  = array();
		foreach ( $rows as $row ) {
			$p = wc_get_product( (int) $row['id'] );
			if ( ! $p ) {
				continue;
			}
			// Entries that didn't come through the shop (postal / free route), confirmed or paid.
			$free = wp_cache_get( 'wphc_free_' . (int) $row['id'], 'drawpnl' );
			if ( false === $free ) {
				$free = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->prepare(
						"SELECT COUNT(*) FROM %i WHERE competition_id = %d AND source <> 'online' AND status IN ('paid','confirmed','winner')",
						$wpdb->prefix . 'wphc_entries',
						(int) $row['id']
					)
				);
				wp_cache_set( 'wphc_free_' . (int) $row['id'], $free, 'drawpnl', MINUTE_IN_SECONDS );
			}
			$out[] = array(
				'product_id'   => (int) $row['id'],
				'name'         => $p->get_name(),
				'price'        => (float) $p->get_price(),
				'max_tickets'  => (int) $row['max_tickets'],
				'start_ts'     => $row['starts_at'] ? strtotime( $row['starts_at'] . ' UTC' ) : 0,
				'end_ts'       => $row['closes_at'] ? strtotime( $row['closes_at'] . ' UTC' ) : 0,
				'status'       => (string) $row['status'],
				'free_entries' => $free,
			);
		}
		return $out;
	}
}
