<?php
namespace JET_AI_Search\Modules\WooCommerce;

use JET_AI_Search\Post_Parser;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/** Builds one plain-text catalog details fragment for an indexed parent product. */
class Product_Fragment {

	/** A byte limit keeps the catalog text below the embedding model's per-input token limit. */
	private const MAX_FRAGMENT_BYTES = 8000;

	/**
	 * Append catalog details to the ordinary parser rows with the existing row metadata.
	 *
	 * @param array       $fragments Ordinary rows, including any earlier filter additions.
	 * @param \WP_Post    $post Post being indexed.
	 * @param Post_Parser $parser Active parser for content cleanup.
	 * @return array Fragment rows, including one details row if a parent product is available.
	 */
	public function append( $fragments, $post, $parser ) {
		if ( 'product' !== $post->post_type || ! did_action( 'woocommerce_init' ) ) {
			return $fragments;
		}

		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return $fragments;
		}

		$stock_labels = wc_get_product_stock_status_options();
		$fields = [
			[ __( 'Product name', 'jet-ai-search' ), $this->plain_text( $product->get_name() ) ],
			[ __( 'Price', 'jet-ai-search' ), $this->price( $product ) ],
			[ __( 'Stock status', 'jet-ai-search' ), $this->plain_text( $stock_labels[ $product->get_stock_status() ] ?? '' ) ],
			[ __( 'SKU', 'jet-ai-search' ), $this->plain_text( $product->get_sku() ) ],
			[ __( 'Short description', 'jet-ai-search' ), $this->plain_text( $parser->prepare_fragment( $product->get_short_description() ) ) ],
			[ __( 'Categories', 'jet-ai-search' ), $this->term_names( $post->ID, 'product_cat' ) ],
			[ __( 'Tags', 'jet-ai-search' ), $this->term_names( $post->ID, 'product_tag' ) ],
			[ __( 'Brand', 'jet-ai-search' ), $this->term_names( $post->ID, 'product_brand' ) ],
		];

		$attributes = $this->attributes( $product );
		if ( $attributes ) {
			$attributes[0][0] = __( 'Attributes', 'jet-ai-search' ) . ': ' . $attributes[0][0];
			$fields = array_merge( $fields, $attributes );
		}

		$fragment = $this->format_details( $fields );
		if ( '' !== $fragment ) {
			$fragments[] = [
				'post_id'    => $post->ID,
				'post_url'   => $post->guid,
				'post_title' => $post->post_title,
				'source'     => $post->post_type,
				'fragment'   => $fragment,
			];
		}
		return $fragments;
	}

	/**
	 * Fit the labeled values into one UTF-8 fragment while preserving their order.
	 *
	 * @param array<array{string, string}> $fields Ordered label and value pairs.
	 * @return string Plain-text catalog details.
	 */
	private function format_details( $fields ) {
		$lines = [];
		$values = [];
		// Each prefix reserves a newline. The last line needs no trailing newline.
		$remaining = self::MAX_FRAGMENT_BYTES + 1;
		foreach ( $fields as [ $label, $value ] ) {
			if ( '' === $value ) {
				continue;
			}
			$prefix = $label . ': ';
			$overhead = strlen( $prefix ) + 1;
			// Leave room for at least one UTF-8 character per included value.
			if ( $remaining - $overhead < 4 * ( count( $values ) + 1 ) ) {
				break;
			}
			$lines[] = $prefix;
			$values[] = $value;
			$remaining -= $overhead;
		}

		// Keep short values intact and let longer values share the remaining bytes.
		uasort( $values, static function ( $left, $right ) {
			return strlen( $left ) <=> strlen( $right );
		} );
		$pending = count( $values );
		foreach ( $values as $index => $value ) {
			$share = intdiv( $remaining, $pending );
			if ( strlen( $value ) > $share ) {
				$value = rtrim( mb_strcut( $value, 0, $share, 'UTF-8' ) );
			}
			$lines[ $index ] .= $value;
			$remaining -= strlen( $value );
			--$pending;
		}

		return implode( "\n", $lines );
	}

	/**
	 * Format the selling price or variable price range in the store currency.
	 *
	 * @param \WC_Product $product Parent product being indexed.
	 * @return string Plain-text price, or an empty string when no price is available.
	 */
	private function price( $product ) {
		$price = $product->get_price();
		$max   = '';
		if ( $product instanceof \WC_Product_Variable ) {
			$prices = $product->get_variation_prices()['price'];
			$price  = $prices ? reset( $prices ) : '';
			$max    = $prices ? end( $prices ) : '';
		}
		if ( '' === $price ) {
			return '';
		}

		$decimals  = wc_get_price_decimals();
		$formatted = wc_format_decimal( $price, $decimals );
		if ( '' !== $max ) {
			$upper = wc_format_decimal( $max, $decimals );
			if ( $upper !== $formatted ) {
				$formatted .= ' – ' . $upper;
			}
		}
		return $formatted . ' ' . $this->plain_text( get_woocommerce_currency() );
	}

	/**
	 * Read assigned terms from WordPress, reusing the product's term cache.
	 *
	 * @param int    $product_id Parent product ID.
	 * @param string $taxonomy Product taxonomy.
	 * @return string Comma-separated names or an empty string when the taxonomy or terms are absent.
	 */
	private function term_names( $product_id, $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return '';
		}
		$terms = get_the_terms( $product_id, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return '';
		}
		return $this->names( wp_list_pluck( $terms, 'name' ) );
	}

	/**
	 * Read the product's global and local attributes as readable label and value pairs.
	 *
	 * @param \WC_Product $product Parent product being indexed.
	 * @return array<array{string, string}> Attribute labels and values in product order.
	 */
	private function attributes( $product ) {
		$attributes = [];
		foreach ( $product->get_attributes() as $attribute ) {
			$name   = $attribute->get_name();
			$label  = $this->plain_text( wc_attribute_label( $name, $product ) );
			$values = $attribute->is_taxonomy()
				? $this->term_names( $product->get_id(), $name )
				: $this->names( $attribute->get_options() );

			if ( '' !== $label && '' !== $values ) {
				$attributes[] = [ $label, $values ];
			}
		}
		return $attributes;
	}

	/**
	 * Join nonempty plain-text terms or attribute values.
	 *
	 * @param string[] $values Display names or local attribute values.
	 * @return string Comma-separated plain-text names.
	 */
	private function names( $values ) {
		$values = array_map( [ $this, 'plain_text' ], $values );
		return implode( ', ', array_diff( $values, [ '' ] ) );
	}

	/**
	 * Decode entities, strip markup, and condense spacing for one field line.
	 *
	 * @param string $value Catalog field.
	 * @return string Plain-text field value.
	 */
	private function plain_text( $value ) {
		$value = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return wp_strip_all_tags( $value, true );
	}
}
