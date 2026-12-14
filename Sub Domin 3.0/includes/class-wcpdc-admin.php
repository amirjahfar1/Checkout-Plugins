<?php
/**
 * Admin screens: the Sub Domain Checkout menu.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tabbed settings page: Stores (create and manage), Checkout, Setup guide.
 */
final class WCPDC_Admin {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_wcpdc_create_store', array( $this, 'handle_create_store' ) );
		add_action( 'admin_post_wcpdc_store_action', array( $this, 'handle_store_action' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WCPDC_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Add the page under the WooCommerce menu.
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Sub Domain Checkout', 'sub-domain-checkout' ),
			__( 'Sub Domain Checkout', 'sub-domain-checkout' ),
			WCPDC_Settings::CAP,
			WCPDC_Settings::PAGE,
			array( $this, 'render_page' ),
			'dashicons-shield-alt',
			56
		);

		// Rename the automatic first sub-item from the menu title to "Stores".
		add_submenu_page(
			WCPDC_Settings::PAGE,
			__( 'Stores', 'sub-domain-checkout' ),
			__( 'Stores', 'sub-domain-checkout' ),
			WCPDC_Settings::CAP,
			WCPDC_Settings::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Whether the current admin request is for one of this plugin's screens.
	 *
	 * Checked by page slug instead of the screen's hook suffix, which changes with the menu's parent and title.
	 *
	 * @return bool
	 */
	public static function is_plugin_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return in_array( $page, array( WCPDC_Settings::PAGE, WCPDC_Transactions_Page::SLUG ), true );
	}

	/**
	 * Print the design system's CSS inline on this plugin's screens.
	 *
	 * Inline output cannot be lost to a wrong URL, a CDN or a stale browser cache, and it saves a request.
	 */
	public static function enqueue_styles() {
		wp_register_style( 'wcpdc-admin', false, array(), WCPDC_VERSION );
		wp_enqueue_style( 'wcpdc-admin' );

		$css = file_get_contents( WCPDC_PATH . 'assets/css/admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		if ( false !== $css ) {
			wp_add_inline_style( 'wcpdc-admin', $css );
		}
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::tab_url( 'stores' ) ) . '">' . esc_html__( 'Settings', 'sub-domain-checkout' ) . '</a>' );
		return $links;
	}

	/**
	 * Styles and scripts, only on this plugin's screens (nothing is loaded on the storefront).
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		unset( $hook_suffix );
		if ( ! self::is_plugin_screen() ) {
			return;
		}

		self::enqueue_styles();

		$deps = array( 'jquery' );
		// The product search is only used inside "Advanced" on the Stores tab.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( isset( $_GET['page'] ) && WCPDC_Settings::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) ) && ( ! isset( $_GET['tab'] ) || 'stores' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_enqueue_style( 'woocommerce_admin_styles' );
			wp_enqueue_script( 'wc-enhanced-select' );
			$deps[] = 'wc-enhanced-select';
		}

		wp_enqueue_script( 'wcpdc-admin', WCPDC_URL . 'assets/js/admin.js', $deps, WCPDC_VERSION, true );
		wp_localize_script(
			'wcpdc-admin',
			'wcpdcAdmin',
			array(
				'copied' => __( 'Copied!', 'sub-domain-checkout' ),
				'copy'   => __( 'Copy', 'sub-domain-checkout' ),
				'toast'  => __( 'Copied to clipboard', 'sub-domain-checkout' ),
				'manual' => __( 'Selected. Press Ctrl+C to copy.', 'sub-domain-checkout' ),
			)
		);
	}

	/**
	 * Inline SVG icon (static markup, safe to print).
	 *
	 * @param string $name Icon name.
	 * @return string
	 */
	public static function icon( $name ) {
		$paths = array(
			'store'  => '<path d="M3 9l1.5-5h15L21 9"/><path d="M4 9v11h16V9"/><path d="M9 20v-6h6v6"/>',
			'plus'   => '<path d="M12 5v14M5 12h14"/>',
			'copy'   => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>',
			'check'  => '<path d="M20 6 9 17l-5-5"/>',
			'lock'   => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
			'info'   => '<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/>',
			'alert'  => '<path d="M12 3 2 20h20L12 3z"/><path d="M12 10v4M12 17h.01"/>',
			'shield' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z"/><path d="M9 12l2 2 4-4"/>',
			'bolt'   => '<path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/>',
		);
		return '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' . ( isset( $paths[ $name ] ) ? $paths[ $name ] : '' ) . '</svg>'; // Static strings above.
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  Tab slug.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function tab_url( $tab, array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => WCPDC_Settings::PAGE,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Tabs.
	 *
	 * @return array
	 */
	private function tabs() {
		return array(
			'stores'   => __( 'Stores', 'sub-domain-checkout' ),
			'checkout' => __( 'Checkout', 'sub-domain-checkout' ),
			'gateways' => __( 'Gateways & limits', 'sub-domain-checkout' ),
			'health'   => __( 'Health check', 'sub-domain-checkout' ),
			'guide'    => __( 'Setup guide', 'sub-domain-checkout' ),
			'updates'  => __( 'Updates', 'sub-domain-checkout' ),
		);
	}

	/**
	 * Messages shown after an action, keyed by the "msg" query argument.
	 *
	 * @return array
	 */
	private function messages() {
		return array(
			'created'     => array( 'ok', __( 'Store created. Copy its connection code below and paste it into the store.', 'sub-domain-checkout' ) ),
			'regenerated' => array( 'ok', __( 'New secret generated. Paste the new connection code into the store within 24 hours. The old one keeps working until then.', 'sub-domain-checkout' ) ),
			'deleted'     => array( 'ok', __( 'Store removed.', 'sub-domain-checkout' ) ),
			'products'    => array( 'ok', __( 'Products saved.', 'sub-domain-checkout' ) ),
			'gateways_saved' => array( 'ok', __( 'Gateway settings saved.', 'sub-domain-checkout' ) ),
			'rules_saved' => array( 'ok', __( 'Store rules saved.', 'sub-domain-checkout' ) ),
			'paused'      => array( 'ok', __( 'Store paused. Its customers cannot pay here until you resume it.', 'sub-domain-checkout' ) ),
			'resumed'     => array( 'ok', __( 'Store resumed.', 'sub-domain-checkout' ) ),
			'bad_url'     => array( 'error', __( 'That store address is not valid. Enter the full address, for example https://mystore.com/.', 'sub-domain-checkout' ) ),
			'duplicate'   => array( 'error', __( 'That store already exists.', 'sub-domain-checkout' ) ),
			'not_found'   => array( 'error', __( 'Store not found.', 'sub-domain-checkout' ) ),
			'connected'   => array( 'ok', __( 'Store connected. Its customers pay in the currency of that store.', 'sub-domain-checkout' ) ),
			'connected_currency' => array( 'ok', __( 'Store connected. Its customers pay in the currency of that store.', 'sub-domain-checkout' ) ),
		);
	}

	/**
	 * Register the Checkout tab's setting.
	 */
	public function register_settings() {
		register_setting(
			WCPDC_Settings::GROUP,
			WCPDC_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => WCPDC_Settings::defaults(),
			)
		);
	}

	/**
	 * Clean the Checkout tab. Every other setting, including the stores, is kept as it is.
	 *
	 * @param mixed $input Raw submitted data.
	 * @return array
	 */
	public function sanitize( $input ) {
		// The plugin's own writes (creating a store and so on) are already clean.
		if ( WCPDC_Settings::is_internal_save() ) {
			return $input;
		}

		$input = is_array( $input ) ? $input : array();
		$out   = WCPDC_Settings::get_all();

		// WordPress runs the sanitizer a second time on the value we just returned. That value has no tab, so keep
		// its known keys as they are (this makes the sanitizer idempotent).
		if ( ! isset( $input['_tab'] ) ) {
			return array_merge( $out, array_intersect_key( $input, WCPDC_Settings::defaults() ) );
		}

		if ( 'checkout' === $input['_tab'] ) {
			foreach ( array( 'hide_customer_fields', 'suppress_customer_emails', 'alerts_enabled' ) as $key ) {
				$out[ $key ] = ( isset( $input[ $key ] ) && 'yes' === $input[ $key ] ) ? 'yes' : 'no';
			}
			$out['alert_email'] = isset( $input['alert_email'] ) ? sanitize_email( $input['alert_email'] ) : '';
			$out['page_header'] = isset( $input['page_header'] ) && 'brand' === $input['page_header'] ? 'brand' : 'none';
		}

		return $out;
	}

	/**
	 * Header with the logo mark, title and a status pill.
	 *
	 * @param string $subtitle Text under the title.
	 * @param string $pill     Pill markup (already escaped).
	 */
	private function render_hero( $subtitle, $pill ) {
		?>
		<header class="wcpdc-hero">
			<div class="wcpdc-brand">
				<span class="wcpdc-mark"><?php echo self::icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?></span>
				<div>
					<div class="wcpdc-title"><?php esc_html_e( 'Sub Domain Checkout', 'sub-domain-checkout' ); ?> <span class="wcpdc-version">v<?php echo esc_html( WCPDC_VERSION ); ?></span></div>
					<p class="wcpdc-sub"><?php echo esc_html( $subtitle ); ?></p>
				</div>
			</div>
			<?php echo $pill; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts. ?>
		</header>
		<?php
	}

	/**
	 * Output the page.
	 */
	public function render_page() {
		if ( ! current_user_can( WCPDC_Settings::CAP ) ) {
			return;
		}

		$tabs = $this->tabs();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'stores';
		$message = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';
		$created = isset( $_GET['created'] ) ? sanitize_key( wp_unslash( $_GET['created'] ) ) : '';
		// A store that finished a connection started from this site sends the admin back with its address.
		if ( isset( $_GET['connected_store'] ) ) {
			$connected = WCPDC_Settings::clean_store_url( sanitize_text_field( wp_unslash( $_GET['connected_store'] ) ) );
			$created   = '' !== $connected ? WCPDC_Settings::store_id( $connected ) : $created;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$tab   = isset( $tabs[ $tab ] ) ? $tab : 'stores';
		$count = count( WCPDC_Settings::get_stores() );

		$pill = $count > 0
			? sprintf(
				'<span class="wcpdc-pill wcpdc-pill--ok">%s</span>',
				/* translators: %d: number of stores. */
				esc_html( sprintf( _n( '%d store connected', '%d stores connected', $count, 'sub-domain-checkout' ), $count ) )
			)
			: '<span class="wcpdc-pill wcpdc-pill--warn">' . esc_html__( 'No stores yet', 'sub-domain-checkout' ) . '</span>';
		?>
		<div class="wrap">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Sub Domain Checkout', 'sub-domain-checkout' ); ?></h1>
			<div class="wcpdc-app">
				<?php $this->render_hero( __( 'Take payments here for all your stores.', 'sub-domain-checkout' ), $pill ); ?>

				<nav class="wcpdc-nav" aria-label="<?php esc_attr_e( 'Sections', 'sub-domain-checkout' ); ?>">
					<?php foreach ( $tabs as $slug => $label ) : ?>
						<a href="<?php echo esc_url( self::tab_url( $slug ) ); ?>" class="<?php echo $slug === $tab ? 'is-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</nav>

				<?php
				$messages = $this->messages();
				if ( isset( $messages[ $message ] ) ) {
					$this->alert( $messages[ $message ][0], $messages[ $message ][1] );
				}
				settings_errors();

				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; approval is a separate nonce-protected form.
				if ( isset( $_GET['wcpdc_connect'] ) ) {
					$this->render_connect_screen();
				} elseif ( 'checkout' === $tab ) {
					$this->render_checkout_tab();
				} elseif ( 'gateways' === $tab ) {
					WCPDC_Limits_Admin::render_tab();
				} elseif ( 'health' === $tab ) {
					$this->render_health_tab();
				} elseif ( 'guide' === $tab ) {
					$this->render_guide_tab();
				} elseif ( 'updates' === $tab ) {
					WCPDC_Updater::render_tab();
				} else {
					$this->render_stores_tab( $created );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Inline message.
	 *
	 * @param string $type    ok|error|warn.
	 * @param string $message Text.
	 */
	private function alert( $type, $message ) {
		$icon  = 'ok' === $type ? 'check' : 'alert';
		$class = 'ok' === $type ? '' : ' wcpdc-alert--' . $type;
		printf(
			'<div class="wcpdc-alert%1$s" role="status">%2$s<p>%3$s</p></div>',
			esc_attr( $class ),
			self::icon( $icon ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
			esc_html( $message )
		);
	}

	/**
	 * Stores tab: add a store, then manage the connected ones.
	 *
	 * @param string $created ID of the store that was just created, if any.
	 */
	private function render_stores_tab( $created ) {
		$stores = WCPDC_Settings::get_stores();

		// Help while testing: why was the latest checkout refused?
		$last = WCPDC_Settings::last_refusal();
		if ( $last && time() - (int) $last['time'] < DAY_IN_SECONDS ) {
			$this->alert(
				'warn',
				sprintf(
					/* translators: 1: how long ago, 2: technical reason. */
					__( 'The last refused checkout was %1$s ago: %2$s', 'sub-domain-checkout' ),
					human_time_diff( (int) $last['time'] ),
					$last['reason']
				)
			);
		}
		?>
		<section class="wcpdc-card wcpdc-card--accent">
			<h2><?php esc_html_e( 'Add a store', 'sub-domain-checkout' ); ?></h2>
			<p class="wcpdc-card__desc"><?php esc_html_e( 'Enter your store\'s address. Its connection keys are created instantly, ready to copy.', 'sub-domain-checkout' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcpdc-create">
				<input type="hidden" name="action" value="wcpdc_create_store" />
				<?php wp_nonce_field( 'wcpdc_create_store' ); ?>
				<div>
					<label class="wcpdc-label" for="wcpdc-store-url"><?php esc_html_e( 'Store address', 'sub-domain-checkout' ); ?></label>
					<input type="text" inputmode="url" id="wcpdc-store-url" name="store_url" placeholder="https://mystore.com" required="required" autocomplete="off" />
				</div>
				<div>
					<label class="wcpdc-label" for="wcpdc-store-name"><?php esc_html_e( 'Name (optional)', 'sub-domain-checkout' ); ?></label>
					<input type="text" id="wcpdc-store-name" name="store_name" placeholder="<?php esc_attr_e( 'My Store', 'sub-domain-checkout' ); ?>" />
				</div>
				<div class="wcpdc-create__buttons">
					<button type="submit" name="mode" value="auto" class="wcpdc-btn wcpdc-btn--primary"><?php echo self::icon( 'bolt' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><?php esc_html_e( 'Connect automatically', 'sub-domain-checkout' ); ?></button>
					<button type="submit" name="mode" value="manual" class="wcpdc-btn"><?php echo self::icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><?php esc_html_e( 'Create keys manually', 'sub-domain-checkout' ); ?></button>
				</div>
			</form>
			<p class="wcpdc-hint wcpdc-create__hint"><strong><?php esc_html_e( 'Automatic:', 'sub-domain-checkout' ); ?></strong> <?php esc_html_e( 'you are taken to the store (it needs Main Domain Checkout installed and you must be logged in as admin there) and everything connects by itself.', 'sub-domain-checkout' ); ?> <strong><?php esc_html_e( 'Manual:', 'sub-domain-checkout' ); ?></strong> <?php esc_html_e( 'keys are created here and you paste them into the store.', 'sub-domain-checkout' ); ?></p>
			<p class="wcpdc-hint">
				<?php
				printf(
					/* translators: %s: this site's currency. */
					esc_html__( 'Each store can use its own currency (this site is set to %s). Customers pay in the currency of the store they come from, so make sure your payment gateway supports it.', 'sub-domain-checkout' ),
					'<strong>' . esc_html( get_woocommerce_currency() ) . '</strong>'
				);
				?>
			</p>
		</section>

		<div class="wcpdc-section">
			<?php esc_html_e( 'Connected stores', 'sub-domain-checkout' ); ?>
			<span class="wcpdc-count"><?php echo esc_html( (string) count( $stores ) ); ?></span>
		</div>

		<?php if ( empty( $stores ) ) : ?>
			<div class="wcpdc-empty">
				<?php echo self::icon( 'store' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?>
				<h3><?php esc_html_e( 'No stores yet', 'sub-domain-checkout' ); ?></h3>
				<p><?php esc_html_e( 'Add your first store above to get its connection code.', 'sub-domain-checkout' ); ?></p>
			</div>
			<?php
			return;
		endif;

		$activity = array();
		foreach ( WCPDC_Ledger::summary( array() ) as $row ) {
			$activity[ $row->store_key ] = $row;
		}

		foreach ( $stores as $store ) {
			$id  = WCPDC_Settings::store_id( $store['url'] );
			$key = WCPDC_Settings::normalize( $store['url'] );
			$this->render_store_card( $store, $id, $created === $id, isset( $activity[ $key ] ) ? $activity[ $key ] : null );
		}
	}

	/**
	 * One store.
	 *
	 * @param array       $store    Store.
	 * @param string      $id       Store ID.
	 * @param bool        $is_new   Whether it was just created (credentials shown open).
	 * @param object|null $activity Ledger summary row.
	 */
	private function render_store_card( array $store, $id, $is_new, $activity ) {
		$host    = (string) wp_parse_url( $store['url'], PHP_URL_HOST );
		$name    = '' !== $store['name'] ? $store['name'] : $host;
		$initial = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 1 ) : substr( $name, 0, 1 );
		?>
		<article class="wcpdc-store <?php echo $is_new ? 'wcpdc-store--new' : ''; ?>" id="store-<?php echo esc_attr( $id ); ?>">
			<div class="wcpdc-store__head">
				<span class="wcpdc-avatar"><?php echo esc_html( $initial ); ?></span>
				<div class="wcpdc-store__info">
					<h3 class="wcpdc-store__name">
						<?php echo esc_html( $name ); ?>
						<?php if ( $is_new ) : ?>
							<span class="wcpdc-badge wcpdc-badge--new"><?php esc_html_e( 'Just created', 'sub-domain-checkout' ); ?></span>
						<?php elseif ( $activity && (int) $activity->orders > 0 ) : ?>
							<span class="wcpdc-badge wcpdc-badge--ok"><?php esc_html_e( 'Active', 'sub-domain-checkout' ); ?></span>
						<?php else : ?>
							<span class="wcpdc-badge"><?php esc_html_e( 'Waiting for first order', 'sub-domain-checkout' ); ?></span>
						<?php endif; ?>
					</h3>
					<a class="wcpdc-store__url" href="<?php echo esc_url( $store['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $store['url'] ); ?></a>
				</div>
				<?php if ( $activity ) : ?>
					<ul class="wcpdc-stats">
						<li><strong><?php echo esc_html( (string) (int) $activity->orders ); ?></strong><span><?php esc_html_e( 'Requests', 'sub-domain-checkout' ); ?></span></li>
						<li><strong><?php echo esc_html( (string) (int) $activity->paid_orders ); ?></strong><span><?php esc_html_e( 'Paid', 'sub-domain-checkout' ); ?></span></li>
						<li><strong><?php echo wp_kses_post( wc_price( $activity->paid_total, array( 'currency' => $activity->currency ) ) ); ?></strong><span><?php esc_html_e( 'Received', 'sub-domain-checkout' ); ?></span></li>
					</ul>
				<?php endif; ?>
			</div>

			<?php $state = WCPDC_Rules::state( $store ); ?>
			<?php if ( 'ok' !== $state['code'] ) : ?>
				<div class="wcpdc-alert wcpdc-alert--warn" style="margin: 0 22px 14px;">
					<?php echo self::icon( 'alert' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?>
					<p><?php echo esc_html( $state['text'] ); ?></p>
				</div>
			<?php endif; ?>

			<details class="wcpdc-acc" <?php echo $is_new ? 'open="open"' : ''; ?>>
				<summary><?php esc_html_e( 'Connection details', 'sub-domain-checkout' ); ?></summary>
				<div class="wcpdc-acc__body"><?php $this->render_credentials( $store ); ?></div>
			</details>

			<details class="wcpdc-acc">
				<summary><?php esc_html_e( 'Limits and rules', 'sub-domain-checkout' ); ?></summary>
				<div class="wcpdc-acc__body"><?php WCPDC_Limits_Admin::render_store_rules( $store, $id ); ?></div>
			</details>

			<details class="wcpdc-acc">
				<summary><?php esc_html_e( 'Advanced', 'sub-domain-checkout' ); ?></summary>
				<div class="wcpdc-acc__body">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="wcpdc_store_action" />
						<input type="hidden" name="store_action" value="products" />
						<input type="hidden" name="store_id" value="<?php echo esc_attr( $id ); ?>" />
						<?php wp_nonce_field( 'wcpdc_store_products_' . $id ); ?>
						<label class="wcpdc-label"><?php esc_html_e( 'Products used for this store\'s orders (optional)', 'sub-domain-checkout' ); ?></label>
						<select class="wc-product-search" multiple="multiple" style="width: 100%;" name="products[]" data-placeholder="<?php esc_attr_e( 'Leave empty to use any product of this site', 'sub-domain-checkout' ); ?>" data-action="woocommerce_json_search_products">
							<?php
							foreach ( (array) $store['products'] as $product_id ) {
								$product = wc_get_product( $product_id );
								if ( $product ) {
									printf( '<option value="%d" selected="selected">%s</option>', (int) $product_id, esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) );
								}
							}
							?>
						</select>
						<p class="wcpdc-hint"><?php esc_html_e( 'Each item of a store order is placed in the cart as one of these products, picked at random (simple or variable). Leave it empty and a random product from all of this site\'s products is used. Customers still see the store\'s own item names and prices, and this site\'s stock is never reduced.', 'sub-domain-checkout' ); ?></p>
						<p><button type="submit" class="wcpdc-btn wcpdc-btn--sm"><?php esc_html_e( 'Save products', 'sub-domain-checkout' ); ?></button></p>
					</form>

					<div class="wcpdc-actions wcpdc-row">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-confirm="<?php esc_attr_e( 'Generate a new secret? You must paste the new connection code into the store within 24 hours.', 'sub-domain-checkout' ); ?>">
							<input type="hidden" name="action" value="wcpdc_store_action" />
							<input type="hidden" name="store_action" value="regenerate" />
							<input type="hidden" name="store_id" value="<?php echo esc_attr( $id ); ?>" />
							<?php wp_nonce_field( 'wcpdc_store_regenerate_' . $id ); ?>
							<button type="submit" class="wcpdc-btn wcpdc-btn--sm"><?php esc_html_e( 'Generate a new secret', 'sub-domain-checkout' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="wcpdc_store_action" />
							<input type="hidden" name="store_action" value="pause" />
							<input type="hidden" name="store_id" value="<?php echo esc_attr( $id ); ?>" />
							<?php wp_nonce_field( 'wcpdc_store_pause_' . $id ); ?>
							<input type="text" name="pause_message" class="regular-text" value="<?php echo esc_attr( isset( $store['pause_message'] ) ? $store['pause_message'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Message for customers (optional)', 'sub-domain-checkout' ); ?>" maxlength="200" />
							<button type="submit" class="wcpdc-btn wcpdc-btn--sm"><?php echo ! empty( $store['paused'] ) ? esc_html__( 'Resume this store', 'sub-domain-checkout' ) : esc_html__( 'Pause this store', 'sub-domain-checkout' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-confirm="<?php esc_attr_e( 'Remove this store? Its customers will no longer be able to pay here. Past transactions are kept.', 'sub-domain-checkout' ); ?>">
							<input type="hidden" name="action" value="wcpdc_store_action" />
							<input type="hidden" name="store_action" value="delete" />
							<input type="hidden" name="store_id" value="<?php echo esc_attr( $id ); ?>" />
							<?php wp_nonce_field( 'wcpdc_store_delete_' . $id ); ?>
							<button type="submit" class="wcpdc-btn wcpdc-btn--sm wcpdc-btn--danger"><?php esc_html_e( 'Remove store', 'sub-domain-checkout' ); ?></button>
						</form>
					</div>
				</div>
			</details>
		</article>
		<?php
	}

	/**
	 * The keys a store admin needs, each with a copy button, plus the three steps.
	 *
	 * @param array $store Store.
	 */
	private function render_credentials( array $store ) {
		$host = (string) wp_parse_url( $store['url'], PHP_URL_HOST );
		?>
		<ol class="wcpdc-steps">
			<li>
				<strong>
					<?php
					printf(
						/* translators: 1: store host, 2: menu path. */
						esc_html__( 'Open %1$s and go to %2$s', 'sub-domain-checkout' ),
						esc_html( $host ),
						'Main Domain Checkout &rarr; Connection'
					);
					?>
				</strong>
			</li>
			<li><strong><?php esc_html_e( 'Paste the connection code below and click Save connection', 'sub-domain-checkout' ); ?></strong></li>
			<li><strong><?php esc_html_e( 'Click Test connection. A green "Connected" means you are done', 'sub-domain-checkout' ); ?></strong></li>
		</ol>

		<?php $this->copy_field( __( 'Connection code', 'sub-domain-checkout' ), WCPDC_Settings::connection_code( $store ), 'code', true, __( 'Recommended. It contains everything the store needs.', 'sub-domain-checkout' ) ); ?>

		<?php $this->copy_field( __( 'Share with the store owner', 'sub-domain-checkout' ), $this->share_message( $store ), 'share', true, __( 'One click copies the instructions, address, secret and code together. Send it privately: anyone who has it can connect as this store.', 'sub-domain-checkout' ), 12 ); ?>

		<details class="wcpdc-more">
			<summary><?php esc_html_e( 'Enter the values by hand instead', 'sub-domain-checkout' ); ?></summary>
			<?php
			$this->copy_field( __( 'Payment site address', 'sub-domain-checkout' ), home_url( '/' ), 'url', false, __( 'Paste into "Payment site address" under Manual setup.', 'sub-domain-checkout' ) );
			$this->copy_field( __( 'Secret key', 'sub-domain-checkout' ), $store['secret'], 'secret', false, __( 'Paste into "Secret key". Keep it private.', 'sub-domain-checkout' ) );
			?>
		</details>
		<?php
	}

	/**
	 * Everything a store owner needs to connect, as one message ready to paste into an email or chat.
	 *
	 * @param array $store Store.
	 * @return string
	 */
	private function share_message( array $store ) {
		return implode(
			"\n",
			array(
				/* translators: %s: store address. */
				sprintf( __( 'Payment connection for %s', 'sub-domain-checkout' ), $store['url'] ),
				'',
				__( 'How to connect:', 'sub-domain-checkout' ),
				__( '1. Install and activate the "Main Domain Checkout" plugin on your website (WooCommerce is required).', 'sub-domain-checkout' ),
				__( '2. In WordPress admin open Main Domain Checkout, then the Connection tab.', 'sub-domain-checkout' ),
				__( '3. Paste the connection code below and click Save connection.', 'sub-domain-checkout' ),
				__( '4. Click Test connection. A green "Connected" means you are done.', 'sub-domain-checkout' ),
				'',
				__( 'Connection code:', 'sub-domain-checkout' ),
				WCPDC_Settings::connection_code( $store ),
				'',
				__( 'Only if the code does not work, use manual setup with these two values:', 'sub-domain-checkout' ),
				__( 'Payment site address:', 'sub-domain-checkout' ) . ' ' . home_url( '/' ),
				__( 'Secret key:', 'sub-domain-checkout' ) . ' ' . $store['secret'],
				'',
				__( 'Keep these private and do not post them publicly.', 'sub-domain-checkout' ),
			)
		);
	}

	/**
	 * A read-only value with a Copy button.
	 *
	 * @param string $label     Label.
	 * @param string $value     Value.
	 * @param string $field     Machine name (data-field).
	 * @param bool   $multiline Use a textarea.
	 * @param string $hint      Small help text.
	 * @param int    $rows      Height of the textarea.
	 */
	private function copy_field( $label, $value, $field, $multiline, $hint, $rows = 3 ) {
		?>
		<div class="wcpdc-copy">
			<span class="wcpdc-label"><?php echo esc_html( $label ); ?></span>
			<div class="wcpdc-copy__row">
				<?php if ( $multiline ) : ?>
					<textarea readonly="readonly" rows="<?php echo (int) $rows; ?>" data-field="<?php echo esc_attr( $field ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
				<?php else : ?>
					<input type="text" readonly="readonly" data-field="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $value ); ?>" />
				<?php endif; ?>
				<button type="button" class="wcpdc-btn wcpdc-copy-btn"><?php echo self::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><span><?php esc_html_e( 'Copy', 'sub-domain-checkout' ); ?></span></button>
			</div>
			<?php if ( '' !== $hint ) : ?>
				<p class="wcpdc-hint"><?php echo esc_html( $hint ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A toggle switch.
	 *
	 * @param string $name        Field name.
	 * @param string $title       Bold line.
	 * @param string $description Muted line.
	 */
	private function switch_field( $name, $title, $description ) {
		printf(
			'<label class="wcpdc-switch"><input type="checkbox" name="%1$s[%2$s]" value="yes" %3$s /><span class="wcpdc-switch__track"></span><span class="wcpdc-switch__text"><strong>%4$s</strong><span>%5$s</span></span></label>',
			esc_attr( WCPDC_Settings::OPTION ),
			esc_attr( $name ),
			checked( 'yes', WCPDC_Settings::get( $name ), false ),
			esc_html( $title ),
			esc_html( $description )
		);
	}

	/**
	 * Checkout tab.
	 */
	private function render_checkout_tab() {
		$opt    = WCPDC_Settings::OPTION;
		$header = WCPDC_Settings::get( 'page_header' );
		?>
		<form method="post" action="options.php" class="wcpdc-card">
			<?php settings_fields( WCPDC_Settings::GROUP ); ?>
			<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[_tab]" value="checkout" />

			<div class="wcpdc-field">
				<div>
					<div class="wcpdc-field__title"><?php esc_html_e( 'Checkout page', 'sub-domain-checkout' ); ?></div>
					<p class="wcpdc-field__desc"><?php esc_html_e( 'How the payment page looks to customers.', 'sub-domain-checkout' ); ?></p>
				</div>
				<div class="wcpdc-field__control">
					<div class="wcpdc-choices">
						<label class="wcpdc-choice">
							<input type="radio" name="<?php echo esc_attr( $opt ); ?>[page_header]" value="none" <?php checked( 'brand' !== $header ); ?> />
							<strong><?php esc_html_e( 'Blank', 'sub-domain-checkout' ); ?></strong>
							<span><?php esc_html_e( 'Only the checkout form. No header, no footer.', 'sub-domain-checkout' ); ?></span>
						</label>
						<label class="wcpdc-choice">
							<input type="radio" name="<?php echo esc_attr( $opt ); ?>[page_header]" value="brand" <?php checked( 'brand', $header ); ?> />
							<strong><?php esc_html_e( 'Store logo', 'sub-domain-checkout' ); ?></strong>
							<span><?php esc_html_e( 'The store\'s logo and name above the form.', 'sub-domain-checkout' ); ?></span>
						</label>
					</div>
					<p class="wcpdc-hint"><?php esc_html_e( 'The store\'s name, colour and icon are used for the browser tab and the pay button either way.', 'sub-domain-checkout' ); ?></p>
				</div>
			</div>

			<div class="wcpdc-field">
				<div>
					<div class="wcpdc-field__title"><?php esc_html_e( 'Customers', 'sub-domain-checkout' ); ?></div>
					<p class="wcpdc-field__desc"><?php esc_html_e( 'What customers see and receive.', 'sub-domain-checkout' ); ?></p>
				</div>
				<div class="wcpdc-field__control">
					<?php
					$this->switch_field( 'hide_customer_fields', __( 'Hide the billing form', 'sub-domain-checkout' ), __( 'When the store already sent the details. It reappears after a failed payment so they can correct it.', 'sub-domain-checkout' ) );
					$this->switch_field( 'suppress_customer_emails', __( 'No emails from this site', 'sub-domain-checkout' ), __( 'The store sends its own emails, so customers only ever hear from the store.', 'sub-domain-checkout' ) );
					?>
				</div>
			</div>

			<div class="wcpdc-field">
				<div>
					<div class="wcpdc-field__title"><?php esc_html_e( 'Alerts', 'sub-domain-checkout' ); ?></div>
					<p class="wcpdc-field__desc"><?php esc_html_e( 'Know when a store could not be told about a payment.', 'sub-domain-checkout' ); ?></p>
				</div>
				<div class="wcpdc-field__control">
					<?php $this->switch_field( 'alerts_enabled', __( 'Email me about problems', 'sub-domain-checkout' ), __( 'Sent only if a paid order could not be confirmed to its store after several tries.', 'sub-domain-checkout' ) ); ?>
					<div>
						<label class="wcpdc-label" for="wcpdc-alert-email"><?php esc_html_e( 'Send alerts to', 'sub-domain-checkout' ); ?></label>
						<input type="email" id="wcpdc-alert-email" name="<?php echo esc_attr( $opt ); ?>[alert_email]" value="<?php echo esc_attr( WCPDC_Settings::get( 'alert_email' ) ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
					</div>
				</div>
			</div>

			<div class="wcpdc-actions">
				<button type="submit" class="wcpdc-btn wcpdc-btn--primary"><?php esc_html_e( 'Save changes', 'sub-domain-checkout' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Health check tab: what is wrong, in plain words, plus the latest log entries.
	 */
	private function render_health_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; only drops a cache.
		if ( isset( $_GET['recheck'] ) ) {
			WCPDC_Health::reset();
		}

		$checks  = WCPDC_Health::run();
		$problem = 0;
		foreach ( $checks as $check ) {
			if ( 'ok' !== $check['status'] ) {
				++$problem;
			}
		}
		?>
		<section class="wcpdc-card">
			<div class="wcpdc-row">
				<div>
					<h2><?php esc_html_e( 'Health check', 'sub-domain-checkout' ); ?></h2>
					<p class="wcpdc-card__desc">
						<?php
						echo esc_html(
							0 === $problem
								? __( 'Everything looks good.', 'sub-domain-checkout' )
								/* translators: %d: number of things to look at. */
								: sprintf( _n( '%d thing needs your attention.', '%d things need your attention.', $problem, 'sub-domain-checkout' ), $problem )
						);
						?>
					</p>
				</div>
				<a class="wcpdc-btn wcpdc-btn--sm" href="<?php echo esc_url( self::tab_url( 'health', array( 'recheck' => 1 ) ) ); ?>"><?php esc_html_e( 'Check again', 'sub-domain-checkout' ); ?></a>
			</div>
			<ul class="wcpdc-list">
				<?php foreach ( $checks as $check ) : ?>
					<li>
						<strong style="color: <?php echo 'ok' === $check['status'] ? '#047857' : ( 'warn' === $check['status'] ? '#b45309' : '#b91c1c' ); ?>;">
							<?php echo 'ok' === $check['status'] ? '&#10003;' : ( 'warn' === $check['status'] ? '!' : '&#10007;' ); ?>
							<?php echo esc_html( $check['label'] ); ?>
						</strong><br />
						<?php echo esc_html( $check['detail'] ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>

		<?php $log = array_reverse( WCPDC_Plugin::recent_log() ); ?>
		<section class="wcpdc-card">
			<h2><?php esc_html_e( 'Recent events', 'sub-domain-checkout' ); ?></h2>
			<p class="wcpdc-card__desc"><?php esc_html_e( 'The latest warnings and errors from this plugin. Copy this if you need help.', 'sub-domain-checkout' ); ?></p>
			<?php if ( empty( $log ) ) : ?>
				<p><?php esc_html_e( 'Nothing to report.', 'sub-domain-checkout' ); ?></p>
			<?php else : ?>
				<?php
				$lines = array();
				foreach ( $log as $entry ) {
					$lines[] = wp_date( 'Y-m-d H:i:s', (int) $entry['time'] ) . ' [' . $entry['level'] . '] ' . $entry['message'];
				}
				?>
				<div class="wcpdc-copy">
					<div class="wcpdc-copy__row">
						<textarea readonly="readonly" rows="8" style="width:100%;font-family:monospace;font-size:12px;"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
						<button type="button" class="wcpdc-btn wcpdc-btn--sm wcpdc-copy-btn"><span><?php esc_html_e( 'Copy', 'sub-domain-checkout' ); ?></span></button>
					</div>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Setup guide tab.
	 */
	private function render_guide_tab() {
		?>
		<section class="wcpdc-card">
			<h2><?php esc_html_e( 'Connect a store in 3 minutes', 'sub-domain-checkout' ); ?></h2>
			<p class="wcpdc-card__desc"><?php esc_html_e( 'Fastest: click Connect automatically on the Stores tab and approve once in your store. The steps below are the manual way.', 'sub-domain-checkout' ); ?></p>
			<ol class="wcpdc-steps">
				<li>
					<strong><?php esc_html_e( 'Create the store here', 'sub-domain-checkout' ); ?></strong>
					<p><?php esc_html_e( 'On the Stores tab enter the store\'s address and click Create store. Its keys appear immediately.', 'sub-domain-checkout' ); ?></p>
				</li>
				<li>
					<strong><?php esc_html_e( 'Copy the connection code', 'sub-domain-checkout' ); ?></strong>
					<p><?php esc_html_e( 'Click the Copy button next to the connection code.', 'sub-domain-checkout' ); ?></p>
				</li>
				<li>
					<strong><?php esc_html_e( 'Paste it in the store', 'sub-domain-checkout' ); ?></strong>
					<p><?php esc_html_e( 'On the store install Main Domain Checkout, open Main Domain Checkout in the admin menu, go to Connection, paste the code and Save.', 'sub-domain-checkout' ); ?></p>
				</li>
				<li>
					<strong><?php esc_html_e( 'Test it', 'sub-domain-checkout' ); ?></strong>
					<p><?php esc_html_e( 'Click Test connection on the store. A green "Connected" message means you are done.', 'sub-domain-checkout' ); ?></p>
				</li>
			</ol>
		</section>

		<section class="wcpdc-card">
			<h2><?php esc_html_e( 'Good to know', 'sub-domain-checkout' ); ?></h2>
			<ul class="wcpdc-list">
				<li><?php esc_html_e( 'Enable your real payment gateway (Stripe, PayPal, and so on) in WooCommerce on this site. Customers pay here.', 'sub-domain-checkout' ); ?></li>
				<li><?php esc_html_e( 'Each customer pays in the currency of their own store. Your payment gateway must support it.', 'sub-domain-checkout' ); ?></li>
				<li><?php esc_html_e( 'You do not need to create any products. A hidden one is created automatically.', 'sub-domain-checkout' ); ?></li>
				<li><?php esc_html_e( 'If you generate a new secret for a store, paste the new connection code into the store within 24 hours.', 'sub-domain-checkout' ); ?></li>
				<li><?php esc_html_e( 'See every store\'s payments under Sub Domain Checkout, Transactions.', 'sub-domain-checkout' ); ?></li>
			</ul>
		</section>
		<?php
	}

	/**
	 * Approval screen for a store that asked to be connected.
	 */
	private function render_connect_screen() {
		$request = WCPDC_Connect::parse( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; the approval form has its own nonce.

		if ( is_wp_error( $request ) ) {
			$this->alert( 'error', $request->get_error_message() );
			echo '<p><a class="wcpdc-btn" href="' . esc_url( self::tab_url( 'stores' ) ) . '">' . esc_html__( 'Back to stores', 'sub-domain-checkout' ) . '</a></p>';
			return;
		}

		$host       = (string) wp_parse_url( $request['store_url'], PHP_URL_HOST );
		$name       = '' !== $request['name'] ? $request['name'] : $host;
		$existing   = (bool) WCPDC_Settings::find_store( $request['store_url'] );
		$cancel_url = add_query_arg(
			array(
				'wcdc_error' => 'cancelled',
				'state'      => $request['state'],
			),
			$request['return_url']
		);
		?>
		<section class="wcpdc-card wcpdc-card--accent wcpdc-consent">
			<h2><?php esc_html_e( 'Connect this store?', 'sub-domain-checkout' ); ?></h2>
			<p class="wcpdc-card__desc"><?php esc_html_e( 'A store is asking to use this site for payments.', 'sub-domain-checkout' ); ?></p>
			<dl class="wcpdc-facts">
				<dt><?php esc_html_e( 'Store', 'sub-domain-checkout' ); ?></dt>
				<dd><?php echo esc_html( $name ); ?></dd>
				<dt><?php esc_html_e( 'Address', 'sub-domain-checkout' ); ?></dt>
				<dd><?php echo esc_html( $request['store_url'] ); ?></dd>
				<?php if ( $existing ) : ?>
					<dt><?php esc_html_e( 'Status', 'sub-domain-checkout' ); ?></dt>
					<dd><?php esc_html_e( 'Already added. Its existing keys are re-sent to the store.', 'sub-domain-checkout' ); ?></dd>
				<?php endif; ?>
			</dl>
			<?php if ( '' !== $request['currency'] ) : ?>
				<div class="wcpdc-alert">
					<?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?>
					<p><?php echo esc_html( sprintf( /* translators: %s: currency code. */ __( 'This store uses %s. Its customers will pay in that currency.', 'sub-domain-checkout' ), $request['currency'] ) ); ?></p>
				</div>
			<?php endif; ?>
			<div class="wcpdc-alert wcpdc-alert--warn">
				<?php echo self::icon( 'alert' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?>
				<p><?php esc_html_e( 'Only approve if you just clicked "Connect automatically" in your own store. Otherwise cancel.', 'sub-domain-checkout' ); ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcpdc-row wcpdc-row--start">
				<input type="hidden" name="action" value="wcpdc_approve_connect" />
				<?php wp_nonce_field( 'wcpdc_approve_connect' ); ?>
				<?php foreach ( array( 'store_url', 'return_url', 'challenge', 'state' ) as $field ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $request[ $field ] ); ?>" />
				<?php endforeach; ?>
				<input type="hidden" name="store_name" value="<?php echo esc_attr( $request['name'] ); ?>" />
				<button type="submit" class="wcpdc-btn wcpdc-btn--primary"><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><?php esc_html_e( 'Approve and connect', 'sub-domain-checkout' ); ?></button>
				<a class="wcpdc-btn wcpdc-btn--ghost" href="<?php echo esc_url( $cancel_url ); ?>"><?php esc_html_e( 'Cancel', 'sub-domain-checkout' ); ?></a>
			</form>
		</section>
		<?php
	}

	/**
	 * Admin action: create a store and show its keys.
	 */
	public function handle_create_store() {
		if ( ! current_user_can( WCPDC_Settings::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sub-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcpdc_create_store' );

		$url  = isset( $_POST['store_url'] ) ? sanitize_text_field( wp_unslash( $_POST['store_url'] ) ) : '';
		$name = isset( $_POST['store_name'] ) ? sanitize_text_field( wp_unslash( $_POST['store_name'] ) ) : '';
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'manual';

		// Automatic: hand the admin to the store, which starts the handshake and comes back with the keys.
		if ( 'auto' === $mode ) {
			$target = WCPDC_Connect::start_remote( $url );
			if ( is_wp_error( $target ) ) {
				$this->redirect( array( 'msg' => 'bad_url' ) );
			}
			wp_redirect( $target ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the store address the admin just typed.
			exit;
		}

		$store = WCPDC_Settings::add_store( $url, $name );

		if ( is_wp_error( $store ) ) {
			$this->redirect( array( 'msg' => 'wcpdc_duplicate' === $store->get_error_code() ? 'duplicate' : 'bad_url' ) );
		}

		$id = WCPDC_Settings::store_id( $store['url'] );
		$this->redirect(
			array(
				'msg'     => 'created',
				'created' => $id,
			),
			'store-' . $id
		);
	}

	/**
	 * Admin action: regenerate a secret, remove a store, or save its products.
	 */
	public function handle_store_action() {
		if ( ! current_user_can( WCPDC_Settings::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sub-domain-checkout' ), '', array( 'response' => 403 ) );
		}

		$action = isset( $_POST['store_action'] ) ? sanitize_key( wp_unslash( $_POST['store_action'] ) ) : '';
		$id     = isset( $_POST['store_id'] ) ? sanitize_key( wp_unslash( $_POST['store_id'] ) ) : '';
		if ( ! in_array( $action, array( 'regenerate', 'delete', 'products', 'pause', 'rules' ), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'sub-domain-checkout' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'wcpdc_store_' . $action . '_' . $id );

		$stores = WCPDC_Settings::get_stores();
		$found  = false;

		foreach ( $stores as $index => $store ) {
			if ( WCPDC_Settings::store_id( $store['url'] ) !== $id ) {
				continue;
			}
			$found = true;

			if ( 'delete' === $action ) {
				unset( $stores[ $index ] );
			} elseif ( 'rules' === $action ) {
				$stores[ $index ]['rules'] = WCPDC_Rules::sanitize( isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? wp_unslash( $_POST['rules'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by WCPDC_Rules::sanitize().
			} elseif ( 'pause' === $action ) {
				$stores[ $index ]['paused']        = empty( $store['paused'] );
				$stores[ $index ]['pause_message'] = isset( $_POST['pause_message'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['pause_message'] ) ), 0, 200 ) : '';
				$pause_message              = $stores[ $index ]['paused'] ? 'paused' : 'resumed';
			} elseif ( 'regenerate' === $action ) {
				// Keep the old secret valid for 24 hours so in-flight payments survive the change.
				$stores[ $index ]['previous_secret'] = $store['secret'];
				$stores[ $index ]['previous_until']  = time() + DAY_IN_SECONDS;
				$stores[ $index ]['secret']          = wp_generate_password( 64, false );
			} else {
				$products                      = isset( $_POST['products'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['products'] ) ) : array();
				$stores[ $index ]['products'] = array_values( array_unique( array_filter( $products ) ) );
			}
			break;
		}

		if ( ! $found ) {
			$this->redirect( array( 'msg' => 'not_found' ) );
		}

		WCPDC_Settings::save_stores( $stores );

		$messages = array(
			'delete'     => 'deleted',
			'regenerate' => 'regenerated',
			'products'   => 'products',
			'pause'      => 'paused',
			'rules'      => 'rules_saved',
		);
		$args     = array( 'msg' => isset( $pause_message ) ? $pause_message : $messages[ $action ] );
		if ( 'regenerate' === $action ) {
			$args['created'] = $id;
		}
		$this->redirect( $args, 'delete' === $action ? '' : 'store-' . $id );
	}

	/**
	 * Go back to the Stores tab.
	 *
	 * @param array  $args   Query arguments.
	 * @param string $anchor Optional element ID to scroll to.
	 */
	private function redirect( array $args, $anchor = '' ) {
		$url = self::tab_url( 'stores', $args ) . ( '' !== $anchor ? '#' . $anchor : '' );
		wp_safe_redirect( $url );
		exit;
	}
}
