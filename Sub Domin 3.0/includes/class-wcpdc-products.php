<?php
/**
 * Chooses which product of this site each store item is added to the cart as.
 *
 * @package SubDomainCheckout
 */

defined( 'ABSPATH' ) || exit;

/**
 * The store's items are shown with the store's own names and prices, but each one still needs a real product of this
 * site to sit in the cart. The choice is "random" yet stable: it depends only on the store order and the line, so a retry
 * of the same payment builds the same cart and WooCommerce reuses the same order instead of creating duplicates.
 */
final class WCPDC_Products {

	const POOL_LIMIT = 200;

	/**
	 * Pick a product (and a variation if it is variable) for one store item.
	 *
	 * Uses the products assigned to the store, if any. Otherwise any product of this site.
	 *
	 * @param array  $store Registered store.
	 * @param string $seed  Stable value for this order and line.
	 * @return array|null product_id, variation_id, attributes. Null if nothing can be used at all.
	 */
	public static function pick( array $store, $seed ) {
		$pool = array_values( array_unique( array_filter( array_map( 'absint', (array) $store['products'] ) ) ) );
		if ( empty( $pool ) ) {
			$pool = self::catalogue_ids();
		}

		$count = count( $pool );
		if ( $count > 0 ) {
			$start = self::index_for( $seed, $count );
			// Start at the seeded position and take the first product that can really be bought.
			for ( $i = 0; $i < $count; $i++ ) {
				$choice = self::resolve( $pool[ ( $start + $i ) % $count ], $seed );
				if ( $choice ) {
					return $choice;
				}
			}
		}

		// Nothing usable: the hidden built-in product always works.
		$default = WCPDC_Settings::placeholder_product_id();
		return $default ? self::simple( $default ) : null;
	}

	/**
	 * IDs of this site's published simple and variable products (not the built-in one).
	 *
	 * @return int[]
	 */
	private static function catalogue_ids() {
		static $ids = null;
		if ( null !== $ids ) {
			return $ids;
		}

		$ids = array_map(
			'absint',
			wc_get_products(
				array(
					'status'  => 'publish',
					'type'    => array( 'simple', 'variable' ),
					'limit'   => self::POOL_LIMIT,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'ids',
					'exclude' => array_filter( array( absint( get_option( WCPDC_Settings::PLACEHOLDER_OPTION ) ) ) ),
				)
			)
		);

		return $ids;
	}

	/**
	 * Stable number in [0, $count) for a seed.
	 *
	 * @param string $seed  Seed.
	 * @param int    $count Size of the range.
	 * @return int
	 */
	private static function index_for( $seed, $count ) {
		return (int) ( abs( crc32( (string) $seed ) ) % max( 1, (int) $count ) );
	}

	/**
	 * A simple-product choice.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private static function simple( $product_id ) {
		return array(
			'product_id'   => (int) $product_id,
			'variation_id' => 0,
			'attributes'   => array(),
		);
	}

	/**
	 * Turn a product ID into something addable to the cart, or null if it cannot be bought.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $seed       Seed, also used to choose a variation.
	 * @return array|null
	 */
	private static function resolve( $product_id, $seed ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() || $product->is_sold_individually() || ! $product->is_purchasable() || ! $product->is_in_stock() || $product->is_downloadable() ) {
			return null;
		}

		if ( $product->is_type( 'simple' ) ) {
			return self::simple( $product_id );
		}

		if ( ! $product->is_type( 'variable' ) ) {
			return null;
		}

		$variations = array();
		foreach ( (array) $product->get_available_variations() as $variation ) {
			if ( ! empty( $variation['variation_id'] ) && ! empty( $variation['is_purchasable'] ) && ! empty( $variation['is_in_stock'] ) && empty( $variation['is_downloadable'] ) ) {
				$variations[] = $variation;
			}
		}
		if ( empty( $variations ) ) {
			return null;
		}

		$chosen = $variations[ self::index_for( $seed . '|variation', count( $variations ) ) ];

		return array(
			'product_id'   => (int) $product_id,
			'variation_id' => (int) $chosen['variation_id'],
			'attributes'   => self::variation_attributes( $product, $chosen ),
		);
	}

	/**
	 * Attribute values for a variation. A variation set to "any" gets the first option of that attribute.
	 *
	 * @param WC_Product $product   Variable product.
	 * @param array      $variation Variation data from get_available_variations().
	 * @return array attribute_name => value.
	 */
	private static function variation_attributes( $product, array $variation ) {
		$options = $product->get_variation_attributes();
		$result  = array();

		foreach ( isset( $variation['attributes'] ) ? (array) $variation['attributes'] : array() as $key => $value ) {
			if ( '' === $value ) {
				$name = substr( (string) $key, strlen( 'attribute_' ) );
				foreach ( $options as $attribute_name => $values ) {
					if ( sanitize_title( (string) $attribute_name ) === $name && ! empty( $values ) ) {
						$value = reset( $values );
						break;
					}
				}
			}
			$result[ $key ] = $value;
		}

		return $result;
	}
}
