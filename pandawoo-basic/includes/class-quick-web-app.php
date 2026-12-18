<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Quick_Web_App {
	const MENU = 'pandawoo';
	const PAGE = 'pandawoo-mobile';
	const APP_QUERY = 'pandawoo_quick_app';
	const WEB_PAIR = 'pandawoo_basic_pair_web';
	const MANIFEST = 'pandawoo_basic_quick_manifest';
	const WORKER = 'pandawoo_basic_quick_worker';
	private static $plugin_file;
	private static $page_hook;

	public static function register( $plugin_file ) {
		self::$plugin_file = $plugin_file;
		add_action( 'init', static function () {
			load_plugin_textdomain( 'pandawoo-basic', false, dirname( plugin_basename( self::$plugin_file ) ) . '/languages' );
			// The retained WebApp assets use their established translation catalogue.
			load_plugin_textdomain( 'pandawoo-quick', false, dirname( plugin_basename( self::$plugin_file ) ) . '/languages' );
		} );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_filter( 'menu_order', array( __CLASS__, 'order_shop_menus' ), 100 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'template_redirect', array( __CLASS__, 'render' ), 0 );
		foreach ( array( self::WEB_PAIR => 'pair', self::MANIFEST => 'manifest', self::WORKER => 'worker' ) as $action => $handler ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, $handler ) );
			add_action( 'admin_post_nopriv_' . $action, array( __CLASS__, $handler ) );
		}
	}

	public static function menu() {
		if ( ! self::legacy_web_app() ) {
			add_menu_page( 'PandaWoo', 'PandaWoo', 'edit_products', self::MENU, array( __CLASS__, 'overview' ), 'dashicons-store', 55.55 );
			add_submenu_page( self::MENU, 'PandaWoo', __( 'Overview', 'pandawoo-basic' ), 'edit_products', self::MENU, array( __CLASS__, 'overview' ) );
		}
		self::$page_hook = add_submenu_page( self::MENU, __( 'Mobile connection', 'pandawoo-basic' ), __( 'Mobile connection', 'pandawoo-basic' ), 'edit_products', self::PAGE, array( __CLASS__, 'connection' ) );
		do_action( 'pandawoo_basic_admin_menu', self::MENU );
	}

	public static function order_shop_menus( $menu_order ) {
		$panda_menus = array_values( array_intersect( array( self::MENU, 'pandawoo-pro', 'cpls-dashboard' ), $menu_order ) );
		$shop_menus = array(
			'woocommerce',
			'edit.php?post_type=product',
			'wc-reports',
			'admin.php?page=wc-settings&tab=checkout&from=PAYMENTS_MENU_ITEM',
			'wc-admin&path=/payments/connect',
			'wc-admin&path=/payments/overview',
			'woocommerce-analytics',
			'wc-admin&path=/analytics/overview',
			'woocommerce-marketing',
		);
		$remaining = array_values( array_diff( $menu_order, $panda_menus ) );
		$shop_positions = array_keys( array_intersect( $remaining, $shop_menus ) );
		if ( ! $panda_menus || ! $shop_positions ) {
			return $menu_order;
		}

		array_splice( $remaining, max( $shop_positions ) + 1, 0, $panda_menus );
		return $remaining;
	}

	public static function overview() {
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'You do not have permission to access PandaWoo.', 'pandawoo-basic' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>PandaWoo</h1><p><a class="button" href="' . esc_url( Shop_Settings::url( 'mobile' ) ) . '">' . esc_html__( 'Mobile connection', 'pandawoo-basic' ) . '</a></p>';
		echo '<section class="card"><h2>' . esc_html__( 'New in this version', 'pandawoo-basic' ) . ' ' . esc_html( PANDAWOO_BASIC_VERSION ) . '</h2><ul class="ul-disc"><li>' . esc_html( 0 === strpos( determine_locale(), 'de' ) ? 'Die gemeinsame Feldauswahl unterstützt WooCommerce, ACF und öffentliche Meta-Keys für Bestellungen, Kunden, Positionen, Produkte und Varianten. Felder lassen sich mit Text kombinieren.' : __( 'The shared field picker combines WooCommerce, ACF and public order, customer, line item, product and variation metadata with text.', 'pandawoo-basic' ) ) . '</li></ul><p><a href="' . esc_url( 'https://pandacosmo.com/pandawoo-basic-changelog/#version-' . PANDAWOO_BASIC_VERSION ) . '">' . esc_html__( 'View changelog', 'pandawoo-basic' ) . '</a></p></section>';
		do_action( 'pandawoo_basic_overview' );
		echo '</div>';
	}

	public static function admin_assets( $hook ) {
		if ( $hook !== self::$page_hook && 'admin_page_' . self::PAGE !== $hook && 'mobile' !== Shop_Settings::active_tab() ) {
			return;
		}
		if ( ! wp_script_is( 'wc-qrcode', 'registered' ) ) {
			wp_register_script( 'wc-qrcode', WC()->plugin_url() . '/assets/js/jquery-qrcode/jquery.qrcode.min.js', array( 'jquery' ), WC_VERSION, true );
		}
		wp_enqueue_script( 'wc-qrcode' );
		wp_add_inline_style( 'common', '.pandawoo-basic-connect .button { border-color:#8c8f94; color:#3c434a; background:#fff; } .pandawoo-basic-connect .button:hover { background:#5c5c5c; border-color:#5c5c5c; color:#fff; } .pandawoo-basic-connect .button:focus-visible { outline:2px solid #5c5c5c; outline-offset:2px; }' );
		wp_add_inline_script( 'wc-qrcode', 'jQuery(function($){$("[data-pandawoo-qr]").each(function(){if($.fn.qrcode){$(this).qrcode({text:this.dataset.pandawooQr,width:240,height:240});}});});' );
	}

	public static function connection( $embedded = false ) {
		if ( ! Mobile_Access::can_use( wp_get_current_user() ) ) {
			wp_die( esc_html__( 'You need permission to edit products and upload images.', 'pandawoo-basic' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		echo '<div class="' . ( $embedded ? 'pandawoo-basic-connect' : 'wrap pandawoo-basic-connect' ) . '">';
		if ( ! $embedded ) {
			echo '<h1>' . esc_html__( 'Mobile connection', 'pandawoo-basic' ) . '</h1>';
		}
		if ( ! is_ssl() ) {
			echo '<p>' . esc_html__( 'Open this WordPress page over HTTPS to pair a device.', 'pandawoo-basic' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'Choose the app you want to connect. Each code can be used once within ten minutes.', 'pandawoo-basic' ) . '</p>';
		$channels = array( 'web' => __( 'Quick WebApp', 'pandawoo-basic' ), 'native' => __( 'PandaWoo Quick for iPhone', 'pandawoo-basic' ) );
		$posted = $_POST['pandawoo_basic_channel'] ?? '';
		$selected = is_string( $posted ) ? sanitize_key( wp_unslash( $posted ) ) : '';
		if ( isset( $channels[ $selected ] ) ) {
			check_admin_referer( self::PAGE );
		}
		foreach ( $channels as $channel => $label ) {
			echo '<section style="margin-block:1.5rem"><h2>' . esc_html( $label ) . '</h2>';
			if ( ( 'web' === $channel && self::legacy_web_app() ) || ( 'native' === $channel && class_exists( '\PandaWoo_Quick_IPhone_Test', false ) ) ) {
				echo '<p>' . esc_html__( 'The existing PandaWoo Quick plugin still manages this connection on this shop.', 'pandawoo-basic' ) . '</p></section>';
				continue;
			}
			echo '<form method="post">';
			wp_nonce_field( self::PAGE );
			echo '<button type="submit" class="button" name="pandawoo_basic_channel" value="' . esc_attr( $channel ) . '">' . esc_html__( 'Generate pairing code', 'pandawoo-basic' ) . '</button></form>';
			if ( $selected === $channel ) {
				self::render_code( $channel );
			}
			echo '</section>';
		}
		echo '</div>';
	}

	private static function render_code( $channel ) {
		$code = Mobile_Access::issue( $channel );
		if ( is_wp_error( $code ) ) {
			echo '<p role="alert">' . esc_html( $code->get_error_message() ) . '</p>';
			return;
		}
		$payload = add_query_arg( 'pairing', '1', self::app_url() ) . '#pair=' . $code;
		if ( 'native' === $channel ) {
			$payload = 'pandawoo-quick://pair?' . http_build_query( array( 'endpoint' => Mobile_API::native_endpoint(), 'shop' => Mobile_Access::shop()['id'], 'code' => $code ), '', '&', PHP_QUERY_RFC3986 );
		}
		echo '<div data-pandawoo-qr="' . esc_attr( $payload ) . '" style="background:#fff;display:table;padding:12px;margin-block:12px"></div>';
		echo '<label for="pandawoo-pair-key">' . esc_html__( 'Pairing code to copy', 'pandawoo-basic' ) . '</label><textarea id="pandawoo-pair-key" class="large-text code" rows="3" readonly>' . esc_textarea( $payload ) . '</textarea>';
	}

	private static function legacy_web_app() {
		return class_exists( '\PandaWoo_Quick_Core', false );
	}

	private static function app_url() {
		return add_query_arg( self::APP_QUERY, '1', home_url( '/' ) );
	}

	public static function assets() {
		return plugin_dir_url( self::$plugin_file ) . 'assets/';
	}

	public static function logo() {
		$logo = (int) get_theme_mod( 'custom_logo' );
		return ( $logo ? wp_get_attachment_image_url( $logo, 'thumbnail' ) : '' ) ?: get_site_icon_url( 96, self::assets() . 'pandawoo-quick-icon-mark.svg' );
	}

	public static function pair() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || self::legacy_web_app() ) {
			wp_die( esc_html__( 'Pairing is unavailable.', 'pandawoo-basic' ), '', array( 'response' => 405 ) );
		}
		nocache_headers();
		$code = $_POST['code'] ?? null;
		$session = Mobile_Access::redeem( is_string( $code ) ? wp_unslash( $code ) : null, 'web' );
		if ( is_wp_error( $session ) ) {
			wp_die( esc_html( $session->get_error_message() ), '', array( 'response' => $session->get_error_data()['status'] ) );
		}
		$previous = Mobile_Access::browser_session();
		if ( $previous ) {
			delete_option( $previous['key'] );
		}
		Mobile_Access::browser_cookie( $session['token'], $session['expires'] );
		wp_safe_redirect( self::app_url(), 303 );
		exit;
	}

	public static function render() {
		if ( ! isset( $_GET[ self::APP_QUERY ] ) || self::legacy_web_app() ) {
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex' );
		$session = Mobile_Access::browser_session();
		echo '<!doctype html><html ';
		language_attributes();
		echo '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>PandaWoo Quick</title>';
		echo '<link rel="stylesheet" href="' . esc_url( self::asset( 'app.css' ) ) . '">';
		if ( ! $session || '1' === ( $_GET['pairing'] ?? '' ) ) {
			echo '</head><body class="pwq-body"><main class="pwq"><section class="pwq-card"><h1>PandaWoo Quick</h1><p>' . esc_html__( 'Open a pairing link or scan a QR code from PandaWoo in WordPress.', 'pandawoo-basic' ) . '</p>';
			echo '<form id="pandawoo-web-pair" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::WEB_PAIR ) . '"><input type="hidden" name="code"><button class="pwq-button primary" type="submit" hidden>' . esc_html__( 'Connect to this shop', 'pandawoo-basic' ) . '</button></form>';
			echo '<script src="' . esc_url( self::asset( 'pair.js' ) ) . '" defer></script></section></main></body></html>';
			exit;
		}
		echo '<link rel="manifest" href="' . esc_url( self::action_url( self::MANIFEST ) ) . '"><link rel="apple-touch-icon" href="' . esc_url( self::assets() . 'pandawoo-quick-app-icon-192.png' ) . '"><meta name="theme-color" content="#ffd300"></head><body class="pwq-body">';
		Quick_Web_View::render();
		$endpoints = array();
		foreach ( array( 'list', 'get', 'save', 'delete', 'disconnect' ) as $operation ) {
			$endpoints[ $operation ] = rest_url( Mobile_API::API . '/web/' . $operation );
		}
		$config = array( 'endpoints' => $endpoints, 'deviceNonce' => $session['csrf'], 'serviceWorkerUrl' => self::action_url( self::WORKER ), 'serviceWorkerScope' => self::scope(),
			'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ), 'i18n' => require __DIR__ . '/web-app-text.php' );
		echo '<script>window.PANDAWOO_QUICK=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';</script><script src="' . esc_url( self::asset( 'panda-rich-text.js' ) ) . '" defer></script><script src="' . esc_url( self::asset( 'app.js' ) ) . '" defer></script></body></html>';
		exit;
	}

	private static function asset( $name ) {
		return add_query_arg( 'v', (string) filemtime( dirname( self::$plugin_file ) . '/assets/' . $name ), self::assets() . $name );
	}

	private static function action_url( $action ) {
		return add_query_arg( 'action', $action, admin_url( 'admin-post.php' ) );
	}

	private static function scope() {
		return wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/';
	}

	public static function manifest() {
		nocache_headers();
		header( 'Content-Type: application/manifest+json; charset=UTF-8' );
		$icons = array();
		foreach ( array( 192, 512 ) as $size ) {
			$icons[] = array( 'src' => self::assets() . 'pandawoo-quick-app-icon-' . $size . '.png', 'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => 'any maskable' );
		}
		echo wp_json_encode( array( 'name' => 'PandaWoo Quick', 'short_name' => 'PandaWoo', 'start_url' => self::app_url(), 'scope' => home_url( '/' ), 'display' => 'standalone', 'theme_color' => '#ffd300', 'icons' => $icons ) );
		exit;
	}

	public static function worker() {
		nocache_headers();
		header( 'Content-Type: application/javascript; charset=UTF-8' );
		header( 'Service-Worker-Allowed: ' . self::scope() );
		echo "self.addEventListener('install',()=>self.skipWaiting());self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));self.addEventListener('fetch',()=>{});";
		exit;
	}
}
