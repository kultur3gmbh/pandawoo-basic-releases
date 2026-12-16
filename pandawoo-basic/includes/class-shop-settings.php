<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Shop_Settings {
	const PAGE = 'pandawoo-settings';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 999 );
		add_action( 'admin_enqueue_scripts', static function () {
			if ( self::PAGE === ( $_GET['page'] ?? '' ) ) {
				Settings_UI::enqueue();
			}
			wp_add_inline_style( 'common', '#toplevel_page_pandawoo .wp-submenu a[href="admin.php?page=pandawoo-settings"], #toplevel_page_pandawoo-pro .wp-submenu a[href="admin.php?page=pandawoo-pro-settings"] { border-top: 1px solid rgba(255,255,255,.25); margin-top: 6px; padding-top: 10px; } .pandawoo-basic-settings .nav-tab-active { background:#5c5c5c; border-color:#5c5c5c; color:#fff; }' );
		} );
	}

	public static function menu() {
		global $submenu;
		$parent = Quick_Web_App::MENU;
		$aliases = array(
			Quick_Web_App::PAGE => array( Quick_Web_App::class, 'connection' ),
			'pandawoo-flow-settings' => array( '\PandaWoo_Pro', 'render_settings' ),
			'pandawoo-pro-product-tabs' => array( '\PandaWoo_Pro_Sales_Tools', 'render_product_tabs' ),
			'pandawoo-pro-product-filters' => array( '\PandaWoo_Pro_Product_Filters', 'render_settings' ),
		);
		foreach ( $aliases as $slug => $callback ) {
			$item = remove_submenu_page( $parent, $slug );
			if ( $item ) {
				add_submenu_page( '', $item[3] ?? $item[0], $item[0], $item[1], $slug, $callback );
			}
		}
		add_submenu_page( $parent, __( 'Settings', 'pandawoo-basic' ), __( 'Settings', 'pandawoo-basic' ), 'edit_products', self::PAGE, array( __CLASS__, 'render' ) );

		if ( isset( $submenu['pandawoo-pro'] ) ) {
			$order = array( 'pandawoo-pro', 'pandawoo-pro-document-templates', 'pandawoo-pro-integrations', 'pandawoo-pro-order-transfer' );
			$rank = static function ( $item ) use ( $order ) {
				if ( 'pandawoo-pro-settings' === $item[2] ) {
					return count( $order ) + 1;
				}
				$position = array_search( $item[2], $order, true );
				return false === $position ? count( $order ) : $position;
			};
			usort( $submenu['pandawoo-pro'], static function ( $a, $b ) use ( $rank ) {
				return $rank( $a ) <=> $rank( $b );
			} );
		}
	}

	public static function url( $tab ) {
		return add_query_arg( array( 'page' => self::PAGE, 'settings_tab' => $tab ), admin_url( 'admin.php' ) );
	}

	private static function tabs() {
		$tabs = array();
		if ( Editions::active( 'flow' ) && current_user_can( 'manage_options' ) ) {
			$tabs['general'] = __( 'General settings', 'pandawoo-pro' );
			$tabs['appearance'] = __( 'Appearance', 'pandawoo-pro' );
		}
		if ( class_exists( '\PandaWoo_Pro_Sales_Tools', false ) && current_user_can( 'manage_woocommerce' ) ) {
			$tabs['product_tabs'] = __( 'Product tabs', 'pandawoo-pro' );
		}
		if ( current_user_can( 'manage_woocommerce' ) ) {
			$tabs['features'] = __( 'Shop features', 'pandawoo-basic' );
		}
		if ( Mobile_Access::can_use( wp_get_current_user() ) ) {
			$tabs['mobile'] = __( 'Mobile connection', 'pandawoo-basic' );
		}
		return $tabs;
	}

	public static function active_tab() {
		if ( self::PAGE !== ( $_GET['page'] ?? '' ) ) {
			return '';
		}
		$tabs = self::tabs();
		$tab = sanitize_key( wp_unslash( $_GET['settings_tab'] ?? '' ) );
		return isset( $tabs[ $tab ] ) ? $tab : ( array_key_first( $tabs ) ?? '' );
	}

	public static function render() {
		$tab = self::active_tab();
		if ( '' === $tab ) {
			wp_die( esc_html__( 'You do not have permission to access PandaWoo.', 'pandawoo-basic' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap pandawoo-basic-settings"><h1>' . esc_html__( 'Settings', 'pandawoo-basic' ) . '</h1>';
		$links = array();
		foreach ( self::tabs() as $key => $label ) {
			$links[ $key ] = array( $label, self::url( $key ) );
		}
		Settings_UI::tabs( $links, $tab );
		if ( 'features' === $tab ) {
			Catalog_Mode::settings();
		} elseif ( 'mobile' === $tab ) {
			Quick_Web_App::connection( true );
		} elseif ( 'product_tabs' === $tab ) {
			\PandaWoo_Pro_Sales_Tools::render_product_tabs( true );
		} else {
			\PandaWoo_Pro::render_settings( $tab );
		}
		echo '</div>';
	}
}
