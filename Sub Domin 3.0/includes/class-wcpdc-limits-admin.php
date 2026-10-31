<?php
/**
 * Admin screens for gateway limits, load balancing and store rules.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * The "Gateways" tab, and the rules form shown on each store card.
 */
final class WCPDC_Limits_Admin {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'admin_post_wcpdc_save_gateways', array( $this, 'handle_save' ) );
	}

	/**
	 * Save the gateway limits form.
	 */
	public function handle_save() {
		if ( ! current_user_can( WCPDC_Settings::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sub-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcpdc_save_gateways' );

		$saved  = WCPDC_Gateways::settings();
		$mode   = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'off';
		$mode   = in_array( $mode, array( 'off', 'round_robin', 'least_used', 'priority' ), true ) ? $mode : 'off';
		$posted = isset( $_POST['gw'] ) && is_array( $_POST['gw'] ) ? wp_unslash( $_POST['gw'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is cleaned below.

		foreach ( array_keys( WCPDC_Gateways::enabled() ) as $id ) {
			$in = isset( $posted[ $id ] ) && is_array( $posted[ $id ] ) ? $posted[ $id ] : array();

			// Usage is kept for about 13 months, so a longer window is shortened to that.
			$window = WCPDC_Rules::clean_window( isset( $in['window_n'] ) ? $in['window_n'] : 0, isset( $in['window_unit'] ) ? $in['window_unit'] : '', 24, 'hours' );
			if ( WCPDC_Rules::window_start( $window['n'], $window['unit'] ) < time() - 395 * DAY_IN_SECONDS ) {
				$window = array(
					'n'    => 395,
					'unit' => 'days',
				);
			}

			$saved['gateways'][ $id ] = array(
				'window_n'    => $window['n'],
				'window_unit' => $window['unit'],
				'use'      => ! empty( $in['use'] ) ? 1 : 0,
				'orders'   => isset( $in['orders'] ) && is_scalar( $in['orders'] ) ? absint( $in['orders'] ) : 0,
				'amount'   => isset( $in['amount'] ) && is_scalar( $in['amount'] ) ? max( 0.0, (float) wc_format_decimal( (string) $in['amount'] ) ) : 0.0,
				'priority' => isset( $in['priority'] ) && is_scalar( $in['priority'] ) ? (int) $in['priority'] : 10,
			);
		}
		$saved['mode'] = $mode;

		update_option( WCPDC_Gateways::OPTION, $saved, false );

		wp_safe_redirect( WCPDC_Admin::tab_url( 'gateways', array( 'msg' => 'gateways_saved' ) ) );
		exit;
	}

	/**
	 * The Gateways tab.
	 */
	public static function render_tab() {
		$enabled  = WCPDC_Gateways::enabled();
		$settings = WCPDC_Gateways::settings();
		$currency = get_woocommerce_currency();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wcpdc_save_gateways" />
			<?php wp_nonce_field( 'wcpdc_save_gateways' ); ?>

			<section class="wcpdc-card">
				<h2><?php esc_html_e( 'Payment gateways and limits', 'sub-domain-checkout' ); ?></h2>
				<p class="wcpdc-card__desc"><?php esc_html_e( 'These are the gateways switched on in WooCommerce. Set how much each one may take inside a time window you choose (minutes, hours, days or months), so you never go over what a merchant account allows. Leave a limit at 0 for no limit.', 'sub-domain-checkout' ); ?></p>

				<?php if ( empty( $enabled ) ) : ?>
					<p><?php esc_html_e( 'No payment gateway is enabled yet. Enable one in WooCommerce, Settings, Payments.', 'sub-domain-checkout' ); ?></p>
				<?php else : ?>
					<div class="wcpdc-tablewrap">
						<table class="wcpdc-table wcpdc-table--gateways">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Gateway', 'sub-domain-checkout' ); ?></th>
									<th><?php esc_html_e( 'Use for store payments', 'sub-domain-checkout' ); ?></th>
									<th><?php esc_html_e( 'Max orders', 'sub-domain-checkout' ); ?></th>
									<th>
										<?php
										/* translators: %s: currency code. */
										echo esc_html( sprintf( __( 'Max amount (%s)', 'sub-domain-checkout' ), $currency ) );
										?>
									</th>
									<th><?php esc_html_e( 'Within the last', 'sub-domain-checkout' ); ?></th>
									<th><?php esc_html_e( 'Priority', 'sub-domain-checkout' ); ?></th>
									<th><?php esc_html_e( 'Used in that time', 'sub-domain-checkout' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								foreach ( $enabled as $id => $title ) :
									$config = WCPDC_Gateways::config( $id );
									$usage  = WCPDC_Gateways::usage( $id, $currency );
									$ratios = array();
									if ( $config['orders'] > 0 ) {
										$ratios[] = $usage['orders'] / $config['orders'];
									}
									if ( $config['amount'] > 0 ) {
										$ratios[] = $usage['amount'] / $config['amount'];
									}
									$percent = empty( $ratios ) ? 0 : min( 100, (int) round( max( $ratios ) * 100 ) );
									$name    = 'gw[' . $id . ']';
									?>
									<tr>
										<td><strong><?php echo esc_html( $title ); ?></strong><br /><small><?php echo esc_html( $id ); ?></small></td>
										<td><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[use]" value="1" <?php checked( $config['use'] ); ?> /></td>
										<td><input type="number" min="0" step="1" class="small-text" name="<?php echo esc_attr( $name ); ?>[orders]" value="<?php echo esc_attr( (string) $config['orders'] ); ?>" /></td>
										<td><input type="number" min="0" step="0.01" class="small-text" name="<?php echo esc_attr( $name ); ?>[amount]" value="<?php echo esc_attr( (string) $config['amount'] ); ?>" /></td>
										<td class="wcpdc-window">
											<input type="number" min="1" step="1" class="small-text" name="<?php echo esc_attr( $name ); ?>[window_n]" value="<?php echo esc_attr( (string) $config['window_n'] ); ?>" />
											<select name="<?php echo esc_attr( $name ); ?>[window_unit]">
												<?php foreach ( WCPDC_Rules::unit_names() as $unit => $unit_label ) : ?>
													<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $config['window_unit'], $unit ); ?>><?php echo esc_html( $unit_label ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
										<td><input type="number" step="1" class="small-text" name="<?php echo esc_attr( $name ); ?>[priority]" value="<?php echo esc_attr( (string) $config['priority'] ); ?>" /></td>
										<td>
											<?php
											echo esc_html(
												sprintf(
													/* translators: 1: number of orders, 2: amount with currency. */
													_n( '%1$d order, %2$s', '%1$d orders, %2$s', $usage['orders'], 'sub-domain-checkout' ),
													$usage['orders'],
													html_entity_decode( wp_strip_all_tags( wc_price( $usage['amount'] ) ), ENT_QUOTES, 'UTF-8' )
												)
											);
											?>
											<?php if ( ! empty( $ratios ) ) : ?>
												<div class="wcpdc-bar" title="<?php echo esc_attr( $percent . '%' ); ?>"><span class="<?php echo $percent >= 100 ? 'is-full' : ''; ?>" style="width: <?php echo esc_attr( (string) $percent ); ?>%;"></span></div>
												<?php if ( $percent >= 100 ) : ?>
													<small style="color:#b91c1c;"><?php esc_html_e( 'Limit reached: not offered right now', 'sub-domain-checkout' ); ?></small>
												<?php endif; ?>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<p class="wcpdc-hint"><?php esc_html_e( 'The time window rolls on from now, it is not a calendar day or month. Orders that are still being paid hold their place for 30 minutes. A lower priority number comes first. The amount limit only adds up orders in the currency of the payment being made; other currencies count towards the order limit only.', 'sub-domain-checkout' ); ?></p>
				<?php endif; ?>
			</section>

			<section class="wcpdc-card">
				<h2><?php esc_html_e( 'Load balancing', 'sub-domain-checkout' ); ?></h2>
				<p class="wcpdc-card__desc"><?php esc_html_e( 'With more than one gateway you can spread customers across them. Only gateways that are switched on, allowed for the store and still under their limits are used.', 'sub-domain-checkout' ); ?></p>
				<?php
				$modes = array(
					'off'         => array( __( 'Off', 'sub-domain-checkout' ), __( 'Customers see every gateway that is under its limit and choose themselves.', 'sub-domain-checkout' ) ),
					'round_robin' => array( __( 'Take turns', 'sub-domain-checkout' ), __( 'Each new payment goes to the next gateway in turn. The customer sees one gateway.', 'sub-domain-checkout' ) ),
					'least_used'  => array( __( 'Least used first', 'sub-domain-checkout' ), __( 'Each new payment goes to the gateway that is furthest from its limit.', 'sub-domain-checkout' ) ),
					'priority'    => array( __( 'Priority order', 'sub-domain-checkout' ), __( 'Always the gateway with the lowest priority number, until it reaches its limit, then the next one.', 'sub-domain-checkout' ) ),
				);
				foreach ( $modes as $key => $info ) :
					?>
					<p>
						<label>
							<input type="radio" name="mode" value="<?php echo esc_attr( $key ); ?>" <?php checked( $settings['mode'], $key ); ?> />
							<strong><?php echo esc_html( $info[0] ); ?></strong> &mdash; <?php echo esc_html( $info[1] ); ?>
						</label>
					</p>
				<?php endforeach; ?>
				<p><button type="submit" class="wcpdc-btn"><?php esc_html_e( 'Save', 'sub-domain-checkout' ); ?></button></p>
			</section>
		</form>
		<?php
	}

	/**
	 * The rules form for one store.
	 *
	 * @param array  $store Store.
	 * @param string $id    Store ID.
	 */
	public static function render_store_rules( array $store, $id ) {
		$rules   = WCPDC_Rules::get( $store );
		$enabled = WCPDC_Gateways::enabled();
		$units   = WCPDC_Rules::unit_names();
		$day     = WCPDC_Rules::usage( $store, WCPDC_Rules::window_start( $rules['day_n'], $rules['day_unit'] ) );
		$month   = WCPDC_Rules::usage( $store, WCPDC_Rules::window_start( $rules['month_n'], $rules['month_unit'] ) );
		$slots   = array(
			'day'   => array( __( 'First limit', 'sub-domain-checkout' ), $day ),
			'month' => array( __( 'Second limit', 'sub-domain-checkout' ), $month ),
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wcpdc_store_action" />
			<input type="hidden" name="store_action" value="rules" />
			<input type="hidden" name="store_id" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'wcpdc_store_rules_' . $id ); ?>

			<p>
				<label class="wcpdc-label"><?php esc_html_e( 'Message customers see when a limit is reached (optional)', 'sub-domain-checkout' ); ?></label>
				<input type="text" name="rules[limit_message]" maxlength="200" style="max-width:none;" value="<?php echo esc_attr( $rules['limit_message'] ); ?>" placeholder="<?php esc_attr_e( 'Sorry, we cannot take more payments for this store right now. Please try again later or contact customer support.', 'sub-domain-checkout' ); ?>" />
			</p>


			<div class="wcpdc-grid2">
				<p>
					<label class="wcpdc-label"><?php esc_html_e( 'Minimum order amount', 'sub-domain-checkout' ); ?></label>
					<input type="number" min="0" step="0.01" class="small-text" name="rules[min]" value="<?php echo esc_attr( (string) $rules['min'] ); ?>" />
				</p>
				<p>
					<label class="wcpdc-label"><?php esc_html_e( 'Maximum order amount', 'sub-domain-checkout' ); ?></label>
					<input type="number" min="0" step="0.01" class="small-text" name="rules[max]" value="<?php echo esc_attr( (string) $rules['max'] ); ?>" />
				</p>
			</div>

			<?php foreach ( $slots as $key => $slot ) : ?>
				<div class="wcpdc-grid2 wcpdc-limit">
					<p class="wcpdc-limit__title"><strong><?php echo esc_html( $slot[0] ); ?></strong></p>
					<p>
						<label class="wcpdc-label"><?php esc_html_e( 'Max orders', 'sub-domain-checkout' ); ?></label>
						<input type="number" min="0" step="1" class="small-text" name="rules[<?php echo esc_attr( $key ); ?>_orders]" value="<?php echo esc_attr( (string) $rules[ $key . '_orders' ] ); ?>" />
					</p>
					<p>
						<label class="wcpdc-label"><?php esc_html_e( 'Max amount', 'sub-domain-checkout' ); ?></label>
						<input type="number" min="0" step="0.01" class="small-text" name="rules[<?php echo esc_attr( $key ); ?>_amount]" value="<?php echo esc_attr( (string) $rules[ $key . '_amount' ] ); ?>" />
					</p>
					<p class="wcpdc-window">
						<label class="wcpdc-label"><?php esc_html_e( 'Within the last', 'sub-domain-checkout' ); ?></label>
						<input type="number" min="1" step="1" class="small-text" name="rules[<?php echo esc_attr( $key ); ?>_n]" value="<?php echo esc_attr( (string) $rules[ $key . '_n' ] ); ?>" />
						<select name="rules[<?php echo esc_attr( $key ); ?>_unit]">
							<?php foreach ( $units as $unit => $unit_label ) : ?>
								<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $rules[ $key . '_unit' ], $unit ); ?>><?php echo esc_html( $unit_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p class="wcpdc-hint wcpdc-limit__used">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of orders, 2: amount. */
								__( 'Paid in this time: %1$d order(s), %2$s', 'sub-domain-checkout' ),
								$slot[1]['orders'],
								number_format_i18n( $slot[1]['amount'], 2 )
							)
						);
						?>
					</p>
				</div>
			<?php endforeach; ?>
			<p class="wcpdc-hint"><?php esc_html_e( '0 means no limit. Set the orders, the amount or both for each limit; the time window rolls on from now. Amounts are in the store\'s currency. When a limit is reached the store\'s customers are told payments are not available right now, before they leave the store.', 'sub-domain-checkout' ); ?></p>

			<p>
				<label class="wcpdc-label"><?php esc_html_e( 'Pause this store automatically on', 'sub-domain-checkout' ); ?></label>
				<input type="date" name="rules[pause_on]" value="<?php echo esc_attr( $rules['pause_on'] ); ?>" />
				<span class="wcpdc-hint"><?php esc_html_e( 'From the start of that day the store is paused, with the pause message. Clear the date to switch it off.', 'sub-domain-checkout' ); ?></span>
			</p>

			<p>
				<label class="wcpdc-label"><?php esc_html_e( 'Payment gateways for this store', 'sub-domain-checkout' ); ?></label>
				<?php if ( empty( $enabled ) ) : ?>
					<span class="wcpdc-hint"><?php esc_html_e( 'No gateway is enabled in WooCommerce yet.', 'sub-domain-checkout' ); ?></span>
				<?php else : ?>
					<?php foreach ( $enabled as $gateway_id => $title ) : ?>
						<label style="display:block;"><input type="checkbox" name="rules[gateways][]" value="<?php echo esc_attr( $gateway_id ); ?>" <?php checked( in_array( $gateway_id, $rules['gateways'], true ) ); ?> /> <?php echo esc_html( $title ); ?></label>
					<?php endforeach; ?>
					<span class="wcpdc-hint"><?php esc_html_e( 'Tick none to allow every gateway. Tick some to give this store only those.', 'sub-domain-checkout' ); ?></span>
				<?php endif; ?>
			</p>

			<p><button type="submit" class="wcpdc-btn wcpdc-btn--sm"><?php esc_html_e( 'Save rules', 'sub-domain-checkout' ); ?></button></p>
		</form>
		<?php
	}
}
