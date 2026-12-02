<?php
/**
 * Pure P&L maths for one draw. No WordPress calls, so it can be tested on its own.
 *
 * @package DrawPnL
 */

namespace DrawPnL;

defined( 'ABSPATH' ) || exit;

class Calculator {

	/**
	 * @param array $d {
	 *   price            float  Ticket price paid by the player.
	 *   paid_tickets     int    Paid tickets sold (net of refunds).
	 *   ticket_income    float  Money taken for those tickets (net of discounts and refunds).
	 *   orders           int    Number of paid orders (for the fixed part of card fees).
	 *   free_entries     int    Postal / free entries.
	 *   max_tickets      int    Total places in the draw (0 = unlimited).
	 *   prize_cost       float  What the prize cost, including any VAT paid.
	 *   prize_vat_reclaim bool  Operator can reclaim VAT on the prize (HMRC view only).
	 *   other_costs      float  Ads, platform, agency etc. for this draw.
	 *   fee_pct          float  Card fee percentage, e.g. 1.5.
	 *   fee_fixed        float  Card fee per order, e.g. 0.20.
	 * }
	 * @return array
	 */
	public static function draw( array $d ) {
		$d = wp_parse_args_lite(
			$d,
			array(
				'price'             => 0.0,
				'paid_tickets'      => 0,
				'ticket_income'     => 0.0,
				'orders'            => 0,
				'free_entries'      => 0,
				'max_tickets'       => 0,
				'prize_cost'        => 0.0,
				'prize_vat_reclaim' => false,
				'other_costs'       => 0.0,
				'fee_pct'           => 1.5,
				'fee_fixed'         => 0.20,
			)
		);

		$income = (float) $d['ticket_income'];
		$pct    = (float) $d['fee_pct'] / 100;
		$fees   = round( $income * $pct + (int) $d['orders'] * (float) $d['fee_fixed'], 2 );

		// Average basket, used to spread the fixed per-order fee across tickets.
		$basket = ( $d['orders'] > 0 && $d['paid_tickets'] > 0 ) ? $d['paid_tickets'] / $d['orders'] : 3;

		$prize_gross = (float) $d['prize_cost'];
		$prize_net   = $d['prize_vat_reclaim'] ? round( $prize_gross / 1.2, 2 ) : $prize_gross;
		$other       = (float) $d['other_costs'];

		$vat_out = round( $income / 6, 2 );

		$paid_places = $d['max_tickets'] > 0 ? max( 0, (int) $d['max_tickets'] - (int) $d['free_entries'] ) : 0;
		// Use the average price actually paid (bundles, multi-buys and coupons), falling back to the list price before any sales.
		$price = ( $d['paid_tickets'] > 0 && $income > 0 ) ? $income / $d['paid_tickets'] : (float) $d['price'];

		$views = array();
		foreach ( array( 'hmrc', 'exempt' ) as $view ) {
			$is_hmrc   = ( 'hmrc' === $view );
			$vat       = $is_hmrc ? $vat_out : 0.0;
			$prize     = $is_hmrc ? $prize_net : $prize_gross;
			$profit    = round( $income - $vat - $fees - $prize - $other, 2 );
			$per_entry = ( $is_hmrc ? $price * 5 / 6 : $price ) - $price * $pct - (float) $d['fee_fixed'] / $basket;
			$fixed     = $prize + $other;
			$be        = $per_entry > 0 ? (int) ceil( $fixed / $per_entry ) : null;

			$views[ $view ] = array(
				'vat'            => $vat,
				'prize'          => $prize,
				'profit'         => $profit,
				'keep_per_entry' => round( $per_entry, 4 ),
				'keep_exact'     => $per_entry,
				'break_even'     => $be,
				'break_even_pct' => ( $be && $paid_places ) ? round( $be / $paid_places * 100, 1 ) : null,
			);
		}

		$all_entries = (int) $d['paid_tickets'] + (int) $d['free_entries'];

		return array(
			'ticket_income' => round( $income, 2 ),
			'fees'          => $fees,
			'other_costs'   => $other,
			'paid_places'   => $paid_places,
			'free_share'    => $all_entries ? round( $d['free_entries'] / $all_entries * 100, 1 ) : 0,
			'sold_pct'      => $paid_places ? round( $d['paid_tickets'] / $paid_places * 100, 1 ) : null,
			'hmrc'          => $views['hmrc'],
			'exempt'        => $views['exempt'],
		);
	}

	/**
	 * Projected paid tickets at the end date, at today's selling pace.
	 */
	public static function pace( $sold, $start_ts, $end_ts, $now_ts ) {
		if ( ! $start_ts || ! $end_ts || $now_ts <= $start_ts || $end_ts <= $start_ts ) {
			return null;
		}
		if ( $now_ts >= $end_ts ) {
			return (int) $sold;
		}
		$elapsed = $now_ts - $start_ts;
		return (int) round( $sold * ( $end_ts - $start_ts ) / $elapsed );
	}
}

/**
 * Minimal defaults merge so the calculator runs without WordPress loaded (tests).
 */
function wp_parse_args_lite( array $args, array $defaults ) {
	return array_merge( $defaults, array_intersect_key( $args, $defaults ) );
}
