<?php

use PandaWoo\Basic\Editions;

defined( 'ABSPATH' ) || exit;

/** Owns the classic cart/checkout presentation while WooCommerce runs the purchase. */
final class PandaWoo_Purchase_Layout {
	const OPTION = 'contactpanda_woocommerce_settings';

	public static function register() {
		add_action( 'admin_init', static function () {
			register_setting( \PandaWoo\Basic\Catalog_Mode::GROUP, 'pandawoo_review_description', array( 'sanitize_callback' => static function ( $value ) {
				return in_array( $value, array( 'short', 'full' ), true ) ? $value : '';
			} ) );
			register_setting( \PandaWoo\Basic\Catalog_Mode::GROUP, 'pandawoo_review_image', array( 'sanitize_callback' => 'rest_sanitize_boolean' ) );
		} );
		add_action( 'pandawoo_shop_feature_controls', static function () {
			echo '<section class="pandawoo-basic-card"><h2>Bestellübersicht</h2><input type="hidden" name="pandawoo_review_image" value="0">';
			\PandaWoo\Basic\Settings_UI::switch_control( 'pandawoo_review_image', 'Produktbild anzeigen', get_option( 'pandawoo_review_image', true ) );
			echo '<p><label>Produktbeschreibung <select name="pandawoo_review_description">';
			foreach ( array( '' => 'Ausblenden', 'short' => 'Kurzbeschreibung', 'full' => 'Lange Beschreibung' ) as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $value, get_option( 'pandawoo_review_description', '' ), false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label></p></section>';
		} );
		add_filter( 'wc_get_template', array( __CLASS__, 'template' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_before_template_part', array( __CLASS__, 'before_review' ), 10, 3 );
		add_action( 'woocommerce_after_template_part', array( __CLASS__, 'after_review' ), 10, 3 );
	}

	public static function active() {
		return self::owns( 'checkout' ) || self::owns( 'cart' );
	}

	public static function owns( $surface ) {
		if ( ! Editions::active( 'flow' ) ) {
			return false;
		}
		$on_page = 'checkout' === $surface ? is_checkout() && ! is_wc_endpoint_url() : is_cart();
		if ( ! $on_page ) {
			return false;
		}
		$options = (array) get_option( self::OPTION, array() );
		return 'contactpanda' === ( $options[ $surface . '_layout' ] ?? '' );
	}

	public static function template( $located, $name ) {
		$surface = explode( '/', $name, 2 )[0];
		if ( ! in_array( $surface, array( 'cart', 'checkout' ), true ) || ! self::owns( $surface ) ) {
			return $located;
		}
		// Respect specialist plugin templates. Only take over theme and builder presentation.
		$roots = array(
			get_stylesheet_directory(), get_template_directory(),
			WP_PLUGIN_DIR . '/fusion-builder', WP_PLUGIN_DIR . '/fusion-core',
			WP_PLUGIN_DIR . '/elementor-pro', WP_PLUGIN_DIR . '/divi-builder',
		);
		$file = wp_normalize_path( $located );
		foreach ( array_unique( $roots ) as $root ) {
			if ( 0 === strpos( $file, trailingslashit( wp_normalize_path( $root ) ) ) ) {
				$canonical = self::woocommerce_template( $name );
				return is_readable( $canonical ) ? $canonical : $located;
			}
		}
		return $located;
	}

	private static function woocommerce_template( $name ) {
		return wp_normalize_path( WC()->plugin_path() . '/templates/' . $name );
	}

	private static function own_review( $name, $located ) {
		return 'checkout/review-order.php' === $name && self::owns( 'checkout' )
			&& self::woocommerce_template( $name ) === wp_normalize_path( $located );
	}

	public static function before_review( $name, $template_path, $located ) {
		if ( self::own_review( $name, $located ) ) {
			add_filter( 'woocommerce_cart_item_name', array( __CLASS__, 'review_item_name' ), PHP_INT_MAX, 2 );
		}
	}

	public static function after_review( $name, $template_path, $located ) {
		if ( self::own_review( $name, $located ) ) {
			remove_filter( 'woocommerce_cart_item_name', array( __CLASS__, 'review_item_name' ), PHP_INT_MAX );
		}
	}

	public static function review_item_name( $name, $item ) {
		$product = $item['data'] ?? null;
		if ( ! $product instanceof WC_Product ) {
			return $name;
		}
		$description = get_option( 'pandawoo_review_description', '' );
		$text = '';
		if ( in_array( $description, array( 'short', 'full' ), true ) ) {
			$source = $product;
			if ( $product->is_type( 'variation' ) && ! $product->get_description() ) $source = wc_get_product( $product->get_parent_id() );
			if ( $source ) $text = 'short' === $description ? $source->get_short_description() : $source->get_description();
		}
		if ( $text ) $name .= '<small class="pandawoo-review-description">' . esc_html( wp_strip_all_tags( strip_shortcodes( $text ) ) ) . '</small>';
		if ( ! get_option( 'pandawoo_review_image', true ) ) return preg_replace( '/<img\b[^>]*>/i', '', $name );
		if ( preg_match( '/<img\b/i', $name ) ) return $name;
		$image = $product->get_image( 'woocommerce_thumbnail', array( 'alt' => '', 'class' => 'pandawoo-pro-product-image' ) );
		return '<span class="pandawoo-pro-product"><span class="pandawoo-pro-product-thumb">' . $image . '</span><span class="pandawoo-pro-product-name">' . $name . '</span></span>';
	}
}
