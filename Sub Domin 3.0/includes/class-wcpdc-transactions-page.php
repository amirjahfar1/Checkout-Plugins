<?php
/**
 * Sub Domain Checkout > Transactions admin screens.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per-store summary, filterable transaction list, order detail view and CSV export.
 */
final class WCPDC_Transactions_Page {

	const SLUG = 'wcpdc-transactions';
	const CAP  = 'manage_woocommerce';

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_wcpdc_export', array( $this, 'handle_export' ) );
		add_action( 'admin_post_wcpdc_rebuild', array( $this, 'handle_rebuild' ) );
	}

	/**
	 * Format a UTC database date in the site's timezone.
	 *
	 * @param string $gmt Y-m-d H:i:s in UTC.
	 * @return string
	 */
	public static function format_date( $gmt ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) );
	}

	/**
	 * Add the page under the Sub Domain Checkout menu.
	 */
	public function add_menu() {
		add_submenu_page(
			WCPDC_Settings::PAGE,
			__( 'Store Transactions', 'sub-domain-checkout' ),
			__( 'Transactions', 'sub-domain-checkout' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Admin styles, only on our page.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		unset( $hook_suffix );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( ! isset( $_GET['page'] ) || self::SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		WCPDC_Admin::enqueue_styles();
	}

	/**
	 * Read and validate filters from the query string.
	 *
	 * @return array
	 */
	private function get_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$filters = array(
			'store'  => isset( $_GET['store'] ) ? sanitize_text_field( wp_unslash( $_GET['store'] ) ) : '',
			'status' => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'from'   => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
			'to'     => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
			's'      => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $filters['status'], array( 'started', 'paid', 'pending', 'failed', 'refunded', 'unconfirmed' ), true ) ) {
			$filters['status'] = '';
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $filters[ $key ] ) ) {
				$filters[ $key ] = '';
			}
		}

		return $filters;
	}

	/**
	 * Route to the list or the detail view.
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'sub-domain-checkout' ) );
		}

		echo '<div class="wrap"><h1 class="screen-reader-text">' . esc_html__( 'Store Transactions', 'sub-domain-checkout' ) . '</h1><div class="wcpdc-app wcpdc-app--wide">';
		$this->render_hero();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
		if ( isset( $_GET['view'], $_GET['tx'] ) && 'detail' === sanitize_key( wp_unslash( $_GET['view'] ) ) ) {
			$this->render_detail( absint( $_GET['tx'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} else {
			$this->render_list();
		}

		echo '</div></div>';
	}

	/**
	 * Header with the title and a link back to the stores.
	 */
	private function render_hero() {
		$unconfirmed = WCPDC_Ledger::unconfirmed_count();
		?>
		<header class="wcpdc-hero">
			<div class="wcpdc-brand">
				<span class="wcpdc-mark"><?php echo WCPDC_Admin::icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?></span>
				<div>
					<div class="wcpdc-title"><?php esc_html_e( 'Transactions', 'sub-domain-checkout' ); ?> <span class="wcpdc-version">v<?php echo esc_html( WCPDC_VERSION ); ?></span></div>
					<p class="wcpdc-sub"><?php esc_html_e( 'Every store\'s payments in one place.', 'sub-domain-checkout' ); ?></p>
				</div>
			</div>
			<div class="wcpdc-row">
				<?php if ( $unconfirmed > 0 ) : ?>
					<a class="wcpdc-pill wcpdc-pill--warn" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'status' => 'unconfirmed' ), admin_url( 'admin.php' ) ) ); ?>">
						<?php
						/* translators: %d: number of orders. */
						echo esc_html( sprintf( _n( '%d store not told', '%d stores not told', $unconfirmed, 'sub-domain-checkout' ), $unconfirmed ) );
						?>
					</a>
				<?php endif; ?>
				<a class="wcpdc-btn wcpdc-btn--sm" href="<?php echo esc_url( WCPDC_Admin::tab_url( 'stores' ) ); ?>"><?php esc_html_e( 'Manage stores', 'sub-domain-checkout' ); ?></a>
			</div>
		</header>
		<?php
	}

	/**
	 * Summary and list.
	 */
	private function render_list() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
		if ( isset( $_GET['rebuilt'] ) ) {
			printf(
				'<div class="wcpdc-alert" role="status">%1$s<p>%2$s</p></div>',
				WCPDC_Admin::icon( 'check' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
				/* translators: %d: number of orders. */
				esc_html( sprintf( _n( 'Rebuilt the ledger from %d order.', 'Rebuilt the ledger from %d orders.', absint( $_GET['rebuilt'] ), 'sub-domain-checkout' ), absint( $_GET['rebuilt'] ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
		if ( isset( $_GET['resent'] ) ) {
			echo '<div class="wcpdc-alert" role="status">' . WCPDC_Admin::icon( 'check' ) . '<p>' . esc_html__( 'Sent again. Check the "Store told" column.', 'sub-domain-checkout' ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static icon markup.
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once WCPDC_PATH . 'includes/class-wcpdc-transactions-table.php';

		$filters = $this->get_filters();
		$summary = WCPDC_Ledger::summary( $filters );
		$stores  = WCPDC_Ledger::stores();

		$this->render_filters( $filters, $stores );
		$this->render_summary( $summary, $filters );

		echo '<div class="wcpdc-section">' . esc_html__( 'All transactions', 'sub-domain-checkout' ) . '</div>';

		$table = new WCPDC_Transactions_Table( $filters );
		$table->prepare_items();

		echo '<form method="get" class="wcpdc-tablewrap">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		foreach ( $filters as $key => $value ) {
			if ( '' !== $value ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" />';
			}
		}
		$table->display();
		echo '</form>';

		$this->render_rebuild_form();
	}

	/**
	 * Filter form and export link.
	 *
	 * @param array    $filters Active filters.
	 * @param object[] $stores  Stores with transactions.
	 */
	private function render_filters( array $filters, array $stores ) {
		$export_url = wp_nonce_url(
			add_query_arg( array_merge( array( 'action' => 'wcpdc_export' ), array_filter( $filters ) ), admin_url( 'admin-post.php' ) ),
			'wcpdc_export'
		);
		?>
		<form method="get" class="wcpdc-card wcpdc-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
			<label><?php esc_html_e( 'From', 'sub-domain-checkout' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $filters['from'] ); ?>" /></label>
			<label><?php esc_html_e( 'To', 'sub-domain-checkout' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $filters['to'] ); ?>" /></label>
			<label><?php esc_html_e( 'Store', 'sub-domain-checkout' ); ?>
				<select name="store">
					<option value=""><?php esc_html_e( 'All stores', 'sub-domain-checkout' ); ?></option>
					<?php foreach ( $stores as $store ) : ?>
						<option value="<?php echo esc_attr( $store->store_key ); ?>" <?php selected( $filters['store'], $store->store_key ); ?>><?php echo esc_html( $store->store_name ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Status', 'sub-domain-checkout' ); ?>
				<select name="status">
					<option value=""><?php esc_html_e( 'All statuses', 'sub-domain-checkout' ); ?></option>
					<option value="started" <?php selected( $filters['status'], 'started' ); ?>><?php esc_html_e( 'Started (not paid)', 'sub-domain-checkout' ); ?></option>
					<option value="paid" <?php selected( $filters['status'], 'paid' ); ?>><?php esc_html_e( 'Paid', 'sub-domain-checkout' ); ?></option>
					<option value="pending" <?php selected( $filters['status'], 'pending' ); ?>><?php esc_html_e( 'Pending', 'sub-domain-checkout' ); ?></option>
					<option value="failed" <?php selected( $filters['status'], 'failed' ); ?>><?php esc_html_e( 'Failed or cancelled', 'sub-domain-checkout' ); ?></option>
					<option value="refunded" <?php selected( $filters['status'], 'refunded' ); ?>><?php esc_html_e( 'Refunded', 'sub-domain-checkout' ); ?></option>
					<option value="unconfirmed" <?php selected( $filters['status'], 'unconfirmed' ); ?>><?php esc_html_e( 'Store not told', 'sub-domain-checkout' ); ?></option>
				</select>
			</label>
			<label><?php esc_html_e( 'Search', 'sub-domain-checkout' ); ?> <input type="search" name="s" value="<?php echo esc_attr( $filters['s'] ); ?>" placeholder="<?php esc_attr_e( 'Order #, name, email, reference', 'sub-domain-checkout' ); ?>" /></label>
			<button type="submit" class="wcpdc-btn wcpdc-btn--primary"><?php esc_html_e( 'Filter', 'sub-domain-checkout' ); ?></button>
			<a class="wcpdc-btn wcpdc-btn--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"><?php esc_html_e( 'Reset', 'sub-domain-checkout' ); ?></a>
			<a class="wcpdc-btn" href="<?php echo esc_url( $export_url ); ?>"><?php esc_html_e( 'Export CSV', 'sub-domain-checkout' ); ?></a>
		</form>
		<?php
	}

	/**
	 * Amounts per currency, one line each (stores may use different currencies).
	 *
	 * @param array  $by_currency Currency => array( received, refunded ).
	 * @param string $key         received or refunded.
	 * @return string
	 */
	private static function money_by_currency( array $by_currency, $key ) {
		$parts = array();
		foreach ( $by_currency as $currency => $sums ) {
			$parts[] = wc_price( isset( $sums[ $key ] ) ? $sums[ $key ] : 0, array( 'currency' => $currency ) );
		}
		return implode( '<br />', $parts );
	}

	/**
	 * One row per store with order counts and money received.
	 *
	 * @param object[] $summary Rows from the ledger.
	 * @param array    $filters Active filters.
	 */
	private function render_summary( array $summary, array $filters ) {
		echo '<div class="wcpdc-section">' . esc_html__( 'By store', 'sub-domain-checkout' ) . '</div>';

		if ( empty( $summary ) ) {
			echo '<div class="wcpdc-empty"><h3>' . esc_html__( 'No transactions yet', 'sub-domain-checkout' ) . '</h3><p>' . esc_html__( 'Payments from your stores will appear here.', 'sub-domain-checkout' ) . '</p></div>';
			return;
		}

		$stat = array(
			'received' => 0.0,
			'paid'     => 0,
			'orders'   => 0,
			'attention' => 0,
		);
		$by_currency = array();
		foreach ( $summary as $row ) {
			$cur = '' !== (string) $row->currency ? (string) $row->currency : get_woocommerce_currency();
			$by_currency[ $cur ]['received'] = ( isset( $by_currency[ $cur ]['received'] ) ? $by_currency[ $cur ]['received'] : 0.0 ) + (float) $row->paid_total;
			$by_currency[ $cur ]['refunded'] = ( isset( $by_currency[ $cur ]['refunded'] ) ? $by_currency[ $cur ]['refunded'] : 0.0 ) + (float) $row->refunded_total;
			$stat['received']  += (float) $row->paid_total;
			$stat['paid']      += (int) $row->paid_orders;
			$stat['orders']    += (int) $row->orders;
			$stat['attention'] += (int) $row->unconfirmed_orders;
		}
		?>
		<div class="wcpdc-statgrid">
			<div class="wcpdc-stat"><span><?php esc_html_e( 'Received', 'sub-domain-checkout' ); ?></span><strong><?php echo wp_kses_post( self::money_by_currency( $by_currency, 'received' ) ); ?></strong></div>
			<div class="wcpdc-stat"><span><?php esc_html_e( 'Paid orders', 'sub-domain-checkout' ); ?></span><strong><?php echo esc_html( (string) $stat['paid'] ); ?></strong></div>
			<div class="wcpdc-stat"><span><?php esc_html_e( 'Requests', 'sub-domain-checkout' ); ?></span><strong><?php echo esc_html( (string) $stat['orders'] ); ?></strong></div>
			<div class="wcpdc-stat <?php echo $stat['attention'] > 0 ? 'wcpdc-stat--bad' : ''; ?>"><span><?php esc_html_e( 'Store not told', 'sub-domain-checkout' ); ?></span><strong><?php echo esc_html( (string) $stat['attention'] ); ?></strong></div>
		</div>
		<?php
		$totals = array(
			'orders'   => 0,
			'started'  => 0,
			'unconf'   => 0,
			'paid'     => 0,
			'pending'  => 0,
			'failed'   => 0,
			'received' => 0.0,
			'refunded' => 0.0,
		);
		?>
		<div class="wcpdc-tablewrap"><table class="wcpdc-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Store', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Requests', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Not paid yet', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Paid', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Pending', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Failed', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Store not told', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Received', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Refunded', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Last request', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Last confirmed to store', 'sub-domain-checkout' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $summary as $row ) :
					$totals['orders']  += (int) $row->orders;
					$totals['started'] += (int) $row->started_orders;
					$totals['unconf']  += (int) $row->unconfirmed_orders;
					$totals['paid']    += (int) $row->paid_orders;
					$totals['pending'] += (int) $row->pending_orders;
					$totals['failed']  += (int) $row->failed_orders;
					$totals['received'] += (float) $row->paid_total;
					$totals['refunded'] += (float) $row->refunded_total;

					$store_link = add_query_arg(
						array_merge(
							$filters,
							array(
								'page'  => self::SLUG,
								'store' => $row->store_key,
							)
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td>
							<a href="<?php echo esc_url( $store_link ); ?>"><strong><?php echo esc_html( $row->store_name ); ?></strong></a><br />
							<small><?php echo esc_html( (string) wp_parse_url( $row->store_url, PHP_URL_HOST ) ); ?></small>
						</td>
						<td><?php echo esc_html( (string) (int) $row->orders ); ?></td>
						<td><?php echo esc_html( (string) (int) $row->started_orders ); ?></td>
						<td><?php echo esc_html( (string) (int) $row->paid_orders ); ?></td>
						<td><?php echo esc_html( (string) (int) $row->pending_orders ); ?></td>
						<td><?php echo esc_html( (string) (int) $row->failed_orders ); ?></td>
						<td><?php echo (int) $row->unconfirmed_orders > 0 ? '<strong style="color:#b32d2e;">' . esc_html( (string) (int) $row->unconfirmed_orders ) . '</strong>' : '0'; ?></td>
						<td><?php echo wp_kses_post( wc_price( $row->paid_total, array( 'currency' => $row->currency ) ) ); ?></td>
						<td><?php echo wp_kses_post( wc_price( $row->refunded_total, array( 'currency' => $row->currency ) ) ); ?></td>
						<td><?php echo esc_html( self::format_date( $row->last_order ) ); ?></td>
						<td><?php echo ! empty( $row->last_confirmed ) ? esc_html( self::format_date( $row->last_confirmed ) ) : '&mdash;'; ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<th><?php esc_html_e( 'All stores', 'sub-domain-checkout' ); ?></th>
					<th><?php echo esc_html( (string) $totals['orders'] ); ?></th>
					<th><?php echo esc_html( (string) $totals['started'] ); ?></th>
					<th><?php echo esc_html( (string) $totals['paid'] ); ?></th>
					<th><?php echo esc_html( (string) $totals['pending'] ); ?></th>
					<th><?php echo esc_html( (string) $totals['failed'] ); ?></th>
					<th><?php echo esc_html( (string) $totals['unconf'] ); ?></th>
					<th><?php echo wp_kses_post( self::money_by_currency( $by_currency, 'received' ) ); ?></th>
					<th><?php echo wp_kses_post( self::money_by_currency( $by_currency, 'refunded' ) ); ?></th>
					<th></th>
					<th></th>
				</tr>
			</tfoot>
		</table></div>
		<?php
	}

	/**
	 * Button to rebuild the ledger from orders.
	 */
	private function render_rebuild_form() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcpdc-card wcpdc-rebuild">
			<input type="hidden" name="action" value="wcpdc_rebuild" />
			<?php wp_nonce_field( 'wcpdc_rebuild' ); ?>
			<p class="wcpdc-hint"><?php esc_html_e( 'Orders are recorded automatically. If this list looks incomplete (for example after updating from an older version), rebuild it from your existing orders.', 'sub-domain-checkout' ); ?></p>
			<button type="submit" class="wcpdc-btn wcpdc-btn--sm"><?php esc_html_e( 'Rebuild from orders', 'sub-domain-checkout' ); ?></button>
		</form>
		<?php
	}

	/**
	 * One transaction in full.
	 *
	 * @param int $tx Ledger ID.
	 */
	private function render_detail( $tx ) {
		$back = admin_url( 'admin.php?page=' . self::SLUG );
		$row  = $tx ? WCPDC_Ledger::get_row( $tx ) : null;

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( $back ), esc_html__( 'Back to transactions', 'sub-domain-checkout' ) );

		if ( ! $row ) {
			echo '<p>' . esc_html__( 'Transaction not found.', 'sub-domain-checkout' ) . '</p>';
			return;
		}

		$order    = (int) $row->order_id ? wc_get_order( (int) $row->order_id ) : false;
		$currency = array( 'currency' => $row->currency );
		?>
		<h2>
			<?php
			/* translators: 1: store name, 2: store order number. */
			echo esc_html( sprintf( __( '%1$s - order #%2$s', 'sub-domain-checkout' ), $row->store_name, $row->store_order_id ) );
			?>
		</h2>

		<div class="wcpdc-tablewrap"><table class="wcpdc-table wcpdc-detailtable">
			<tbody>
				<tr><th><?php esc_html_e( 'Store', 'sub-domain-checkout' ); ?></th><td><a href="<?php echo esc_url( $row->store_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row->store_url ); ?></a></td></tr>
				<tr><th><?php esc_html_e( 'Store order', 'sub-domain-checkout' ); ?></th><td><a href="<?php echo esc_url( WCPDC_Ledger::store_order_url( $row->store_url, $row->store_order_id ) ); ?>" target="_blank" rel="noopener">#<?php echo esc_html( (string) $row->store_order_id ); ?></a></td></tr>
				<tr><th><?php esc_html_e( 'Payment order', 'sub-domain-checkout' ); ?></th><td>
					<?php if ( $order ) : ?>
						<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a>
					<?php elseif ( (int) $row->order_id ) : ?>
						#<?php echo esc_html( (string) $row->order_id ); ?> (<?php esc_html_e( 'deleted', 'sub-domain-checkout' ); ?>)
					<?php else : ?>
						&mdash; <?php esc_html_e( '(customer has not placed the payment order yet)', 'sub-domain-checkout' ); ?>
					<?php endif; ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Status', 'sub-domain-checkout' ); ?></th><td><?php echo esc_html( WCPDC_Ledger::status_label( $row->status ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Amount', 'sub-domain-checkout' ); ?></th><td><?php echo wp_kses_post( wc_price( $row->total, $currency ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Refunded', 'sub-domain-checkout' ); ?></th><td><?php echo wp_kses_post( wc_price( $row->refunded, $currency ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Payment method', 'sub-domain-checkout' ); ?></th><td><?php echo esc_html( '' !== $row->payment_method ? $row->payment_method : '-' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Payment reference', 'sub-domain-checkout' ); ?></th><td><?php echo esc_html( '' !== $row->reference ? $row->reference : '-' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Placed', 'sub-domain-checkout' ); ?></th><td><?php echo esc_html( self::format_date( $row->created_at ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Store told about the payment', 'sub-domain-checkout' ); ?></th><td>
					<?php
					if ( 'sent' === $row->notify_status ) {
						echo esc_html( self::format_date( $row->notified_at ) );
					} elseif ( 'pending' === $row->notify_status ) {
						/* translators: 1: attempts so far, 2: maximum attempts, 3: last error. */
						echo esc_html( sprintf( __( 'Retrying (%1$d of %2$d). Last error: %3$s', 'sub-domain-checkout' ), (int) $row->notify_attempts, WCPDC_Notifier::MAX_ATTEMPTS, $row->notify_error ) );
					} elseif ( 'failed' === $row->notify_status ) {
						echo esc_html( sprintf( /* translators: %s: last error. */ __( 'Failed. Last error: %s', 'sub-domain-checkout' ), $row->notify_error ) );
						if ( (int) $row->order_id ) {
							echo ' <a class="button button-small" href="' . esc_url( WCPDC_Notifier::resend_url( (int) $row->order_id ) ) . '">' . esc_html__( 'Resend', 'sub-domain-checkout' ) . '</a>';
						}
					} else {
						echo '&mdash;';
					}
					?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Customer sent back to store', 'sub-domain-checkout' ); ?></th><td><?php echo ! empty( $row->returned_at ) ? esc_html( self::format_date( $row->returned_at ) ) : esc_html__( 'Not yet', 'sub-domain-checkout' ); ?></td></tr>
			</tbody>
		</table></div>
		<?php
		if ( ! $order ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Customer', 'sub-domain-checkout' ); ?></h3>
		<div class="wcpdc-tablewrap"><table class="wcpdc-table wcpdc-detailtable">
			<tbody>
				<tr><th><?php esc_html_e( 'Name', 'sub-domain-checkout' ); ?></th><td><?php echo esc_html( $order->get_formatted_billing_full_name() ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Email', 'sub-domain-checkout' ); ?></th><td><?php echo esc_html( $order->get_billing_email() ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Phone', 'sub-domain-checkout' ); ?></th><td><?php echo esc_html( $order->get_billing_phone() ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Billing address', 'sub-domain-checkout' ); ?></th><td><?php echo wp_kses_post( $order->get_formatted_billing_address( '-' ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Shipping address', 'sub-domain-checkout' ); ?></th><td><?php echo wp_kses_post( $order->get_formatted_shipping_address( '-' ) ); ?></td></tr>
			</tbody>
		</table></div>

		<h3><?php esc_html_e( 'Items', 'sub-domain-checkout' ); ?></h3>
		<div class="wcpdc-tablewrap"><table class="wcpdc-table wcpdc-detailtable">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Item', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Qty', 'sub-domain-checkout' ); ?></th>
					<th><?php esc_html_e( 'Total', 'sub-domain-checkout' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) : ?>
					<tr>
						<td><?php echo esc_html( $item->get_name() ); ?></td>
						<td><?php echo esc_html( $item instanceof WC_Order_Item_Product ? (string) $item->get_quantity() : '' ); ?></td>
						<td><?php echo wp_kses_post( wc_price( $item->get_total(), $currency ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		if ( $notes ) :
			?>
			<h3><?php esc_html_e( 'Order notes', 'sub-domain-checkout' ); ?></h3>
			<div class="wcpdc-tablewrap"><table class="wcpdc-table wcpdc-detailtable">
				<tbody>
					<?php foreach ( $notes as $note ) : ?>
						<tr>
							<th><?php echo esc_html( wc_format_datetime( $note->date_created, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></th>
							<td><?php echo wp_kses_post( $note->content ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php
		endif;
	}

	/**
	 * Download the filtered transactions as CSV.
	 */
	public function handle_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to export transactions.', 'sub-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcpdc_export' );

		$filters = $this->get_filters();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=transactions-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so Excel reads accents correctly.
		fputcsv( $out, array( 'Date', 'Store', 'Store URL', 'Store order', 'Payment order', 'Status', 'Total', 'Refunded', 'Currency', 'Customer', 'Email', 'Method', 'Reference', 'Sent back' ), ',', '"', '' );

		$offset = 0;
		do {
			$rows = WCPDC_Ledger::get_rows( $filters, 'created_at', 'DESC', 500, $offset );
			foreach ( $rows as $row ) {
				$cells = array(
					self::format_date( $row->created_at ),
					$row->store_name,
					$row->store_url,
					$row->store_order_id,
					$row->order_id,
					$row->status,
					$row->total,
					$row->refunded,
					$row->currency,
					$row->customer_name,
					$row->customer_email,
					$row->payment_method,
					$row->reference,
					! empty( $row->returned_at ) ? self::format_date( $row->returned_at ) : '',
				);
				fputcsv( $out, array_map( array( __CLASS__, 'csv_safe' ), $cells ), ',', '"', '' );
			}
			$offset += 500;
		} while ( 500 === count( $rows ) );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Stop spreadsheet apps from running a cell as a formula.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		return '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}

	/**
	 * Rebuild the ledger from orders, then return to the page.
	 */
	public function handle_rebuild() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sub-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcpdc_rebuild' );

		$count = WCPDC_Ledger::rebuild();

		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'rebuilt' => $count ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
