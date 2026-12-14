<?php
/**
 * Blank checkout page: just the checkout form, no theme header or footer. Optionally shows the store's logo.
 *
 * Override with the `wcpdc_branded_template` filter.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

$wcpdc_brand = WCPDC_Brand::current();
if ( ! $wcpdc_brand ) {
	return;
}
$wcpdc_name = empty( $wcpdc_brand['hide_name'] ) ? $wcpdc_brand['name'] : '';
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex, nofollow" />
	<title><?php echo esc_html( wp_get_document_title() ); ?></title>
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'wcpdc-branded' ); ?>>
<?php wp_body_open(); ?>
<header class="wcpdc-header">
	<div class="wcpdc-header__inner">
		<?php if ( 'brand' === WCPDC_Settings::get( 'page_header' ) && ( '' !== $wcpdc_name || '' !== $wcpdc_brand['logo_url'] ) ) : ?>
			<a class="wcpdc-header__brand" href="<?php echo esc_url( $wcpdc_brand['store_url'] ); ?>">
				<?php if ( '' !== $wcpdc_brand['logo_url'] ) : ?>
					<img src="<?php echo esc_url( $wcpdc_brand['logo_url'] ); ?>" alt="<?php echo esc_attr( $wcpdc_name ); ?>" />
				<?php else : ?>
					<span class="wcpdc-header__name"><?php echo esc_html( $wcpdc_name ); ?></span>
				<?php endif; ?>
			</a>
		<?php else : ?>
			<a class="wcpdc-header__back" href="<?php echo esc_url( $wcpdc_brand['store_url'] ); ?>">&larr; <?php esc_html_e( 'Continue shopping', 'sub-domain-checkout' ); ?></a>
		<?php endif; ?>
		<span class="wcpdc-secure">
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"></rect><path d="M8 11V8a4 4 0 0 1 8 0v3"></path></svg>
			<?php esc_html_e( 'Secure payment', 'sub-domain-checkout' ); ?>
		</span>
	</div>
</header>

<main class="wcpdc-main">
	<div class="wcpdc-container">
		<?php
		$wcpdc_handoff = WCPDC_Handoff::get();
		if ( $wcpdc_handoff ) {
			printf(
				'<p class="wcpdc-store-links"><a href="%1$s">&larr; %2$s</a>%3$s</p>',
				esc_url( $wcpdc_handoff['cart_url'] ),
				esc_html__( 'Back to cart', 'sub-domain-checkout' ),
				'brand' === WCPDC_Settings::get( 'page_header' ) ? ' <a href="' . esc_url( $wcpdc_handoff['store_url'] ) . '">' . esc_html__( 'Continue shopping', 'sub-domain-checkout' ) . '</a>' : ''
			);
		}
		// The block checkout does not print notices left in the session (e.g. a failed payment), so show them here.
		if ( function_exists( 'wc_print_notices' ) && has_block( 'woocommerce/checkout' ) ) {
			wc_print_notices();
		}
		
		while ( have_posts() ) {
			the_post();
			the_content();
		}
		?>
	</div>
</main>
<footer class="wcpdc-footer">
	<?php /* translators: %s: store name. */ ?>
	<p><?php echo esc_html( '' !== $wcpdc_name ? sprintf( __( 'You are paying %s for your order. This is their secure payment page.', 'sub-domain-checkout' ), $wcpdc_name ) : __( 'This is a secure payment page for your order.', 'sub-domain-checkout' ) ); ?></p>
	<p>
		<?php if ( ! empty( $wcpdc_brand['support_email'] ) ) : ?>
			<?php esc_html_e( 'Need help?', 'sub-domain-checkout' ); ?>
			<a href="<?php echo esc_url( 'mailto:' . $wcpdc_brand['support_email'] ); ?>"><?php echo esc_html( $wcpdc_brand['support_email'] ); ?></a>
			&middot;
		<?php endif; ?>
		<?php /* translators: %s: store name. */ ?>
		<a href="<?php echo esc_url( $wcpdc_brand['store_url'] ); ?>"><?php echo esc_html( '' !== $wcpdc_name ? sprintf( __( 'Back to %s', 'sub-domain-checkout' ), $wcpdc_name ) : __( 'Back to the store', 'sub-domain-checkout' ) ); ?></a>
	</p>
</footer>
<?php wp_footer(); ?>
</body>
</html>
