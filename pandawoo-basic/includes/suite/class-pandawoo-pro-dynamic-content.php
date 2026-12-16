<?php

defined( 'ABSPATH' ) || exit;

/** Safe dynamic values shared by shop layouts, emails, and document templates. */
final class PandaWoo_Pro_Dynamic_Content {
	private static $rendering = false;

	public static function boot() {
		add_shortcode( 'pandawoo_dynamic', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'pandawoo_field', array( __CLASS__, 'shortcode' ) );
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'source' => '', 'field' => '', 'object_id' => 0, 'fallback' => '' ), (array) $atts, 'pandawoo_dynamic' );
		$source = sanitize_text_field( $atts['source'] ?: $atts['field'] );
		$context = array();
		if ( absint( $atts['object_id'] ) ) $context['object_id'] = absint( $atts['object_id'] );
		$value = self::value( $source, $context );
		return '' === trim( wp_strip_all_tags( (string) $value ) ) ? esc_html( $atts['fallback'] ) : wp_kses_post( $value );
	}

	/** Resolve {{ field }} tokens and registered WordPress shortcodes. */
	public static function render( $content, $context = array(), $run_shortcodes = true ) {
		if ( self::$rendering ) return (string) $content;
		self::$rendering = true;
		$content = preg_replace_callback( '/\{\{\s*([a-z0-9_.:-]+)\s*\}\}/i', static function ( $matches ) use ( $context ) {
			return (string) self::value( $matches[1], $context );
		}, (string) $content );
		if ( $run_shortcodes ) $content = do_shortcode( $content );
		self::$rendering = false;
		return wp_kses_post( $content );
	}

	public static function value( $source, $context = array() ) {
		$source = strtolower( trim( (string) $source ) );
		if ( 0 === strpos( $source, 'acf:' ) ) return self::acf_value( substr( $source, 4 ), $context );
		if ( 0 === strpos( $source, 'product.provider.' ) && function_exists( 'pandawoo_suite_load_module' ) && pandawoo_suite_load_module( 'contributors' ) ) {
			return PandaWoo_Pro_Contributors::dynamic_value( '', $source, $context );
		}
		$product = self::product( $context );
		$order = self::order( $context );
		$user = self::user( $context, $order );
		$values = array(
			'shop.name'        => get_bloginfo( 'name' ),
			'shop.url'         => home_url( '/' ),
			'shop.email'       => get_option( 'admin_email' ),
			'customer.name'    => $order ? trim( $order->get_formatted_billing_full_name() ) : ( $user ? $user->display_name : '' ),
			'customer.email'   => $order ? $order->get_billing_email() : ( $user ? $user->user_email : '' ),
			'product.name'     => $product ? $product->get_name() : '',
			'product.sku'      => $product ? $product->get_sku() : '',
			'product.price'    => $product ? $product->get_price_html() : '',
			'product.woocommerce_price' => $product ? self::product_woocommerce_price( $product ) : '',
			'product.name_price.minimum' => $product ? self::product_name_price( $product, 'minimum' ) : '',
			'product.name_price.maximum' => $product ? self::product_name_price( $product, 'maximum' ) : '',
			'product.name_price.suggested' => $product ? self::product_name_price( $product, 'suggested' ) : '',
			'product.regular_price' => $product ? wc_price( (float) $product->get_regular_price() ) : '',
			'product.sale_price' => $product && '' !== $product->get_sale_price() ? wc_price( (float) $product->get_sale_price() ) : '',
			'product.rrp'      => $product ? self::product_rrp( $product ) : '',
			'product.stock'    => $product ? wc_get_stock_html( $product ) : '',
			'product.url'      => $product ? get_permalink( $product->get_id() ) : '',
			'product.categories' => $product ? wc_get_product_category_list( $product->get_id() ) : '',
			'product.brand'    => $product ? self::product_brand( $product ) : '',
			'product.badges'   => $product ? self::product_badges( $product ) : '',
			'order.number'     => $order ? $order->get_order_number() : '',
			'order.date'       => $order && $order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '',
			'order.total'      => $order ? $order->get_formatted_order_total() : '',
			'payment.details'  => $order ? $order->get_payment_method_title() : '',
			'document.date'    => wp_date( get_option( 'date_format' ) ),
		);
		return apply_filters( 'pandawoo_pro_dynamic_value', $values[ $source ] ?? '', $source, $context );
	}

	public static function fields() {
		$fields = array(
			'shop.name' => __( 'Shop name', 'pandawoo-pro' ), 'shop.url' => __( 'Shop URL', 'pandawoo-pro' ), 'shop.email' => __( 'Shop email', 'pandawoo-pro' ),
			'customer.name' => __( 'Customer name', 'pandawoo-pro' ), 'customer.email' => __( 'Customer email', 'pandawoo-pro' ),
			'product.name' => __( 'Product name', 'pandawoo-pro' ), 'product.sku' => __( 'Product SKU', 'pandawoo-pro' ), 'product.price' => __( 'Product price', 'pandawoo-pro' ),
			'product.woocommerce_price' => __( 'WooCommerce product price', 'pandawoo-pro' ), 'product.name_price.minimum' => __( 'Minimum amount', 'pandawoo-pro' ), 'product.name_price.maximum' => __( 'Maximum amount', 'pandawoo-pro' ), 'product.name_price.suggested' => __( 'Suggested customer amount', 'pandawoo-pro' ),
			'product.regular_price' => __( 'Regular product price', 'pandawoo-pro' ), 'product.sale_price' => __( 'Sale price', 'pandawoo-pro' ), 'product.rrp' => __( 'Recommended retail price', 'pandawoo-pro' ),
			'product.stock' => __( 'Product stock', 'pandawoo-pro' ), 'product.url' => __( 'Product URL', 'pandawoo-pro' ), 'product.categories' => __( 'Product categories', 'pandawoo-pro' ), 'product.brand' => __( 'Product brand', 'pandawoo-pro' ), 'product.badges' => 'Produktbanner',
			'order.number' => __( 'Order number', 'pandawoo-pro' ), 'order.date' => __( 'Order date', 'pandawoo-pro' ), 'order.total' => __( 'Order total', 'pandawoo-pro' ), 'payment.details' => __( 'Payment details', 'pandawoo-pro' ), 'document.date' => __( 'Document date', 'pandawoo-pro' ),
		);
		if ( function_exists( 'pandawoo_suite_load_module' ) && pandawoo_suite_load_module( 'contributors' ) ) $fields = PandaWoo_Pro_Contributors::dynamic_fields( $fields );
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			foreach ( (array) acf_get_field_groups() as $group ) {
				foreach ( (array) acf_get_fields( $group ) as $field ) {
					if ( empty( $field['name'] ) || in_array( $field['type'] ?? '', array( 'tab', 'accordion', 'message' ), true ) ) continue;
					$fields[ 'acf:' . sanitize_key( $field['name'] ) ] = sprintf( 'ACF: %s', sanitize_text_field( $field['label'] ?: $field['name'] ) );
				}
			}
		}
		return (array) apply_filters( 'pandawoo_pro_dynamic_fields', $fields );
	}

	/** Central definitions can be reused by every current and future composer. */
	public static function field_definitions() {
		$definitions = array();
		foreach ( self::fields() as $key => $label ) {
			$category = strstr( $key, '.', true );
			if ( false === $category ) $category = 0 === strpos( $key, 'acf:' ) ? 'acf' : 'custom';
			$definitions[ $key ] = array(
				'id' => $key,
				'label' => $label,
				'category' => sanitize_key( $category ),
				'token' => '{{ ' . $key . ' }}',
				'type' => 0 === strpos( $key, 'acf:' ) ? 'external' : 'fixed',
				'fallback' => '',
			);
		}
		return (array) apply_filters( 'pandawoo_pro_dynamic_field_definitions', $definitions );
	}

	private static function acf_value( $field, $context ) {
		$field = sanitize_key( $field );
		$object_id = self::context_object_id( $context );
		if ( function_exists( 'get_field' ) ) $value = get_field( $field, $object_id ?: false );
		else $value = $object_id ? get_post_meta( $object_id, $field, true ) : '';
		if ( is_array( $value ) ) $value = implode( ', ', array_map( static function ( $item ) { return is_scalar( $item ) ? (string) $item : ''; }, $value ) );
		return is_scalar( $value ) ? esc_html( (string) $value ) : '';
	}

	private static function product_rrp( $product ) {
		$value = '';
		foreach ( array( '_pandawoo_rrp', '_alg_msrp', '_wgm_product_uvp', 'b2bking_regular_product_price' ) as $key ) {
			$value = $product->get_meta( $key, true );
			if ( '' !== (string) $value ) break;
		}
		$value = apply_filters( 'pandawoo_pro_product_rrp', $value, $product );
		return is_numeric( $value ) ? wc_price( (float) $value ) : wp_kses_post( (string) $value );
	}

	private static function product_woocommerce_price( $product ) {
		if ( function_exists( 'pandawoo_suite_load_module' ) ) pandawoo_suite_load_module( 'name-price' );
		if ( class_exists( 'PandaWoo_Pro_Name_Price' ) ) return PandaWoo_Pro_Name_Price::woocommerce_price_html( $product );
		$raw = $product->get_price( 'edit' );
		return is_numeric( $raw ) ? wc_price( wc_get_price_to_display( $product, array( 'price' => (float) $raw ) ) ) : '';
	}

	private static function product_name_price( $product, $key ) {
		if ( function_exists( 'pandawoo_suite_load_module' ) ) pandawoo_suite_load_module( 'name-price' );
		return class_exists( 'PandaWoo_Pro_Name_Price' ) ? PandaWoo_Pro_Name_Price::dynamic_amount_html( $product, $key ) : '';
	}

	private static function product_brand( $product ) {
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) continue;
			$terms = get_the_term_list( $product->get_id(), $taxonomy, '', ', ' );
			if ( $terms && ! is_wp_error( $terms ) ) return $terms;
		}
		return '';
	}

	private static function product_badges( $product ) {
		if ( ! function_exists( 'pandawoo_suite_load_module' ) || ! pandawoo_suite_load_module( 'product-badges' ) ) return '';
		return PandaWoo_Pro_Product_Badges::render( $product, array( 'display'=>'inline' ) );
	}

	private static function product( $context ) {
		$context_product = $context['product'] ?? null;
		if ( $context_product && is_a( $context_product, 'WC_Product' ) ) return $context_product;

		foreach ( array( 'product_id', 'object_id' ) as $key ) {
			$id = absint( $context[ $key ] ?? 0 );
			if ( $id && function_exists( 'wc_get_product' ) ) {
				$candidate = wc_get_product( $id );
				if ( $candidate && is_a( $candidate, 'WC_Product' ) ) return $candidate;
			}
		}

		// Theme builders such as Avada expose the product belonging to the current
		// postcard through WooCommerce's loop global. Resolve it for every shortcode
		// invocation so multiple cards never reuse the product from a previous card.
		global $product;
		if ( $product && is_a( $product, 'WC_Product' ) ) return $product;

		$id = absint( get_the_ID() );
		if ( ! $id || ! function_exists( 'wc_get_product' ) ) return null;
		$candidate = wc_get_product( $id );
		return $candidate && is_a( $candidate, 'WC_Product' ) ? $candidate : null;
	}

	private static function context_object_id( $context ) {
		foreach ( array( 'object_id', 'product_id', 'order_id' ) as $key ) {
			$id = absint( $context[ $key ] ?? 0 );
			if ( $id ) return $id;
		}

		global $product;
		if ( $product && is_a( $product, 'WC_Product' ) ) return absint( $product->get_id() );
		return absint( get_the_ID() );
	}

	private static function order( $context ) {
		$order = $context['order'] ?? null;
		if ( $order && is_a( $order, 'WC_Order' ) ) return $order;
		$id = absint( $context['order_id'] ?? 0 );
		return $id && function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
	}

	private static function user( $context, $order ) {
		$id = absint( $context['user_id'] ?? ( $order ? $order->get_customer_id() : get_current_user_id() ) );
		return $id ? get_userdata( $id ) : null;
	}
}
