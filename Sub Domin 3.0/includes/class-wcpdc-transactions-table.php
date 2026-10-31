<?php
/**
 * Transactions list table.
 *
 * Loaded only when the Transactions page renders, because WP_List_Table is not always available.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Paginated, sortable list of store transactions.
 */
final class WCPDC_Transactions_Table extends WP_List_Table {

	/**
	 * Active filters.
	 *
	 * @var array
	 */
	private $filters;

	/**
	 * Constructor.
	 *
	 * @param array $filters Filters from the page.
	 */
	public function __construct( array $filters ) {
		parent::__construct(
			array(
				'singular' => 'transaction',
				'plural'   => 'transactions',
				'ajax'     => false,
			)
		);
		$this->filters = $filters;
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'created_at'     => __( 'Date', 'sub-domain-checkout' ),
			'store_name'     => __( 'Store', 'sub-domain-checkout' ),
			'store_order_id' => __( 'Store order', 'sub-domain-checkout' ),
			'order_id'       => __( 'Payment order', 'sub-domain-checkout' ),
			'customer'       => __( 'Customer', 'sub-domain-checkout' ),
			'status'         => __( 'Status', 'sub-domain-checkout' ),
			'total'          => __( 'Amount', 'sub-domain-checkout' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'created_at'     => array( 'created_at', true ),
			'store_name'     => array( 'store_name', false ),
			'store_order_id' => array( 'store_order_id', false ),
			'status'         => array( 'status', false ),
			'total'          => array( 'total', false ),
		);
	}

	/**
	 * Load the current page of rows.
	 */
	public function prepare_items() {
		$per_page = 20;

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list controls.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at';
		$order   = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'ASC' : 'DESC';
		$paged   = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->items = WCPDC_Ledger::get_rows( $this->filters, $orderby, $order, $per_page, ( $paged - 1 ) * $per_page );

		$this->set_pagination_args(
			array(
				'total_items' => WCPDC_Ledger::count_rows( $this->filters ),
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Message for an empty list.
	 */
	public function no_items() {
		esc_html_e( 'No transactions match these filters.', 'sub-domain-checkout' );
	}

	/**
	 * Date, linking to the detail view.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_created_at( $item ) {
		$url = add_query_arg(
			array(
				'page' => WCPDC_Transactions_Page::SLUG,
				'view' => 'detail',
				'tx'   => (int) $item->id,
			),
			admin_url( 'admin.php' )
		);

		$timestamp = strtotime( $item->created_at . ' UTC' );

		return '<a href="' . esc_url( $url ) . '"><strong>' . esc_html( wp_date( get_option( 'date_format' ), $timestamp ) ) . '</strong></a><br /><small>' . esc_html( wp_date( get_option( 'time_format' ), $timestamp ) ) . '</small>';
	}

	/**
	 * Store name and host.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_store_name( $item ) {
		return esc_html( $item->store_name ) . '<br /><small><a href="' . esc_url( $item->store_url ) . '" target="_blank" rel="noopener">' . esc_html( (string) wp_parse_url( $item->store_url, PHP_URL_HOST ) ) . '</a></small>';
	}

	/**
	 * Customer name and email.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_customer( $item ) {
		return esc_html( $item->customer_name ) . '<br /><small>' . esc_html( $item->customer_email ) . '</small>';
	}

	/**
	 * Status badge.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		$variants = array(
			'processing' => 'ok',
			'completed'  => 'ok',
			'failed'     => 'danger',
			'cancelled'  => 'danger',
			'pending'    => 'warn',
			'on-hold'    => 'warn',
		);
		$variant  = isset( $variants[ $item->status ] ) ? ' wcpdc-badge--' . $variants[ $item->status ] : '';

		$out = sprintf(
			'<span class="wcpdc-badge%1$s">%2$s</span>',
			esc_attr( $variant ),
			esc_html( WCPDC_Ledger::status_label( $item->status ) )
		);

		// Only speak up when the store could not be told about a payment.
		if ( 'failed' === $item->notify_status ) {
			$out .= '<br /><small style="color:#b32d2e;">' . esc_html__( 'Store not notified', 'sub-domain-checkout' ) . '</small>';
			if ( (int) $item->order_id ) {
				$out .= ' <small><a href="' . esc_url( WCPDC_Notifier::resend_url( (int) $item->order_id ) ) . '">' . esc_html__( 'Resend', 'sub-domain-checkout' ) . '</a></small>';
			}
		}

		return $out;
	}

	/**
	 * Amount, with any refund underneath.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_total( $item ) {
		$out = wc_price( $item->total, array( 'currency' => $item->currency ) );
		if ( (float) $item->refunded > 0 ) {
			/* translators: %s: refunded amount. */
			$out .= '<br /><small>' . sprintf( esc_html__( 'Refunded %s', 'sub-domain-checkout' ), wc_price( $item->refunded, array( 'currency' => $item->currency ) ) ) . '</small>';
		}
		return $out;
	}

	/**
	 * Everything else.
	 *
	 * @param object $item        Row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'store_order_id':
				return '<a href="' . esc_url( WCPDC_Ledger::store_order_url( $item->store_url, $item->store_order_id ) ) . '" target="_blank" rel="noopener"><strong>#' . esc_html( (string) $item->store_order_id ) . '</strong></a>';
			case 'order_id':
				if ( ! (int) $item->order_id ) {
					return '&mdash;';
				}
				$order = wc_get_order( (int) $item->order_id );
				return $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '#' . esc_html( (string) $item->order_id );
		}
		return '';
	}
}
