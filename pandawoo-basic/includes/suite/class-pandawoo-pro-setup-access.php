<?php

defined( 'ABSPATH' ) || exit;

/** Guard paid configuration storage, independent of the editor or submission route. */
use PandaWoo\Basic\Editions;

final class PandaWoo_Pro_Setup_Access {
	private static $options = array(
		'pandawoo_pro_sales_tools', 'pandawoo_pro_sales_promotion', 'pandawoo_pro_product_filters',
		'pandawoo_pro_product_search', 'pandawoo_pro_product_badges', 'pandawoo_pro_document_templates',
		'pandawoo_pro_visual_layouts', 'pandawoo_pro_email_designer', 'pandawoo_pro_name_price',
		'pandawoo_pro_gift_voucher_settings', 'pandawoo_pro_provider_settings',
	);
	public static function boot() {
		foreach ( self::$options as $option ) {
			if ( Editions::active( self::edition( $option ) ) ) add_filter( 'pre_update_option_' . $option, array( __CLASS__, 'option' ), 20, 3 );
		}
		add_filter( 'update_post_metadata', array( __CLASS__, 'metadata' ), 20, 5 );
		add_filter( 'add_post_metadata', array( __CLASS__, 'metadata' ), 20, 5 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}
	public static function option( $value, $old, $option ) {
		if ( self::allowed( $old, $value, self::edition( $option ) ) ) return $value;
		if ( get_current_user_id() ) set_transient( 'pandawoo_setup_denied_' . get_current_user_id(), 1, 60 );
		return $old;
	}
	public static function metadata( $check, $id, $key, $value, $previous = null ) {
		if ( ! Editions::active( 'flow' ) || null !== $check || ! in_array( $key, array( '_pandawoo_pro_custom_tabs', '_pandawoo_pro_name_your_price', '_pandawoo_coupon_auto_apply', '_pandawoo_coupon_start_date', '_pandawoo_coupon_roles' ), true ) ) return $check;
		if ( ! in_array( get_post_type( $id ), array( 'product', 'product_variation', 'shop_coupon' ), true ) ) return $check;
		if ( self::allowed( get_post_meta( $id, $key, true ), $value ) ) return $check;
		if ( get_current_user_id() ) set_transient( 'pandawoo_setup_denied_' . get_current_user_id(), 1, 60 );
		return false;
	}
	private static function edition( $option ) {
		return 'pandawoo_pro_document_templates' === $option ? 'pro' : 'flow';
	}
	public static function allowed( $old, $value, $edition = 'flow' ) {
		if ( Editions::supports_license( 'write', array(), $edition ) ) return true;
		return ! empty( $old ) && Editions::supports_license( 'maintain', array( 'existing' => true ), $edition ) && ! self::extends( $old, $value );
	}
	/** Existing values may be corrected or removed; new entries and enabled functions require setup rights. */
	public static function extends( $old, $value, $key = '' ) {
		if ( $old === $value ) return false;
		if ( is_array( $value ) ) {
			if ( ! is_array( $old ) ) return ! empty( $value );
			foreach ( $value as $name => $item ) {
				if ( ! array_key_exists( $name, $old ) ) { if ( ! empty( $item ) ) return true; continue; }
				if ( self::extends( $old[ $name ], $item, (string) $name ) ) return true;
			}
			return false;
		}
		if ( empty( $value ) ) return false;
		if ( empty( $old ) ) return true;
		// Stable identities and selected resource lists cannot be swapped to add new setups.
		if ( preg_match( '/(?:^id$|_id$|_ids$|^field$|^source$|^document_type$)/', $key ) ) return (string) $old !== (string) $value;
		if ( is_int( $old ) || is_bool( $old ) ) return ( 1 === $value || true === $value ) && ! $old;
		return false;
	}
	public static function notice() {
		$key = 'pandawoo_setup_denied_' . get_current_user_id();
		if ( ! get_transient( $key ) ) return;
		delete_transient( $key );
		echo '<div class="notice notice-error"><p>' . esc_html( ContactPanda_License::operation_error()->get_error_message() ) . '</p></div>';
	}
}
