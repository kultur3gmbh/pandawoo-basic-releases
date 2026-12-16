<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Catalog_Mode {
	const GROUP  = 'pandawoo_shop_features';
	const OPTION = 'pandawoo_basic_catalog_mode';

	public static function register() {
		add_action( 'admin_init', static function () {
			register_setting( self::GROUP, 'pandawoo_catalog_hide_prices', array( 'type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean' ) );
			register_setting( self::GROUP, self::OPTION, array( 'type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean', 'default' => false ) );
		} );
		add_filter( 'option_page_capability_' . self::GROUP, static function () { return 'manage_woocommerce'; } );

		add_action( 'woocommerce_product_options_general_product_data', static function () {
			woocommerce_wp_select( array( 'id' => '_pandawoo_catalog_mode', 'label' => 'Katalogmodus', 'options' => self::choices() ) );
		} );
		add_action( 'woocommerce_admin_process_product_object', static function ( $product ) {
			if ( isset( $_POST['_pandawoo_catalog_mode'] ) && current_user_can( 'edit_post', $product->get_id() ) ) {
				$mode = sanitize_key( wp_unslash( $_POST['_pandawoo_catalog_mode'] ) );
				if ( isset( self::choices()[ $mode ] ) ) $product->update_meta_data( '_pandawoo_catalog_mode', $mode );
			}
		} );
		add_action( 'product_cat_edit_form_fields', static function ( $term ) {
			if ( ! current_user_can( 'edit_term', $term->term_id ) ) return;
			wp_nonce_field( 'pandawoo_catalog_category', '_pandawoo_catalog_nonce' );
			echo '<tr><th><label for="pandawoo-cat-mode">Katalogmodus</label></th><td><select id="pandawoo-cat-mode" name="pandawoo_catalog_category">';
			foreach ( self::choices() as $key => $label ) echo '<option value="' . esc_attr( $key ) . '"' . selected( get_term_meta( $term->term_id, '_pandawoo_catalog_mode', true ), $key, false ) . '>' . esc_html( $label ) . '</option>';
			echo '</select></td></tr>';
		} );
		add_action( 'edited_product_cat', static function ( $id ) {
			if ( ! current_user_can( 'edit_term', $id ) || ! isset( $_POST['pandawoo_catalog_category'], $_POST['_pandawoo_catalog_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_pandawoo_catalog_nonce'] ) ), 'pandawoo_catalog_category' ) ) return;
			$mode = sanitize_key( wp_unslash( $_POST['pandawoo_catalog_category'] ) );
			if ( isset( self::choices()[ $mode ] ) ) update_term_meta( $id, '_pandawoo_catalog_mode', $mode );
		} );
		add_filter( 'woocommerce_add_to_cart_validation', static function ( $passed, $id ) {
			if ( ! self::restricted( $id ) ) return $passed;
			if ( ! wc_has_notice( self::message(), 'error' ) ) wc_add_notice( self::message(), 'error' );
			return false;
		}, PHP_INT_MAX, 2 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', static function ( $product ) {
			if ( self::restricted( $product ) ) throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'pandawoo_catalog_mode', self::message(), 403 );
		} );
		add_action( 'woocommerce_after_checkout_validation', static function ( $data, $errors ) {
			if ( self::cart_restricted() ) $errors->add( 'pandawoo_catalog_mode', self::message() );
		}, 10, 2 );
		add_action( 'woocommerce_store_api_cart_errors', static function ( $errors ) {
			if ( self::cart_restricted() ) $errors->add( 'pandawoo_catalog_mode', self::message() );
		} );
		add_filter( 'woocommerce_loop_add_to_cart_link', static function ( $html, $product ) {
			return self::restricted( $product ) ? '' : $html;
		}, PHP_INT_MAX, 2 );
		add_action( 'wp', static function () {
			if ( is_product() && self::restricted( get_queried_object_id() ) ) remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30 );
		} );
		add_filter( 'woocommerce_get_price_html', static function ( $price, $product ) {
			return get_option( 'pandawoo_catalog_hide_prices' ) && self::restricted( $product ) ? '' : $price;
		}, 99, 2 );
		add_filter( 'pre_do_shortcode_tag', static function ( $output, $tag, $atts ) {
			if ( ( 'woocommerce_checkout' === $tag || ( 'woocommerce_cart' === $tag && ( ! WC()->cart || WC()->cart->is_empty() ) ) ) && ! is_wc_endpoint_url() && self::cart_restricted() ) return '<p>' . esc_html( self::message() ) . '</p>';
			return in_array( $tag, array( 'add_to_cart', 'add_to_cart_url' ), true ) && self::restricted( $atts['id'] ?? get_the_ID() ) ? '' : $output;
		}, 10, 3 );
		add_filter( 'render_block', static function ( $html, $block, $instance ) {
			$name = $block['blockName'] ?? '';
			if ( ( 'woocommerce/checkout' === $name || ( 'woocommerce/cart' === $name && ( ! WC()->cart || WC()->cart->is_empty() ) ) ) && ! is_wc_endpoint_url() && self::cart_restricted() ) return '<p>' . esc_html( self::message() ) . '</p>';
			$id = $instance->context['postId'] ?? ( $block['attrs']['productId'] ?? get_the_ID() );
			if ( in_array( $name, array( 'woocommerce/product-button', 'woocommerce/add-to-cart-form', 'woocommerce/add-to-cart-with-options' ), true ) && self::restricted( $id ) ) return '';
			return $html;
		}, 20, 3 );
		add_action( 'template_redirect', static function () {
			if ( ( is_cart() || is_checkout() ) && ! is_wc_endpoint_url() && self::cart_restricted() ) {
				// A mixed cart must stay editable so the customer can remove an unavailable item.
				if ( is_cart() && WC()->cart && ! WC()->cart->is_empty() ) return;
				$target = WC()->cart && ! WC()->cart->is_empty() ? wc_get_cart_url() : wc_get_page_permalink( 'shop' );
				if ( $target && ! is_shop() ) { wc_add_notice( self::message(), 'notice' ); wp_safe_redirect( $target ); exit; }
			}
		}, 5 );
	}

	private static function choices() {
		return array( '' => 'Vorgabe übernehmen', 'catalog' => 'Nur Katalog', 'sell' => 'Kauf erlauben' );
	}

	public static function restricted( $product ) {
		$id = $product instanceof \WC_Product ? ( $product->get_parent_id() ?: $product->get_id() ) : absint( $product );
		if ( $id ) {
			if ( ! ( $product instanceof \WC_Product ) && 'product_variation' === get_post_type( $id ) ) $id = wp_get_post_parent_id( $id );
			$mode = get_post_meta( $id, '_pandawoo_catalog_mode', true );
			if ( $mode ) return 'catalog' === $mode;
			$categories = get_the_terms( $id, 'product_cat' );
			$allow = false;
			foreach ( is_array( $categories ) ? $categories : array() as $term ) {
				$mode = get_term_meta( $term->term_id, '_pandawoo_catalog_mode', true );
				if ( 'catalog' === $mode ) return true;
				if ( 'sell' === $mode ) $allow = true;
			}
			if ( $allow ) return false;
		}
		return (bool) get_option( self::OPTION, false );
	}

	private static function cart_restricted() {
		$items = WC()->cart ? WC()->cart->get_cart() : array();
		foreach ( $items as $item ) if ( self::restricted( $item['product_id'] ) ) return true;
		return ! $items && (bool) get_option( self::OPTION, false );
	}

	private static function message() {
		return __( 'This shop is currently a catalogue. Ordering is unavailable.', 'pandawoo-basic' );
	}

	public static function settings() {
		Settings_UI::guard();
		settings_errors();
		echo '<form action="' . esc_url( admin_url( 'options.php' ) ) . '" method="post">';
		settings_fields( self::GROUP );
		echo '<section class="pandawoo-basic-card">';
		echo '<input type="hidden" name="' . esc_attr( self::OPTION ) . '" value="0">';
		Settings_UI::switch_control( self::OPTION, __( 'Shop-wide catalogue mode', 'pandawoo-basic' ), (bool) get_option( self::OPTION ) );
		echo '<input type="hidden" name="pandawoo_catalog_hide_prices" value="0">';
		Settings_UI::switch_control( 'pandawoo_catalog_hide_prices', 'Preise bei Katalogprodukten ausblenden', get_option( 'pandawoo_catalog_hide_prices' ) );
		echo '</section>';
		do_action( 'pandawoo_shop_feature_controls' );
		Settings_UI::save();
		echo '</form>';
	}
}
