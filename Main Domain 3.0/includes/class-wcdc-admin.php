<?php
/**
 * Admin screens: the Main Domain Checkout menu.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tabbed settings page: Connection, Checkout, Branding, Setup guide.
 */
final class WCDC_Admin {

	/**
	 * Hook into WordPress.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_wcdc_test', array( $this, 'handle_test' ) );
		add_action( 'admin_post_wcdc_disconnect', array( $this, 'handle_disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WCDC_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Add the page under the WooCommerce menu.
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Main Domain Checkout', 'main-domain-checkout' ),
			__( 'Main Domain Checkout', 'main-domain-checkout' ),
			WCDC_Settings::CAP,
			WCDC_Settings::PAGE,
			array( $this, 'render_page' ),
			'dashicons-randomize',
			56
		);
	}

	/**
	 * Whether the current admin request is for this plugin's screen.
	 *
	 * Checked by page slug instead of the screen's hook suffix, which changes with the menu's parent and title.
	 *
	 * @return bool
	 */
	public static function is_plugin_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		return isset( $_GET['page'] ) && WCDC_Settings::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	/**
	 * Print the design system's CSS inline on this plugin's screen.
	 *
	 * Inline output cannot be lost to a wrong URL, a CDN or a stale browser cache, and it saves a request.
	 */
	public static function enqueue_styles() {
		wp_register_style( 'wcdc-admin', false, array(), WCDC_VERSION );
		wp_enqueue_style( 'wcdc-admin' );

		$css = file_get_contents( WCDC_PATH . 'assets/css/admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		if ( false !== $css ) {
			wp_add_inline_style( 'wcdc-admin', $css );
		}
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::tab_url( 'connection' ) ) . '">' . esc_html__( 'Settings', 'main-domain-checkout' ) . '</a>' );
		return $links;
	}

	/**
	 * Styles and scripts, only on this plugin's screen (nothing is loaded on the storefront).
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
		// The media and colour pickers are only needed on the Branding tab.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( isset( $_GET['tab'] ) && 'branding' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) {
			wp_enqueue_media();
			wp_enqueue_style( 'wp-color-picker' );
			$deps[] = 'wp-color-picker';
		}

		wp_enqueue_script( 'wcdc-admin', WCDC_URL . 'assets/js/admin.js', $deps, WCDC_VERSION, true );
		wp_localize_script(
			'wcdc-admin',
			'wcdcAdmin',
			array(
				'copied'  => __( 'Copied!', 'main-domain-checkout' ),
				'copy'    => __( 'Copy', 'main-domain-checkout' ),
				'toast'   => __( 'Copied to clipboard', 'main-domain-checkout' ),
				'manual'  => __( 'Selected. Press Ctrl+C to copy.', 'main-domain-checkout' ),
				'show'    => __( 'Show', 'main-domain-checkout' ),
				'hide'    => __( 'Hide', 'main-domain-checkout' ),
				'valid'   => __( 'Valid code for', 'main-domain-checkout' ),
				'invalid' => __( 'This does not look like a connection code. It should start with wcpdc1.', 'main-domain-checkout' ),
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
			'plug'   => '<path d="M9 2v6M15 2v6"/><path d="M6 8h12v4a6 6 0 0 1-12 0V8z"/><path d="M12 18v4"/>',
			'check'  => '<path d="M20 6 9 17l-5-5"/>',
			'alert'  => '<path d="M12 3 2 20h20L12 3z"/><path d="M12 10v4M12 17h.01"/>',
			'bolt'   => '<path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/>',
			'image'  => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-8 8"/>',
		);
		return '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' . ( isset( $paths[ $name ] ) ? $paths[ $name ] : '' ) . '</svg>'; // Static strings above.
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function tab_url( $tab ) {
		return add_query_arg(
			array(
				'page' => WCDC_Settings::PAGE,
				'tab'  => $tab,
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
			'connection' => __( 'Connection', 'main-domain-checkout' ),
			'checkout'   => __( 'Checkout', 'main-domain-checkout' ),
			'branding'   => __( 'Branding', 'main-domain-checkout' ),
			'health'     => __( 'Health check', 'main-domain-checkout' ),
			'guide'      => __( 'Setup guide', 'main-domain-checkout' ),
			'updates'    => __( 'Updates', 'main-domain-checkout' ),
		);
	}

	/**
	 * Register the setting.
	 */
	public function register_settings() {
		register_setting(
			WCDC_Settings::GROUP,
			WCDC_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => WCDC_Settings::defaults(),
			)
		);
	}

	/**
	 * Clean one tab's fields. Every other setting is kept as it is.
	 *
	 * @param mixed $input Raw submitted data.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input   = is_array( $input ) ? $input : array();
		$current = WCDC_Settings::get_all();
		$out     = $current;
		$tab     = isset( $input['_tab'] ) ? (string) $input['_tab'] : '';

		if ( '' === $tab ) {
			// WordPress runs the sanitizer a second time on the value we just returned, and plugin code may save
			// the whole array. Both carry no tab, so keep the known keys as they are (this makes it idempotent).
			return array_merge( $current, array_intersect_key( $input, WCDC_Settings::defaults() ) );
		}

		if ( 'connection' === $tab ) {
			$out = $this->sanitize_connection( $input, $current );
		} elseif ( 'checkout' === $tab ) {
			$out['button_text']         = isset( $input['button_text'] ) ? sanitize_text_field( $input['button_text'] ) : '';
			$out['gateway_name']        = isset( $input['gateway_name'] ) ? sanitize_text_field( $input['gateway_name'] ) : '';
			$out['gateway_description'] = isset( $input['gateway_description'] ) ? sanitize_textarea_field( $input['gateway_description'] ) : '';

			$defaults                   = WCDC_Settings::defaults();
			$out['gateway_name']        = '' !== $out['gateway_name'] ? $out['gateway_name'] : $defaults['gateway_name'];
			$out['gateway_description'] = '' !== $out['gateway_description'] ? $out['gateway_description'] : $defaults['gateway_description'];

			$out['reminder_hours'] = (string) max( 1, min( 48, isset( $input['reminder_hours'] ) ? absint( $input['reminder_hours'] ) : 1 ) );

			foreach ( array( 'show_loader', 'send_customer_data', 'use_custom_gateway', 'send_reminder' ) as $key ) {
				$out[ $key ] = ( isset( $input[ $key ] ) && 'yes' === $input[ $key ] ) ? 'yes' : 'no';
			}
		} elseif ( 'branding' === $tab ) {
			foreach ( array( 'show_name', 'show_logo', 'show_icon', 'show_accent', 'show_email' ) as $key ) {
				$out[ $key ] = ( isset( $input[ $key ] ) && 'yes' === $input[ $key ] ) ? 'yes' : 'no';
			}
			$logo_id              = isset( $input['logo_id'] ) ? absint( $input['logo_id'] ) : 0;
			$out['logo_id']       = $logo_id ? (string) $logo_id : '';
			$out['store_name']    = isset( $input['store_name'] ) ? sanitize_text_field( $input['store_name'] ) : '';
			$out['accent_color']  = isset( $input['accent_color'] ) ? (string) sanitize_hex_color( $input['accent_color'] ) : '';
			$out['support_email'] = isset( $input['support_email'] ) ? sanitize_email( $input['support_email'] ) : '';
		}

		return $out;
	}

	/**
	 * Connection tab: a pasted code, or a manual URL and secret.
	 *
	 * @param array $input   Submitted data.
	 * @param array $current Current settings.
	 * @return array
	 */
	private function sanitize_connection( array $input, array $current ) {
		$out = $current;

		$code = isset( $input['connection_code'] ) ? trim( (string) $input['connection_code'] ) : '';
		if ( '' !== $code ) {
			$decoded = WCDC_Settings::decode_connection_code( $code );
			if ( $decoded ) {
				$input['payment_url']   = $decoded['u'];
				$input['shared_secret'] = $decoded['s'];
			} else {
				add_settings_error( WCDC_Settings::OPTION, 'wcdc_bad_code', __( 'That connection code is not valid. Copy it again from the payment site.', 'main-domain-checkout' ) );
			}
		}

		// Payment URL.
		$raw_url = isset( $input['payment_url'] ) ? trim( (string) $input['payment_url'] ) : $current['payment_url'];
		$url     = '' === $raw_url ? '' : WCDC_Connect::clean_url( $raw_url );
		if ( '' !== $raw_url && '' === $url ) {
			add_settings_error( WCDC_Settings::OPTION, 'wcdc_bad_url', __( 'The payment site address is not valid, so the previous value was kept.', 'main-domain-checkout' ) );
			$url = $current['payment_url'];
		} elseif ( 0 === strpos( $url, 'http://' ) ) {
			add_settings_error( WCDC_Settings::OPTION, 'wcdc_insecure_url', __( 'The payment site does not use HTTPS. Customer details will travel unencrypted.', 'main-domain-checkout' ), 'warning' );
		}
		$out['payment_url'] = $url;

		// Secret.
		$secret = isset( $input['shared_secret'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $input['shared_secret'] ) : $current['shared_secret'];
		if ( strlen( $secret ) < 32 ) {
			if ( '' !== $secret ) {
				add_settings_error( WCDC_Settings::OPTION, 'wcdc_short_secret', __( 'The secret key must be at least 32 letters and numbers, so the previous value was kept.', 'main-domain-checkout' ) );
			}
			$secret = $current['shared_secret'];
		}
		$out['shared_secret'] = $secret;

		// A different address or secret means the stored currency may no longer be right.
		if ( $out['payment_url'] !== $current['payment_url'] || $secret !== $current['shared_secret'] ) {
			$out['payment_currency'] = '';
		}

		// Keep the old secret valid for 24 hours so in-flight payments survive a change.
		if ( '' !== $current['shared_secret'] && $current['shared_secret'] !== $secret ) {
			$out['previous_secret'] = $current['shared_secret'];
			$out['previous_until']  = (string) ( time() + DAY_IN_SECONDS );
		} elseif ( (int) $current['previous_until'] <= time() ) {
			$out['previous_secret'] = '';
			$out['previous_until']  = '';
		}
		if ( ! empty( $input['revoke_previous'] ) ) {
			$out['previous_secret'] = '';
			$out['previous_until']  = '';
		}

		return $out;
	}

	/**
	 * Output the page.
	 */
	public function render_page() {
		if ( ! current_user_can( WCDC_Settings::CAP ) ) {
			return;
		}

		$tabs = $this->tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'connection';

		$pill = WCDC_Settings::is_configured()
			? '<span class="wcdc-pill wcdc-pill--ok">' . esc_html__( 'Connected', 'main-domain-checkout' ) . '</span>'
			: '<span class="wcdc-pill wcdc-pill--warn">' . esc_html__( 'Not connected', 'main-domain-checkout' ) . '</span>';
		?>
		<div class="wrap">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Main Domain Checkout', 'main-domain-checkout' ); ?></h1>
			<div class="wcdc-app">
				<header class="wcdc-hero">
					<div class="wcdc-brand">
						<span class="wcdc-mark"><?php echo self::icon( 'plug' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?></span>
						<div>
							<div class="wcdc-title"><?php esc_html_e( 'Main Domain Checkout', 'main-domain-checkout' ); ?> <span class="wcdc-version">v<?php echo esc_html( WCDC_VERSION ); ?></span></div>
							<p class="wcdc-sub"><?php esc_html_e( 'Customers pay on your payment site and come straight back.', 'main-domain-checkout' ); ?></p>
						</div>
					</div>
					<?php echo $pill; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts. ?>
				</header>

				<nav class="wcdc-nav" aria-label="<?php esc_attr_e( 'Sections', 'main-domain-checkout' ); ?>">
					<?php foreach ( $tabs as $slug => $label ) : ?>
						<a href="<?php echo esc_url( self::tab_url( $slug ) ); ?>" class="<?php echo $slug === $tab ? 'is-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</nav>

				<?php
				settings_errors();

				if ( 'checkout' === $tab ) {
					$this->render_checkout_tab();
				} elseif ( 'branding' === $tab ) {
					$this->render_branding_tab();
				} elseif ( 'health' === $tab ) {
					$this->render_health_tab();
				} elseif ( 'guide' === $tab ) {
					$this->render_guide_tab();
				} elseif ( 'updates' === $tab ) {
					WCDC_Updater::render_tab();
				} else {
					$this->render_connection_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Inline message.
	 *
	 * @param string   $type     ok|error|warn.
	 * @param string   $message  Text.
	 * @param string[] $warnings Extra lines.
	 */
	private function alert( $type, $message, array $warnings = array() ) {
		$icon  = 'ok' === $type ? 'check' : 'alert';
		$class = 'ok' === $type ? '' : ' wcdc-alert--' . $type;
		echo '<div class="wcdc-alert' . esc_attr( $class ) . '" role="status">' . self::icon( $icon ) . '<div><p><strong>' . esc_html( $message ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static icon markup.
		foreach ( $warnings as $warning ) {
			echo '<p>' . esc_html( $warning ) . '</p>';
		}
		echo '</div></div>';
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
			'<label class="wcdc-switch"><input type="checkbox" name="%1$s[%2$s]" value="yes" %3$s /><span class="wcdc-switch__track"></span><span class="wcdc-switch__text"><strong>%4$s</strong><span>%5$s</span></span></label>',
			esc_attr( WCDC_Settings::OPTION ),
			esc_attr( $name ),
			checked( 'yes', WCDC_Settings::get( $name ), false ),
			esc_html( $title ),
			esc_html( $description )
		);
	}

	/**
	 * Open a settings form for one tab.
	 *
	 * @param string $tab  Tab slug.
	 * @param bool   $card Style the form as a card.
	 */
	private function form_open( $tab, $card = true ) {
		echo '<form method="post" action="options.php"' . ( $card ? ' class="wcdc-card"' : '' ) . '>';
		settings_fields( WCDC_Settings::GROUP );
		printf( '<input type="hidden" name="%s[_tab]" value="%s" />', esc_attr( WCDC_Settings::OPTION ), esc_attr( $tab ) );
	}

	/**
	 * A read-only value with a Copy button, and optionally a Show/Hide button for secrets.
	 *
	 * @param string $label     Label.
	 * @param string $value     Value.
	 * @param string $id        Element ID.
	 * @param bool   $multiline Use a textarea.
	 * @param bool   $secret    Mask the value until the admin clicks Show.
	 * @param string $hint      Small help text.
	 */
	private function copy_field( $label, $value, $id, $multiline, $secret, $hint = '' ) {
		?>
		<div class="wcdc-copy">
			<label class="wcdc-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<div class="wcdc-copy__row">
				<?php if ( $multiline ) : ?>
					<textarea id="<?php echo esc_attr( $id ); ?>" readonly="readonly" rows="3"><?php echo esc_textarea( $value ); ?></textarea>
				<?php else : ?>
					<input type="<?php echo $secret ? 'password' : 'text'; ?>" id="<?php echo esc_attr( $id ); ?>" readonly="readonly" value="<?php echo esc_attr( $value ); ?>" autocomplete="off" />
				<?php endif; ?>
				<?php if ( $secret ) : ?>
					<button type="button" class="wcdc-btn wcdc-reveal-btn"><span><?php esc_html_e( 'Show', 'main-domain-checkout' ); ?></span></button>
				<?php endif; ?>
				<button type="button" class="wcdc-btn wcdc-copy-btn"><span><?php esc_html_e( 'Copy', 'main-domain-checkout' ); ?></span></button>
			</div>
			<?php if ( '' !== $hint ) : ?>
				<p class="wcdc-hint"><?php echo esc_html( $hint ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Form that starts the automatic connection.
	 *
	 * @param string $value       Prefilled payment site address.
	 * @param string $button      Button label.
	 * @param bool   $primary     Primary button style.
	 * @param bool   $show_input  Show the address field (otherwise it is sent as a hidden value).
	 */
	private function auto_form( $value, $button, $primary, $show_input ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcdc-autoform">
			<input type="hidden" name="action" value="wcdc_connect_start" />
			<?php wp_nonce_field( 'wcdc_connect_start' ); ?>
			<?php if ( $show_input ) : ?>
				<div>
					<label class="wcdc-label" for="wcdc-auto-url-<?php echo $primary ? 'a' : 'b'; ?>"><?php esc_html_e( 'Payment site address', 'main-domain-checkout' ); ?></label>
					<input type="text" inputmode="url" id="wcdc-auto-url-<?php echo $primary ? 'a' : 'b'; ?>" name="payment_url" value="<?php echo esc_attr( $value ); ?>" placeholder="https://pay.example.com" required="required" autocomplete="off" />
				</div>
			<?php else : ?>
				<input type="hidden" name="payment_url" value="<?php echo esc_attr( $value ); ?>" />
			<?php endif; ?>
			<button type="submit" class="wcdc-btn <?php echo $primary ? 'wcdc-btn--primary' : ''; ?>"><?php echo self::icon( 'bolt' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><?php echo esc_html( $button ); ?></button>
		</form>
		<?php
	}

	/**
	 * Form that saves a pasted connection code (with a live check) or manual values.
	 *
	 * @param bool $with_manual Include the manual address and secret fields.
	 */
	private function code_form( $with_manual ) {
		$opt = WCDC_Settings::OPTION;
		$this->form_open( 'connection', false );
		?>
			<label class="wcdc-label" for="wcdc-code-input"><?php esc_html_e( 'Connection code', 'main-domain-checkout' ); ?></label>
			<textarea id="wcdc-code-input" class="wcdc-code-input" name="<?php echo esc_attr( $opt ); ?>[connection_code]" rows="3" autocomplete="off" spellcheck="false" placeholder="wcpdc1...."></textarea>
			<p class="wcdc-code-preview" aria-live="polite"></p>

			<?php if ( $with_manual ) : ?>
				<details class="wcdc-more">
					<summary><?php esc_html_e( 'Enter the address and secret by hand instead', 'main-domain-checkout' ); ?></summary>
					<div class="wcdc-field">
						<div class="wcdc-field__title"><label for="wcdc-payment-url"><?php esc_html_e( 'Payment site address', 'main-domain-checkout' ); ?></label></div>
						<div class="wcdc-field__control"><input type="url" id="wcdc-payment-url" name="<?php echo esc_attr( $opt ); ?>[payment_url]" value="<?php echo esc_attr( WCDC_Settings::get( 'payment_url' ) ); ?>" placeholder="https://pay.example.com/" /></div>
					</div>
					<div class="wcdc-field">
						<div>
							<div class="wcdc-field__title"><label for="wcdc-secret"><?php esc_html_e( 'Secret key', 'main-domain-checkout' ); ?></label></div>
							<p class="wcdc-field__desc"><?php esc_html_e( 'At least 32 letters and numbers, the same as on the payment site.', 'main-domain-checkout' ); ?></p>
						</div>
						<div class="wcdc-field__control">
							<input type="text" id="wcdc-secret" name="<?php echo esc_attr( $opt ); ?>[shared_secret]" value="<?php echo esc_attr( WCDC_Settings::get( 'shared_secret' ) ); ?>" autocomplete="off" spellcheck="false" />
							<?php if ( '' !== WCDC_Settings::get( 'previous_secret' ) && (int) WCDC_Settings::get( 'previous_until' ) > time() ) : ?>
								<label class="wcdc-switch">
									<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[revoke_previous]" value="1" />
									<span class="wcdc-switch__track"></span>
									<span class="wcdc-switch__text"><strong><?php esc_html_e( 'Stop accepting the previous secret now', 'main-domain-checkout' ); ?></strong><span><?php esc_html_e( 'It keeps working for a while after a change so payments in progress are not lost.', 'main-domain-checkout' ); ?></span></span>
								</label>
							<?php endif; ?>
						</div>
					</div>
				</details>
			<?php endif; ?>

			<div class="wcdc-actions">
				<button type="submit" class="wcdc-btn wcdc-btn--primary wcdc-code-submit"><?php esc_html_e( 'Save connection', 'main-domain-checkout' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * A payment site sent the admin here to connect. Ask for a confirming click before doing anything.
	 */
	private function render_incoming_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only; the form below carries a nonce.
		$target = isset( $_GET['wcdc_connect_to'] ) ? WCDC_Connect::clean_url( sanitize_text_field( wp_unslash( $_GET['wcdc_connect_to'] ) ) ) : '';
		$intent = isset( $_GET['wcdc_intent'] ) ? sanitize_text_field( wp_unslash( $_GET['wcdc_intent'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $target ) {
			return;
		}
		?>
		<section class="wcdc-card wcdc-card--accent">
			<h2><?php esc_html_e( 'Connect to this payment site?', 'main-domain-checkout' ); ?></h2>
			<p class="wcdc-card__desc"><?php esc_html_e( 'A payment site asked to connect to this store.', 'main-domain-checkout' ); ?></p>
			<dl class="wcdc-facts"><dt><?php esc_html_e( 'Payment site', 'main-domain-checkout' ); ?></dt><dd><?php echo esc_html( $target ); ?></dd></dl>
			<div class="wcdc-alert wcdc-alert--warn">
				<?php echo self::icon( 'alert' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?>
				<p><?php esc_html_e( 'Only continue if you just clicked "Connect automatically" on your own payment site. Customers\' payments will go there.', 'main-domain-checkout' ); ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcdc-row wcdc-row--start">
				<input type="hidden" name="action" value="wcdc_connect_start" />
				<?php wp_nonce_field( 'wcdc_connect_start' ); ?>
				<input type="hidden" name="payment_url" value="<?php echo esc_attr( $target ); ?>" />
				<input type="hidden" name="intent" value="<?php echo esc_attr( $intent ); ?>" />
				<button type="submit" class="wcdc-btn wcdc-btn--primary"><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><?php esc_html_e( 'Yes, connect', 'main-domain-checkout' ); ?></button>
				<a class="wcdc-btn wcdc-btn--ghost" href="<?php echo esc_url( self::tab_url( 'connection' ) ); ?>"><?php esc_html_e( 'Cancel', 'main-domain-checkout' ); ?></a>
			</form>
		</section>
		<?php
	}

	/**
	 * Connection tab.
	 */
	private function render_connection_tab() {
		$configured = WCDC_Settings::is_configured();
		$url        = WCDC_Settings::get( 'payment_url' );
		$result     = get_transient( 'wcdc_test_' . get_current_user_id() );

		// Outcome of the automatic connection.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only message key.
		$connect  = isset( $_GET['connect'] ) ? sanitize_key( wp_unslash( $_GET['connect'] ) ) : '';
		$messages = WCDC_Connect::messages();
		if ( isset( $messages[ $connect ] ) ) {
			$extra = array();
			if ( 'ok' === $connect && '' !== WCDC_Settings::get( 'payment_currency' ) ) {
				/* translators: %s: this store's currency code. */
				$extra[] = sprintf( __( 'Customers will pay in this store\'s currency (%s), whatever currency the payment site uses.', 'main-domain-checkout' ), get_woocommerce_currency() );
			}
			$this->alert( $messages[ $connect ][0], $messages[ $connect ][1], $extra );
		}

		if ( is_array( $result ) ) {
			delete_transient( 'wcdc_test_' . get_current_user_id() );
			$this->alert( $result['ok'] ? 'ok' : 'error', $result['message'], $result['warnings'] );
		}

		// Learn the payment site's currency once in a while, so a mismatch is reported before a customer hits it.
		if ( $configured && ( '' === WCDC_Settings::get( 'payment_currency' ) || null === WCDC_Settings::calc_check() ) && false === get_transient( 'wcdc_currency_probe' ) ) {
			set_transient( 'wcdc_currency_probe', 1, HOUR_IN_SECONDS );
			WCDC_Settings::run_connection_test();
		}

		$check = $configured ? WCDC_Settings::calc_check() : null;
		if ( $check ) {
			$yes = __( 'On', 'main-domain-checkout' );
			$no  = __( 'Off', 'main-domain-checkout' );
			$this->alert(
				empty( $check['notes'] ) ? 'ok' : 'warn',
				sprintf(
					/* translators: 1: store taxes On/Off, 2: payment site taxes On/Off, 3: store shipping On/Off, 4: payment site shipping On/Off. */
					__( 'Order calculation check. Taxes: this store %1$s, payment site %2$s. Shipping: this store %3$s, payment site %4$s. Totals on the payment site always equal this store\'s totals.', 'main-domain-checkout' ),
					$check['mine']['tax'] ? $yes : $no,
					$check['theirs']['tax'] ? $yes : $no,
					$check['mine']['shipping'] ? $yes : $no,
					$check['theirs']['shipping'] ? $yes : $no
				),
				$check['notes']
			);
		}

		$this->render_incoming_request();

		if ( $configured ) :
			?>
			<section class="wcdc-card wcdc-card--ok">
				<div class="wcdc-row">
					<div>
						<h2><?php esc_html_e( 'Connected to your payment site', 'main-domain-checkout' ); ?></h2>
						<p class="wcdc-card__desc"><?php esc_html_e( 'Customers who check out here are sent to this site to pay.', 'main-domain-checkout' ); ?></p>
					</div>
					<div class="wcdc-row wcdc-row--start">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="wcdc_test" />
							<?php wp_nonce_field( 'wcdc_test', 'wcdc_test_nonce' ); ?>
							<button type="submit" class="wcdc-btn wcdc-btn--primary"><?php echo self::icon( 'bolt' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><?php esc_html_e( 'Test connection', 'main-domain-checkout' ); ?></button>
						</form>
						<?php $this->auto_form( $url, __( 'Reconnect automatically', 'main-domain-checkout' ), false, false ); ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-confirm="<?php esc_attr_e( 'Disconnect from the payment site? Customers will not be able to pay until you connect again. Orders already placed are not affected.', 'main-domain-checkout' ); ?>">
							<input type="hidden" name="action" value="wcdc_disconnect" />
							<?php wp_nonce_field( 'wcdc_disconnect', 'wcdc_disconnect_nonce' ); ?>
							<button type="submit" class="wcdc-btn wcdc-btn--danger"><?php esc_html_e( 'Disconnect', 'main-domain-checkout' ); ?></button>
						</form>
					</div>
				</div>

				<div class="wcdc-copy">
					<label class="wcdc-label" for="wcdc-saved-url"><?php esc_html_e( 'Payment site address', 'main-domain-checkout' ); ?></label>
					<div class="wcdc-copy__row">
						<input type="text" id="wcdc-saved-url" readonly="readonly" value="<?php echo esc_attr( $url ); ?>" />
						<button type="button" class="wcdc-btn wcdc-edit-toggle"><span><?php esc_html_e( 'Edit', 'main-domain-checkout' ); ?></span></button>
						<button type="button" class="wcdc-btn wcdc-copy-btn"><span><?php esc_html_e( 'Copy', 'main-domain-checkout' ); ?></span></button>
					</div>
				</div>
				<form method="post" action="options.php" class="wcdc-edit">
					<?php settings_fields( WCDC_Settings::GROUP ); ?>
					<input type="hidden" name="<?php echo esc_attr( WCDC_Settings::OPTION ); ?>[_tab]" value="connection" />
					<input type="text" inputmode="url" name="<?php echo esc_attr( WCDC_Settings::OPTION ); ?>[payment_url]" value="<?php echo esc_attr( $url ); ?>" aria-label="<?php esc_attr_e( 'Payment site address', 'main-domain-checkout' ); ?>" required="required" />
					<button type="submit" class="wcdc-btn wcdc-btn--primary"><?php esc_html_e( 'Save address', 'main-domain-checkout' ); ?></button>
					<button type="button" class="wcdc-btn wcdc-btn--ghost wcdc-edit-cancel"><?php esc_html_e( 'Cancel', 'main-domain-checkout' ); ?></button>
				</form>

				<?php
				$this->copy_field( __( 'Secret key', 'main-domain-checkout' ), WCDC_Settings::get( 'shared_secret' ), 'wcdc-saved-secret', false, true );
				$this->copy_field( __( 'Connection code', 'main-domain-checkout' ), WCDC_Settings::saved_connection_code(), 'wcdc-saved-code', true, false, __( 'The same code the payment site shows. Handy if you need to connect another copy of this store.', 'main-domain-checkout' ) );
				?>
			</section>

			<details class="wcdc-card wcdc-acc wcdc-replace">
				<summary><?php esc_html_e( 'Replace the connection', 'main-domain-checkout' ); ?></summary>
				<div class="wcdc-acc__body">
					<div class="wcdc-options">
						<div>
							<h3><?php esc_html_e( 'Connect to another payment site automatically', 'main-domain-checkout' ); ?></h3>
							<p class="wcdc-hint"><?php esc_html_e( 'You approve once on that site and come straight back.', 'main-domain-checkout' ); ?></p>
							<?php $this->auto_form( '', __( 'Connect automatically', 'main-domain-checkout' ), false, true ); ?>
						</div>
						<div>
							<h3><?php esc_html_e( 'Or paste a new connection code', 'main-domain-checkout' ); ?></h3>
							<p class="wcdc-hint"><?php esc_html_e( 'The code is checked as you paste it, before anything is saved.', 'main-domain-checkout' ); ?></p>
							<?php $this->code_form( true ); ?>
						</div>
					</div>
				</div>
			</details>
		<?php else : ?>
			<div class="wcdc-options">
				<section class="wcdc-card wcdc-card--accent wcdc-option">
					<span class="wcdc-badge wcdc-badge--new"><?php esc_html_e( 'Recommended', 'main-domain-checkout' ); ?></span>
					<h2><?php esc_html_e( 'Connect automatically', 'main-domain-checkout' ); ?></h2>
					<p class="wcdc-card__desc"><?php esc_html_e( 'Enter your payment site address. You approve once on that site and come straight back, connected. No keys to copy.', 'main-domain-checkout' ); ?></p>
					<?php $this->auto_form( '', __( 'Connect automatically', 'main-domain-checkout' ), true, true ); ?>
					<p class="wcdc-hint"><?php esc_html_e( 'The payment site needs Sub Domain Checkout installed, and you must be logged in there as an admin.', 'main-domain-checkout' ); ?></p>
					<p class="wcdc-hint">
						<?php
						printf(
							/* translators: %s: this store's currency. */
							esc_html__( 'Customers pay in this store\'s currency (%s). The payment site follows it automatically; its payment gateway must support that currency.', 'main-domain-checkout' ),
							'<strong>' . esc_html( get_woocommerce_currency() ) . '</strong>'
						);
						?>
					</p>
				</section>

				<section class="wcdc-card wcdc-option">
					<h2><?php esc_html_e( 'Paste a connection code', 'main-domain-checkout' ); ?></h2>
					<p class="wcdc-card__desc"><?php esc_html_e( 'On the payment site open Sub Domain Checkout, add this store and copy its connection code.', 'main-domain-checkout' ); ?></p>
					<?php $this->code_form( true ); ?>
				</section>
			</div>
		<?php
		endif;
	}

	/**
	 * Checkout tab.
	 */
	private function render_checkout_tab() {
		$opt = WCDC_Settings::OPTION;
		$this->form_open( 'checkout' );
		?>
			<div class="wcdc-field">
				<div>
					<div class="wcdc-field__title"><?php esc_html_e( 'Payment method', 'main-domain-checkout' ); ?></div>
					<p class="wcdc-field__desc"><?php esc_html_e( 'What customers pick at checkout.', 'main-domain-checkout' ); ?></p>
				</div>
				<div class="wcdc-field__control">
					<?php $this->switch_field( 'use_custom_gateway', __( 'Offer a "pay on the secure page" method', 'main-domain-checkout' ), __( 'Recommended, and required for the block checkout. When off, every order placed on the classic checkout is sent to the payment site instead.', 'main-domain-checkout' ) ); ?>
					<div>
						<label class="wcdc-label" for="wcdc-gateway-name"><?php esc_html_e( 'Name', 'main-domain-checkout' ); ?></label>
						<input type="text" id="wcdc-gateway-name" name="<?php echo esc_attr( $opt ); ?>[gateway_name]" value="<?php echo esc_attr( WCDC_Settings::get( 'gateway_name' ) ); ?>" />
					</div>
					<div>
						<label class="wcdc-label" for="wcdc-gateway-description"><?php esc_html_e( 'Description', 'main-domain-checkout' ); ?></label>
						<textarea id="wcdc-gateway-description" rows="2" name="<?php echo esc_attr( $opt ); ?>[gateway_description]"><?php echo esc_textarea( WCDC_Settings::get( 'gateway_description' ) ); ?></textarea>
					</div>
				</div>
			</div>

			<div class="wcdc-field">
				<div>
					<div class="wcdc-field__title"><?php esc_html_e( 'Button', 'main-domain-checkout' ); ?></div>
					<p class="wcdc-field__desc"><?php esc_html_e( 'The final button on the checkout page.', 'main-domain-checkout' ); ?></p>
				</div>
				<div class="wcdc-field__control">
					<label class="wcdc-label" for="wcdc-button-text"><?php esc_html_e( 'Place order button text', 'main-domain-checkout' ); ?></label>
					<input type="text" id="wcdc-button-text" name="<?php echo esc_attr( $opt ); ?>[button_text]" value="<?php echo esc_attr( WCDC_Settings::get( 'button_text' ) ); ?>" placeholder="<?php esc_attr_e( 'Place order', 'main-domain-checkout' ); ?>" />
					<p class="wcdc-hint"><?php esc_html_e( 'Leave empty to keep the WooCommerce default.', 'main-domain-checkout' ); ?></p>
				</div>
			</div>

			<div class="wcdc-field">
				<div>
					<div class="wcdc-field__title"><?php esc_html_e( 'Options', 'main-domain-checkout' ); ?></div>
					<p class="wcdc-field__desc"><?php esc_html_e( 'Make the hand-off smooth.', 'main-domain-checkout' ); ?></p>
				</div>
				<div class="wcdc-field__control">
					<?php
					$this->switch_field( 'send_customer_data', __( 'Send billing and shipping details', 'main-domain-checkout' ), __( 'So the customer does not have to type them again on the payment site.', 'main-domain-checkout' ) );
					$this->switch_field( 'show_loader', __( 'Show a loading screen', 'main-domain-checkout' ), __( 'While the customer is being redirected (classic checkout).', 'main-domain-checkout' ) );
					?>
				</div>
			</div>

			<div class="wcdc-field">
				<div>
					<div class="wcdc-field__title"><?php esc_html_e( 'Abandoned payments', 'main-domain-checkout' ); ?></div>
					<p class="wcdc-field__desc"><?php esc_html_e( 'For customers who placed the order but did not pay.', 'main-domain-checkout' ); ?></p>
				</div>
				<div class="wcdc-field__control">
					<?php $this->switch_field( 'send_reminder', __( 'Email a payment reminder', 'main-domain-checkout' ), __( 'One email from this store, with a link that takes the customer straight back to payment.', 'main-domain-checkout' ) ); ?>
					<div>
						<label class="wcdc-label" for="wcdc-reminder-hours"><?php esc_html_e( 'Send after (hours)', 'main-domain-checkout' ); ?></label>
						<input type="number" min="1" max="48" id="wcdc-reminder-hours" name="<?php echo esc_attr( $opt ); ?>[reminder_hours]" value="<?php echo esc_attr( WCDC_Settings::get( 'reminder_hours' ) ); ?>" />
						<p class="wcdc-hint"><?php esc_html_e( 'Checked once an hour, so the email can go out up to an hour later.', 'main-domain-checkout' ); ?></p>
					</div>
				</div>
			</div>

			<div class="wcdc-actions">
				<button type="submit" class="wcdc-btn wcdc-btn--primary"><?php esc_html_e( 'Save changes', 'main-domain-checkout' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Branding tab.
	 */
	private function render_branding_tab() {
		$opt      = WCDC_Settings::OPTION;
		$logo_id  = absint( WCDC_Settings::get( 'logo_id' ) );
		$logo_url = $logo_id ? (string) wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$accent   = WCDC_Settings::get( 'accent_color' );
		$name     = WCDC_Settings::get( 'store_name' );
		$this->form_open( 'branding' );
		?>
			<h2><?php esc_html_e( 'Make the payment page yours', 'main-domain-checkout' ); ?></h2>
			<p class="wcdc-card__desc"><?php esc_html_e( 'Your customers see your name, icon and colour while they pay, so it feels like one seamless checkout.', 'main-domain-checkout' ); ?></p>

			<div class="wcdc-preview" aria-hidden="true">
				<div class="wcdc-preview__logo">
					<img id="wcdc-preview-logo" src="<?php echo esc_url( $logo_url ); ?>" alt="" style="display: <?php echo '' !== $logo_url ? 'block' : 'none'; ?>;" />
					<span id="wcdc-preview-name"><?php echo esc_html( '' !== $name ? $name : get_bloginfo( 'name' ) ); ?></span>
				</div>
				<span class="wcdc-preview__button" id="wcdc-preview-button" style="background: <?php echo esc_attr( '' !== $accent ? $accent : '#4f46e5' ); ?>;"><?php esc_html_e( 'Pay now', 'main-domain-checkout' ); ?></span>
			</div>

			<div class="wcdc-field">
				<div class="wcdc-field__title"><label for="wcdc-store-name"><?php esc_html_e( 'Store name', 'main-domain-checkout' ); ?></label>
					<p class="wcdc-field__desc"><?php esc_html_e( 'Shown in the browser tab.', 'main-domain-checkout' ); ?></p></div>
				<div class="wcdc-field__control">
					<input type="text" id="wcdc-store-name" name="<?php echo esc_attr( $opt ); ?>[store_name]" value="<?php echo esc_attr( $name ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
					<p class="wcdc-hint"><?php esc_html_e( 'Leave empty to use the site title.', 'main-domain-checkout' ); ?></p>
					<?php $this->switch_field( 'show_name', __( 'Show the store name', 'main-domain-checkout' ), __( 'In the header, footer and browser tab.', 'main-domain-checkout' ) ); ?>
				</div>
			</div>

			<div class="wcdc-field">
				<div class="wcdc-field__title"><?php esc_html_e( 'Logo', 'main-domain-checkout' ); ?>
					<p class="wcdc-field__desc"><?php esc_html_e( 'Shown on the payment page if the site owner turns the header on.', 'main-domain-checkout' ); ?></p></div>
				<div class="wcdc-field__control">
					<input type="hidden" id="wcdc-logo_id" name="<?php echo esc_attr( $opt ); ?>[logo_id]" value="<?php echo esc_attr( $logo_id ? (string) $logo_id : '' ); ?>" />
					<div class="wcdc-row wcdc-row--start">
						<button type="button" class="wcdc-btn" id="wcdc-logo-select" data-title="<?php esc_attr_e( 'Choose a logo', 'main-domain-checkout' ); ?>"><?php echo self::icon( 'image' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?><?php esc_html_e( 'Choose logo', 'main-domain-checkout' ); ?></button>
						<button type="button" class="wcdc-btn wcdc-btn--ghost" id="wcdc-logo-remove"><?php esc_html_e( 'Remove', 'main-domain-checkout' ); ?></button>
					</div>
					<p class="wcdc-hint"><?php esc_html_e( 'Leave empty to use your theme logo, then the site icon.', 'main-domain-checkout' ); ?></p>
					<?php
					$this->switch_field( 'show_logo', __( 'Show the logo', 'main-domain-checkout' ), __( 'On the payment page and the redirect screen.', 'main-domain-checkout' ) );
					$this->switch_field( 'show_icon', __( 'Show the site icon', 'main-domain-checkout' ), __( 'The small icon in the browser tab.', 'main-domain-checkout' ) );
					?>
				</div>
			</div>

			<div class="wcdc-field">
				<div class="wcdc-field__title"><label for="wcdc-accent"><?php esc_html_e( 'Accent colour', 'main-domain-checkout' ); ?></label>
					<p class="wcdc-field__desc"><?php esc_html_e( 'The pay button on the payment page.', 'main-domain-checkout' ); ?></p></div>
				<div class="wcdc-field__control">
					<input type="text" id="wcdc-accent" class="wcdc-color-field" name="<?php echo esc_attr( $opt ); ?>[accent_color]" value="<?php echo esc_attr( $accent ); ?>" />
					<?php $this->switch_field( 'show_accent', __( 'Use this colour on the pay button', 'main-domain-checkout' ), __( 'Off keeps the payment site\'s default button.', 'main-domain-checkout' ) ); ?>
				</div>
			</div>

			<div class="wcdc-field">
				<div class="wcdc-field__title"><label for="wcdc-support"><?php esc_html_e( 'Support email', 'main-domain-checkout' ); ?></label>
					<p class="wcdc-field__desc"><?php esc_html_e( 'Optional.', 'main-domain-checkout' ); ?></p></div>
				<div class="wcdc-field__control">
					<input type="email" id="wcdc-support" name="<?php echo esc_attr( $opt ); ?>[support_email]" value="<?php echo esc_attr( WCDC_Settings::get( 'support_email' ) ); ?>" />
					<?php $this->switch_field( 'show_email', __( 'Show the support email', 'main-domain-checkout' ), __( 'At the bottom of the payment page.', 'main-domain-checkout' ) ); ?>
				</div>
			</div>

			<div class="wcdc-actions">
				<button type="submit" class="wcdc-btn wcdc-btn--primary"><?php esc_html_e( 'Save changes', 'main-domain-checkout' ); ?></button>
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
			WCDC_Health::reset();
		}

		$checks  = WCDC_Health::run();
		$problem = 0;
		foreach ( $checks as $check ) {
			if ( 'ok' !== $check['status'] ) {
				++$problem;
			}
		}
		?>
		<section class="wcdc-card">
			<div class="wcdc-row">
				<div>
					<h2><?php esc_html_e( 'Health check', 'main-domain-checkout' ); ?></h2>
					<p class="wcdc-card__desc">
						<?php
						echo esc_html(
							0 === $problem
								? __( 'Everything looks good.', 'main-domain-checkout' )
								/* translators: %d: number of things to look at. */
								: sprintf( _n( '%d thing needs your attention.', '%d things need your attention.', $problem, 'main-domain-checkout' ), $problem )
						);
						?>
					</p>
				</div>
				<a class="wcdc-btn" href="<?php echo esc_url( add_query_arg( 'recheck', 1, self::tab_url( 'health' ) ) ); ?>"><?php esc_html_e( 'Check again', 'main-domain-checkout' ); ?></a>
			</div>
			<ul class="wcdc-list">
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

		<?php $log = array_reverse( WCDC_Plugin::recent_log() ); ?>
		<section class="wcdc-card">
			<h2><?php esc_html_e( 'Recent events', 'main-domain-checkout' ); ?></h2>
			<p class="wcdc-card__desc"><?php esc_html_e( 'The latest warnings and errors from this plugin. Copy this if you need help.', 'main-domain-checkout' ); ?></p>
			<?php if ( empty( $log ) ) : ?>
				<p><?php esc_html_e( 'Nothing to report.', 'main-domain-checkout' ); ?></p>
			<?php else : ?>
				<?php
				$lines = array();
				foreach ( $log as $entry ) {
					$lines[] = wp_date( 'Y-m-d H:i:s', (int) $entry['time'] ) . ' [' . $entry['level'] . '] ' . $entry['message'];
				}
				?>
				<div class="wcdc-copy">
					<div class="wcdc-copy__row">
						<textarea readonly="readonly" rows="8" style="width:100%;font-family:monospace;font-size:12px;"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
						<button type="button" class="wcdc-btn wcdc-copy-btn"><span><?php esc_html_e( 'Copy', 'main-domain-checkout' ); ?></span></button>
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
		<section class="wcdc-card">
			<h2><?php esc_html_e( 'Set up in 4 steps', 'main-domain-checkout' ); ?></h2>
			<p class="wcdc-card__desc"><?php esc_html_e( 'Fastest: open the Connection tab, enter your payment site address and click Connect automatically. The steps below are the manual way.', 'main-domain-checkout' ); ?></p>
			<ol class="wcdc-steps">
				<li>
					<strong><?php esc_html_e( 'Create this store on the payment site', 'main-domain-checkout' ); ?></strong>
					<p><?php esc_html_e( 'On the payment site open Sub Domain Checkout, then Stores. Enter this store\'s address and click Create store.', 'main-domain-checkout' ); ?></p>
				</li>
				<li>
					<strong><?php esc_html_e( 'Copy the connection code', 'main-domain-checkout' ); ?></strong>
					<p><?php esc_html_e( 'Click the Copy button next to it.', 'main-domain-checkout' ); ?></p>
				</li>
				<li>
					<strong><?php esc_html_e( 'Paste it here', 'main-domain-checkout' ); ?></strong>
					<p>
						<?php
						printf(
							/* translators: %s: link to the Connection tab. */
							esc_html__( 'Open the %s tab, paste the code and click Save connection.', 'main-domain-checkout' ),
							'<a href="' . esc_url( self::tab_url( 'connection' ) ) . '">' . esc_html__( 'Connection', 'main-domain-checkout' ) . '</a>'
						);
						?>
					</p>
				</li>
				<li>
					<strong><?php esc_html_e( 'Test it', 'main-domain-checkout' ); ?></strong>
					<p><?php esc_html_e( 'Click Test connection. A green "Connected" message means customers can now pay.', 'main-domain-checkout' ); ?></p>
				</li>
			</ol>
		</section>

		<section class="wcdc-card">
			<h2><?php esc_html_e( 'Then, optionally', 'main-domain-checkout' ); ?></h2>
			<ul class="wcdc-list">
				<li><?php esc_html_e( 'Checkout tab: turn on the payment method so customers can choose it, and set the button text.', 'main-domain-checkout' ); ?></li>
				<li><?php esc_html_e( 'Branding tab: add your name, logo and colour for the payment page.', 'main-domain-checkout' ); ?></li>
				<li><?php esc_html_e( 'Customers pay in this store\'s currency. The payment site follows it automatically for each order; its payment gateway must support that currency.', 'main-domain-checkout' ); ?></li>
				<li><?php esc_html_e( 'Payments are confirmed automatically, even if the customer closes the browser. Refunds made on the payment site appear here too.', 'main-domain-checkout' ); ?></li>
			</ul>
		</section>
		<?php
	}

	/**
	 * Admin action: forget the payment site (address, secret and its currency).
	 */
	public function handle_disconnect() {
		if ( ! current_user_can( WCDC_Settings::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'main-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcdc_disconnect', 'wcdc_disconnect_nonce' );

		$settings                     = WCDC_Settings::get_all();
		$settings['payment_url']      = '';
		$settings['shared_secret']    = '';
		$settings['previous_secret']  = '';
		$settings['previous_until']   = '';
		$settings['payment_currency'] = '';
		delete_option( WCDC_Settings::INFO_OPTION );
		update_option( WCDC_Settings::OPTION, $settings );

		wp_safe_redirect( add_query_arg( 'connect', 'disconnected', self::tab_url( 'connection' ) ) );
		exit;
	}

	/**
	 * Admin action: run the connection test and come back.
	 */
	public function handle_test() {
		if ( ! current_user_can( WCDC_Settings::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'main-domain-checkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wcdc_test', 'wcdc_test_nonce' );

		set_transient( 'wcdc_test_' . get_current_user_id(), WCDC_Settings::run_connection_test(), 120 );

		wp_safe_redirect( self::tab_url( 'connection' ) );
		exit;
	}
}
