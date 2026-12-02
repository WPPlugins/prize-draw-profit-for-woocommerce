<?php
/**
 * Admin screens: the Draw P&L report under WooCommerce, and the "is a draw" fields on products.
 *
 * @package DrawPnL
 */

namespace DrawPnL;

defined( 'ABSPATH' ) || exit;

class Admin {

	const CAP = 'manage_woocommerce';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_post_drawpnl_save', array( __CLASS__, 'save' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_fields' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Draw P&L', 'prize-draw-profit-for-woocommerce' ), __( 'Draw P&L', 'prize-draw-profit-for-woocommerce' ), self::CAP, 'drawpnl', array( __CLASS__, 'page' ) );
	}

	public static function styles( $hook ) {
		if ( 'woocommerce_page_drawpnl' !== $hook ) {
			return;
		}
		wp_register_style( 'drawpnl-admin', false, array(), DRAWPNL_VERSION );
		wp_enqueue_style( 'drawpnl-admin' );
		wp_add_inline_style(
			'drawpnl-admin',
			'.drawpnl-box{background:#fff;border:1px solid #c3c4c7;padding:12px 14px;margin:12px 0;max-width:720px}'
			. '.drawpnl .drawpnl-neg,.drawpnl table.widefat td.drawpnl-neg{color:#b32d2e;font-weight:600}'
			. '.drawpnl .drawpnl-pos,.drawpnl table.widefat td.drawpnl-pos{color:#008a20;font-weight:600}'
			. '.drawpnl td{vertical-align:top}.drawpnl td .description{color:#646970;font-weight:400}'
			. '.drawpnl input.drawpnl-n{width:90px}'
		);
	}

	/* ---------- settings ---------- */

	public static function settings() {
		return wp_parse_args(
			get_option( 'drawpnl_settings', array() ),
			array(
				'fee_pct'   => 1.5,
				'fee_fixed' => 0.20,
			)
		);
	}

	public static function draw_inputs( $product_id, $round = 0 ) {
		if ( $round ) {
			$all = get_post_meta( $product_id, '_drawpnl_round_inputs', true );
			$in  = is_array( $all ) && isset( $all[ $round ] ) ? $all[ $round ] : array();
			return array(
				'prize_cost'        => isset( $in['prize'] ) ? (float) $in['prize'] : 0.0,
				'prize_vat_reclaim' => ! empty( $in['reclaim'] ),
				'other_costs'       => isset( $in['other'] ) ? (float) $in['other'] : 0.0,
				'free_manual'       => isset( $in['free'] ) ? $in['free'] : '',
			);
		}
		return array(
			'prize_cost'        => (float) get_post_meta( $product_id, '_drawpnl_prize_cost', true ),
			'prize_vat_reclaim' => 'yes' === get_post_meta( $product_id, '_drawpnl_prize_vat_reclaim', true ),
			'other_costs'       => (float) get_post_meta( $product_id, '_drawpnl_other_costs', true ),
			'free_manual'       => get_post_meta( $product_id, '_drawpnl_free_entries', true ),
		);
	}

	/* ---------- data ---------- */

	public static function readers() {
		$readers = array( new Reader_WPGenie(), new Reader_WPHostee(), new Reader_Generic() );
		/**
		 * Add readers for other competition plugins.
		 *
		 * @param Reader[] $readers
		 */
		return apply_filters( 'drawpnl_readers', $readers );
	}

	public static function rows() {
		$s    = self::settings();
		$seen = array();
		$rows = array();
		foreach ( self::readers() as $reader ) {
			if ( ! $reader->available() ) {
				continue;
			}
			foreach ( $reader->draws() as $draw ) {
				$draw += array(
					'round' => 0,
					'since' => null,
					'until' => null,
				);
				$key = $draw['product_id'] . '-' . (int) $draw['round'];
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;

				$in    = self::draw_inputs( $draw['product_id'], (int) $draw['round'] );
				$sales = Sales::for_product( $draw['product_id'], $draw['since'], $draw['until'] );
				// A number typed in always wins; otherwise use what the competition plugin recorded (if anything).
				$free = '' !== (string) $in['free_manual'] ? (int) $in['free_manual'] : (int) $draw['free_entries'];

				$calc = Calculator::draw(
					array_merge(
						$sales,
						array(
							'price'             => $draw['price'],
							'free_entries'      => $free,
							'max_tickets'       => $draw['max_tickets'],
							'prize_cost'        => $in['prize_cost'],
							'prize_vat_reclaim' => $in['prize_vat_reclaim'],
							'other_costs'       => $in['other_costs'],
							'fee_pct'           => $s['fee_pct'],
							'fee_fixed'         => $s['fee_fixed'],
						)
					)
				);

				$now  = time();
				$live = $draw['end_ts'] && $draw['end_ts'] > $now;
				$proj = $live ? Calculator::pace( $sales['paid_tickets'], $draw['start_ts'], $draw['end_ts'], $now ) : null;
				if ( null !== $proj && $calc['paid_places'] > 0 ) {
					$proj = min( $proj, $calc['paid_places'] ); // A draw can't sell more than its paid places.
				}

				$rows[] = compact( 'draw', 'in', 'sales', 'free', 'calc', 'live', 'proj', 'key' ) + array( 'source' => $reader->label() );
			}
		}
		return $rows;
	}

	/** Ticket money from paid orders in the last 12 months, across the draws in the report. */
	public static function rolling_12m( $rows ) {
		$since = strtotime( '-12 months' );
		$total = 0.0;
		foreach ( $rows as $r ) {
			$from   = max( (int) $since, (int) $r['draw']['since'] );
			$total += Sales::for_product( $r['draw']['product_id'], $from, $r['draw']['until'] )['ticket_income'];
		}
		return round( $total, 2 );
	}

	/* ---------- page ---------- */

	private static function cur() {
		return html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
	}

	private static function money( $v ) {
		$v = (float) $v;
		return ( $v < 0 ? '−' : '' ) . self::cur() . number_format_i18n( abs( $v ), 0 );
	}

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s    = self::settings();
		$rows = self::rows();
		$r12  = self::rolling_12m( $rows );
		?>
		<div class="wrap drawpnl">
			<h1><?php esc_html_e( 'Draw P&L', 'prize-draw-profit-for-woocommerce' ); ?></h1>
			<p class="description"><?php esc_html_e( 'What each draw made, with VAT shown two ways: HMRC’s view once you are VAT-registered (paid prize-draw entries standard-rated at 20%), and the exempt view. It never edits your orders, prices, stock or competition settings, and no data leaves your site.', 'prize-draw-profit-for-woocommerce' ); ?></p>

			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', 'prize-draw-profit-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<div class="drawpnl-box">
				<strong><?php esc_html_e( 'VAT registration line (£90,000)', 'prize-draw-profit-for-woocommerce' ); ?></strong><br>
				<?php
				/* translators: 1: ticket money in last 12 months, 2: percentage of the 90k threshold */
				printf( esc_html__( 'Ticket money from your draws in the last 12 months: %1$s, which is %2$s%% of the line. Add any other taxable sales you make.', 'prize-draw-profit-for-woocommerce' ), esc_html( self::money( $r12 ) ), esc_html( number_format_i18n( $r12 / 90000 * 100, 0 ) ) );
				?>
				<br><span class="description"><?php esc_html_e( 'On HMRC’s view paid prize-draw entries count towards it. If entries are exempt, they don’t.', 'prize-draw-profit-for-woocommerce' ); ?></span>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="drawpnl_save">
				<?php wp_nonce_field( 'drawpnl_save' ); ?>

				<p>
					<label><?php esc_html_e( 'Card fees:', 'prize-draw-profit-for-woocommerce' ); ?>
						<input class="drawpnl-n" type="number" step="0.01" min="0" name="fee_pct" value="<?php echo esc_attr( $s['fee_pct'] ); ?>"> %</label>
					<label> + <?php echo esc_html( self::cur() ); ?><input class="drawpnl-n" type="number" step="0.01" min="0" name="fee_fixed" value="<?php echo esc_attr( $s['fee_fixed'] ); ?>"> <?php esc_html_e( 'per order', 'prize-draw-profit-for-woocommerce' ); ?></label>
				</p>

				<?php if ( ! $rows ) : ?>
					<p><?php esc_html_e( 'No draws found yet. Tick “This product is a draw” on a product (Product data → General), or use a supported competition plugin.', 'prize-draw-profit-for-woocommerce' ); ?></p>
				<?php else : ?>
				<table class="widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Draw', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Paid sold', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Free entries', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Ticket money', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Prize cost', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Other costs', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Profit, HMRC view', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Profit, exempt view', 'prize-draw-profit-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Break-even (HMRC view)', 'prize-draw-profit-for-woocommerce' ); ?></th>
					</tr></thead>
					<tbody>
					<?php
					foreach ( $rows as $r ) :
						$id     = (int) $r['draw']['product_id'];
						$fk     = $r['key'];
						$c      = $r['calc'];
						$h      = $c['hmrc'];
						$status = $r['live'] ? __( 'live', 'prize-draw-profit-for-woocommerce' ) : $r['draw']['status'];
						?>
						<tr>
							<td><a href="<?php echo esc_url( get_edit_post_link( $id ) ); ?>"><?php echo esc_html( $r['draw']['name'] ); ?></a><br>
								<span class="description"><?php echo esc_html( $r['source'] . ' · ' . self::cur() . number_format_i18n( $r['draw']['price'], 2 ) . ( $status ? ' · ' . $status : '' ) ); ?></span></td>
							<td><?php echo esc_html( number_format_i18n( $r['sales']['paid_tickets'] ) ); ?>
								<?php if ( $c['paid_places'] ) : ?>
									<br><span class="description">
									<?php
									/* translators: 1: percentage sold, 2: number of paid places */
									echo esc_html( sprintf( __( '%1$s%% of %2$s', 'prize-draw-profit-for-woocommerce' ), number_format_i18n( $c['sold_pct'], 1 ), number_format_i18n( $c['paid_places'] ) ) );
									?>
									</span>
								<?php endif; ?></td>
							<td>
								<input class="drawpnl-n" type="number" min="0" step="1" name="draw[<?php echo esc_attr( $fk ); ?>][free]" value="<?php echo esc_attr( $r['in']['free_manual'] ); ?>" placeholder="<?php echo esc_attr( null !== $r['draw']['free_entries'] ? (string) (int) $r['draw']['free_entries'] : '0' ); ?>">
								<br><span class="description">
								<?php
								/* translators: %s: share of all entries that were free */
								echo esc_html( sprintf( __( '%s%% of entries', 'prize-draw-profit-for-woocommerce' ), number_format_i18n( $c['free_share'], 1 ) ) );
								?>
								</span></td>
							<td><?php echo esc_html( self::money( $c['ticket_income'] ) ); ?></td>
							<td><?php echo esc_html( self::cur() ); ?><input class="drawpnl-n" type="number" min="0" step="0.01" name="draw[<?php echo esc_attr( $fk ); ?>][prize]" value="<?php echo esc_attr( $r['in']['prize_cost'] ); ?>"><br>
								<label class="description"><input type="checkbox" name="draw[<?php echo esc_attr( $fk ); ?>][reclaim]" value="yes" <?php checked( $r['in']['prize_vat_reclaim'] ); ?>> <?php esc_html_e( 'VAT on prize reclaimable', 'prize-draw-profit-for-woocommerce' ); ?></label></td>
							<td><?php echo esc_html( self::cur() ); ?><input class="drawpnl-n" type="number" min="0" step="0.01" name="draw[<?php echo esc_attr( $fk ); ?>][other]" value="<?php echo esc_attr( $r['in']['other_costs'] ); ?>"></td>
							<?php if ( $r['in']['prize_cost'] <= 0 ) : ?>
							<td colspan="2"><span class="description"><?php esc_html_e( 'Enter the prize cost to see profit.', 'prize-draw-profit-for-woocommerce' ); ?></span></td>
							<?php else : ?>
							<td class="<?php echo $h['profit'] < 0 ? 'drawpnl-neg' : 'drawpnl-pos'; ?>"><?php echo esc_html( self::money( $h['profit'] ) ); ?><br><span class="description">
								<?php
								/* translators: 1: VAT amount, 2: card fees amount */
								echo esc_html( sprintf( __( 'VAT %1$s · fees %2$s', 'prize-draw-profit-for-woocommerce' ), self::money( $h['vat'] ), self::money( $c['fees'] ) ) );
								?>
								</span></td>
							<td class="<?php echo $c['exempt']['profit'] < 0 ? 'drawpnl-neg' : 'drawpnl-pos'; ?>"><?php echo esc_html( self::money( $c['exempt']['profit'] ) ); ?></td>
							<?php endif; ?>
							<td>
								<?php if ( $r['in']['prize_cost'] <= 0 || ! $h['break_even'] ) : ?>
									—
								<?php else : ?>
									<?php echo esc_html( number_format_i18n( $h['break_even'] ) ); ?>
									<?php if ( $h['break_even_pct'] ) : ?>
										<br><span class="<?php echo $h['break_even_pct'] > 100 ? 'drawpnl-neg' : 'description'; ?>">
										<?php
										if ( $h['break_even_pct'] > 100 ) {
											/* translators: %s: break-even as a percentage of paid places */
											echo esc_html( sprintf( __( '%s%% of paid places: can’t break even even if every paid place sells', 'prize-draw-profit-for-woocommerce' ), number_format_i18n( $h['break_even_pct'], 1 ) ) );
										} else {
											/* translators: %s: break-even as a percentage of paid places */
											echo esc_html( sprintf( __( '%s%% of paid places', 'prize-draw-profit-for-woocommerce' ), number_format_i18n( $h['break_even_pct'], 1 ) ) );
										}
										?>
										</span>
									<?php endif; ?>
									<?php
									if ( $r['live'] && null !== $r['proj'] ) :
										$short = $r['proj'] < $h['break_even'];
										?>
										<br><span class="<?php echo $short ? 'drawpnl-neg' : 'drawpnl-pos'; ?>">
										<?php
										/* translators: %s: projected paid tickets by the end date */
										echo esc_html( sprintf( __( 'At today’s pace: %s by the end date', 'prize-draw-profit-for-woocommerce' ), number_format_i18n( $r['proj'] ) ) );
										?>
										</span>
									<?php endif; ?>
								<?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php endif; ?>
				<?php submit_button( __( 'Save and recalculate', 'prize-draw-profit-for-woocommerce' ) ); ?>
			</form>

			<?php
			/**
			 * Fires after the report table, with the calculated rows. Used by add-ons such as Prize Draw Profit Pro.
			 *
			 * @param array $rows Report rows (draw, sales, inputs and results).
			 */
			do_action( 'drawpnl_after_report', $rows );

			if ( ! has_action( 'drawpnl_after_report' ) ) :
				?>
				<p><?php esc_html_e( 'Prize Draw Profit Pro adds a price what-if for every draw and a monthly and yearly view with an export for your accountant.', 'prize-draw-profit-for-woocommerce' ); ?>
					<a href="https://thelotterycfo.com/prize-draw-profit?utm_source=drawpnl&amp;utm_medium=plugin#pro" target="_blank" rel="noopener"><?php esc_html_e( 'See Pro', 'prize-draw-profit-for-woocommerce' ); ?></a></p>
			<?php endif; ?>

			<p class="description">
				<?php esc_html_e( 'Estimates to help you plan, not tax advice. On HMRC’s view, paid prize-draw entries are standard-rated once you are VAT-registered; whether they are exempt is being tested at tribunal. Break-even uses the average price actually paid and spreads the fixed card fee over your average basket. Refunds made against the ticket line are subtracted.', 'prize-draw-profit-for-woocommerce' ); ?>
				<a href="https://thelotterycfo.com/services?utm_source=drawpnl&amp;utm_medium=plugin" target="_blank" rel="noopener"><?php esc_html_e( 'Want a second pair of eyes on your draws? The Lottery CFO →', 'prize-draw-profit-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	public static function save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'prize-draw-profit-for-woocommerce' ) );
		}
		check_admin_referer( 'drawpnl_save' );

		update_option(
			'drawpnl_settings',
			array(
				'fee_pct'   => isset( $_POST['fee_pct'] ) ? max( 0, (float) sanitize_text_field( wp_unslash( $_POST['fee_pct'] ) ) ) : 1.5,
				'fee_fixed' => isset( $_POST['fee_fixed'] ) ? max( 0, (float) sanitize_text_field( wp_unslash( $_POST['fee_fixed'] ) ) ) : 0.20,
			)
		);

		$draws = isset( $_POST['draw'] ) && is_array( $_POST['draw'] ) ? wp_unslash( $_POST['draw'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field cast below.
		foreach ( $draws as $key => $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			list( $id, $round ) = array_map( 'absint', array_pad( explode( '-', (string) $key, 2 ), 2, 0 ) );
			if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$prize   = isset( $f['prize'] ) ? max( 0, (float) $f['prize'] ) : 0;
			$other   = isset( $f['other'] ) ? max( 0, (float) $f['other'] ) : 0;
			$reclaim = ! empty( $f['reclaim'] );
			$free    = isset( $f['free'] ) && '' !== (string) $f['free'] ? absint( $f['free'] ) : '';

			if ( $round ) {
				$all           = get_post_meta( $id, '_drawpnl_round_inputs', true );
				$all           = is_array( $all ) ? $all : array();
				$all[ $round ] = array(
					'prize'   => $prize,
					'other'   => $other,
					'reclaim' => $reclaim,
					'free'    => $free,
				);
				update_post_meta( $id, '_drawpnl_round_inputs', $all );
				continue;
			}
			self::set_meta( $id, '_drawpnl_prize_cost', $prize ? $prize : '' );
			self::set_meta( $id, '_drawpnl_other_costs', $other ? $other : '' );
			self::set_meta( $id, '_drawpnl_prize_vat_reclaim', $reclaim ? 'yes' : '' );
			self::set_meta( $id, '_drawpnl_free_entries', $free );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=drawpnl&saved=1' ) );
		exit;
	}

	/** Store a value, or remove the key when empty, so nothing is left on products that don't use it. */
	private static function set_meta( $id, $key, $value ) {
		if ( '' === $value || null === $value ) {
			delete_post_meta( $id, $key );
		} else {
			update_post_meta( $id, $key, $value );
		}
	}

	/* ---------- product edit screen ---------- */

	public static function product_fields() {
		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => '_drawpnl_is_draw',
				'label'       => __( 'This product is a draw', 'prize-draw-profit-for-woocommerce' ),
				'description' => __( 'Show it in WooCommerce → Draw P&L.', 'prize-draw-profit-for-woocommerce' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_drawpnl_max_tickets',
				'label'             => __( 'Total places', 'prize-draw-profit-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'    => '_drawpnl_start',
				'label' => __( 'Draw opens', 'prize-draw-profit-for-woocommerce' ),
				'type'  => 'date',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'    => '_drawpnl_end',
				'label' => __( 'Draw closes', 'prize-draw-profit-for-woocommerce' ),
				'type'  => 'date',
			)
		);
		echo '</div>';
	}

	public static function save_product_fields( $post_id ) {
		// Nonce already checked by WooCommerce before this hook fires.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$is_draw = isset( $_POST['_drawpnl_is_draw'] );
		$max     = isset( $_POST['_drawpnl_max_tickets'] ) ? absint( wp_unslash( $_POST['_drawpnl_max_tickets'] ) ) : 0;
		self::set_meta( $post_id, '_drawpnl_is_draw', $is_draw ? 'yes' : '' );
		self::set_meta( $post_id, '_drawpnl_max_tickets', ( $is_draw && $max ) ? $max : '' );
		foreach ( array( '_drawpnl_start', '_drawpnl_end' ) as $k ) {
			$v = isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
			self::set_meta( $post_id, $k, ( $is_draw && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) ? $v : '' );
		}
		// phpcs:enable
	}
}
