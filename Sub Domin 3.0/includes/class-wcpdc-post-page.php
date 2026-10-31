<?php
/**
 * Auto-submitting POST page.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends the browser to another site with a POST body, so customer data never appears in a URL.
 */
final class WCPDC_Post_Page {

	/**
	 * Output a page that immediately POSTs the fields to the target, then stop.
	 *
	 * @param string $action_url Where to post.
	 * @param array  $fields     Hidden fields, name => value.
	 * @param string $message    Text shown while the browser moves on.
	 * @param string $fallback_url   Where a visible button leads if the browser has not moved on after a few seconds.
	 * @param string $fallback_label Text of that button.
	 */
	public static function render( $action_url, array $fields, $message, $fallback_url = '', $fallback_label = '' ) {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex, nofollow" />
	<title><?php echo esc_html( $message ); ?></title>
	<style>
		body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1f2937;background:#fff}
		.box{text-align:center;padding:24px}
		.spin{width:56px;height:56px;margin:0 auto 20px;border:6px solid #e5e7eb;border-top-color:#e57200;border-radius:50%;animation:s 1s linear infinite}
		.back{display:none;margin-top:18px}
		.back a{display:inline-block;padding:12px 22px;color:#fff;background:#111827;border-radius:8px;text-decoration:none;font-weight:600}
		@keyframes s{to{transform:rotate(360deg)}}
		@media (prefers-reduced-motion:reduce){.spin{animation-duration:3s}}
	</style>
</head>
<body>
	<div class="box" role="status" aria-live="polite">
		<div class="spin"></div>
		<p><?php echo esc_html( $message ); ?></p>
		<form id="wcpdc-post" method="post" action="<?php echo esc_url( $action_url ); ?>">
			<?php foreach ( $fields as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" />
			<?php endforeach; ?>
			<noscript><button type="submit"><?php esc_html_e( 'Continue', 'sub-domain-checkout' ); ?></button></noscript>
		</form>
	</div>
	<?php if ( '' !== $fallback_url ) : ?>
		<div class="box back" id="wcpdc-back" style="position:fixed;left:0;right:0;bottom:24px"><a href="<?php echo esc_url( $fallback_url ); ?>"><?php echo esc_html( $fallback_label ); ?></a></div>
		<script>window.setTimeout(function(){var b=document.getElementById('wcpdc-back');if(b){b.style.display='block';}},8000);</script>
	<?php endif; ?>
	<script>document.getElementById('wcpdc-post').submit();</script>
</body>
</html>
		<?php
		exit;
	}
}
