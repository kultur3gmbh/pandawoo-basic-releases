<?php
/**
 * Plugin Name: PandaWoo Basic
 * Description: Shared PandaWoo administration and mobile WooCommerce product capture.
 * Version: 0.5.5
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Update URI: https://github.com/kultur3gmbh/pandawoo-basic-releases
 * Requires Plugins: woocommerce
 * License: GPL-2.0-or-later
 * Text Domain: pandawoo-basic
 */

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;
// Display the local product artwork on the Plugins screen, including offline installs.
add_filter( 'plugin_row_meta', static function ( $links, $file ) {
	if ( plugin_basename( __FILE__ ) === $file ) {
		array_unshift( $links, '<img alt="" width="34" height="34" style="vertical-align:middle" src="' . esc_url( plugins_url( 'assets/pandawoo-basic-icon.svg', __FILE__ ) ) . '">' );
	}
	return $links;
}, 10, 2 );


define( 'PANDAWOO_BASIC_VERSION', '0.5.5' );

if ( ! class_exists( '\Panda_Public_Updater', false ) ) {
	require_once __DIR__ . '/includes/class-panda-public-updater.php';
}
new \Panda_Public_Updater( plugin_basename( __FILE__ ), PANDAWOO_BASIC_VERSION, array(
	'repository'   => 'kultur3gmbh/pandawoo-basic-releases',
	'slug'         => 'pandawoo-basic',
	'name'         => 'PandaWoo Basic',
	'asset_prefix' => 'pandawoo-basic',
	'manifest'     => 'pandawoo-basic-update.json',
) );

add_filter( 'plugins_api', static function ( $info, $action, $args ) {
	if ( 'plugin_information' !== $action || 'pandawoo-basic' !== ( $args->slug ?? '' ) || ! is_object( $info ) || is_wp_error( $info ) ) {
		return $info;
	}
	$url = 'https://pandacosmo.com/pandawoo-basic-changelog/#version-' . rawurlencode( $info->version );
	$note = PANDAWOO_BASIC_VERSION === $info->version ? '<p>' . esc_html( 0 === strpos( determine_locale(), 'de' ) ? 'Verständliche Feldnamen in der Produktauswahl, im Warenkorb und in Bestellpositionen. Der Texteditor erhält einen Radiergummi und PandaWoo Basic ein eigenes Einkaufskorb-Symbol.' : __( 'Readable product, cart and order item labels, a text editor eraser and a shopping basket icon for PandaWoo Basic.', 'pandawoo-basic' ) ) . '</p>' : '';
	$info->icons = array( 'svg' => plugins_url( 'assets/pandawoo-basic-icon.svg', __FILE__ ) );
	$info->sections['changelog'] = $note . '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'View changelog', 'pandawoo-basic' ) . '</a></p>';
	return $info;
}, 30, 3 );

require_once __DIR__ . '/includes/class-pandawoo-fields.php';
add_filter( 'register_meta_args', array( '\PandaWoo_Fields', 'register_labels' ), 20, 4 );
add_filter( 'woocommerce_order_item_display_meta_key', array( '\PandaWoo_Fields', 'order_label' ), 90, 2 );
add_filter( 'woocommerce_get_item_data', array( '\PandaWoo_Fields', 'cart_labels' ), 90 );
require_once __DIR__ . '/includes/class-mobile-access.php';
require_once __DIR__ . '/includes/class-mobile-products.php';
require_once __DIR__ . '/includes/class-mobile-api.php';
require_once __DIR__ . '/includes/class-quick-web-view.php';
require_once __DIR__ . '/includes/class-quick-web-app.php';
require_once __DIR__ . '/includes/class-settings-ui.php';
require_once __DIR__ . '/includes/class-shop-settings.php';
require_once __DIR__ . '/includes/class-catalog-mode.php';
require_once __DIR__ . '/includes/class-editions.php';
add_action( 'plugins_loaded', array( Editions::class, 'boot' ), -1 );
require_once __DIR__ . '/includes/class-simple-checkout.php';
require_once __DIR__ . '/includes/class-product-search-settings.php';
require_once __DIR__ . '/includes/class-product-search-query.php';
require_once __DIR__ . '/includes/class-product-search.php';

add_action( 'plugins_loaded', static function () {
	if ( ! class_exists( '\WooCommerce' ) ) {
		return;
	}
	if ( ! Editions::legacy_active() && ! class_exists( 'PandaWoo_Pro_Product_Archive', false ) ) {
		require_once __DIR__ . '/includes/class-pandawoo-pro-product-archive.php';
		\PandaWoo_Pro_Product_Archive::boot();
	}
	Mobile_Access::register();
	Mobile_API::register();
	Quick_Web_App::register( __FILE__ );
	Settings_UI::register( __FILE__ );
	Shop_Settings::register();
	Catalog_Mode::register();
	Simple_Checkout::register( __FILE__ );
	Product_Search_Settings::register();
	Product_Search_Query::register();
	Product_Search::register( __FILE__ );
}, 60 );

add_filter( 'pre_set_site_transient_update_plugins', static function ( $updates ) {
	$file = plugin_basename( __FILE__ );
	foreach ( array( 'response', 'no_update' ) as $status ) {
		if ( isset( $updates->{$status}[ $file ] ) && is_object( $updates->{$status}[ $file ] ) ) {
			$updates->{$status}[ $file ]->icons = array( 'svg' => plugins_url( 'assets/pandawoo-basic-icon.svg', __FILE__ ) );
		}
	}
	return $updates;
}, 99 );
