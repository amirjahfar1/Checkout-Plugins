<?php
/**
 * Signed tokens used to talk to the payment domain.
 *
 * @package MainDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and verifies HMAC-SHA256 signed tokens: base64url(json).base64url(signature).
 *
 * The payment domain must use the same shared secret and algorithm.
 */
final class WCDC_Signer {

	/**
	 * Maximum token age in seconds.
	 */
	const MAX_AGE = 7200;

	/**
	 * Allowed clock difference between the two servers, in seconds.
	 */
	const CLOCK_SKEW = 300;

	/**
	 * Maximum token length in characters (large carts need room).
	 */
	const MAX_LENGTH = 262144;

	/**
	 * Build a signed token. Adds "iat" (issued at) and "jti" (unique ID).
	 *
	 * @param array  $data   Payload.
	 * @param string $secret Shared secret.
	 * @return string
	 */
	public static function encode( array $data, $secret ) {
		$data['iat'] = time();
		$data['jti'] = wp_generate_password( 24, false );

		$body      = self::base64url_encode( wp_json_encode( $data ) );
		$signature = self::base64url_encode( hash_hmac( 'sha256', $body, $secret, true ) );

		return $body . '.' . $signature;
	}

	/**
	 * Verify a token and return its payload.
	 *
	 * @param string          $token   Token.
	 * @param string|string[] $secrets One secret, or several (current and previous) to try in turn.
	 * @return array|WP_Error
	 */
	public static function decode( $token, $secrets ) {
		if ( ! is_string( $token ) || strlen( $token ) > self::MAX_LENGTH || ! preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token ) ) {
			return new WP_Error( 'wcdc_malformed', 'Malformed token.' );
		}

		list( $body, $signature ) = explode( '.', $token, 2 );

		$verified = false;
		foreach ( (array) $secrets as $secret ) {
			if ( ! is_string( $secret ) || '' === $secret ) {
				continue;
			}
			$expected = self::base64url_encode( hash_hmac( 'sha256', $body, $secret, true ) );
			if ( hash_equals( $expected, $signature ) ) {
				$verified = true;
				break;
			}
		}
		if ( ! $verified ) {
			return new WP_Error( 'wcdc_bad_signature', 'Signature mismatch.' );
		}

		$json = self::base64url_decode( $body );
		$data = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['iat'] ) ) {
			return new WP_Error( 'wcdc_bad_payload', 'Invalid payload.' );
		}

		$age = time() - (int) $data['iat'];
		if ( $age > self::MAX_AGE || $age < -self::CLOCK_SKEW ) {
			return new WP_Error( 'wcdc_expired', 'Token expired.' );
		}

		return $data;
	}

	/**
	 * Mark a verified token as used. Returns false if it was used before.
	 *
	 * @param array $data Verified payload.
	 * @return bool
	 */
	public static function claim( array $data ) {
		if ( empty( $data['jti'] ) || ! is_string( $data['jti'] ) ) {
			return false;
		}

		$key = 'wcdc_jti_' . md5( $data['jti'] );
		if ( false !== get_transient( $key ) ) {
			return false;
		}

		set_transient( $key, 1, self::MAX_AGE + self::CLOCK_SKEW );
		return true;
	}

	/**
	 * URL-safe base64 encode, also used for connection codes.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function base64url_encode( $value ) {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * URL-safe base64 decode.
	 *
	 * @param string $value Encoded value.
	 * @return string|false
	 */
	public static function base64url_decode( $value ) {
		$padding = ( 4 - strlen( $value ) % 4 ) % 4;
		return base64_decode( strtr( $value, '-_', '+/' ) . str_repeat( '=', $padding ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}
}
